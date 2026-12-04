<?php

namespace App\Extensions;

use SilverStripe\Core\Extension;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldDataColumns;
use SilverStripe\ORM\DataObject;
use Symbiote\GridFieldExtensions\GridFieldOrderableRows;

class OrderableModelAdminExtension extends Extension
{
    public function updateEditForm(Form $form): void
    {
        if (!class_exists(GridFieldOrderableRows::class)) {
            return;
        }

        $schema = DataObject::getSchema();

        foreach ($form->Fields()->dataFields() as $field) {
            if (!$field instanceof GridField) {
                continue;
            }

            $modelClass = $field->getModelClass();
            if (!$modelClass || !$schema->databaseField($modelClass, 'SortOrder')) {
                continue;
            }

            $config = $field->getConfig();
            if (!$config->getComponentByType(GridFieldOrderableRows::class)) {
                $config->addComponent(GridFieldOrderableRows::create('SortOrder'));
            }

            $cols = $config->getComponentByType(GridFieldDataColumns::class);
            if ($cols instanceof GridFieldDataColumns) {
                $displayFields = $cols->getDisplayFields($field);
                if (array_key_exists('SortOrder', $displayFields)) {
                    unset($displayFields['SortOrder']);
                    $cols->setDisplayFields($displayFields);
                }
            }
        }
    }
}
