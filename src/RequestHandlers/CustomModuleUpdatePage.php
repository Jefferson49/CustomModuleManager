<?php

/**
 * webtrees: online genealogy
 * Copyright (C) 2026 webtrees development team
 *                    <http://webtrees.net>
 *
 * CustomModuleManager (webtrees custom module):
 * Copyright (C) 2026 Markus Hemprich
 *                    <http://www.familienforschung-hemprich.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 *
 * CustomModuleManager
 *
 * A weebtrees(https://webtrees.net) 2.2 custom module to manage custom modules
 *
 */

declare(strict_types=1);

namespace Jefferson49\Webtrees\Module\CustomModuleManager\RequestHandlers;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\Http\RequestHandlers\HomePage;
use Fisharebest\Webtrees\Http\ViewResponseTrait;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Module\ModuleCustomInterface;
use Fisharebest\Webtrees\Module\ModuleThemeInterface;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\ModuleService;
use Fisharebest\Webtrees\User;
use Fisharebest\Webtrees\Validator;
use Fisharebest\Webtrees\Webtrees;
use Jefferson49\Webtrees\Module\CustomModuleManager\Configuration\ModuleUpdateServiceConfiguration;
use Jefferson49\Webtrees\Module\CustomModuleManager\CustomModuleManager;
use Jefferson49\Webtrees\Module\CustomModuleManager\Exceptions\CustomModuleManagerException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;


/**
 * Manage custom module updates
 */
class CustomModuleUpdatePage implements RequestHandlerInterface
{
    use ViewResponseTrait;

    /**
     * @param ServerRequestInterface $request
     *
     * @return ResponseInterface
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $tree                 = Validator::attributes($request)->treeOptional();
        $user                 = Validator::attributes($request)->user();
        $fetch_latest         = Validator::queryParams($request)->boolean('fetch_latest', false);
        $module_name_selected = Validator::queryParams($request)->string('module', '');
        $version_selected     = Validator::queryParams($request)->string('version', '');

        // If no administrator, redirect to home page
        if (!($user instanceof User) OR !Auth::isAdmin($user)) {
            return redirect(route(HomePage::class, ['tree' => $tree?->name()]));
        }

        CustomModuleManager::clearUpdateNotices();

        $this->layout = 'layouts/administration';

        $module_service        = New ModuleService();
        $custom_module_manager = Registry::container()->get(CustomModuleManager::class);

        // Refresh the information about module updates
        $custom_module_manager->checkModuleUpdates(true, false);

        try {
            $module_names = ModuleUpdateServiceConfiguration::getModuleNames();
        }
        catch (CustomModuleManagerException $ex) {
            $module_names = [];
            FlashMessages::addMessage($ex->getMessage(), 'danger');
        }

        return $this->viewResponse(CustomModuleManager::viewsNamespace() . (version_compare(Webtrees::VERSION, '2.3.0-dev', '>=') ? '::module_catalog' : '::module_update'), [
            'title'                                           => I18N::translate('Custom Module Updates'),
            'custom_module_manager'                           => $custom_module_manager,
            'module_service'                                  => $module_service,
            'module_names'                                    => $module_names,
            'custom_modules'                                  => $module_service->findByInterface(ModuleCustomInterface::class, true),
            'themes'                                          => $module_service->findByInterface(ModuleThemeInterface::class, true),
            'fetch_latest'                                    => $fetch_latest,
            'module_name_selected'                            => $module_name_selected,
            'version_selected'                                => $version_selected,
            CustomModuleManager::PREF_MODULES_TO_SHOW         => $custom_module_manager->getPreference(CustomModuleManager::PREF_MODULES_TO_SHOW, CustomModuleManager::PREF_SHOW_ALL),
            CustomModuleManager::PREF_SHOW_COLUMN_DESCR       => boolval($custom_module_manager->getPreference(CustomModuleManager::PREF_SHOW_COLUMN_DESCR, '1')),
            CustomModuleManager::PREF_SHOW_COLUMN_FOLDER      => boolval($custom_module_manager->getPreference(CustomModuleManager::PREF_SHOW_COLUMN_FOLDER, '1')),
            CustomModuleManager::PREF_SHOW_COLUMN_AUTHOR      => boolval($custom_module_manager->getPreference(CustomModuleManager::PREF_SHOW_COLUMN_AUTHOR, '0')),
            CustomModuleManager::PREF_SHOW_COLUMN_CATEGORY    => boolval($custom_module_manager->getPreference(CustomModuleManager::PREF_SHOW_COLUMN_CATEGORY, '1')),
            CustomModuleManager::PREF_SHOW_COLUMN_DATE_ADDED  => boolval($custom_module_manager->getPreference(CustomModuleManager::PREF_SHOW_COLUMN_DATE_ADDED, '1')),
            CustomModuleManager::PREF_SHOW_COLUMN_UPD_SERV    => boolval($custom_module_manager->getPreference(CustomModuleManager::PREF_SHOW_COLUMN_UPD_SERV, '1')),
            CustomModuleManager::PREF_SHOW_COLUMN_DOWNLOADS   => boolval($custom_module_manager->getPreference(CustomModuleManager::PREF_SHOW_COLUMN_DOWNLOADS, '1')),
            CustomModuleManager::PREF_SHOW_COLUMN_SELECT_VERS => boolval($custom_module_manager->getPreference(CustomModuleManager::PREF_SHOW_COLUMN_SELECT_VERS, '1')),
            CustomModuleManager::PREF_SHOW_COLUMN_COMPATIB    => $custom_module_manager->getPreference(CustomModuleManager::PREF_COMP_WEBTREES_VERSION, CustomModuleManager::VERSION_WEBTREES_COMP_DEFAULT) !== '',
            CustomModuleManager::PREF_TABLE_LAYOUT            => $custom_module_manager->getPreference(CustomModuleManager::PREF_TABLE_LAYOUT, CustomModuleManager::TABLE_LAYOUT_STICKY_HEAD),
            CustomModuleManager::PREF_VESTA_CONFIRMED         => boolval($custom_module_manager->getPreference(CustomModuleManager::PREF_VESTA_CONFIRMED, '0')),
            CustomModuleManager::PREF_COMP_WEBTREES_VERSION   => $custom_module_manager->getPreference(CustomModuleManager::PREF_COMP_WEBTREES_VERSION, CustomModuleManager::VERSION_WEBTREES_COMP_DEFAULT),
        ]);
    }
}
