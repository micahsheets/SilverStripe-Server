<?php

namespace App\Extensions;

use App\Model\SystemModule;
use SilverStripe\Admin\CMSMenu;
use SilverStripe\Admin\ModelAdmin;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Extension;

class LeftAndMainMenuOrderExtension extends Extension
{
    private const ROUTE_TO_URL_SEGMENT = [
        '/panel/ahm'        => 'ahm',
        '/panel/ibt'        => 'ibt-matrix',
        '/panel/projector'  => 'projectors',
        '/panel/rodecaster' => 'av-rodecaster',
        '/panel/auctioneer' => 'auctioneers',
        '/panel/camera'     => 'av-cameras',
        '/panel/lighting'   => 'av-lighting',
        '/panel/p300'       => 'p300-dsp',
        '/panel/audio'      => 'av-audio',
        '/panel/video'      => 'av-matrix',
    ];

    public function onBeforeInit(): void
    {
        try {
            $segmentToClass = [];
            foreach (ClassInfo::subclassesFor(ModelAdmin::class, false) as $adminClass) {
                $segment = (string) Config::inst()->get($adminClass, 'url_segment');
                if ($segment !== '') {
                    $segmentToClass[$segment] = $adminClass;
                }
            }

            $priority = 100;
            foreach (SystemModule::get()->sort('SortOrder', 'ASC') as $module) {
                $route = '/' . ltrim((string) $module->Route, '/');
                $segment = self::ROUTE_TO_URL_SEGMENT[$route] ?? null;
                if ($segment && isset($segmentToClass[$segment])) {
                    Config::modify()->set($segmentToClass[$segment], 'menu_priority', $priority--);
                }
            }

            if (method_exists(CMSMenu::class, 'clear_menu') && method_exists(CMSMenu::class, 'populate_menu')) {
                CMSMenu::clear_menu();
                CMSMenu::populate_menu();
            }
        } catch (\Throwable $e) {
            // Skip during initial db:build before SystemModule table exists
        }
    }
}
