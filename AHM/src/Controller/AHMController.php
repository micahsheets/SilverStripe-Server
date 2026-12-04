<?php

namespace App\AHM\Controller;

use App\AHM\Model\AHMDevice;
use App\AHM\Model\AHMSnapshot;
use App\AHM\Service\AHMService;
use App\Contract\TouchPanelModuleInterface;
use App\Model\PanelSettings;
use App\Security\PanelSecurityGuard;
use App\Traits\TouchPanelControllerTrait;
use Exception;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Security\Permission;
use SilverStripe\Security\PermissionProvider;
use Throwable;

class AHMController extends Controller implements TouchPanelModuleInterface, PermissionProvider
{
    use TouchPanelControllerTrait;

    public const PERM_ACCESS = 'PANEL_ACCESS_AHM';

    private static string $url_segment = 'panel/ahm';

    private static array $url_handlers = [
        ''             => 'index',
        'status'       => 'status',
        'api'          => 'api',
        'sync-catalog' => 'syncCatalog',
    ];

    private static array $allowed_actions = [
        'index',
        'status',
        'api',
        'syncCatalog',
    ];

    public static function getModuleTitle(): string { return 'AHM Mixer'; }
    public static function getModuleRoute(): string { return '/panel/ahm'; }
    public static function getModulePermission(): string { return self::PERM_ACCESS; }
    public static function getModuleSortOrder(): int { return 25; }

    public function providePermissions(): array
    {
        return [
            self::PERM_ACCESS => [
                'name'     => 'Access Allen & Heath AHM Control',
                'category' => 'AV & Control System',
                'help'     => 'Allows adjusting Allen & Heath AHM zones, input faders, mutes, sends, and presets.',
            ],
        ];
    }

    public function index(HTTPRequest $request)
    {
        $session = $request->getSession();
        if (!PanelSecurityGuard::canAccess($request, self::PERM_ACCESS)) {
            $session->save($request);
            return $this->redirect('/panel/splash');
        }
        $session->save($request);

        return $this->customise([
            'PanelSettings' => PanelSettings::current(),
            'Devices'       => AHMDevice::get()->filter('Active', 1),
        ])->renderWith([
            'App\\AHM\\Controller\\TouchPanelAHM',
            'Page',
        ]);
    }

    public function status(HTTPRequest $request): HTTPResponse
    {
        if (!PanelSecurityGuard::canAccess($request, self::PERM_ACCESS)) {
            return $this->jsonResponse(['success' => false, 'error' => 'Permission denied'], 403);
        }

        $fetchNames = filter_var($request->getVar('names') ?? false, FILTER_VALIDATE_BOOLEAN);
        $service = AHMService::singleton();
        $list = [];

        foreach (AHMDevice::get()->filter('Active', 1) as $dev) {
            $state = $service->getDeviceState($dev, $fetchNames);
            $list[] = [
                'id'         => (int) $dev->ID,
                'title'      => (string) $dev->Title,
                'ip'         => (string) $dev->IPAddress,
                'port'       => (int) ($dev->Port ?: 51325),
                'model'      => $state['model'],
                'locationId' => (int) $dev->LocationID,
                'online'     => $state['online'],
                'syncedAt'   => $state['syncedAt'],
                'zones'      => $state['zones'],
                'inputs'     => $state['inputs'],
                'groups'     => $state['groups'],
                'sends'             => $state['sends'],
                'presets'           => $state['presets'],
                'presetDisplayMode' => (string) ($dev->PresetDisplayMode ?: 'both'),
                'snapshots'         => array_map(static fn(AHMSnapshot $snap): array => [
                    'id'      => (int) $snap->ID,
                    'title'   => (string) $snap->Title,
                    'updated' => (string) $snap->LastEdited,
                ], $dev->Snapshots()->toArray()),
            ];
        }

        return $this->jsonResponse(['success' => true, 'devices' => $list]);
    }

    public function syncCatalog(HTTPRequest $request): HTTPResponse
    {
        if (!$request->isPOST()) {
            return $this->jsonResponse(['success' => false, 'error' => 'POST required'], 405);
        }
        if (!Permission::check('CMS_ACCESS') && !PanelSecurityGuard::canAccess($request, self::PERM_ACCESS)) {
            return $this->jsonResponse(['success' => false, 'error' => 'CMS permission required'], 403);
        }

        $data = $this->parseRequestData($request);
        $deviceId = (int) ($data['device_id'] ?? 0);
        $includeAllXpoints = filter_var($data['include_all_xpoints'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $applyDefaults = filter_var($data['apply_defaults'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $device = AHMDevice::get()->byID($deviceId);
        if (!$device) {
            return $this->jsonResponse(['success' => false, 'error' => 'Save the AHM processor first before syncing.'], 404);
        }

        $newIp = trim((string) ($data['ip_address'] ?? ''));
        if ($newIp !== '' && filter_var($newIp, FILTER_VALIDATE_IP)) {
            $device->IPAddress = $newIp;
        }
        if (!empty($data['port'])) {
            $device->Port = (int) $data['port'];
        }
        if (!empty($data['device_model']) && in_array($data['device_model'], ['AHM-16', 'AHM-32', 'AHM-64'], true)) {
            $device->DeviceModel = (string) $data['device_model'];
        }
        if (!empty($data['midi_channel'])) {
            $device->MidiChannel = max(1, min(16, (int) $data['midi_channel']));
        }

        try {
            $catalog = AHMService::singleton()->fetchFullCatalog($device, $includeAllXpoints);
            $catalog['presets'] = array_map(static fn($n) => [
                'num' => $n, 'label' => "Preset {$n}", 'db' => null, 'muted' => false,
            ], range(1, 500));
            $device->DiscoveredCatalog = json_encode($catalog);

            if ($applyDefaults) {
                $formatLines = static fn(array $items, string $kField): string => implode(
                    "\n",
                    array_map(static fn($item) => $item[$kField] . ':' . $item['label'], $items)
                );
                $device->ZonesConfig = $formatLines($catalog['zones'] ?? [], 'num');
                $device->InputsConfig = $formatLines($catalog['inputs'] ?? [], 'num');
                $device->GroupsConfig = $formatLines($catalog['groups'] ?? [], 'num');
                $device->SendsConfig = $formatLines($catalog['sends'] ?? [], 'key');
                $device->PresetsConfig = '';
            }

            $device->write();
            return $this->jsonResponse(['success' => true, 'catalog' => $catalog]);
        } catch (Throwable $e) {
            return $this->jsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    public function api(HTTPRequest $request): HTTPResponse
    {
        if (!$request->isPOST()) {
            return $this->jsonResponse(['success' => false, 'error' => 'Method Not Allowed'], 405);
        }
        if (!PanelSecurityGuard::canAccess($request, self::PERM_ACCESS)) {
            return $this->jsonResponse(['success' => false, 'error' => 'Permission denied'], 403);
        }

        $data = $this->parseRequestData($request);
        $deviceId = (int) ($data['device_id'] ?? 0);
        $action = strtolower(trim((string) ($data['action'] ?? '')));
        $targetType = strtolower(trim((string) ($data['target_type'] ?? 'zone')));
        $number = (int) ($data['number'] ?? 0);
        $value = $data['value'] ?? null;

        $device = AHMDevice::get()->byID($deviceId);
        if (!$device) {
            return $this->jsonResponse(['success' => false, 'error' => 'AHM processor not found'], 404);
        }

        $service = AHMService::singleton();

        try {
            switch ($action) {
                case 'level':
                    $percent = (float) $value;
                    $db = $service->setLevel($device, $targetType, $number, $percent);
                    $this->safeAudit('Audio_Control', "AHM {$targetType} {$number} level on {$device->Title}", "Level: {$percent}% ({$db} dB)", true, '');
                    return $this->jsonResponse(['success' => true, 'db' => $db]);

                case 'mute':
                    $muted = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                    $service->setMute($device, $targetType, $number, $muted);
                    $this->safeAudit('Audio_Control', "AHM {$targetType} {$number} mute on {$device->Title}", 'Muted: ' . ($muted ? 'Yes' : 'No'), true, '');
                    return $this->jsonResponse(['success' => true, 'muted' => $muted]);

                case 'send_level':
                    $in = (int) ($data['input'] ?? 0);
                    $zone = (int) ($data['zone'] ?? 0);
                    $percent = (float) $value;
                    $db = $service->setCrosspointSend($device, $in, $zone, $percent);
                    $this->safeAudit('Audio_Control', "AHM Send {$in}->{$zone} on {$device->Title}", "Level: {$percent}% ({$db} dB)", true, '');
                    return $this->jsonResponse(['success' => true, 'db' => $db]);

                case 'send_mute':
                    $in = (int) ($data['input'] ?? 0);
                    $zone = (int) ($data['zone'] ?? 0);
                    $muted = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                    $service->setCrosspointMute($device, $in, $zone, $muted);
                    $this->safeAudit('Audio_Control', "AHM Send {$in}->{$zone} mute on {$device->Title}", 'Muted: ' . ($muted ? 'Yes' : 'No'), true, '');
                    return $this->jsonResponse(['success' => true, 'muted' => $muted]);

                case 'preset':
                    $presetNum = (int) $value;
                    $service->recallPreset($device, $presetNum);
                    $this->safeAudit('Audio_Control', "AHM Preset {$presetNum} on {$device->Title}", "Preset: {$presetNum}", true, '');
                    return $this->jsonResponse(['success' => true]);

                case 'snapshot_save':
                    $snapId = (int) ($data['snapshot_id'] ?? 0);
                    $title = trim((string) ($data['title'] ?? ''));
                    if ($snapId > 0) {
                        $snap = AHMSnapshot::get()->filter(['ID' => $snapId, 'DeviceID' => $device->ID])->first();
                        if (!$snap) {
                            return $this->jsonResponse(['success' => false, 'error' => 'Snapshot not found'], 404);
                        }
                        if ($title !== '') {
                            $snap->Title = $title;
                        }
                    } else {
                        if ($title === '') {
                            return $this->jsonResponse(['success' => false, 'error' => 'Snapshot name is required'], 400);
                        }
                        $snap = AHMSnapshot::create();
                        $snap->DeviceID = $device->ID;
                        $snap->Title = $title;
                    }
                    $payload = $service->captureSnapshot($device);
                    $snap->Payload = json_encode($payload);
                    $snap->write();
                    $this->safeAudit('Audio_Control', "AHM Snapshot saved: {$snap->Title} on {$device->Title}", "Snapshot ID: {$snap->ID}", true, '');
                    return $this->jsonResponse(['success' => true, 'snapshot' => ['id' => (int) $snap->ID, 'title' => (string) $snap->Title]]);

                case 'snapshot_recall':
                    $snapId = (int) ($data['snapshot_id'] ?? 0);
                    $snap = AHMSnapshot::get()->filter(['ID' => $snapId, 'DeviceID' => $device->ID])->first();
                    if (!$snap) {
                        return $this->jsonResponse(['success' => false, 'error' => 'Snapshot not found'], 404);
                    }
                    $payload = json_decode((string) $snap->Payload, true);
                    if (!is_array($payload)) {
                        return $this->jsonResponse(['success' => false, 'error' => 'Snapshot data is invalid'], 500);
                    }
                    $service->applySnapshot($device, $payload);
                    $this->safeAudit('Audio_Control', "AHM Snapshot recalled: {$snap->Title} on {$device->Title}", "Snapshot ID: {$snap->ID}", true, '');
                    return $this->jsonResponse(['success' => true]);

                case 'snapshot_delete':
                    $snapId = (int) ($data['snapshot_id'] ?? 0);
                    $snap = AHMSnapshot::get()->filter(['ID' => $snapId, 'DeviceID' => $device->ID])->first();
                    if (!$snap) {
                        return $this->jsonResponse(['success' => false, 'error' => 'Snapshot not found'], 404);
                    }
                    $snapTitle = (string) $snap->Title;
                    $snap->delete();
                    $this->safeAudit('Audio_Control', "AHM Snapshot deleted: {$snapTitle} on {$device->Title}", "Snapshot ID: {$snapId}", true, '');
                    return $this->jsonResponse(['success' => true]);

                default:
                    throw new Exception("Unsupported AHM action: {$action}");
            }
        } catch (Throwable $e) {
            $this->safeAudit('Audio_Control', "AHM {$action} failed on {$device->Title}", "Target: {$targetType} {$number}", false, $e->getMessage());
            return $this->jsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
        }
    }

    private function safeAudit(string $category, string $summary, string $details, bool $success, string $error): void
    {
        try {
            $this->extend('onPanelAudit', $category, $summary, $details, $success, $error);
        } catch (Throwable $ignored) {
        }
    }
}
