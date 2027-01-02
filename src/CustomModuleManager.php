<?php

/**
 * webtrees: online genealogy
 * Copyright (C) 2026 webtrees development team
 *                    <http://webtrees.net>
 *
 * Fancy Research Links (webtrees custom module):
 * Copyright (C) 2026 Carmen Just
 *                    <https://justcarmen.nl>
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

namespace Jefferson49\Webtrees\Module\CustomModuleManager;

use Composer\Semver\Comparator;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\Http\Middleware\AuthAdministrator;
use Fisharebest\Webtrees\Http\ViewResponseTrait;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Module\AbstractModule;
use Fisharebest\Webtrees\Module\ModuleConfigInterface;
use Fisharebest\Webtrees\Module\ModuleConfigTrait;
use Fisharebest\Webtrees\Module\ModuleCustomInterface;
use Fisharebest\Webtrees\Module\ModuleGlobalInterface;
use Fisharebest\Webtrees\Module\ModuleGlobalTrait;
use Fisharebest\Webtrees\Module\ModuleLanguageInterface;
use Fisharebest\Webtrees\Module\ModuleListInterface;
use Fisharebest\Webtrees\Module\ModuleListTrait;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\ModuleService;
use Fisharebest\Webtrees\Validator;
use Fisharebest\Webtrees\Session;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\View;
use Fisharebest\Webtrees\Webtrees;
use Jefferson49\Webtrees\Exceptions\GithubCommunicationError;
use Jefferson49\Webtrees\Exceptions\HostingPlatformCommunicationError;
use Jefferson49\Webtrees\Helpers\Functions;
use Jefferson49\Webtrees\Helpers\WebtreesVersion;
use Jefferson49\Webtrees\Http\Middleware\RequireHttpPostMethod;
use Jefferson49\Webtrees\Log\CustomModuleLogInterface;
use Jefferson49\Webtrees\Log\CustomModuleLogTrait;
use Jefferson49\Webtrees\Module\CustomModuleManager\Configuration\ModuleUpdateServiceConfiguration;
use Jefferson49\Webtrees\Module\CustomModuleManager\Factories\CustomModuleUpdateFactory;
use Jefferson49\Webtrees\Module\CustomModuleManager\ModuleUpdates\CodebergModuleUpdate;
use Jefferson49\Webtrees\Module\CustomModuleManager\ModuleUpdates\GithubModuleUpdate;
use Jefferson49\Webtrees\Module\CustomModuleManager\ModuleUpdates\PlatformModuleUpdate;
use Jefferson49\Webtrees\Module\CustomModuleManager\RequestHandlers\ColumnConfigurationAction;
use Jefferson49\Webtrees\Module\CustomModuleManager\RequestHandlers\ColumnConfigurationModal;
use Jefferson49\Webtrees\Module\CustomModuleManager\RequestHandlers\CompatibilityCheckModal;
use Jefferson49\Webtrees\Module\CustomModuleManager\RequestHandlers\CustomModuleUpdateAction;
use Jefferson49\Webtrees\Module\CustomModuleManager\RequestHandlers\CustomModuleUpdatePage;
use Jefferson49\Webtrees\Module\CustomModuleManager\RequestHandlers\IgnoreUpdateAction;
use Jefferson49\Webtrees\Module\CustomModuleManager\RequestHandlers\ModuleInformationModal;
use Jefferson49\Webtrees\Module\CustomModuleManager\RequestHandlers\ModuleUpgradeWizardPage;
use Jefferson49\Webtrees\Module\CustomModuleManager\RequestHandlers\ModuleUpgradeWizardStep;
use Jefferson49\Webtrees\Module\CustomModuleManager\RequestHandlers\ReleaseNotesModal;
use Jefferson49\Webtrees\Module\CustomModuleManager\RequestHandlers\UpdateNotificationAction;
use Jefferson49\Webtrees\Module\CustomModuleManager\RequestHandlers\VestaInformationAction;
use Jefferson49\Webtrees\Module\CustomModuleManager\RequestHandlers\VestaInformationModal;
use Jefferson49\Webtrees\Module\ModuleCustomTrait;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use RuntimeException;
use Throwable;


class CustomModuleManager extends AbstractModule implements
    CustomModuleLogInterface,
    MiddlewareInterface,
	ModuleConfigInterface,
    ModuleCustomInterface,
    ModuleGlobalInterface,
    ModuleListInterface
{
    use CustomModuleLogTrait;
    use ModuleConfigTrait;
    use ModuleCustomTrait;
    use ModuleGlobalTrait;
    use ModuleListTrait;
    use ViewResponseTrait;


	//Custom module version
	public const CUSTOM_VERSION = 'v3.2.2';

	//GitHub repository
	public const GITHUB_REPO = 'Jefferson49/CustomModuleManager';

	//Author of custom module
	public const CUSTOM_AUTHOR = 'Markus Hemprich';

    //Whether a GiHub communication error occured
    private static bool $platform_communication_error = false;

    //Whether the current version is lower than the latest version of the module
    private static bool $is_lower_than_latest_version;

    //Prefences, Settings
	public const PREF_MODULE_VERSION            = 'module_version';
    public const PREF_DEBUGGING_ACTIVATED       = 'debugging_activated';
	public const PREF_CODEBERG_API_TOKEN        = 'codeberg_api_token';
	public const PREF_GITHUB_API_TOKEN          = 'github_api_token';
	public const PREF_LAST_UPDATED_MODULE       = 'last_updated_module';
    public const PREF_ROLLBACK_ONGOING          = 'rollback_ongoing';
    public const PREF_MODULES_TO_SHOW           = 'modules_to_show';
    public const PREF_SHOW_ALL                  = 'show_all_modules';
    public const PREF_SHOW_INSTALLED            = 'show_installed_modules';
    public const PREF_SHOW_NOT_INSTALLED        = 'show_not_installed_modules';
    public const PREF_SHOW_MENU_LIST_ITEM       = 'show_menu_list_item';
    public const PREF_SHOW_UPDATE_NOTICES       = 'show_update_notices';
    public const PREF_HIDE_UPDATE_NOTICES_UNTIL = 'hide_update_notices_until';
    public const PREF_IGNORE_VERSION            = 'ignore';
    public const PREF_SHOW_COLUMN_DESCR         = 'show_column_description';
    public const PREF_SHOW_COLUMN_AUTHOR        = 'show_column_author';
    public const PREF_SHOW_COLUMN_CATEGORY      = 'show_column_category';
    public const PREF_SHOW_COLUMN_DATE_ADDED    = 'show_column_date_added';
    public const PREF_SHOW_COLUMN_COMPATIB      = 'show_column_compatibility';
    public const PREF_SHOW_COLUMN_UPD_SERV      = 'show_column_update_service';
    public const PREF_SHOW_COLUMN_DOWNLOADS     = 'show_column_downloads';
    public const PREF_SHOW_COLUMN_SELECT_VERS   = 'show_column_select_version';
    public const PREF_SHOW_COLUMN_FOLDER        = 'show_column_folder';
    public const PREF_LOG_MODULE_INSTALLATION   = 'log_module_installation';
    public const PREF_TABLE_LAYOUT              = 'table_layout';
    public const PREF_VESTA_CONFIRMED           = 'vesta_confirmed';
    public const PREF_COMP_WEBTREES_VERSION     = 'webtrees_version';

    //Table layout
    public const TABLE_LAYOUT_TABLE       = 'table_layout_table';
    public const TABLE_LAYOUT_STICKY_HEAD = 'table_layout_sticky_head';
    public const TABLE_LAYOUT_RESPONSIVE  = 'table_layout_responsive';

    //Actions
    public const ACTION_DELETE            = 'action_delete';
    public const ACTION_UPDATE            = 'action_update';
    public const ACTION_INSTALL           = 'action_install';

    //Routes
    public const ROUTE_WIZARD_PAGE         = '/module-upgrade-wizard_page';
    public const ROUTE_WIZARD_STEP         = '/module-upgrade-wizard-step';
    public const ROUTE_MODULE_UPDATE_PAGE  = '/module-update-page';
    public const ROUTE_MODULE_INFO_MODAL   = '/module-info-modal';
    public const ROUTE_RELEASE_NOTES_MODAL = '/release-notes-modal';
    public const ROUTE_ACTIVATE_ACTION     = '/activate-action';
    public const ROUTE_IGNORE_UPDATE       = '/ignore-update';
    public const ROUTE_COLUMN_CONF_MODAL   = '/column-config-modal';
    public const ROUTE_COMPAT_CHECK_MODAL  = '/compatibility-check-modal';
    public const ROUTE_COLUMN_CONF_ACTION  = '/column-config-action';
    public const ROUTE_VESTA_INFORMATION   = '/vesta-information';
    public const ROUTE_VESTA_INFO_ACTION   = '/vesta-information-action';
    public const ROUTE_UPDATE_NOTIFICATION = '/update-notification-action';

    //Language
    public const DEFAULT_LANGUAGE         = 'en-US';
    public const DEFAULT_LANGUAGE_PREFIX  = "[English:]";

    //Session
    public const SESSION_WIZARD_ABORTED   = 'wizard_aborted';

    //Errors
    public const ERROR_MAX_LENGTH = 500;

    //Cache
    public const CACHE_REALEASE_INFO      = 'cmm-release-info-';
    public const CACHE_MODULE_UPDATES     = 'cache-module-updates-v2';
    public const UPDATE_CACHE_TTL         = 86400;
    public const UPDATE_NOTICE_MARKER     = 'cmm-update-notice';

    //Config GitHub
    public const CONFIG_GITHUB_BRANCH      = 'config';
    public const CONFIG_GITHUB_PATH        = 'custom_module_list.json';

    //Versions
    public const VERSION_NOT_AVAILABLE         = 'not available';
    public const VERSION_LATEST                = 'latest';
    public const VERSION_WEBTREES_COMP_DEFAULT = '2.3.0-alpha.1';
    public const VERSION_WEBTREES_MINIMUM      = '2.2.6';

    //Path
    public const PATH_LOCAL_CONFIG                    = '/Configuration/module_update_service_configuration.json';
    public const PATH_CUSTOM_MODULE_LIST              = '/Configuration/custom_module_list.json';
    public const PATH_DEFAULT_TITLES_AND_DESCRIPTIONS = '/Configuration/DefaultTitlesAndDescriptions.php';

    //Supported webtrees version
    public const MINIMUM_WEBTREES_VERSION = '2.2.3';

    //Switch to generate new default titles and description (in class DefaultTitlesAndDescriptions.php)
    public const GENERATE_DEFAULT_TITLES_AND_DESCRIPTIONS = false;

    //Switch to generate a JSON file with the custom module list
    public const GENERATE_CUSTOM_MODULE_LIST = false;

    //Whether data of existing versions shall be replaced
    public const REPLACE_EXISTING_VERSIONS = false;

    //Switch to add conflicts with the current webtrees version
    public const ADD_CONFLICTS_FOR_MODULES_NOT_EXISTING = false;

    //Switch to remove earlier versions from the custom module lists if they had the same conflict rules
    public const REMOVE_EARLIER_VERSIONS_WITH_SAME_CONFLICT_RULE = false;

    //Use the local json file for the custom module update configuration (in module_update_service_configuration.json)
    public const USE_LOCAL_CONFIG_FROM_CUSTOM_MODULE_LIST = false;

    //Whether the enabled status is included during submitting the update form
    public const ENABLED_STATUS_INCLUDED = 'enabled_status_included';

    //Whether logging of communication errors with hosting platforms (i.e. GitHub, Codeberg) is activated
    public const LOGGING_COMM_ERRORS_ENABLEDD = 'logging_of_communication_errors_enabled';

    //Conflict rules
    public const CONFLICT_RULE_NONE = 'none';


    /**
     * Constructor
     */
    public function __construct()
    {
        //Caution: Do not use the shared library jefferson47/webtrees-common within __construct(),
        //         because it might result in wrong autoload behavior
    }

    /**
     * {@inheritDoc}
     *
     * @return void
     *
     * @see \Fisharebest\Webtrees\Module\AbstractModule::boot()
     */
    public function boot(): void
    {
        //Register the custom module in the webtrees container
        Registry::container()->set(CustomModuleManager::class, $this);

        //Check update of module version
        $this->checkModuleVersionUpdate();

		// Register a namespace for the views.
		View::registerNamespace(self::viewsNamespace(), $this->resourcesFolder() . 'views/');

        //Register the routes for the custom module
        Functions::registerRoute(self::ROUTE_WIZARD_PAGE, ModuleUpgradeWizardPage::class, null, [AuthAdministrator::class]);
        Functions::registerRoute(self::ROUTE_WIZARD_STEP, ModuleUpgradeWizardStep::class, null, [AuthAdministrator::class]);
        Functions::registerRoute(self::ROUTE_MODULE_UPDATE_PAGE, CustomModuleUpdatePage::class, null, [AuthAdministrator::class]);
        Functions::registerRoute(self::ROUTE_MODULE_INFO_MODAL, ModuleInformationModal::class, null, [AuthAdministrator::class]);
        Functions::registerRoute(self::ROUTE_RELEASE_NOTES_MODAL, ReleaseNotesModal::class, null, [AuthAdministrator::class]);
        Functions::registerRoute(self::ROUTE_ACTIVATE_ACTION, CustomModuleUpdateAction::class, null, [RequireHttpPostMethod::class, AuthAdministrator::class]);
        Functions::registerRoute(self::ROUTE_IGNORE_UPDATE, IgnoreUpdateAction::class, null, [RequireHttpPostMethod::class, AuthAdministrator::class]);
        Functions::registerRoute(self::ROUTE_COLUMN_CONF_MODAL, ColumnConfigurationModal::class, null, [AuthAdministrator::class]);
        Functions::registerRoute(self::ROUTE_COMPAT_CHECK_MODAL, CompatibilityCheckModal::class, null, [AuthAdministrator::class]);
        Functions::registerRoute(self::ROUTE_COLUMN_CONF_ACTION, ColumnConfigurationAction::class, null, [RequireHttpPostMethod::class, AuthAdministrator::class]);
        Functions::registerRoute(self::ROUTE_VESTA_INFORMATION, VestaInformationModal::class, null, [AuthAdministrator::class]);
        Functions::registerRoute(self::ROUTE_VESTA_INFO_ACTION, VestaInformationAction::class, null, [RequireHttpPostMethod::class, AuthAdministrator::class]);
        Functions::registerRoute(self::ROUTE_UPDATE_NOTIFICATION, UpdateNotificationAction::class, null, [RequireHttpPostMethod::class, AuthAdministrator::class]);
    }

    /**
     * Return available updates for installed modules. The result is cached for 24 hours.
     *
     * @param bool $forget_cache  Whether to forget the cached updates
     * @param bool $fetch_latest  Whether to fetch the latest custom module versions
     *
     * @return array<string, string> Module name => available version
     */
    public function checkModuleUpdates(bool $forget_cache = false, bool $fetch_latest = false): array
    {
        // If forget cache or latest updates shall be fetched, we delete the cache in advance
        if ($forget_cache OR $fetch_latest) {
            Registry::cache()->file()->forget(self::CACHE_MODULE_UPDATES);
        }

        return Registry::cache()->file()->remember(self::CACHE_MODULE_UPDATES, function () use ($fetch_latest): array {
            $module_service = new ModuleService();
            $updates = [];

            foreach (ModuleUpdateServiceConfiguration::getModuleNames() as $module_name => $standard_module_name) {
                $module = $module_service->findByName($module_name, true);
                if (!$module instanceof ModuleCustomInterface) {
                    continue;
                }

                $update_service = CustomModuleUpdateFactory::make($module_name);
                if ($update_service === null) {
                    continue;
                }

                $version         = $update_service->getCompatibleVersionInfo($fetch_latest)['version'];
                $current_version = $module->customModuleVersion();
                $ignored_version = $this->getPreference(self::getShortModuleName($module_name) . self::PREF_IGNORE_VERSION, '');
                $prefixes        = ModuleUpdateServiceConfiguration::getPrefixList();
                $prefix          = $prefixes[$standard_module_name] ?? null;

                if (!in_array($version, ['', self::VERSION_NOT_AVAILABLE], true)
                    && $current_version !== ''
                    && $version !== $ignored_version
                    && version_compare(self::normalizeVersionPrefix($version, $prefix), self::normalizeVersionPrefix($current_version, $prefix)) > 0) {
                    $updates[$module_name] = $version;
                }
            }

            return $updates;
        }, self::UPDATE_CACHE_TTL);
    }

    private function showUpdateNotice(): void
    {
        $already_queued = false;

        foreach (FlashMessages::getMessages() as $message) {
            $already_queued = $already_queued || str_contains($message->text, self::UPDATE_NOTICE_MARKER);
            FlashMessages::addMessage($message->text, $message->status);
        }

        if ($already_queued) {
            return;
        }

        $message = '<span ' . self::UPDATE_NOTICE_MARKER . '>' . I18N::translate('Custom module updates are available.') . ' ';
        $message .= '<a class="alert-link" href="' . e(route(CustomModuleUpdatePage::class)) . '">' . I18N::translate('Manage custom modules') . '</a> | ';
        $message .= '<a class="alert-link" href="#" data-wt-post-url="' . e(route(UpdateNotificationAction::class, ['action' => 'snooze'])) . '">' . I18N::translate('Hide for 24 hours') . '</a> | ';
        $message .= '<a class="alert-link" href="#" data-wt-post-url="' . e(route(UpdateNotificationAction::class, ['action' => 'disable'])) . '">' . I18N::translate('Disable update notifications') . '</a></span>';
        FlashMessages::addMessage($message, 'info');
    }

    public static function clearUpdateNotices(): void
    {
        foreach (FlashMessages::getMessages() as $message) {
            if (!str_contains($message->text, self::UPDATE_NOTICE_MARKER)) {
                FlashMessages::addMessage($message->text, $message->status);
            }
        }
    }

    /**
     * {@inheritDoc}
     *
     * @return string
     *
     * @see \Fisharebest\Webtrees\Module\AbstractModule::title()
     */
    public function title(): string
    {
        return I18N::translate('Custom Module Manager');
    }

    /**
     * {@inheritDoc}
     *
     * @return string
     *
     * @see \Fisharebest\Webtrees\Module\AbstractModule::description()
     */
    public function description(): string
    {
        /* I18N: Description of the “AncestorsChart” module */
        return I18N::translate('A custom module to manage webtrees custom modules.');
    }

    /**
     * {@inheritDoc}
     *
     * @return string
     *
     * @see \Fisharebest\Webtrees\Module\ModuleGlobalInterface::headContent()
     */
    public function headContent(): string
    {
        //Include CSS file in head of webtrees HTML to make sure it is always found
        $css = '<link href="' . $this->assetUrl('css/custom-module-manager.css') . '" type="text/css" rel="stylesheet" />';

        return $css;
    }

    /**
     * {@inheritDoc}
     *
     * @param Tree  $tree
     * @param array $parameters
     *
     * @return string
     *
     * @see \Fisharebest\Webtrees\Module\ModuleListInterface::listUrl()
     */

    public function listUrl(Tree $tree, array $parameters = []): string
    {
        return route(CustomModuleUpdatePage::class);
    }

    /**
     * {@inheritDoc}
     *
     * @param Tree  $tree
     *
     * @return string
     *
     * @see \Fisharebest\Webtrees\Module\ModuleListInterface::listIsEmpty()
     */
    public function listIsEmpty(Tree $tree): bool
    {
        return (   !Auth::isAdmin()
                OR !boolval($this->getPreference(self::PREF_SHOW_MENU_LIST_ITEM, '1'))
        );
    }

    /**
     * {@inheritDoc}
     *
     * @return string
     *
     * @see \Fisharebest\Webtrees\Module\ModuleListInterface::listMenuClass()
     */
    public function listMenuClass(): string
    {
        //CSS class for module Icon (included in CSS file) is returned to be shown in the list menu
        return 'menu-list-custom-module-manager';
    }

    /**
     * Get the prefix for custom module specific logs
     *
     * @return string
     */
    public static function getLogPrefix() : string {
        return 'Custom Module Manager';
    }

    /**
     * Whether debugging is activated
     *
     * @return bool
     */
    public function debuggingActivated(): bool {
        return boolval($this->getPreference(self::PREF_DEBUGGING_ACTIVATED, '0'));
    }

    /**
     * View module settings in control panel
     *
     * @param ServerRequestInterface $request
     *
     * @return ResponseInterface
     */
    public function getAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        //Before generating configuration files, we need to initialize the configuration
        $config = ModuleUpdateServiceConfiguration::getModuleUpdateServiceConfig();

        //If the corresponding switch is turned on, we generate default titles and descriptions
        if (self::GENERATE_DEFAULT_TITLES_AND_DESCRIPTIONS) {
            self::generateDefaultTitlesAndDescriptions();
        }

        //If the corresponding switch is turned on, we generate a JSON file for the custom module list
        if (self::GENERATE_CUSTOM_MODULE_LIST) {
            $this->generateCustomModuleList(self::REPLACE_EXISTING_VERSIONS);
        }

        //If the corresponding switch is turned on, we add conflicts to the custom module list
        if (self::ADD_CONFLICTS_FOR_MODULES_NOT_EXISTING) {
            $this->addConflictsForModulesNotExisting();
        }

        //If the corresponding switch is turned on, we add conflicts to the custom module list
        if (self::REMOVE_EARLIER_VERSIONS_WITH_SAME_CONFLICT_RULE) {
            $this->removeEarlierVersionsWithSameConflictRule();
        }


        $this->layout = 'layouts/administration';

        return $this->viewResponse(
            self::viewsNamespace() . '::settings',
            [
                'runs_with_webtrees_version'       => CustomModuleManager::runsWithInstalledWebtreesVersion(),
                'php_extension_zip_missing'        => !extension_loaded('zip'),
                'title'                            => $this->title(),
                self::PREF_CODEBERG_API_TOKEN      => $this->getPreference(self::PREF_CODEBERG_API_TOKEN, ''),
                self::PREF_GITHUB_API_TOKEN        => $this->getPreference(self::PREF_GITHUB_API_TOKEN, ''),
                self::PREF_MODULES_TO_SHOW         => $this->getPreference(self::PREF_MODULES_TO_SHOW, self::PREF_SHOW_ALL),
				self::PREF_SHOW_MENU_LIST_ITEM     => boolval($this->getPreference(self::PREF_SHOW_MENU_LIST_ITEM, '1')),
                self::PREF_SHOW_UPDATE_NOTICES     => boolval($this->getPreference(self::PREF_SHOW_UPDATE_NOTICES, '1')),
				self::PREF_TABLE_LAYOUT            => $this->getPreference(self::PREF_TABLE_LAYOUT, self::TABLE_LAYOUT_STICKY_HEAD),
				self::PREF_DEBUGGING_ACTIVATED     => boolval($this->getPreference(self::PREF_DEBUGGING_ACTIVATED, '0')),
				self::PREF_LOG_MODULE_INSTALLATION => boolval($this->getPreference(self::PREF_LOG_MODULE_INSTALLATION, '1')),
            ]
        );
    }

    /**
     * Save module settings after returning from control panel
     *
     * @param ServerRequestInterface $request
     *
     * @return ResponseInterface
     */
    public function postAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $save                    = Validator::parsedBody($request)->string('save', '');
        $codeberg_api_token      = Validator::parsedBody($request)->string(self::PREF_CODEBERG_API_TOKEN, '');
        $github_api_token        = Validator::parsedBody($request)->string(self::PREF_GITHUB_API_TOKEN, '');
        $modules_to_show         = Validator::parsedBody($request)->string(self::PREF_MODULES_TO_SHOW, self::PREF_SHOW_ALL);
        $show_menu_list_item     = Validator::parsedBody($request)->boolean(self::PREF_SHOW_MENU_LIST_ITEM, false);
        $show_update_notices     = Validator::parsedBody($request)->boolean(self::PREF_SHOW_UPDATE_NOTICES, false);
        $table_layout            = Validator::parsedBody($request)->string(self::PREF_TABLE_LAYOUT, SELF::TABLE_LAYOUT_STICKY_HEAD);
        $debugging_activated     = Validator::parsedBody($request)->boolean(self::PREF_DEBUGGING_ACTIVATED, false);
        $log_module_installation = Validator::parsedBody($request)->boolean(self::PREF_LOG_MODULE_INSTALLATION, false);

        //Save the received settings to the user preferences
        if ($save === '1') {
			$this->setPreference(self::PREF_CODEBERG_API_TOKEN, $codeberg_api_token);
			$this->setPreference(self::PREF_GITHUB_API_TOKEN, $github_api_token);
			$this->setPreference(self::PREF_MODULES_TO_SHOW, $modules_to_show);
			$this->setPreference(self::PREF_SHOW_MENU_LIST_ITEM, $show_menu_list_item ? '1' : '0');
            $this->setPreference(self::PREF_SHOW_UPDATE_NOTICES, $show_update_notices ? '1' : '0');
            if (!$show_update_notices) {
                self::clearUpdateNotices();
            }
			$this->setPreference(self::PREF_TABLE_LAYOUT, $table_layout);
			$this->setPreference(self::PREF_DEBUGGING_ACTIVATED, $debugging_activated ? '1' : '0');
			$this->setPreference(self::PREF_LOG_MODULE_INSTALLATION, $log_module_installation ? '1' : '0');
        }

        //Finally, show a success message
        $message = I18N::translate('The preferences for the module "%s" were updated.', $this->title());
        FlashMessages::addMessage($message, 'success');

        return redirect($this->getConfigLink());
    }

    /**
     * Code here is executed before and after we process the request/response.
     *
     * @param ServerRequestInterface  $request
     * @param RequestHandlerInterface $handler
     *
     * @return ResponseInterface
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        //If admin, check for module updates and show a flash message for update notices if applicable
        if (Auth::check() && Auth::isAdmin()) {

            $updates = $this->checkModuleUpdates(false, false);
            if ($updates !== []
                && boolval($this->getPreference(self::PREF_SHOW_UPDATE_NOTICES, '1'))
                && (int) Auth::user()->getPreference(self::PREF_HIDE_UPDATE_NOTICES_UNTIL, '0') <= time())
            {
                $this->showUpdateNotice();
            } else {
                self::clearUpdateNotices();
            }
        } else {
            self::clearUpdateNotices();
        }

        //If a module has recently been updated, check for potential module errors and rollback requirements
        $updated_module_name = $this->getPreference(CustomModuleManager::PREF_LAST_UPDATED_MODULE, '');

        if ($updated_module_name !== '') {

            $rollback_ongoing = boolval($this->getPreference(CustomModuleManager::PREF_ROLLBACK_ONGOING, '0'));

            //If we are not already in the middle of an ongoing rollback
            if (!$rollback_ongoing) {

                //Test the updated module for potential errors
                $module_update_service = CustomModuleUpdateFactory::make($updated_module_name);
                $test_result = $module_update_service !== null ? substr($module_update_service->testModuleUpdate(), 0, self::ERROR_MAX_LENGTH) : 'Error';

                //If the module test failed, trigger a rollback of the updated module
                if ($test_result !== '') {

                    //Trigger rollback of the udpated module
                    $this->setPreference(CustomModuleManager::PREF_ROLLBACK_ONGOING, '1');
                    $modal = Validator::queryParams($request)->boolean('modal', false);

                    if ($modal) {
                        $this->layout = 'layouts/ajax';
                        $view         = '::modals/steps-modal';
                    }
                    else{
                        $this->layout = 'layouts/administration';
                        $view         = '::steps';
                    }

                    return $this->viewResponse(CustomModuleManager::viewsNamespace() . $view, [
                        'title'    => I18N::translate('Rollback Custom Module Update'),
                        'steps'    => [route(ModuleUpgradeWizardStep::class, ['step' => ModuleUpgradeWizardStep::STEP_ROLLBACK, 'module_name' => $updated_module_name, 'error_message' => $test_result, 'modal' => $modal]) => I18N::translate('Rollback')],
                    ]);
                }

                //After successful test, reset update information
                $this->setPreference(CustomModuleManager::PREF_LAST_UPDATED_MODULE, '');
            }
        }

        return $handler->handle($request);
    }

    /**
     * Check if module version is new and start update activities if needed
     *
     * @return void
     */
    public function checkModuleVersionUpdate(): void
    {
        $updated = false;

        // Update custom module version if changed
        if($this->getPreference(self::PREF_MODULE_VERSION, '') !== self::CUSTOM_VERSION) {

			$updated = false;
        }

        if ($updated) {
            //Show flash message for update of preferences
            $message = I18N::translate('The preferences for the custom module "%s" were sucessfully updated to the new module version %s.', $this->title(), self::CUSTOM_VERSION);
            FlashMessages::addMessage($message, 'success');
        }
    }

    /**
     * Gemerate default titles and descriptions for all custom modules, which are available in this webtrees installation
     *
     * If a (complete) list of modules is installed, we can use the generate a (complete) list of default values for all languages,
     * The default values are written to a PHP file, which is delivered with the Custom Module Manager code.
     *
     * @return void
     */
    public static function generateDefaultTitlesAndDescriptions(): void {

        $module_service = New ModuleService();
        $custom_modules = $module_service->findByInterface(ModuleCustomInterface::class, true);
        $titles = [];
        $descriptions = [];

        //Remember current language
        $current_language = Session::get('language', '');

        $languages = $module_service->findByInterface(ModuleLanguageInterface::class, true, true)
            ->mapWithKeys(static function (ModuleLanguageInterface $module): array {
                if (version_compare(Webtrees::VERSION, WebtreesVersion::VERSION_2_3, '>=')) {
                    $language = $module->language();
                }
                else {
                    $language = $module->locale();
                }
                return [$language->languageTag() => $language->endonym()];
            });

        foreach ($languages as $language_tag => $language_name) {

            //Activate the language
            I18N::init($language_tag);
            Session::put('language', $language_tag);

            foreach ($custom_modules as $module) {

                $title = $module->title();
                $title = json_encode($title) !== false ? $title : mb_convert_encoding($title, 'UTF-8');

                $description = $module->description();
                $description = json_encode($description) !== false ? $description : mb_convert_encoding($description, 'UTF-8');

                $titles[$language_tag][$module->name()]       = $title;
                $descriptions[$language_tag][$module->name()] = $description;
            }
        }

        //Reset language
        I18N::init($current_language);
        Session::put('language', $current_language);

        //Delete values, which are identical to default language
        $titles_for_default_language = $titles[CustomModuleManager::DEFAULT_LANGUAGE];
        $descriptions_for_default_language = $descriptions[CustomModuleManager::DEFAULT_LANGUAGE];

        foreach ($languages as $language_tag => $language_name) {

            //Skip default language
            if ($language_tag === CustomModuleManager::DEFAULT_LANGUAGE) continue;

            $titles_for_language = $titles[$language_tag];

            foreach ($titles_for_language as $module_name => $title) {

                if ($title === $titles_for_default_language[$module_name]) {
                    unset($titles[$language_tag][$module_name]);
                }
            }

            $descriptions_for_language = $descriptions[$language_tag];

            foreach ($descriptions_for_language as $module_name => $description) {

                if ($description === $descriptions_for_default_language[$module_name]) {
                    unset($descriptions[$language_tag][$module_name]);
                }
            }
        }

        $file = __DIR__ . self::PATH_DEFAULT_TITLES_AND_DESCRIPTIONS;

        //Delete file if already existing
        if (file_exists($file)) {
            unlink($file);
        }

        //Open stream
        if (!$stream = fopen($file, "c")) {
            throw new RuntimeException('Cannot open file: ' . $file);
        }

        if (fwrite($stream, "<?php\n\n") === false) {
            throw new RuntimeException('Cannot write to file: ' . $file);
        }

        fwrite($stream, "declare(strict_types=1);\n\n");
        fwrite($stream, "namespace Jefferson49\Webtrees\Module\CustomModuleManager\Configuration;\n\n");
        fwrite($stream, "/**\n");
        fwrite($stream, " * Default titles and descriptions\n");
        fwrite($stream, " */\n");
        fwrite($stream, "class DefaultTitlesAndDescriptions \n");
        fwrite($stream, "{\n");
        fwrite($stream, "    public const MODULE_TITLES = [\n");

        foreach ($languages as $language_tag => $language_name) {

            //Generate JSON
            $titles_for_language = $titles[$language_tag];
            $title_json = json_encode($titles_for_language);
            $title_json = str_replace("'", "\'", $title_json);

            fwrite($stream, "        '" . $language_tag . "' => '");
            fwrite($stream, $title_json . "',\n");
        }

        fwrite($stream, "    ];\n\n");
        fwrite($stream, "    public const MODULE_DESCRIPTIONS = [\n");

        foreach ($languages as $language_tag => $language_name) {

            //Generate JSON
            $descriptions_for_language = $descriptions[$language_tag];
            $description_json = json_encode($descriptions_for_language);
            $description_json = str_replace("'", "\'", $description_json);

            fwrite($stream, "        '" . $language_tag . "' => '");
            fwrite($stream, $description_json . "',\n");
        }

        fwrite($stream, "    ];\n\n");
        fwrite($stream, "}\n");
        fclose($stream);
    }

    /**
     * Generate a custom module list based on the Packagist API v2 JSON format
     *
     * Documentation:     https://packagist.org/apidoc#get-package-data
     * Example JSON file: https://repo.packagist.org/p2/monolog/monolog.json
     *
     * @param
     *
     * @return bool $replace_existing_versions  Whether data of existing versions shall be replaced
     */
    private function generateCustomModuleList(bool $replace_existing_versions = false): void {

        $custom_module_list = ModuleUpdateServiceConfiguration::getCustomModuleList();
        $config             = ModuleUpdateServiceConfiguration::getModuleUpdateServiceConfig();

        $modified = false;

        foreach ($config as $module_name => $module_config) {

            $module_update_service = CustomModuleUpdateFactory::make($module_name);

            //Skip if module update service or module is not available
            if ($module_update_service === null) {
                continue;
            }
            elseif ($module_update_service->getModule() === null) {
                continue;
            }

            //Get the module version
            $version      = CustomModuleManager::normalizeVersion($module_name, $module_update_service->customModuleVersion());
            $tag          = $module_update_service->customModuleVersion();
            $package_name = $module_update_service->getPackageName();

            //If current module version is not available
            if ($version === '') {
                $version = self::VERSION_NOT_AVAILABLE;
            }

            //Do not include alpha or beta versions
            if (preg_match('/.*(alpha|beta).*$/', $version) === 1) {
                continue;
            }

            /** @var PlatformModuleUpdate $module_update_service */

            //If the version is not included in the list yet or we shall replace the existing version
            if (!self::versionIsInList($custom_module_list, $package_name, $version) OR $replace_existing_versions) {

                //Get the content of the current composer.json file
                $composer_json = self::getComposerJson($module_update_service::getInstallationFolderFromModuleName($module_name));

                //If we were not able to read composer.json data from the file, we try to retrieve it from GitHub
                if ($composer_json === [] && in_array($module_update_service::NAME, [GithubModuleUpdate::NAME, CodebergModuleUpdate::NAME], true)) {

                    if ($tag !== '' && in_array($module_update_service::NAME, [CodebergModuleUpdate::NAME, GithubModuleUpdate::NAME])) {

                        try {
                            $json = $module_update_service->getTextFileContent($module_update_service->getRepository(), $tag, 'composer.json');
                            $composer_json = json_decode($json, true);
                        }
                        catch (HostingPlatformCommunicationError $e) {
                            //Fail gracefully if communication with GitHub failed
                        }
                    }
                }

                //Get existing module versions
                $module_versions = $custom_module_list['packages'][$package_name] ?? [];

                //Add additional content to composer.json data
                $composer_json['version'] = $version;

                if (!isset($composer_json['time']) && in_array($module_update_service::NAME, [GithubModuleUpdate::NAME, CodebergModuleUpdate::NAME], true)) {
                    $release_info = $module_update_service->fetchReleasesInfoCached();

                    if (isset($release_info['published_at']) && CustomModuleManager::versionCompare($module_name, $release_info['tag'], $tag) === 0) {

                        $dt = new DateTimeImmutable($release_info['published_at']);
                        $composer_json['time'] = $dt->format("Y-m-d");
                    }
                }
                // If no conflict rule is available, copy conflict rule from version before
                if (!isset($composer_json['conflict'])) {

                    $version_before = self::getVersionBefore($module_versions, $version);

                    foreach ($module_versions as $module_version) {

                        if ($module_version['version'] === $version_before && isset($module_version['conflict'])) {

                            $composer_json['conflict'] = $module_version['conflict'];
                        }
                    }

                }
                if (!isset($composer_json['name'])) {
                    $composer_json['name'] = $package_name;
                }
                if (!isset($composer_json['description'])) {
                    $composer_json['description'] = $module_update_service->description();
                }
                if (!isset($composer_json['authors'])) {

                    $module = $module_update_service->getModule();

                    if ($module !== null && $module->customModuleAuthorName() !== '') {
                        $composer_json['authors'] = [['name' => $module->customModuleAuthorName()]];
                    }
                }

                // Remove conflicts from module configuration if they exist
                if (isset($module_config['params']['conflicts'])) {
                    unset($module_config['params']['conflicts']);
                }

                $extra = ['module_name' => $module_name] + $module_config;
                $composer_json['extra'] = ['custom-module-manager' => $extra];

                //Sort composer.json data
                self::sortComposerJsonData($composer_json);

                //Remove data for version if already exists
                self::removeVersionFromCustomModuleList($custom_module_list, $package_name, $version);

                //If package already exists, add the data of the new version at the beginning of the module list
                if (isset($custom_module_list['packages'][$package_name])) {

                    array_unshift($custom_module_list['packages'][$package_name], $composer_json);
                }
                //Otherwise, add as new package
                else {
                    $custom_module_list['packages'][$package_name][] = $composer_json;
                }

                $modified = true;
            }
        }

        if ($modified) {
            //Sort the module list by package name
            ksort($custom_module_list['packages']);

            //Save the custom module list
            self::writeCustomModuleList($custom_module_list);
        }

        return;
    }

    /**
     * Add conflicts to custom module list for any modules, which are not existing in the current installation
     *
     * @return void
     */
    public function addConflictsForModulesNotExisting(): void {

        //Load existing custom module list
        $custom_module_list = self::readCustomModuleList();
        $modifed = false;

        $config = ModuleUpdateServiceConfiguration::getModuleUpdateServiceConfig();

        foreach ($config as $module_name => $module_config) {

            $module_update_service = CustomModuleUpdateFactory::make($module_name);

            if ($module_update_service === null) {
                continue;
            }

            $package_name = $module_update_service->getPackageName();

            //Add a conflict with the current webtrees version, if module is not availalbe
            if (    $module_update_service->getModule() === null
                &&  isset($custom_module_list['packages'][$package_name])) {

                $latest_version = end($custom_module_list['packages'][$package_name]);
                $version        = $latest_version['version'];

                //Add a conflict with the current webtrees version
                if (!isset($latest_version['conflict']['fisharebest/webtrees'])) {

                    $latest_version['conflict'] = ['fisharebest/webtrees' => '>=' . Webtrees::VERSION];
                    $modifed = true;
                }
                //Append a conflict
                elseif (strpos($latest_version['conflict']['fisharebest/webtrees'], '>=' . Webtrees::VERSION) === false) {
                    $latest_version['conflict']['fisharebest/webtrees'] .= ' || >=' . Webtrees::VERSION;
                    $modifed = true;
                }

                //Sort
                self::sortComposerJsonData($latest_version);

                //Remove data for version if already exists
                self::removeVersionFromCustomModuleList($custom_module_list, $package_name, $version);

                //Add updated version data
                $custom_module_list['packages'][$package_name][] = $latest_version;
            }
        }

        if ($modifed) {
            self::writeCustomModuleList($custom_module_list);
        }
    }

    /**
     * Remove versions from the custom module list, which have the same conflict rules as earlier versions
     *
     * @return void
     */
    public function removeEarlierVersionsWithSameConflictRule(): void {

        //Load existing custom module list
        $custom_module_list = self::readCustomModuleList();
        $modifed = false;

        $config = ModuleUpdateServiceConfiguration::getModuleUpdateServiceConfig();

        foreach ($config as $module_name => $module_config) {

            $module_update_service = CustomModuleUpdateFactory::make($module_name);

            if ($module_update_service === null) {
                continue;
            }

            $package_name = $module_update_service->getPackageName();

            if (isset($custom_module_list['packages'][$package_name])) {

                $module_versions = ($custom_module_list['packages'][$package_name]);
                $earlier_version = '';
                $earlier_conflict_rule = self::CONFLICT_RULE_NONE;

                foreach ($module_versions as $module_version) {

                    $conflict_rule = $module_version['conflict']['fisharebest/webtrees'] ?? '';

                    if ($earlier_conflict_rule !== self::CONFLICT_RULE_NONE && $conflict_rule === $earlier_conflict_rule) {

                        //If the earlier version is alpha or beta and the current version is not, do not remove the current version
                        if (    preg_match('/.*(alpha|beta).*$/', $earlier_version) === 1
                            &&  preg_match('/.*(alpha|beta).*$/', $module_version['version']) === 0) {

                            continue;
                        }

                        //Remove version
                        self::removeVersionFromCustomModuleList($custom_module_list, $package_name, $module_version['version']);
                        $modifed = true;
                        continue;
                    }

                    $earlier_version       = $module_version['version'];
                    $earlier_conflict_rule = $conflict_rule;
                }
            }
        }

        if ($modifed) {
            self::writeCustomModuleList($custom_module_list);
        }
    }

    /**
     * Read custom module list
     *
     * @return array
     */
    private static function readCustomModuleList(): array {

        $json_file = __DIR__ . self::PATH_CUSTOM_MODULE_LIST;

        //Get the data from the JSON custom module list
        return json_decode(self::readFromFile($json_file), true) ?? [];
    }

    /**
     * Write the custom module list to its file
     *
     * @param array $custom_module_list
     * @return void
     */
    private static function writeCustomModuleList(array $custom_module_list): void {

        $json_file = __DIR__ . self::PATH_CUSTOM_MODULE_LIST;

        //Create JSON
        $json_custom_module_list = json_encode($custom_module_list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        //Delete file if already existing
        if (file_exists($json_file)) {
            unlink($json_file);
        }

        //Write JSON to file
        try {
            if (!$stream = fopen($json_file, "c")) {
                throw new RuntimeException('Cannot open file: ' . $json_file);
            }
            fwrite($stream, $json_custom_module_list);
            fclose($stream);
        }
        catch (Throwable $th) {
            throw new RuntimeException('Cannot write to file: ' . $json_file);
        }

        return;

    }

    /**
     * Get content of a module composer.json file decoded as an array
     *
     * @param string $module_folder
     *
     * @return array
     */
    private static function getComposerJson(string $module_folder): array {

        $json_file = __DIR__ . '/../../' . $module_folder . '/composer.json';

        //Get data from current JSON custom module list
        $json = self::readFromFile($json_file);

        $composer_json = json_decode($json, true);

        return $composer_json ?? [];
    }

    /**
     * Sort composer.json data
     *
     * @return void
     */
    private static function sortComposerJsonData(array &$composer_json): void {

        uksort($composer_json, function ($a, $b) {

                $property_order = [
                    'version',
                    'time',
                    'conflict',
                    'name',
                    'description',
                    'extra',
                    'require',
                    'require-dev',
                    'minimum-stability',
                    'prefer-stable',
                    'replace',
                    'authors',
                    'homepage',
                    'readme',
                    'support',
                    'type',
                    'keywords',
                    'license',
                    'repositories',
                    'custom_repositories',
                    'config',
                    'autoload',
                    'autoload-dev',
                    'archive',
                    'scripts',
                    'scripts-descriptions',
                ];

                $orderMap = array_flip($property_order);

                $hasA = isset($orderMap[$a]);
                $hasB = isset($orderMap[$b]);

                if ($hasA && $hasB) {
                    return $orderMap[$a] <=> $orderMap[$b];
                }
                else if ($hasA) {
                    return -1;
                }
                else if ($hasB) {
                    return 1;
                }
                else {
                    return strcmp($a, $b);
                }
            }
        );

        return;
    }

    /**
     * Whether a certain module version exists
     *
     * @param array  $module_versions
     * @param string $version
     *
     * @return bool
     */
    private static function versionExists(array $module_versions, string $version): bool {

        foreach($module_versions as $module_version) {

            if ($module_version['version'] === $version) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get version before
     *
     * @param array  $module_versions  List of module versions sorted in descending order
     * @param string $version          The version to find the one before
     *
     * @return string  The version before the given version, or an empty string if none was found
     */
    private static function getVersionBefore(array $module_versions, string $version): string {

        // Sort module versions in descending order
        uasort($module_versions, function (array $a, array $b) {
                return Comparator::greaterThan($a['version'], $b['version']) ? -1 : 1;
            }
        );

        // Return the first version that is less than the given version
        foreach($module_versions as $module_version) {

            if (Comparator::lessThan($module_version['version'], $version)) {
                return $module_version['version'];
            }
        }

        return '';
    }

    /**
     * Whether a version for a custom module is in the custom module list
     *
     * @param array  $custom_module_list
     * @param string $package_name
     * @param string $version
     *
     * @return bool
     */
    private static function versionIsInList(array &$custom_module_list, string $package_name, string $version): bool {

        if (isset($custom_module_list['packages'][$package_name])) {
            $module_versions = $custom_module_list['packages'][$package_name];
        }
        else {
            //Package name not in list
            return false;
        }

        if (self::versionExists($module_versions, $version)) {
            return true;
        }

        //Version not found
        return false;
    }

    /**
     * Remove a version from the custom module list
     *
     * @param array  $custom_module_list
     * @param string $package_name
     * @param string $version
     *
     * @return void
     */
    private static function removeVersionFromCustomModuleList(array &$custom_module_list, string $package_name, string $version): void {

        $reduced_module_versions = [];

        if (isset($custom_module_list['packages'][$package_name])) {
            $module_versions = $custom_module_list['packages'][$package_name];
        }
        else {
            return;
        }

        foreach($module_versions as $module_version) {
            if ($module_version['version'] !== $version) {
                $reduced_module_versions[] = $module_version;
            }
        }

        //Replace module versions with reduced versions
        $custom_module_list['packages'][$package_name] = $reduced_module_versions;

        return;
    }

    /**
     * Compare two texts in the order of the current language (webtrees 2.2 and 2.3)
     *
     * @param string $first
     * @param string $second
     *
     * @return int
     */
    public static function compareTexts(string $first, string $second): int
    {
        if (method_exists(I18N::class, 'compare')) {
            return I18N::compare($first, $second);
        }

        return (I18N::comparator())($first, $second);
    }

    /**
     * Compare two module version number strings
     *
     * @param string $module_name
     * @param string $version1,
     * @param string $version2,
     *
     * @return int Returns -1 if the first version is lower than the second, 0 if they are equal, and 1 if the second is lower
     */
    public static function versionCompare(string $module_name, string $version1, $version2): int
    {
        return version_compare(self::normalizeVersion($module_name, $version1), self::normalizeVersion($module_name, $version2));
    }

    /**
     * Normalize a module version number strings
     *
     * @param string $module_name
     * @param string $version,
     *
     * @return string
     */
    public static function normalizeVersion(string $module_name, string $version): string
    {
        $module_name = ModuleUpdateServiceConfiguration::getStandardModuleName($module_name);
        $prefix_list = ModuleUpdateServiceConfiguration::getPrefixList();

        return self::normalizeVersionPrefix($version, $prefix_list[$module_name] ?? null);
    }

    private static function normalizeVersionPrefix(string $version, ?string $prefix): string
    {
        if ($prefix !== null) {
            $replaced_version = str_replace($prefix, '', $version, $count);
            if (strpos($version, $prefix, 0) === 0 && $count === 1) {
                return $replaced_version;
            }
        }

        return $version;
    }

    /**
     * Whether the module runs with the webtrees version of this installation
     *
     * @return bool
     */
    public static function runsWithInstalledWebtreesVersion(): bool
    {
        if (version_compare(Webtrees::VERSION, self::MINIMUM_WEBTREES_VERSION, '>=')) {
            return true;
        }

        return false;
    }

    /**
     * Remember if a communication with the platform occured. Return true if it is the first occurance
     *
     * @return bool
     */
    public static function rememberPlatformCommunciationError(): bool {

        //If communication error has already occured before
        if (self::$platform_communication_error) {
            return true;
        }

        //Remember error for further requests
        self::$platform_communication_error = true;

        return false;
    }

    /**
     * Whether the current version is the latest version of the module
     *
     * @return bool
     */
    public function isLowerThanLatestVersion(): bool {

        //If latest version information is already available
        if (isset(self::$is_lower_than_latest_version)) {
            return self::$is_lower_than_latest_version;
        }
        else {
            $current_version = self::CUSTOM_VERSION;

            //Delete the cache for the latest version of this module (in order to force fetching the latest version from GitHub)
            Registry::cache()->file()->forget($this->name() . '-latest-version');

            try {
                $latest_version = $this->customModuleLatestVersion();

                //Remember in static variable
                self::$is_lower_than_latest_version = version_compare($current_version, $latest_version) < 0;
            }
            catch (GithubCommunicationError $ex) {
                //Cant connect to GitHub
            }
        }

        return self::$is_lower_than_latest_version ?? false;
    }

    /**
     * Get a short module name, for example to be used for storing module preferences
     *
     * @param string $module_name
     *
     * @return string
     */
    public static function getShortModuleName(string $module_name): string {

        return substr($module_name, 0, 25) . '_';
    }

    /**
     * Read the content of a file to a string
     *
     * @param string $file
     *
     * @return string
     */
    private static function readFromFile(string $file): string {

        try {
            //Code from: Fisharebest\Webtrees\Cli\Commands\TreeImport, last check: 2026-08-28
            $total_bytes  = filesize($file);
            $bytes_loaded = 0;

            $fp = fopen($file, 'rb');
            $buffer = '';

            while ($bytes_loaded < $total_bytes) {
                $tmp = fread($fp, 8192);
                $buffer .= $tmp;
                $bytes_loaded += strlen($tmp);
            }
        }
        catch (Throwable $th) {
            // Fail gracefully
            $buffer = '';
        }

        return $buffer;
    }

    /**
     * Check whether a given webtrees version conflicts with a
     * conflict rule (e.g. ">2.1 || <=2.3") using Composer\Semver.
     *
     * @param string $webtrees_version  The version to check (e.g. "2.0.9")
     * @param string $conflict_rule     The conflict constraint (e.g. ">2.1 || <=2.3")
     *
     * @return bool  True if the version conflicts, false otherwise.
     *
     * @throws InvalidArgumentException If version or constraint are invalid.
     */
    public static function webtreesVersionSatifiesConflictRule(string $webtrees_version, string $conflict_rule): bool
    {
        if ($conflict_rule === '') {
            throw new InvalidArgumentException("Conflict rule must not be empty.");
        }

        if ($webtrees_version === '') {
            throw new InvalidArgumentException("Webtrees version must not be empty.");
        }

        $parser = new VersionParser();

        // Validate version
        try {
            $parser->normalize($webtrees_version);
        } catch (Exception $e) {
            throw new InvalidArgumentException("Invalid webtrees version '{$webtrees_version}': " . $e->getMessage());
        }

        // Validate constraint
        try {
            $parser->parseConstraints($conflict_rule);
        } catch (Exception $e) {
            throw new InvalidArgumentException("Invalid conflict rule '{$conflict_rule}': " . $e->getMessage());
        }

        // Perform actual conflict check
        return Semver::satisfies($webtrees_version, $conflict_rule);
    }
}
