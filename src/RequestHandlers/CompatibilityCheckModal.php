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

use Fisharebest\Webtrees\Http\ViewResponseTrait;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Module\ModuleCustomInterface;
use Fisharebest\Webtrees\Services\ModuleService;
use Fisharebest\Webtrees\Validator;
use Fisharebest\Webtrees\Webtrees;
use Jefferson49\Webtrees\Module\CustomModuleManager\Configuration\ModuleUpdateServiceConfiguration;
use Jefferson49\Webtrees\Module\CustomModuleManager\CustomModuleManager;
use Jefferson49\Webtrees\Module\CustomModuleManager\Enums\CustomModuleCompatibility;
use Jefferson49\Webtrees\Module\CustomModuleManager\Factories\CustomModuleUpdateFactory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

use function str_replace;
use function version_compare;

/**
 * Compatibility check: which installed modules work with a webtrees version, which need an update, which do not work
 */
class CompatibilityCheckModal implements RequestHandlerInterface
{
    use ViewResponseTrait;

    public const GROUP_READY        = 'ready';
    public const GROUP_UPDATE       = 'update';
    public const GROUP_UNCERTAIN    = 'uncertain';
    public const GROUP_INCOMPATIBLE = 'incompatible';
    public const GROUP_UNKNOWN      = 'unknown';

    /**
     * @param ServerRequestInterface $request
     *
     * @return ResponseInterface
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->layout = 'layouts/ajax';

        $module_service        = new ModuleService();

        $default_version  = Webtrees::VERSION;
        $webtrees_version = trim(Validator::queryParams($request)->string('webtrees_version', $default_version));
        $is_version_valid = version_compare($webtrees_version, CustomModuleManager::VERSION_WEBTREES_MINIMUM) >= 0;

        $groups = [
            self::GROUP_READY        => [],
            self::GROUP_UPDATE       => [],
            self::GROUP_UNCERTAIN    => [],
            self::GROUP_INCOMPATIBLE => [],
            self::GROUP_UNKNOWN      => [],
        ];

        if ($is_version_valid) {
            foreach ($module_service->findByInterface(ModuleCustomInterface::class, true) as $module) {
                $module_name     = $module->name();
                $current_version = $module->customModuleVersion();
                $row             = [
                    'name'       => $module_name,
                    'title'      => str_replace(["\u{26b6} ", "\u{210d} ", "\u{210d}&\u{210d}wt "], '', $module->title()),
                    'current'    => $current_version,
                    'version'    => '',
                    'compat'     => CustomModuleCompatibility::NOT_AVAILABLE,
                    'is_enabled' => $module->isEnabled(),
                    'is_older'   => false,
                ];

                $update_service = ModuleUpdateServiceConfiguration::getUpdateServiceName($module_name) !== ''
                    ? CustomModuleUpdateFactory::make($module_name) : null;

                if ($update_service === null) {
                    $groups[self::GROUP_UNKNOWN][] = $row;
                    continue;
                }

                $row['current'] = CustomModuleManager::normalizeVersion($module_name, $current_version);
                $current_compat = $update_service->getCompatibilityForVersion($current_version, $webtrees_version);
                $info           = $update_service->getCompatibleVersionInfo(false, $webtrees_version);
                $best           = $current_compat->value >= $info['compatiblilty']->value ? $current_compat : $info['compatiblilty'];
                $row['compat']  = $current_compat;

                if ($current_compat->value >= CustomModuleCompatibility::PRESUMABLY_COMPATIBLE->value) {
                    $group = self::GROUP_READY;
                } elseif ($info['compatiblilty']->value >= CustomModuleCompatibility::PRESUMABLY_COMPATIBLE->value
                    && !in_array($info['version'], ['', CustomModuleManager::VERSION_NOT_AVAILABLE], true)
                    && $info['version'] !== $current_version) {
                    $group          = self::GROUP_UPDATE;
                    $row['compat']  = $info['compatiblilty'];
                    $row['version'] = $info['version'] === CustomModuleManager::VERSION_LATEST
                        ? I18N::translate('Latest version')
                        : CustomModuleManager::normalizeVersion($module_name, $info['version']);
                    $row['is_older'] = $info['version'] !== CustomModuleManager::VERSION_LATEST
                        && CustomModuleManager::versionCompare($module_name, $info['version'], $current_version) < 0;
                } elseif ($best === CustomModuleCompatibility::POSSIBLY_COMPATIBLE) {
                    $group         = self::GROUP_UNCERTAIN;
                    $row['compat'] = $best;
                } elseif ($best === CustomModuleCompatibility::NOT_COMPATIBLE) {
                    $group = self::GROUP_INCOMPATIBLE;
                } else {
                    $group = self::GROUP_UNKNOWN;
                }

                $groups[$group][] = $row;
            }

            foreach ($groups as $key => $rows) {
                usort($rows, static fn (array $a, array $b): int => CustomModuleManager::compareTexts($a['title'], $b['title']));
                $groups[$key] = $rows;
            }
        }

        return $this->viewResponse(CustomModuleManager::viewsNamespace() . '::modals/compatibility_check', [
            'title'            => I18N::translate('Compatibility check'),
            'webtrees_version' => $webtrees_version,
            'is_version_valid' => $is_version_valid,
            'installed'        => Webtrees::VERSION,
            'groups'           => $groups,
        ]);
    }
}
