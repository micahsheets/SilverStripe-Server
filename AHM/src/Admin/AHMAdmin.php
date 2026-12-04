<?php

namespace App\AHM\Admin;

use App\AHM\Model\AHMDevice;
use App\Model\PanelSettings;
use SilverStripe\Admin\ModelAdmin;
use SilverStripe\Forms\GridField\GridField;
use Symbiote\GridFieldExtensions\GridFieldOrderableRows;

class AHMAdmin extends ModelAdmin
{
    private static string $url_segment = 'ahm';

    private static string $menu_title = 'Allen & Heath AHM';

    private static string $menu_icon_class = 'font-icon-sliders';

    private static int $menu_priority = 62;

    private static array $managed_models = [
        AHMDevice::class,
    ];

    public function canView($member = null)
    {
        if (!PanelSettings::isModuleRouteEnabled('/panel/ahm')) {
            return false;
        }

        return parent::canView($member);
    }

    public function getEditForm($id = null, $fields = null)
    {
        $form = parent::getEditForm($id, $fields);
        $gridFieldName = $this->sanitiseClassName($this->modelClass);
        $gridField = $form->Fields()->dataFieldByName($gridFieldName);

        if (
            $gridField instanceof GridField
            && $this->modelClass === AHMDevice::class
            && class_exists(GridFieldOrderableRows::class)
        ) {
            $gridField->getConfig()->addComponent(GridFieldOrderableRows::create('SortOrder'));
        }

        return $form;
    }
}
