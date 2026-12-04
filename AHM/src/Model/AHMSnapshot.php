<?php

namespace App\AHM\Model;

use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\DataObject;

class AHMSnapshot extends DataObject
{
    private static string $table_name = 'AHMSnapshot';
    private static string $singular_name = 'AHM Snapshot';
    private static string $plural_name = 'AHM Snapshots';
    private static string $default_sort = 'SortOrder ASC, Title ASC';

    private static array $db = [
        'Title'     => 'Varchar(100)',
        'Payload'   => 'Text',
        'SortOrder' => 'Int',
    ];

    private static array $has_one = [
        'Device' => AHMDevice::class,
    ];

    private static array $summary_fields = [
        'Title'      => 'Snapshot Name',
        'LastEdited' => 'Last Saved',
    ];

    public function getCMSFields(): FieldList
    {
        return FieldList::create(
            TextField::create('Title', 'Snapshot Name'),
            DropdownField::create('DeviceID', 'AHM Processor', AHMDevice::get()->map('ID', 'Title'))
                ->setEmptyString('-- Select AHM Processor --')
        );
    }
}
