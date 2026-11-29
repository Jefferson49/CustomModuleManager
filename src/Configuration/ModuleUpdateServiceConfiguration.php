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

namespace Jefferson49\Webtrees\Module\CustomModuleManager\Configuration;

use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Module\ModuleCustomInterface;
use Fisharebest\Webtrees\Services\ModuleService;
use Fisharebest\Webtrees\Session;
use Jefferson49\Webtrees\Exceptions\HostingPlatformCommunicationError;
use Jefferson49\Webtrees\Helpers\Functions;
use Jefferson49\Webtrees\Helpers\GithubService;
use Jefferson49\Webtrees\Module\CustomModuleManager\CustomModuleManager;
use Jefferson49\Webtrees\Module\CustomModuleManager\Exceptions\CustomModuleManagerException;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;

use RuntimeException;

/**
 * Configuration of the module update services
 */
class ModuleUpdateServiceConfiguration
{
    //The language used
    private static string $language = '';

    //Titles [language][module_name]
    private static array $titles = [];

    //Descriptions [language][module_name]
    private static array $descriptions = [];

    //A list with all tag prefixes, which module use at GitHub
    private static array $tag_prefixes = [];

    //The custom module list (an array representing a Packagist JSON configuration)
    private static array $custom_module_list = [];

    //The module update service configuration
    private static array $module_update_service_config = [];

    //A map from titles to standard module names
    private static array $map_module_name_to_standard_module_name = [];

    //A map from descriptions to standard module names
    private static array $map_description_to_standard_module_name = [];


    //Categories for custom modules
    public const CATEGORY                  = 'category';
    public const CATEGORY_ADMIN            = 'admin';
    public const CATEGORY_CHARTS           = 'charts';
    public const CATEGORY_CLIPPINGS_CART   = 'clippings_cart';
    public const CATEGORY_DATA_VALIDATION  = 'data_validation';
    public const CATEGORY_EMAIL            = 'email';
    public const CATEGORY_FACT             = 'fact';
    public const CATEGORY_FOOTER           = 'footer';
    public const CATEGORY_FRONTEND         = 'frontend';
    public const CATEGORY_FRONTEND_TAB     = 'frontend_tab';
    public const CATEGORY_FRONTEND_SIDEBAR = 'frontend_sidebar';
    public const CATEGORY_GEDCOM           = 'gedcom';
    public const CATEGORY_LANGUAGE         = 'language';
    public const CATEGORY_MAP              = 'maps';
    public const CATEGORY_MEDIA            = 'media';
    public const CATEGORY_MENU             = 'menu';
    public const CATEGORY_MESSAGES         = 'messages';
    public const CATEGORY_NONE             = 'none';
    public const CATEGORY_PLACES           = 'places';
    public const CATEGORY_REPORTS          = 'reports';
    public const CATEGORY_SIGNIN           = 'signin';
    public const CATEGORY_SOURCES          = 'sources';
    public const CATEGORY_TAGS             = 'tags';
    public const CATEGORY_THEME            = 'theme';


    /* Modules with beta versions

    */

    /* Modules with known issues or special handling requirements

        '_MABeatty1978/webtrees_modules_'    =>  ['update_service' => 'GithubModuleUpdate',   'params' => ['repository' => 'MABeatty1978/webtrees_modules']],
        //Four custom modules in one repo. Not possible to handle in CMM; seperate repo needed for each module

        '_maoli-yuqing_'                     =>  ['update_service' => 'GithubModuleUpdate',   'params' => ['repository' => 'mastermaoli/webtrees-theme-maoli-yuqing', 'no_release' => true, 'default_branch' => 'main', self::CATEGORY => self::CATEGORY_THEME]],
        //Last check: 2026-09-20
        //PHP error after opening webtrees (not during installation):
        //Error: Call to undefined function Maoli\Webtrees\Module\app() in /webtrees/modules_v4/webtrees-theme-maoli-yuqing/module.php:161

        '_webtrees-translate_'               =>  ['update_service' => 'GithubModuleUpdate',   'params' => ['repository' => 'Aengelking/webtrees-translate', 'no_release' => true, 'default_branch' => 'main', self::CATEGORY => self::CATEGORY_FRONTEND]],
        //Last check: 2026-09-20
        //PHP errors after installation

        '_admin-announcement-billboard_'     =>  ['update_service' => 'GithubModuleUpdate',   'params' => ['repository' => '0ldM4cM4n/admin-announcement-billboard', 'no_release' => true, 'default_branch' => 'main', self::CATEGORY => self::CATEGORY_FRONTEND]],
        //Last check: 2026-09-20
        //Wrongly shows new version available in CMM
        //Does not provide releases yet

        '_WebtreesChatBot_'                  =>  ['update_service' => 'GithubModuleUpdate',   'params' => ['repository' => 'MABeatty1978/WebtreesChatBot', 'no_release' => true, 'default_branch' => 'master', 'tag_prefix' => 'v', self::CATEGORY => self::CATEGORY_ADMIN]],
        //No standard custom module files; needs manual copying of specific files to webtrees core

        '_custom-css_'                       =>  ['update_service' => 'GithubModuleUpdate',   'params' => ['repository'  => 'makitso/custom-css']],
        //Unusual folder structure; disabled by default: modules_v4/custom-css-1.0.19/custom-css.disable/module.php

        '_SA-history-4-webtrees_'            =>  ['update_service' => 'GithubModuleUpdate',   'params' => ['repository'  => 'tronsmit/SA-history-4-webtrees']],
        //Last check: 2026-09-20
        //Creates errors if module folder is renamed (e.g. from "SA-history-4-webtrees-1.1.0" to "SA-history-4-webtrees")
        //Seems not to occur in control panel, even if installed manually
        //Last update in Dec 2024

        '_paradiso-master_'                  =>  ['update_service' => 'GithubModuleUpdate',   'params' => ['repository' => 'filicis/paradiso', 'no_release' => true, 'default_branch' => 'master', self::CATEGORY => self::CATEGORY_THEME]],
        //Last commit is 6 years ago; seemingly not compatible to webtrees 2.2
        //Main folder "paradiso-master" seems to contain 5 module in sub-directories
        //Included modules create PHP errors

        '_jsonld_'                           =>  ['update_service' => 'GithubModuleUpdate',   'params' => ['repository' => 'bmarwell/webtrees-jsonld', 'tag_prefix' => 'v', self::CATEGORY => self::CATEGORY_THEME]],
        //Last check: 2026-09-20
        //Only preliminary release from Nov. 2025 available; creates errors

    */

    /* Modules to clarify or investigate further

        '_source-worklist_',
        //No download link available

        '_new_reports_'                      =>  ['update_service' => 'GithubModuleUpdate',   'params' => ['repository' => 'sevtor/modules']],
        //No module, but substitution of webtrees core code

        '_changes_'
        //Does not have a GitHub or download link; creates PHP errors during use
    */


    /**
     * Get the module update service configuration
     *
     * @return array module_name => module_config
     */
    public static function getCustomModuleList(): array {

        // If the list is already available, take it
        if (!empty(self::$custom_module_list)) {
            return self::$custom_module_list;
        }

        // Try to load the configuration from GitHub
        if (!CustomModuleManager::USE_LOCAL_CONFIG_FROM_CUSTOM_MODULE_LIST) {

            $custom_module_manager = Functions::getFromContainer(CustomModuleManager::class);
            $github_api_token = $custom_module_manager->getPreference(CustomModuleManager::PREF_GITHUB_API_TOKEN, '');

            // If we use a module version, which is suitable to the remote module update service configuration on GitHub.
            //Rational: The remote configuration file on GitHub might not be compatible with the local code if the module is not updated to the latest version
            if (!$custom_module_manager->isLowerThanLatestVersion()) {
                try {
                    $json_config = GithubService::getTextFileContent(CustomModuleManager::GITHUB_REPO, CustomModuleManager::CONFIG_GITHUB_BRANCH, CustomModuleManager::CONFIG_GITHUB_PATH, $github_api_token);
                }
                catch (HostingPlatformCommunicationError $ex) {
                    // Fail gracefully; local configuration will be loaded below
                }
            }
        }
        // Try to load the configuration from a local custom module list
        if (empty(self::$module_update_service_config)) {
            try {
                $json_config = self::getLocalCustomModuleList();
            }
            catch (RuntimeException $ex) {
                throw new CustomModuleManagerException('Failed to load local module update service configuration' . ': ' . $ex->getMessage());
            }
        }

        self::$custom_module_list = json_decode($json_config, true);
        self::$module_update_service_config = self::getConfigFromPackagistJson($json_config);

        return self::$custom_module_list;
    }

    /**
     * Get the module update service configuration
     *
     * @return array module_name => module_config
     */
    public static function getModuleUpdateServiceConfig(): array {

        // If the config is already available, take it
        if (!empty(self::$module_update_service_config)) {
            return self::$module_update_service_config;
        }
        // If the config is not available, try to load the custom module list
        else {
            self::getCustomModuleList();
        }

        return self::$module_update_service_config;
    }

    /**
     * Get the local custom module list (from a Packagist JSON file)
     *
     * @return string  JSON content of the local custom module list
     */
    private static function getLocalCustomModuleList(): string {

        $json_file   = __DIR__ . '/..' . CustomModuleManager::PATH_CUSTOM_MODULE_LIST;
        $file_system = new Filesystem(new LocalFilesystemAdapter(__DIR__ . '/..'));

        //Open file
        if (!$file_system->fileExists(CustomModuleManager::PATH_CUSTOM_MODULE_LIST)) {
             throw new RuntimeException('Cannot open file: ' . $json_file);
        }

        return $file_system->read(CustomModuleManager::PATH_CUSTOM_MODULE_LIST);
    }

    /**
     * Get the configuration from Packagist JSON data
     *
     * @param string $packagist_json  Packagist JSON data
     *
     * @return array<string> module_name => module_config
     */
    private static function getConfigFromPackagistJson(string $packagist_json): array {

        $custom_module_list = json_decode($packagist_json, true);

        /** @var $conflicts array<string>  version => conflict rule for version*/
        $config = [];
        $packages = $custom_module_list['packages'] ?? [];

        foreach ($packages as $package_name => $versions) {

            $conflicts = [];

            foreach ($versions as $version) {

                if (isset($version['version'])) {

                    if (isset($version['conflict']) && isset($version['conflict']['fisharebest/webtrees'])) {

                        $conflicts[$version['version']] = $version['conflict']['fisharebest/webtrees'];
                    }
                    else {
                        $conflicts[$version['version']] = '';
                    }
                }
            }

            $latest_version = $versions[array_key_first($versions)] ?? [];

            if (!isset($latest_version['extra']['custom-module-manager'])) {
                continue;
            }

            $module_config = $latest_version['extra']['custom-module-manager'];

            if (!isset($module_config['module_name'])) {
                continue;
            }

            $module_name = $module_config['module_name'];
            unset($module_config['module_name']);

            $module_config['params']['conflicts'] = $conflicts;

            $config[$module_name] = $module_config;
        }

        return $config;
    }

    /**
     * Get a list of all module names
     *
     * @param bool $getVesta Whether to get Vesta modules only
     *
     * @return array<string> module_name => standard_module_name
     */
    public static function getModuleNames(bool $getVesta = false): array
    {
        $module_names = [];
        $module_service = new ModuleService();
        $custom_modules = $module_service->findByInterface(ModuleCustomInterface::class, true);

        //Initialize list with standard module names
        $module_update_service_config = self::getModuleUpdateServiceConfig();

        foreach($module_update_service_config as $module_name => $config) {
            if ($getVesta) {
                //Only add to list if has Vesta update service
                if (    isset($module_update_service_config[$module_name]['update_service'])
                     && $module_update_service_config[$module_name]['update_service'] === 'VestaModuleUpdate') {

                    $module_names[$module_name] = $module_name;
                }
            }
            else {
                $module_names[$module_name] = $module_name;
            }
        }

        //Add non-standard module names (with non-standard folder names) to list
        foreach ($custom_modules as $custom_module) {
            $module_name = $custom_module->name();

            if (!in_array($module_name, $module_names)) {

                $standard_module_name = self::getStandardModuleName($module_name);
                unset($module_names[$standard_module_name]);

                if ($getVesta) {
                    //Only add to list if has Vesta update service
                    if (   isset($module_update_service_config[$standard_module_name]['update_service'])
                        && $module_update_service_config[$standard_module_name]['update_service'] === 'VestaModuleUpdate') {

                        //Add (or replace) module name to list
                        $module_names[$module_name] = $standard_module_name;
                    }
                }
                else {
                    //Add (or replace) module name to list
                    $module_names[$module_name] = $standard_module_name;
                }
            }
        }

        return $module_names;
    }

    /**
     * Get the configuration parameters for the update service of a module
     *
     * @param string $module_name
     *
     * @return array
     */
    public static function getParams(string $module_name): array
    {
        $config = self::getModuleUpdateServiceConfig();
        $standard_module_name = self::getStandardModuleName($module_name);

        if (array_key_exists($standard_module_name, $config)) {
            $module_config = (array) $config[$standard_module_name];
            $params = (array) $module_config['params'];
            return $params;
        }

        return [];
    }

    /**
     * Get the update service name for a module
     *
     * @param string $module_name
     *
     * @return string
     */
    public static function getUpdateServiceName(string $module_name): string
    {
        $config = self::getModuleUpdateServiceConfig();
        $standard_module_name = self::getStandardModuleName($module_name);

        if (array_key_exists($standard_module_name, $config)) {
            $module_config = (array) $config[$standard_module_name];
            $update_service = (string) $module_config['update_service'];
            return $update_service;
        }

        return '';
    }

    /**
     * Get the standard module name; if not in list, match name by the module title
     *
     * @param string $module_name
     *
     * @return string
     */
    public static function getStandardModuleName(string $module_name): string
    {
        self::initializeMapsForModuleNames();
        $config = self::getModuleUpdateServiceConfig();
        $module_service = new ModuleService();
        $module = $module_service->findByName($module_name, true);

        //If module exists, get standard name from map
        if ($module !== null) {

            return self::$map_module_name_to_standard_module_name[$module_name] ?? $module_name;
        }

        //Try to identify by module name (e.g. based on folder in modules_v4)
        if (array_key_exists($module_name, $config)) {
            return $module_name;
        }

        return '';
    }

    /**
     * Initialize the maps for default titles/descriptions to module names
     *
     * @return string
     */
    public static function initializeMapsForModuleNames(): void
    {
        if (!empty(self::$map_module_name_to_standard_module_name)) {
            return;
        }

        $default_language = CustomModuleManager::DEFAULT_LANGUAGE;
        $current_language = Session::get('language', '');

        //Set language to default language, i.e. en-US
        $default_language = CustomModuleManager::DEFAULT_LANGUAGE;
        I18N::init($default_language);
        Session::put('language', $default_language);

        // Initialize the mapping of module titles and descriptions to standard module names (if not done yet)
        self::initializeTitlesAndDescriptions();

        $map_default_titles_to_names       = array_flip( self::$titles[CustomModuleManager::DEFAULT_LANGUAGE]);
        $map_default_descriptions_to_names = array_flip( self::$descriptions[CustomModuleManager::DEFAULT_LANGUAGE]);

        $module_service = new ModuleService();
        $modules = $module_service->findByInterface(ModuleCustomInterface::class);

        foreach ($modules as $module) {

            $english_title = $module->title();
            $english_title = json_encode($english_title) !== false ? $english_title : mb_convert_encoding($english_title, 'UTF-8');

            $english_description = $module->description();
            $english_description = json_encode($english_description) !== false ? $english_description : mb_convert_encoding($english_description, 'UTF-8');

            //Try to identify by title (if different from default title in AbstractModule)
            if ($module->title() !== 'Module name goes here'  && array_key_exists($english_title, $map_default_titles_to_names)) {
                self::$map_module_name_to_standard_module_name[$module->name()] = $map_default_titles_to_names[$english_title];
            }
            //Try to identify by description
            elseif (array_key_exists($english_description, $map_default_descriptions_to_names)) {
                self::$map_description_to_standard_module_name[$module->name()] = $map_default_descriptions_to_names[$english_description];
            }
        }

        //Reset language
        I18N::init($current_language);
        Session::put('language', $current_language);

        return;
    }

    /**
     * Get a title from the stored configuration
     *
     * @param string $module_name
     * @param string $language_tag
     *
     * @return string
     */
    public static function getTitle(string $module_name, string $language_tag = CustomModuleManager::DEFAULT_LANGUAGE): string {

        self::initializeTitlesAndDescriptions();

        return self::$titles[$language_tag][$module_name] ?? '';
    }

    /**
     * Get a description from the stored configuration
     *
     * @param string $module_name
     * @param string $language_tag
     *
     * @return string
     */
    public static function getDescription(string $module_name, string $language_tag = CustomModuleManager::DEFAULT_LANGUAGE): string {

        self::initializeTitlesAndDescriptions();

        return self::$descriptions[$language_tag][$module_name] ?? '';
    }

    /**
     * Get the date added (to the module list of Custom Module Manager) from the stored configuration
     *
     * @param string $module_name
     *
     * @return string
     */
    public static function getDateAdded(string $module_name): string {

        $module_update_service_config = self::getModuleUpdateServiceConfig();

        if (!isset($module_update_service_config[$module_name]['date_added'])) {
            return '';
        }

        return $module_update_service_config[$module_name]['date_added'];
    }

    /**
     * Initialize the titles and descriptions for current and default language
     */
    public static function initializeTitlesAndDescriptions() {

        $current_language = Session::get('language', CustomModuleManager::DEFAULT_LANGUAGE);

        //If language has changed or not initialied yet
        if (!in_array($current_language, [self::$language, CustomModuleManager::DEFAULT_LANGUAGE]) OR self::$titles === []) {

            //Set language
            self::$language = $current_language;

            $titles_all_languages = (array) DefaultTitlesAndDescriptions::MODULE_TITLES;
            $descriptions_all_languages = (array) DefaultTitlesAndDescriptions::MODULE_DESCRIPTIONS;

            //Values for default language
            $titles = json_decode($titles_all_languages[CustomModuleManager::DEFAULT_LANGUAGE], true);
            $descriptions = json_decode($descriptions_all_languages[CustomModuleManager::DEFAULT_LANGUAGE], true);

            foreach ($titles as $module_name => $title) {
                self::$titles[CustomModuleManager::DEFAULT_LANGUAGE][$module_name] = $title;
            }

            foreach ($descriptions as $module_name => $description) {
                self::$descriptions[CustomModuleManager::DEFAULT_LANGUAGE][$module_name] = $description;
            }

            //Values for new modules from the module update configuration
            $module_update_service_config = self::getModuleUpdateServiceConfig();

            foreach($module_update_service_config as $module_name => $update_config) {
                if(!isset(self::$titles[CustomModuleManager::DEFAULT_LANGUAGE][$module_name])) {

                    if (isset($module_update_service_config[$module_name]['params']['title'])) {
                        self::$titles[CustomModuleManager::DEFAULT_LANGUAGE][$module_name] = $module_update_service_config[$module_name]['params']['title'];
                    }
                    if (isset($module_update_service_config[$module_name]['params']['description'])) {
                        self::$descriptions[CustomModuleManager::DEFAULT_LANGUAGE][$module_name] =$module_update_service_config[$module_name]['params']['description'];
                    }
                }
            }

            //Values for current language
            if (array_key_exists($current_language, $titles_all_languages)) {
                $titles = json_decode($titles_all_languages[$current_language], true);

                foreach ($titles as $module_name => $title) {
                    self::$titles[$current_language][$module_name] = $title;
                }
            }
            if (array_key_exists($current_language, $descriptions_all_languages)) {
                $descriptions = json_decode($descriptions_all_languages[$current_language], true);

                foreach ($descriptions as $module_name => $description) {
                    self::$descriptions[$current_language][$module_name] = $description;
                }
            }
        }

        return;
    }

    /**
     * Get a list with all tag prefixes used by the custom modules
     *
     * @return array [module_name => tag_prefix]
     */
    public static function getPrefixList(): array {

        self::initializePrefixList();

        return self::$tag_prefixes;
    }

    /**
     * Initialize the prefix list for GitHub tags
     */
    public static function initializePrefixList() {

        //If prefixes are already initialized or no config is available (at early module start)
        if (self::$tag_prefixes !== [] OR self::$module_update_service_config === []) {
            return;
        }

        foreach (self::getModuleUpdateServiceConfig() as $module_name => $module_config) {

            $module_config = (array) $module_config;
            $params = (array) $module_config['params'];
            if (isset($params['tag_prefix'])) {
                $tag_prefix = $params['tag_prefix'];

                self::$tag_prefixes[$module_name] = $tag_prefix;
            }
        }

        return;
    }
}
