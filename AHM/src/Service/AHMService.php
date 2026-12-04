<?php

namespace App\AHM\Service;

use App\AHM\Model\AHMDevice;
use RuntimeException;
use SilverStripe\Core\Extensible;
use SilverStripe\Core\Injector\Injectable;

class AHMService
{
    use Extensible;
    use Injectable;

    public function fetchFullCatalog(AHMDevice $device, bool $includeAllCrosspoints = false): array
    {
        $max = $device->getMaxChannels();
        $baseCh = $this->getBaseChannel($device);

        $messages = [];
        for ($i = 1; $i <= $max; $i++) {
            $idx = $i - 1;
            $messages[] = $this->buildLevelGet($baseCh, 0, $idx);
            $messages[] = $this->buildMuteGet($baseCh + 0, $idx);
            $messages[] = $this->buildNameGet($baseCh, 0, $idx);
            $messages[] = $this->buildLevelGet($baseCh, 1, $idx);
            $messages[] = $this->buildMuteGet($baseCh + 1, $idx);
            $messages[] = $this->buildNameGet($baseCh, 1, $idx);
        }
        for ($g = 1; $g <= 32; $g++) {
            $idx = $g - 1;
            $messages[] = $this->buildLevelGet($baseCh, 2, $idx);
            $messages[] = $this->buildMuteGet($baseCh + 2, $idx);
            $messages[] = $this->buildNameGet($baseCh, 2, $idx);
        }

        $raw = $this->transactBatched($device, $messages, 16, 60);
        [$levels, $mutes, $names] = $this->parseMidiAndSysExReplies($raw, $baseCh);
        $stateCache = $this->loadStateCache($device);
        $cachedMutes = $stateCache['mutes'] ?? [];
        $cachedLevels = $stateCache['levels'] ?? [];

        $xpointLevels = [];
        $xpointMutes = [];
        $xpMessages = [];
        for ($in = 1; $in <= $max; $in++) {
            for ($z = 1; $z <= $max; $z++) {
                $xpMessages[] = $this->buildCrosspointLevelGet($baseCh, $in - 1, $z - 1);
                $xpMessages[] = $this->buildCrosspointMuteGet($baseCh, $in - 1, $z - 1);
            }
        }
        $xpRaw = $this->transactBatched($device, $xpMessages, 16, 75);
        $this->parseCrosspointReplies($xpRaw, $baseCh, $xpointLevels, $xpointMutes);

        $buildList = static function (int $limit, int $offset, string $prefix) use ($levels, $cachedLevels, $mutes, $cachedMutes, $names): array {
            $out = [];
            for ($n = 1; $n <= $limit; $n++) {
                $key = "{$offset}:" . ($n - 1);
                $midiVal = $levels[$key] ?? ($cachedLevels[$key] ?? 0);
                $out[] = [
                    'num' => $n,
                    'label' => $names[$key] ?? "{$prefix} {$n}",
                    'percent' => self::midiToPercent($midiVal),
                    'db' => round(self::midiToDecibels($midiVal), 1),
                    'muted' => $mutes[$key] ?? ($cachedMutes[$key] ?? false),
                ];
            }
            return $out;
        };

        $hasNonZeroXpoint = !empty(array_filter($xpointLevels, static fn($v) => $v > 0));
        $sends = [];
        for ($in = 1; $in <= $max; $in++) {
            $inLabel = $names['0:' . ($in - 1)] ?? "In {$in}";
            for ($z = 1; $z <= $max; $z++) {
                $pairKey = ($in - 1) . ':' . ($z - 1);
                $replied = isset($xpointLevels[$pairKey]) || isset($xpointMutes[$pairKey]);
                if (!$replied) continue;
                $muted = $xpointMutes[$pairKey] ?? false;
                $assigned = !$muted;
                $midiVal = $xpointLevels[$pairKey] ?? 0;
                if (!$includeAllCrosspoints) {
                    if ($hasNonZeroXpoint && $midiVal === 0) continue;
                    if (!$hasNonZeroXpoint && !$assigned) continue;
                }
                $zoneLabel = $names['1:' . ($z - 1)] ?? "Zone {$z}";
                $sends[] = [
                    'key' => "{$in}>{$z}", 'input' => $in, 'zone' => $z, 'label' => "{$inLabel} -> {$zoneLabel}",
                    'assigned' => $assigned, 'muted' => $muted,
                    'percent' => self::midiToPercent($midiVal), 'db' => round(self::midiToDecibels($midiVal), 1),
                ];
            }
        }

        return [
            'fetchedAt' => date('Y-m-d H:i:s'),
            'model' => (string) ($device->DeviceModel ?: 'AHM-16'),
            'zones' => $buildList($max, 1, 'Zone'),
            'inputs' => $buildList($max, 0, 'Input'),
            'groups' => $buildList(32, 2, 'Group'),
            'sends' => $sends,
        ];
    }

    public function getDeviceState(AHMDevice $device, bool $fetchNames = false): array
    {
        $max = $device->getMaxChannels();
        $zones = $device->parseNumberedList((string) $device->ZonesConfig, $max);
        $inputs = $device->parseNumberedList((string) $device->InputsConfig, $max);
        $groups = $device->parseNumberedList((string) $device->GroupsConfig, 32);
        $sends = $device->parseSendsList((string) $device->SendsConfig, $max);
        $presets = $device->parseNumberedList((string) $device->PresetsConfig, 500);

        $baseCh = $this->getBaseChannel($device);
        $messages = [];
        foreach ([1 => $zones, 0 => $inputs, 2 => $groups] as $offset => $list) {
            foreach ($list as $item) {
                $chByte = $item['num'] - 1;
                $messages[] = $this->buildLevelGet($baseCh, $offset, $chByte);
                $messages[] = $this->buildMuteGet($baseCh + $offset, $chByte);
                if ($fetchNames) {
                    $messages[] = $this->buildNameGet($baseCh, $offset, $chByte);
                }
            }
        }
        foreach ($sends as $s) {
            $messages[] = $this->buildCrosspointLevelGet($baseCh, $s['input'] - 1, $s['zone'] - 1);
            $messages[] = $this->buildCrosspointMuteGet($baseCh, $s['input'] - 1, $s['zone'] - 1);
            if ($fetchNames) {
                $messages[] = $this->buildNameGet($baseCh, 0, $s['input'] - 1);
                $messages[] = $this->buildNameGet($baseCh, 1, $s['zone'] - 1);
            }
        }

        $stateCache = $this->loadStateCache($device);
        $cachedMutes = $stateCache['mutes'] ?? [];
        $cachedLevels = $stateCache['levels'] ?? [];
        $cachedXpLevels = $stateCache['xpLevels'] ?? [];
        $cachedXpMutes = $stateCache['xpMutes'] ?? [];

        $online = false;
        $parsedLevels = $parsedMutes = $parsedNames = $xpointLevels = $xpointMutes = [];
        try {
            $raw = $this->transactBatched($device, $messages, 16, $fetchNames ? 60 : 45);
            if (empty($messages) || $raw !== '') {
                $online = true;
                [$parsedLevels, $parsedMutes, $parsedNames] = $this->parseMidiAndSysExReplies($raw, $baseCh);
                $this->parseCrosspointReplies($raw, $baseCh, $xpointLevels, $xpointMutes);
                if (!empty($parsedLevels) || !empty($parsedMutes) || !empty($xpointLevels) || !empty($xpointMutes)) {
                    $cachedLevels = array_merge($cachedLevels, $parsedLevels);
                    $cachedMutes = array_merge($cachedMutes, $parsedMutes);
                    $cachedXpLevels = array_merge($cachedXpLevels, $xpointLevels);
                    $cachedXpMutes = array_merge($cachedXpMutes, $xpointMutes);
                    $this->saveStateCache($device, [
                        'levels'   => $cachedLevels,
                        'mutes'    => $cachedMutes,
                        'xpLevels' => $cachedXpLevels,
                        'xpMutes'  => $cachedXpMutes,
                    ]);
                }
            }
        } catch (RuntimeException $e) {
            $online = false;
        }

        $hydrate = static function (array $items, int $offset, string $prefix) use ($online, $parsedLevels, $cachedLevels, $parsedMutes, $cachedMutes, $parsedNames): array {
            $out = [];
            foreach ($items as $item) {
                $num = $item['num'];
                $key = "{$offset}:" . ($num - 1);
                $midiVal = $parsedLevels[$key] ?? ($online ? 0 : ($cachedLevels[$key] ?? 0));
                $cfgLabel = trim((string) $item['label']);
                $isGeneric = ($cfgLabel === '' || $cfgLabel === "Ch {$num}" || $cfgLabel === "{$prefix} {$num}");
                $out[] = [
                    'num' => $num,
                    'label' => ($isGeneric && !empty($parsedNames[$key])) ? $parsedNames[$key] : $cfgLabel,
                    'percent' => self::midiToPercent($midiVal),
                    'db' => round(self::midiToDecibels($midiVal), 1),
                    'muted' => $parsedMutes[$key] ?? ($online ? false : ($cachedMutes[$key] ?? false)),
                ];
            }
            return $out;
        };

        $sendItems = [];
        foreach ($sends as $s) {
            $inIdx = $s['input'] - 1;
            $zIdx = $s['zone'] - 1;
            $pairKey = "{$inIdx}:{$zIdx}";
            $midiVal = $xpointLevels[$pairKey] ?? ($online ? 0 : ($cachedXpLevels[$pairKey] ?? 0));
            $muted = $xpointMutes[$pairKey] ?? ($online ? false : ($cachedXpMutes[$pairKey] ?? false));
            $cfgLabel = trim((string) $s['label']);
            $liveLabel = $cfgLabel;
            if (($cfgLabel === '' || $cfgLabel === "In {$s['input']} -> Zone {$s['zone']}") && (!empty($parsedNames["0:{$inIdx}"]) || !empty($parsedNames["1:{$zIdx}"]))) {
                $liveLabel = ($parsedNames["0:{$inIdx}"] ?? "In {$s['input']}") . ' -> ' . ($parsedNames["1:{$zIdx}"] ?? "Zone {$s['zone']}");
            }
            $sendItems[] = [
                'key' => $s['key'], 'input' => $s['input'], 'zone' => $s['zone'], 'label' => $liveLabel,
                'percent' => self::midiToPercent($midiVal), 'db' => round(self::midiToDecibels($midiVal), 1), 'muted' => $muted,
            ];
        }

        return [
            'online' => $online, 'syncedAt' => date('H:i:s'), 'model' => (string) ($device->DeviceModel ?: 'AHM-16'),
            'zones' => $hydrate($zones, 1, 'Zone'), 'inputs' => $hydrate($inputs, 0, 'Input'),
            'groups' => $hydrate($groups, 2, 'Group'), 'sends' => $sendItems, 'presets' => $presets,
        ];
    }

    public function setLevel(AHMDevice $device, string $targetType, int $number, float $percent): float
    {
        $offset = $this->typeToChannelOffset($targetType);
        $midiCh = ($this->getBaseChannel($device) + $offset) & 0x0F;
        $chByte = max(0, min(127, $number - 1));
        $midiVal = self::percentToMidi($percent);

        $state = $this->loadStateCache($device);
        $state['levels']["{$offset}:{$chByte}"] = $midiVal;
        $this->saveStateCache($device, $state);

        try {
            $this->transact($device, pack('CCCCCCCCC', 0xB0 | $midiCh, 0x63, $chByte, 0xB0 | $midiCh, 0x62, 0x17, 0xB0 | $midiCh, 0x06, $midiVal), 65);
        } catch (RuntimeException $ignored) {
        }

        return round(self::midiToDecibels($midiVal), 1);
    }

    public function setMute(AHMDevice $device, string $targetType, int $number, bool $muted): void
    {
        $offset = $this->typeToChannelOffset($targetType);
        $midiCh = ($this->getBaseChannel($device) + $offset) & 0x0F;
        $chByte = max(0, min(127, $number - 1));

        $state = $this->loadStateCache($device);
        $state['mutes']["{$offset}:{$chByte}"] = $muted;
        $this->saveStateCache($device, $state);

        try {
            $this->transact($device, pack('CCCCCC', 0x90 | $midiCh, $chByte, $muted ? 0x7F : 0x3F, 0x90 | $midiCh, $chByte, 0x00), 65);
        } catch (RuntimeException $ignored) {
        }
    }

    public function setCrosspointSend(AHMDevice $device, int $inputNum, int $zoneNum, float $percent): float
    {
        $baseCh = $this->getBaseChannel($device);
        $inIdx = max(0, min(63, $inputNum - 1));
        $zIdx = max(0, min(63, $zoneNum - 1));
        $midiVal = self::percentToMidi($percent);

        $state = $this->loadStateCache($device);
        $state['xpLevels']["{$inIdx}:{$zIdx}"] = $midiVal;
        $this->saveStateCache($device, $state);

        try {
            $this->transact(
                $device,
                $this->buildSysEx($baseCh & 0x0F, 0x02, $inIdx, ($baseCh + 1) & 0x0F, $zIdx, $midiVal),
                35
            );
        } catch (RuntimeException $ignored) {
        }

        return round(self::midiToDecibels($midiVal), 1);
    }

    public function setCrosspointMute(AHMDevice $device, int $inputNum, int $zoneNum, bool $muted): void
    {
        $baseCh = $this->getBaseChannel($device);
        $inIdx = max(0, min(63, $inputNum - 1));
        $zIdx = max(0, min(63, $zoneNum - 1));

        $state = $this->loadStateCache($device);
        $state['xpMutes']["{$inIdx}:{$zIdx}"] = $muted;
        $this->saveStateCache($device, $state);

        try {
            $this->transact(
                $device,
                $this->buildSysEx($baseCh & 0x0F, 0x03, $inIdx, ($baseCh + 1) & 0x0F, $zIdx, $muted ? 0x7F : 0x3F),
                35
            );
        } catch (RuntimeException $ignored) {
        }
    }

    public function recallPreset(AHMDevice $device, int $presetNumber): void
    {
        $zeroIdx = max(1, min(500, $presetNumber)) - 1;
        $baseCh = $this->getBaseChannel($device) & 0x0F;
        $this->transact($device, pack('CCCCC', 0xB0 | $baseCh, 0x00, (int) floor($zeroIdx / 128), 0xC0 | $baseCh, $zeroIdx % 128), 80);
    }

    public function captureSnapshot(AHMDevice $device): array
    {
        $state = $this->getDeviceState($device, false);
        $extract = static fn(array $items): array => array_map(static fn(array $item): array => [
            'num'     => (int) $item['num'],
            'percent' => (float) $item['percent'],
            'muted'   => (bool) $item['muted'],
        ], $items);

        $sends = array_map(static fn(array $s): array => [
            'input'   => (int) $s['input'],
            'zone'    => (int) $s['zone'],
            'percent' => (float) $s['percent'],
            'muted'   => (bool) $s['muted'],
        ], $state['sends'] ?? []);

        return [
            'capturedAt' => date('Y-m-d H:i:s'),
            'zones'      => $extract($state['zones'] ?? []),
            'inputs'     => $extract($state['inputs'] ?? []),
            'groups'     => $extract($state['groups'] ?? []),
            'sends'      => $sends,
        ];
    }

    public function applySnapshot(AHMDevice $device, array $payload): void
    {
        $baseCh = $this->getBaseChannel($device);
        $messages = [];
        $cache = $this->loadStateCache($device);

        $map = ['zones' => 1, 'inputs' => 0, 'groups' => 2];
        foreach ($map as $key => $offset) {
            $midiCh = ($baseCh + $offset) & 0x0F;
            foreach ($payload[$key] ?? [] as $item) {
                $num = (int) ($item['num'] ?? 0);
                if ($num < 1) {
                    continue;
                }
                $chByte = max(0, min(127, $num - 1));
                $midiVal = self::percentToMidi((float) ($item['percent'] ?? 0));
                $muted = (bool) ($item['muted'] ?? false);

                $messages[] = pack('CCCCCCCCC', 0xB0 | $midiCh, 0x63, $chByte, 0xB0 | $midiCh, 0x62, 0x17, 0xB0 | $midiCh, 0x06, $midiVal);
                $messages[] = pack('CCCCCC', 0x90 | $midiCh, $chByte, $muted ? 0x7F : 0x3F, 0x90 | $midiCh, $chByte, 0x00);

                $cache['levels']["{$offset}:{$chByte}"] = $midiVal;
                $cache['mutes']["{$offset}:{$chByte}"] = $muted;
            }
        }

        foreach ($payload['sends'] ?? [] as $s) {
            $in = (int) ($s['input'] ?? 0);
            $zone = (int) ($s['zone'] ?? 0);
            if ($in < 1 || $zone < 1) {
                continue;
            }
            $inIdx = max(0, min(63, $in - 1));
            $zoneIdx = max(0, min(63, $zone - 1));
            $midiVal = self::percentToMidi((float) ($s['percent'] ?? 0));
            $muted = (bool) ($s['muted'] ?? false);

            $messages[] = $this->buildSysEx($baseCh & 0x0F, 0x02, $inIdx, ($baseCh + 1) & 0x0F, $zoneIdx, $midiVal);
            $messages[] = $this->buildSysEx($baseCh & 0x0F, 0x03, $inIdx, ($baseCh + 1) & 0x0F, $zoneIdx, $muted ? 0x7F : 0x3F);

            $cache['xpLevels']["{$inIdx}:{$zoneIdx}"] = $midiVal;
            $cache['xpMutes']["{$inIdx}:{$zoneIdx}"] = $muted;
        }

        $this->saveStateCache($device, $cache);

        if (!empty($messages)) {
            try {
                $this->transactBatched($device, $messages, 16, 45);
            } catch (RuntimeException $ignored) {
            }
        }
    }

    public static function percentToMidi(float $percent): int { return (int) round((max(0.0, min(100.0, $percent)) / 100.0) * 127.0); }
    public static function midiToPercent(int $midi): int { return (int) round((max(0, min(127, $midi)) / 127.0) * 100.0); }
    public static function midiToDecibels(int $midi): float
    {
        if ($midi <= 0) {
            return -90.0;
        }
        $rawDb = $midi >= 107
            ? (($midi - 107) / 20.0) * 10.0
            : (($midi - 107) / 107.0) * 70.0;
        return self::calibratePanelDbToAhm($rawDb);
    }

    public static function calibratePanelDbToAhm(float $panelDb): float
    {
        if ($panelDb <= -85.0) {
            return -90.0;
        }
        if ($panelDb <= -69.4) {
            $ahm = -59.0 + (($panelDb - (-69.4)) / (-58.9 - (-69.4))) * (-40.0 - (-59.0));
            return max(-90.0, $ahm);
        }
        if ($panelDb <= -58.9) {
            return -40.0 + (($panelDb - (-58.9)) / (-1.3 - (-58.9))) * (0.0 - (-40.0));
        }
        if ($panelDb <= -1.3) {
            return 0.0 + (($panelDb - (-1.3)) / (10.0 - (-1.3))) * (10.0 - 0.0);
        }
        return min(10.0, $panelDb);
    }

    private function buildSysEx(int ...$bytes): string
    {
        $packet = [0xF0, 0x00, 0x00, 0x1A, 0x50, 0x12, 0x01, 0x00];
        foreach ($bytes as $b) {
            $packet[] = $b & 0x7F;
        }
        $packet[] = 0xF7;
        return pack('C*', ...$packet);
    }

    private function buildLevelGet(int $baseCh, int $offset, int $chIdx): string
    {
        return $this->buildSysEx(($baseCh + $offset) & 0x0F, 0x01, 0x0B, 0x17, $chIdx & 0x7F);
    }

    private function buildMuteGet(int $midiCh, int $chByte): string
    {
        return $this->buildSysEx($midiCh & 0x0F, 0x01, 0x09, $chByte & 0x7F);
    }

    private function buildNameGet(int $baseCh, int $offset, int $chIdx): string
    {
        return $this->buildSysEx(($baseCh + $offset) & 0x0F, 0x09, $chIdx & 0x7F);
    }

    private function buildCrosspointLevelGet(int $baseCh, int $inIdx, int $zoneIdx): string
    {
        return $this->buildSysEx($baseCh & 0x0F, 0x01, 0x0F, 0x02, $inIdx & 0x3F, ($baseCh + 1) & 0x0F, $zoneIdx & 0x3F);
    }

    private function buildCrosspointMuteGet(int $baseCh, int $inIdx, int $zoneIdx): string
    {
        return $this->buildSysEx($baseCh & 0x0F, 0x01, 0x0F, 0x03, $inIdx & 0x3F, ($baseCh + 1) & 0x0F, $zoneIdx & 0x3F);
    }

    private function getStateCachePath(AHMDevice $device): string
    {
        return rtrim(sys_get_temp_dir(), '/') . '/ahm_state_' . (int) $device->ID . '.json';
    }

    private function loadStateCache(AHMDevice $device): array
    {
        $path = $this->getStateCachePath($device);
        if (!is_file($path)) {
            return ['levels' => [], 'mutes' => [], 'xpLevels' => [], 'xpMutes' => []];
        }
        $data = json_decode((string) @file_get_contents($path), true);
        if (!is_array($data)) {
            return ['levels' => [], 'mutes' => [], 'xpLevels' => [], 'xpMutes' => []];
        }
        return [
            'levels'   => is_array($data['levels'] ?? null) ? $data['levels'] : [],
            'mutes'    => is_array($data['mutes'] ?? null) ? $data['mutes'] : [],
            'xpLevels' => is_array($data['xpLevels'] ?? null) ? $data['xpLevels'] : [],
            'xpMutes'  => is_array($data['xpMutes'] ?? null) ? $data['xpMutes'] : [],
        ];
    }

    private function saveStateCache(AHMDevice $device, array $state): void
    {
        $path = $this->getStateCachePath($device);
        @file_put_contents($path, json_encode($state), LOCK_EX);
        @chmod($path, 0666);
    }

    private function parseMidiAndSysExReplies(string $raw, int $baseCh): array
    {
        $levels = $mutes = $names = $nrpnMsb = $nrpnLsb = [];
        $bytes = array_values(unpack('C*', $raw) ?: []);
        $len = count($bytes);
        $i = 0;
        while ($i < $len) {
            $s = $bytes[$i];
            if ($s === 0xF0) {
                $end = $i + 1;
                while ($end < $len && $bytes[$end] !== 0xF7) $end++;
                if ($end < $len && ($end - $i) >= 11 && $bytes[$i + 1] === 0x00 && $bytes[$i + 2] === 0x00 && $bytes[$i + 3] === 0x1A && $bytes[$i + 4] === 0x50) {
                    $offset = (($bytes[$i + 8] & 0x0F) - $baseCh + 16) % 16;
                    $cmd = $bytes[$i + 9];
                    $chIdx = $bytes[$i + 10];
                    if ($cmd === 0x0A) {
                        $chars = '';
                        for ($k = $i + 11; $k < $end; $k++) {
                            if ($bytes[$k] === 0) break;
                            if ($bytes[$k] >= 32 && $bytes[$k] <= 126) $chars .= chr($bytes[$k]);
                        }
                        if (trim($chars) !== '') $names["{$offset}:{$chIdx}"] = trim($chars);
                    }
                }
                $i = $end + 1;
            } elseif (($s & 0xF0) === 0xB0) {
                $offset = (($s & 0x0F) - $baseCh + 16) % 16;
                $i++;
                while (($i + 1) < $len && $bytes[$i] < 0x80) {
                    $cc = $bytes[$i];
                    $val = $bytes[$i + 1];
                    if ($cc === 0x63) $nrpnMsb[$offset] = $val;
                    elseif ($cc === 0x62) $nrpnLsb[$offset] = $val;
                    elseif ($cc === 0x06 && isset($nrpnMsb[$offset])) {
                        $param = $nrpnLsb[$offset] ?? 0x17;
                        if ($param === 0x17) $levels["{$offset}:{$nrpnMsb[$offset]}"] = $val;
                        elseif ($param === 0x09) $mutes["{$offset}:{$nrpnMsb[$offset]}"] = ($val >= 0x40);
                    }
                    $i += 2;
                }
            } elseif (($s & 0xF0) === 0x90) {
                $offset = (($s & 0x0F) - $baseCh + 16) % 16;
                $i++;
                while (($i + 1) < $len && $bytes[$i] < 0x80) {
                    $chIdx = $bytes[$i];
                    $vel = $bytes[$i + 1];
                    if ($vel >= 0x40) $mutes["{$offset}:{$chIdx}"] = true;
                    elseif ($vel >= 0x01) $mutes["{$offset}:{$chIdx}"] = false;
                    $i += 2;
                }
            } else {
                $i++;
            }
        }
        return [$levels, $mutes, $names];
    }

    private function parseCrosspointReplies(string $raw, int $baseCh, array &$levels, array &$mutes): void
    {
        $bytes = array_values(unpack('C*', $raw) ?: []);
        $len = count($bytes);
        $inCh = $baseCh & 0x0F;
        $zoneCh = ($baseCh + 1) & 0x0F;
        for ($i = 0; $i < $len; $i++) {
            if ($bytes[$i] === 0xF0) {
                $end = $i + 1;
                while ($end < $len && $bytes[$end] !== 0xF7) $end++;
                if (
                    $end < $len
                    && ($end - $i) >= 14
                    && $bytes[$i + 1] === 0x00
                    && $bytes[$i + 2] === 0x00
                    && $bytes[$i + 3] === 0x1A
                    && $bytes[$i + 4] === 0x50
                    && ($bytes[$i + 8] & 0x0F) === $inCh
                    && ($bytes[$i + 11] & 0x0F) === $zoneCh
                ) {
                    $cmd = $bytes[$i + 9];
                    $pair = "{$bytes[$i + 10]}:{$bytes[$i + 12]}";
                    if ($cmd === 0x02) $levels[$pair] = $bytes[$i + 13];
                    elseif ($cmd === 0x03) $mutes[$pair] = ($bytes[$i + 13] >= 0x40);
                }
                $i = $end;
            }
        }
    }

    private function typeToChannelOffset(string $type): int
    {
        return match (strtolower(trim($type))) { 'input', 'inputs' => 0, 'zone', 'zones' => 1, 'group', 'groups', 'dca' => 2, default => throw new RuntimeException("Unsupported AHM target: {$type}") };
    }

    private function getBaseChannel(AHMDevice $device): int { return max(0, min(15, ((int) ($device->MidiChannel ?: 1)) - 1)); }

    private function openSocket(AHMDevice $device)
    {
        $ip = trim((string) $device->IPAddress);
        $port = (int) ($device->Port ?: 51325);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            throw new RuntimeException("Invalid IP for '{$device->Title}'.");
        }
        $fp = @stream_socket_client("tcp://{$ip}:{$port}", $errno, $errstr, 0.75);
        if (!is_resource($fp)) {
            throw new RuntimeException("Unable to connect to AHM at {$ip}:{$port} ({$errstr}).");
        }
        stream_set_blocking($fp, false);
        return $fp;
    }

    private function readSocketWindow($fp, int $maxWaitMs, int $idleGapMs = 15): string
    {
        $raw = '';
        $deadline = microtime(true) + ($maxWaitMs / 1000);
        $hardDeadline = $deadline + ($idleGapMs / 1000);
        while (!feof($fp)) {
            $now = microtime(true);
            if ($now >= $deadline || $now >= $hardDeadline) {
                break;
            }
            $waitUs = max(1_000, min(20_000, (int) (($deadline - $now) * 1_000_000)));
            $read = [$fp];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, $waitUs);
            if ($ready > 0) {
                $chunk = @fread($fp, 8192);
                if ($chunk !== false && $chunk !== '') {
                    $raw .= $chunk;
                    $deadline = min($hardDeadline, microtime(true) + ($idleGapMs / 1000));
                }
            }
        }
        return $raw;
    }

    private function transactBatched(AHMDevice $device, array $messages, int $batchSize = 16, int $batchWaitMs = 45): string
    {
        if (empty($messages)) {
            return '';
        }
        $fp = $this->openSocket($device);
        $ip = trim((string) $device->IPAddress);
        $port = (int) ($device->Port ?: 51325);
        $raw = '';
        foreach (array_chunk($messages, $batchSize) as $chunk) {
            $payload = implode('', $chunk);
            if (@fwrite($fp, $payload) === false) {
                fclose($fp);
                throw new RuntimeException("Failed writing to AHM at {$ip}:{$port}.");
            }
            fflush($fp);
            $raw .= $this->readSocketWindow($fp, $batchWaitMs, 15);
        }
        fclose($fp);
        return $raw;
    }

    private function transact(AHMDevice $device, string $payload, int $readWindowMs = 40): string
    {
        $fp = $this->openSocket($device);
        $ip = trim((string) $device->IPAddress);
        $port = (int) ($device->Port ?: 51325);
        if ($payload !== '' && @fwrite($fp, $payload) === false) {
            fclose($fp);
            throw new RuntimeException("Failed writing to AHM at {$ip}:{$port}.");
        }
        fflush($fp);
        $raw = $this->readSocketWindow($fp, $readWindowMs, 15);
        fclose($fp);
        return $raw;
    }
}
