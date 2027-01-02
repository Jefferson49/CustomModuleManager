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

use Fig\Http\Message\RequestMethodInterface;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\Module\ModuleCustomInterface;
use Fisharebest\Webtrees\Services\ModuleService;
use Fisharebest\Webtrees\Validator;
use Fisharebest\Webtrees\Webtrees;
use Jefferson49\Webtrees\Helpers\Functions;
use Jefferson49\Webtrees\Internationalization\MoreI18N;
use Jefferson49\Webtrees\Module\CustomModuleManager\Configuration\ModuleUpdateServiceConfiguration;
use Jefferson49\Webtrees\Module\CustomModuleManager\CustomModuleManager;
use Jefferson49\Webtrees\Module\CustomModuleManager\Exceptions\CustomModuleManagerException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

use function redirect;
use function route;

// Code from: Fisharebest\Webtrees\Http\RequestHandlers\ModulesAllAction
final class CustomModuleUpdateAction implements RequestHandlerInterface
{
    public function __construct(
        private readonly ModuleService $module_service,
    ) {
    }
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // Handle module version information from the request
        try {
            $module_names = ModuleUpdateServiceConfiguration::getModuleNames();
        }
        catch (CustomModuleManagerException $ex) {
            $module_names = [];
        }

        //Determine whether a specific module/version is selected in the request
        foreach ($module_names as $module_name => $standard_module_name) {
            $version = Validator::parsedBody($request)->string('version' . $module_name, '');
            if ($version !== '') {
                $version_selected = $version;
                $module_name_selected = $module_name;
                break;
            }
        }

        $module_name_selected = $module_name_selected ?? '';
        $version_selected = $version_selected ?? '';

        // If a specific module/version is selected, forward the request to the CustomModuleUpdatePage handler
        if ($version_selected !== '') {
            $request = $request
                ->withQueryParams([
                    'version' => $version_selected,
                    'module' => $module_name_selected,
                    ])
                ->withMethod(RequestMethodInterface::METHOD_GET);

        $handler = Functions::getFromContainer(CustomModuleUpdatePage::class);

            return $handler->handle($request);
        }

        // Enable or disable modules based on the request parameters
        $modules = $this->module_service->all(true);

        foreach ($modules as $module) {

            if ($module instanceof  ModuleCustomInterface) {
                $enabled_status_included = Validator::parsedBody($request)->string(CustomModuleManager::ENABLED_STATUS_INCLUDED . $module->name(), '');
                $new_status              = Validator::parsedBody($request)->boolean('status-' . $module->name(), false);
                $old_status              = $module->isEnabled();

                if ($enabled_status_included && $new_status !== $old_status) {

                    // webtrees 2.3: DB::table() defines a table schema; queries start with DB::query()
                    if (version_compare(Webtrees::VERSION, '2.3.0-dev', '>=')) {
                        DB::query('module')
                            ->whereEqual('module_name', $module->name())
                            ->update(['status' => $new_status ? 'enabled' : 'disabled']);
                    } else {
                        DB::table('module')
                            ->where('module_name', '=', $module->name())
                            ->update(['status' => $new_status ? 'enabled' : 'disabled']);
                    }

                    if ($new_status) {
                        $message = MoreI18N::xlate('The module “%s” has been enabled.', $module->title());
                    } else {
                        $message = MoreI18N::xlate('The module “%s” has been disabled.', $module->title());
                    }

                    FlashMessages::addMessage($message, 'success');
                }
            }
        }

        return redirect(route(CustomModuleUpdatePage::class));
    }
}
