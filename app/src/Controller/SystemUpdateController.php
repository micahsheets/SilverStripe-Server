<?php

namespace App\Controller;

use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Environment;
use SilverStripe\ORM\DatabaseAdmin;
use SilverStripe\Security\Permission;
use SilverStripe\Security\Security;
use Throwable;
use ZipArchive;

class SystemUpdateController extends Controller
{
    private static string $url_segment = 'admin/system-update';

    private static array $allowed_actions = [
        'index',
        'upload',
    ];

    public function index(HTTPRequest $request): HTTPResponse
    {
        if (!Security::getCurrentUser()) {
            return Security::permissionFailure($this);
        }
        if (!Permission::check('ADMIN')) {
            return $this->jsonResponse(['success' => false, 'error' => 'Admin permission required'], 403);
        }

        return HTTPResponse::create($this->renderWith(['App\\Controller\\SystemUpdateController', 'Page'])->RAW());
    }

    public function upload(HTTPRequest $request): HTTPResponse
    {
        if (!$this->isAuthorized($request)) {
            return $this->jsonResponse(['success' => false, 'error' => 'Unauthorized'], 403);
        }

        if (Security::getCurrentUser() && !Permission::check('ADMIN')) {
            return $this->jsonResponse(['success' => false, 'error' => 'Admin permission required'], 403);
        }

        $uploaded = $request->postVar('patchFile');
        if (!is_array($uploaded) || empty($uploaded['tmp_name']) || !is_uploaded_file($uploaded['tmp_name'])) {
            return $this->jsonResponse(['success' => false, 'error' => 'No valid patch zip uploaded'], 400);
        }

        $zip = new ZipArchive();
        if ($zip->open($uploaded['tmp_name']) !== true) {
            return $this->jsonResponse(['success' => false, 'error' => 'Unable to open zip archive'], 400);
        }

        // 1. Validate manifest.json
        $manifestRaw = $zip->getFromName('manifest.json');
        if (!$manifestRaw) {
            $zip->close();
            return $this->jsonResponse(['success' => false, 'error' => 'Missing manifest.json in patch'], 400);
        }

        $manifest = json_decode($manifestRaw, true);
        if (!is_array($manifest) || ($manifest['target'] ?? '') !== 'av-touchpanel') {
            $zip->close();
            return $this->jsonResponse(['success' => false, 'error' => 'Invalid patch target in manifest.json'], 400);
        }

        // 2. Prevent path traversal attacks before extracting
        $filesWritten = 0;
        $hasHook = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            if (str_contains($entry, '..') || str_starts_with($entry, '/')) {
                $zip->close();
                return $this->jsonResponse(['success' => false, 'error' => "Unsafe path in archive: {$entry}"], 400);
            }
            if (!str_ends_with($entry, '/') && $entry !== 'manifest.json') {
                if ($entry === 'patch-post-install.sh' || $entry === 'patch-post-install.php') {
                    $hasHook = true;
                } else {
                    $filesWritten++;
                }
            }
        }

        // 3. Extract files directly into SilverStripe BASE_PATH
        $extractOk = $zip->extractTo(BASE_PATH);
        $zip->close();

        if (!$extractOk) {
            return $this->jsonResponse(['success' => false, 'error' => 'Failed to extract files (check folder permissions)'], 500);
        }

        @unlink(BASE_PATH . '/manifest.json');

        $postInstallOutput = '';
        if ($hasHook) {
            foreach (['patch-post-install.sh', 'patch-post-install.php'] as $candidateHook) {
                $hookPath = BASE_PATH . '/' . $candidateHook;
                if (is_file($hookPath)) {
                    $hookResult = $this->runPostInstallHook($hookPath, $manifest);
                    @unlink($hookPath);
                    if (!$hookResult['ok']) {
                        return $this->jsonResponse([
                            'success'           => false,
                            'version'           => $manifest['version'] ?? 'unknown',
                            'modules'           => $manifest['modules'] ?? [],
                            'filesWritten'      => $filesWritten,
                            'postInstallOutput' => $hookResult['output'],
                            'error'             => 'Post-install script failed: ' . $hookResult['error'],
                        ], 500);
                    }
                    $postInstallOutput = $hookResult['output'];
                    break;
                }
            }
        }

        // 4. Reset PHP OPcache and clear SilverStripe cache directories
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        foreach (array_merge(glob('/tmp/silverstripe-cache*') ?: [], glob(BASE_PATH . '/silverstripe-cache*') ?: []) as $cacheDir) {
            $this->deleteDirectory($cacheDir);
        }

        // 5. Rebuild database schema & class manifest in-process (works identically on Mac and Pi)
        $buildLog = '';
        try {
            ob_start();
            $dbAdmin = DatabaseAdmin::create();
            $dbAdmin->doBuild(true, true);
            $buildLog = trim(strip_tags((string) ob_get_clean()));
        } catch (Throwable $e) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            return $this->jsonResponse([
                'success' => false,
                'version' => $manifest['version'] ?? 'unknown',
                'modules' => $manifest['modules'] ?? [],
                'filesWritten' => $filesWritten,
                'error' => 'Database rebuild failed: ' . $e->getMessage(),
            ], 500);
        }

        $payload = [
            'success' => true,
            'version' => $manifest['version'] ?? 'unknown',
            'modules' => $manifest['modules'] ?? [],
            'filesWritten' => $filesWritten,
            'buildOutput' => $buildLog !== '' ? $buildLog : 'Database schema and manifest flushed.',
        ];
        if ($postInstallOutput !== '') {
            $payload['postInstallOutput'] = $postInstallOutput;
        }

        return $this->jsonResponse($payload, 200);
    }

    private function runPostInstallHook(string $scriptPath, array $manifest): array
    {
        if (!function_exists('exec')) {
            return ['ok' => false, 'output' => '', 'error' => 'PHP exec() is disabled on this host'];
        }

        $version = (string) ($manifest['version'] ?? 'unknown');
        $modulesJson = json_encode(is_array($manifest['modules'] ?? null) ? $manifest['modules'] : []);
        $envPrefix = sprintf(
            'BASE_PATH=%s PATCH_VERSION=%s PATCH_MODULES=%s',
            escapeshellarg(BASE_PATH),
            escapeshellarg($version),
            escapeshellarg((string) $modulesJson)
        );

        if (str_ends_with($scriptPath, '.php')) {
            $phpCli = is_executable('/usr/local/bin/php') ? '/usr/local/bin/php' : (is_executable('/usr/bin/php') ? '/usr/bin/php' : PHP_BINARY);
            $runner = sprintf('%s %s', escapeshellarg($phpCli), escapeshellarg($scriptPath));
        } else {
            @chmod($scriptPath, 0755);
            $runner = sprintf('/bin/sh %s', escapeshellarg($scriptPath));
        }

        $cmd = sprintf('cd %s && %s %s 2>&1', escapeshellarg(BASE_PATH), $envPrefix, $runner);
        $output = [];
        $exitCode = 1;
        @exec($cmd, $output, $exitCode);
        $text = implode("\n", $output);

        if ($exitCode !== 0) {
            return ['ok' => false, 'output' => $text, 'error' => "Exit code {$exitCode}"];
        }

        return ['ok' => true, 'output' => $text !== '' ? $text : 'Post-install script completed.', 'error' => ''];
    }

    private function deleteDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->deleteDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function isAuthorized(HTTPRequest $request): bool
    {
        if (Security::getCurrentUser()) {
            return true;
        }
        $configuredToken = (string) Environment::getEnv('PANEL_UPDATE_TOKEN');
        $submittedToken = (string) $request->postVar('token');

        return $configuredToken !== '' && hash_equals($configuredToken, $submittedToken);
    }

    private function jsonResponse(array $payload, int $status = 200): HTTPResponse
    {
        return HTTPResponse::create(json_encode($payload, JSON_PRETTY_PRINT), $status)
            ->addHeader('Content-Type', 'application/json');
    }
}
