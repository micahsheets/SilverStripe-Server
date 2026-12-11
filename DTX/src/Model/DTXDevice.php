<?php

namespace App\DTX\Model;

use App\Model\Location;
use SilverStripe\Forms\CheckboxSetField;
use SilverStripe\Forms\CompositeField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\DataObject;

class DTXDevice extends DataObject
{
    private static string $table_name = 'DTXDevice';

    private static string $default_sort = 'SortOrder ASC, Title ASC';

    private static array $db = [
        'Title'         => 'Varchar(255)',
        'IPAddress'     => 'Varchar(45)',
        'ControlPort'   => 'Int',
        'DeviceModel'   => "Enum('DTX-44,DTX-88,DTX-32,DTX-64', 'DTX-44')",
        'PresetsConfig' => 'Text',
        'Active'        => 'Boolean(1)',
        'SortOrder'     => 'Int',
    ];

    private static array $has_one = [
        'Location' => Location::class,
    ];

    private static array $defaults = [
        'ControlPort'   => 5000,
        'DeviceModel'   => 'DTX-44',
        'PresetsConfig' => '',
        'Active'        => 1,
    ];

    private static array $summary_fields = [
        'Title'              => 'Title',
        'IPAddress'          => 'IP Address',
        'ControlPortDisplay' => 'Control Port',
        'DeviceModel'        => 'Model',
        'Location.Title'     => 'Location',
        'Active.Nice'        => 'Active',
    ];

    public function getChannelCapacity(): int
    {
        return match ((string) $this->DeviceModel) {
            'DTX-64' => 64,
            'DTX-32' => 32,
            'DTX-88' => 8,
            default  => 4,
        };
    }

    public function getControlPortDisplay(): string
    {
        return (string) $this->ControlPort;
    }

    /**
     * Parses PresetsConfig lines/entries ("1:Scene 1" or "1") for hard-coded DTX slots 1..16.
     *
     * @return array<int, array{num: int, label: string}>
     */
    public function getSelectedPresets(): array
    {
        $items = [];
        foreach (preg_split('/[\r\n,]+/', trim((string) $this->PresetsConfig)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            [$numStr, $label] = strpos($line, ':') !== false ? explode(':', $line, 2) : [$line, ''];
            $num = (int) trim($numStr);
            if ($num >= 1 && $num <= 16) {
                $cleanLabel = trim($label);
                $items[$num] = [
                    'num'   => $num,
                    'label' => $cleanLabel !== '' ? $cleanLabel : "Preset {$num}",
                ];
            }
        }
        ksort($items);
        return array_values($items);
    }

    public function getCMSFields(): FieldList
    {
        $fields = parent::getCMSFields();

        $fields->replaceField(
            'ControlPort',
            TextField::create('ControlPort', 'Control Port')
                ->setAttribute('type', 'number')
                ->setAttribute('inputmode', 'numeric')
                ->setAttribute('step', '1')
                ->setAttribute('min', '1')
                ->setAttribute('max', '65535')
                ->setDescription('UDP/TCP control port (default: 5000)')
        );

        $fields->removeByName('PresetsConfig');

        $selectedMap = [];
        foreach ($this->getSelectedPresets() as $preset) {
            $selectedMap[$preset['num']] = $preset['label'];
        }

        $presetOptions = [];
        $labelFields = [];
        for ($i = 1; $i <= 16; $i++) {
            $presetOptions[$i] = "Preset {$i}";
            $labelFields[] = TextField::create("PresetLabel_{$i}", "Preset {$i} Label")
                ->setValue($selectedMap[$i] ?? "Preset {$i}");
        }

        $fields->addFieldsToTab(
            'Root.Presets',
            [
                LiteralField::create(
                    'DTXPresetsHelp',
                    '<p class="alert alert-info">Check which of the 16 DTX presets should appear on the touch panel, and customize their button labels.</p>'
                ),
                CheckboxSetField::create('EnabledDTXPresets', 'Show Presets on Touch Panel', $presetOptions)
                    ->setValue(array_keys($selectedMap)),
                CompositeField::create($labelFields)->setName('DTXPresetLabels'),
            ]
        );

        return $fields;
    }

    public function onBeforeWrite(): void
    {
        parent::onBeforeWrite();

        $input = !empty($_POST) ? $_POST : $_REQUEST;

        $checked = [];
        if (isset($input['EnabledDTXPresets']) && is_array($input['EnabledDTXPresets'])) {
            foreach ($input['EnabledDTXPresets'] as $val) {
                $num = (int) $val;
                if ($num >= 1 && $num <= 16) {
                    $checked[$num] = true;
                }
            }
        } elseif ($this->PresetsConfig !== null && trim((string) $this->PresetsConfig) !== '') {
            foreach ($this->getSelectedPresets() as $preset) {
                $checked[$preset['num']] = true;
            }
        }

        if (!empty($checked) || isset($input['EnabledDTXPresets'])) {
            $existingMap = [];
            foreach ($this->getSelectedPresets() as $ex) {
                $existingMap[$ex['num']] = $ex['label'];
            }

            $lines = [];
            for ($i = 1; $i <= 16; $i++) {
                if (!isset($checked[$i])) {
                    continue;
                }
                $rawLabel = isset($input["PresetLabel_{$i}"]) ? trim((string) $input["PresetLabel_{$i}"]) : '';
                if ($rawLabel === '' && isset($existingMap[$i])) {
                    $rawLabel = $existingMap[$i];
                }
                $finalLabel = $rawLabel !== '' ? $rawLabel : "Preset {$i}";
                $lines[] = "{$i}:{$finalLabel}";
            }
            $this->PresetsConfig = implode("\n", $lines);
        }
    }
}
