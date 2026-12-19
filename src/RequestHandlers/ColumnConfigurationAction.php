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

use Composer\Semver\VersionParser;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Validator;
use Jefferson49\Webtrees\Module\CustomModuleManager\CustomModuleManager;
use Jefferson49\Webtrees\Module\CustomModuleManager\RequestHandlers\CustomModuleUpdatePage;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

use Exception;

use function redirect;
use function route;

class ColumnConfigurationAction implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $show_column_description    = Validator::parsedBody($request)->boolean(CustomModuleManager::PREF_SHOW_COLUMN_DESCR, false);
        $show_column_folder         = Validator::parsedBody($request)->boolean(CustomModuleManager::PREF_SHOW_COLUMN_FOLDER, false);
        $show_column_author         = Validator::parsedBody($request)->boolean(CustomModuleManager::PREF_SHOW_COLUMN_AUTHOR, false);
        $show_column_category       = Validator::parsedBody($request)->boolean(CustomModuleManager::PREF_SHOW_COLUMN_CATEGORY, false);
        $show_column_date_added     = Validator::parsedBody($request)->boolean(CustomModuleManager::PREF_SHOW_COLUMN_DATE_ADDED, false);
        $show_column_update_service = Validator::parsedBody($request)->boolean(CustomModuleManager::PREF_SHOW_COLUMN_UPD_SERV, false);
        $show_column_downloads      = Validator::parsedBody($request)->boolean(CustomModuleManager::PREF_SHOW_COLUMN_DOWNLOADS, false);
        $show_column_select_version = Validator::parsedBody($request)->boolean(CustomModuleManager::PREF_SHOW_COLUMN_SELECT_VERS, false);
        $table_layout               = Validator::parsedBody($request)->string(CustomModuleManager::PREF_TABLE_LAYOUT, CustomModuleManager::TABLE_LAYOUT_STICKY_HEAD);
        $webtrees_version           = Validator::parsedBody($request)->string(CustomModuleManager::PREF_COMP_WEBTREES_VERSION);

        if ($webtrees_version !== '') {

            // Validate version
            $parser = new VersionParser();
            try {
                $parser->normalize($webtrees_version);
            } catch (Exception $e) {
                $webtrees_version = '';
            }
        }

        $custom_module_manager = Registry::container()->get(CustomModuleManager::class);

        $custom_module_manager->setPreference(CustomModuleManager::PREF_SHOW_COLUMN_DESCR, $show_column_description ? '1' : '0');
        $custom_module_manager->setPreference(CustomModuleManager::PREF_SHOW_COLUMN_FOLDER, $show_column_folder ? '1' : '0');
        $custom_module_manager->setPreference(CustomModuleManager::PREF_SHOW_COLUMN_AUTHOR, $show_column_author ? '1' : '0');
        $custom_module_manager->setPreference(CustomModuleManager::PREF_SHOW_COLUMN_CATEGORY, $show_column_category ? '1' : '0');
        $custom_module_manager->setPreference(CustomModuleManager::PREF_SHOW_COLUMN_DATE_ADDED, $show_column_date_added ? '1' : '0');
        $custom_module_manager->setPreference(CustomModuleManager::PREF_SHOW_COLUMN_UPD_SERV, $show_column_update_service ? '1' : '0');
        $custom_module_manager->setPreference(CustomModuleManager::PREF_SHOW_COLUMN_DOWNLOADS, $show_column_downloads ? '1' : '0');
        $custom_module_manager->setPreference(CustomModuleManager::PREF_SHOW_COLUMN_SELECT_VERS, $show_column_select_version ? '1' : '0');
        $custom_module_manager->setPreference(CustomModuleManager::PREF_TABLE_LAYOUT, $table_layout);
        $custom_module_manager->setPreference(CustomModuleManager::PREF_COMP_WEBTREES_VERSION, $webtrees_version);

        return redirect(route(CustomModuleUpdatePage::class));
    }
}
