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

use Fig\Http\Message\StatusCodeInterface;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Http\Exceptions\HttpServerErrorException;
use Fisharebest\Webtrees\Http\RequestHandlers\HomePage;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\MaintenanceModeService;
use Fisharebest\Webtrees\Services\TimeoutService;
use Fisharebest\Webtrees\Services\UpgradeService;
use Fisharebest\Webtrees\Session;
use Fisharebest\Webtrees\User;
use Fisharebest\Webtrees\Validator;
use Fisharebest\Webtrees\Webtrees;
use Illuminate\Support\Collection;
use Jefferson49\Webtrees\Helpers\Functions;
use Jefferson49\Webtrees\Internationalization\MoreI18N;
use Jefferson49\Webtrees\Log\CustomModuleLog;
use Jefferson49\Webtrees\Module\CustomModuleManager\CustomModuleManager;
use Jefferson49\Webtrees\Module\CustomModuleManager\Factories\CustomModuleUpdateFactory;
use Jefferson49\Webtrees\Module\CustomModuleManager\ModuleUpdates\AbstractModuleUpdate;
use Jefferson49\Webtrees\Module\CustomModuleManager\ModuleUpdates\CustomModuleUpdateInterface;
use Jefferson49\Webtrees\Module\CustomModuleManager\ModuleUpdates\VestaModuleUpdate;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\FilesystemReader;
use League\Flysystem\StorageAttributes;
use League\Flysystem\ZipArchive\FilesystemZipArchiveProvider;
use League\Flysystem\ZipArchive\ZipArchiveAdapter;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

use function e;
use function intdiv;
use function response;
use function route;
use function view;


/**
 * Upgrade to a new version of a custom module.
 */
class ModuleUpgradeWizardStep implements RequestHandlerInterface
{

    private TimeoutService $timeout_service;

    // We make the upgrade in a number of small steps to keep within server time limits.
    public const STEP_CHECK    = 'Check';
    public const STEP_PREPARE  = 'Prepare';
    public const STEP_BACKUP   = 'Backup';
    public const STEP_DOWNLOAD = 'Download';
    public const STEP_UNZIP    = 'Unzip';
    public const STEP_COPY     = 'Copy';
    public const STEP_ROLLBACK = 'Rollback';
    public const STEP_DELETE   = 'Delete';
    public const STEP_ERROR    = 'Error';

    // Alert types
    public const ALERT_DANGER  = 'alert-danger';
    public const ALERT_SUCCESS = 'alert-success';


    // Where to store our temporary files.
    private const UPGRADE_FOLDER = 'data/tmp/upgrade/';

    // Where to store our backup files.
    private const BACKUP_FOLDER = 'data/tmp/backup/';

    // Where to store the downloaded ZIP archive.
    private const ZIP_FILENAME   = 'data/tmp/custom_module.zip';


    // The webtrees upgrade service
    private UpgradeService $webtrees_upgrade_service;

    // The custom module
    private CustomModuleManager $custom_module_manager;

    // The webtrees upgrade service
    private MaintenanceModeService $maintenance_mode_service;

    // The custom module update service
    private CustomModuleUpdateInterface|null $module_update_service;

    // Wether we operate in the context of a modal
    private bool $modal;


    /**
     * @param UpgradeService         $webtrees_upgrade_service
     * @param MaintenanceModeService $maintenance_mode_service
     */
    public function __construct(UpgradeService $webtrees_upgrade_service, MaintenanceModeService $maintenance_mode_service, TimeoutService $timeout_service) {

        $this->webtrees_upgrade_service = $webtrees_upgrade_service;
        $this->maintenance_mode_service = $maintenance_mode_service;
        $this->timeout_service          = $timeout_service;
        $this->custom_module_manager    = Functions::getFromContainer(CustomModuleManager::class);
    }

    /**
     * Perform one step of the wizard
     *
     * @param ServerRequestInterface $request
     *
     * @return ResponseInterface
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (Session::get($this->custom_module_manager->name() . CustomModuleManager::SESSION_WIZARD_ABORTED, false)) {
            return $this->viewAlert(I18N::translate('Update Wizard was aborted'), self::ALERT_DANGER, '', true);
        }

        $tree            = Validator::attributes($request)->treeOptional();
        $user            = Validator::attributes($request)->user();
        $step            = Validator::queryParams($request)->string('step', self::STEP_CHECK);
        $module_name     = Validator::queryParams($request)->string('module_name', '');
        $current_version = Validator::queryParams($request)->string('current_version', '');
        $version         = Validator::queryParams($request)->string('version', '');
        $download_url    = Validator::queryParams($request)->string('download_url', '');
        $message         = Validator::queryParams($request)->string('message', '');
        $action          = Validator::queryParams($request)->string('action', '');
        $error_message   = Validator::queryParams($request)->string('error_message', '');
        $modal           = Validator::queryParams($request)->boolean('modal', false);

        // If no administrator, redirect to home page
        if (!($user instanceof User) OR !Auth::isAdmin($user)) {
            return redirect(route(HomePage::class, ['tree' => $tree?->name()]));
        }

        $this->module_update_service = CustomModuleUpdateFactory::make($module_name);
        $this->modal = $modal;

        if ($this->module_update_service === null && in_array($step, [self::STEP_BACKUP, self::STEP_DELETE])) {
            $module_names = [$module_name => $module_name];
        }
        else {
            $zip_file         = Webtrees::ROOT_DIR . self::ZIP_FILENAME;
            $module_names     = $this->module_update_service->getModuleNamesToUpdate();
            $unzip_folder     = $this->module_update_service->getUnzipFolder();
        }

        switch ($step) {
            case self::STEP_CHECK:
                return $this->wizardStepCheck($current_version, $version, $action);

            case self::STEP_PREPARE:
                return $this->wizardStepPrepare($action);

            case self::STEP_BACKUP:
                return $this->wizardStepBackup($module_names);

            case self::STEP_DOWNLOAD:
                return $this->wizardStepDownload($download_url);

            case self::STEP_UNZIP:
                return $this->wizardStepUnzip($zip_file, $unzip_folder);

            case self::STEP_COPY:
                return $this->wizardStepCopyAndCleanUp($module_names, $action, $version);

            case self::STEP_ROLLBACK:
                return $this->wizardStepRollback($module_names, CustomModuleManager::ACTION_UPDATE, $error_message);

            case self::STEP_DELETE:
                return $this->wizardStepDelete($module_names);

            case self::STEP_ERROR:
                return $this->wizardStepError($message);

            default:
                return response('', StatusCodeInterface::STATUS_NO_CONTENT);
        }
    }

    /**
     * @return ResponseInterface
     *
     * @param string $current_version
     * @param string $version
     * @param string $action The action to be performed, i.e. update or install
     *
     * @return ResponseInterface
     */
    private function wizardStepCheck(string $current_version, string $version, string $action): ResponseInterface
    {
        if (!in_array($action, [CustomModuleManager::ACTION_UPDATE, CustomModuleManager::ACTION_INSTALL])) {
            $action = CustomModuleManager::ACTION_UPDATE;
        }

        $abort = false;
        /** @var AbstractModuleUpdate $module_update_service  To avoid IDE warnings */
        $module_update_service = $this->module_update_service;
        $module_name  = $module_update_service->getModuleName();
        $module_title = $module_update_service->title();
        $folder_name  = $module_update_service::getInstallationFolderFromModuleName($module_update_service->getModuleName());

        if ($action === CustomModuleManager::ACTION_INSTALL) {
            $alert = I18N::translate('Installing module "%s" (to folder: "/module_v4/%s")', $module_title, $folder_name) . "\n\n";
        }
        else {
            $alert = I18N::translate('Updating module "%s" (in folder: "/module_v4/%s")', $module_title, $folder_name) . "\n\n";
        }

        if (!CustomModuleManager::runsWithInstalledWebtreesVersion()) {
            $alert_type = self::ALERT_DANGER;
            $alert      .= I18N::translate('This custom module can only be used with a webtrees version greater or equal than %s', CustomModuleManager::MINIMUM_WEBTREES_VERSION);
            $abort      = true;
        }
        elseif (!extension_loaded('zip')) {
            $alert_type = self::ALERT_DANGER;
            $alert      .= I18N::translate('The PHP extension "zip" is not installed. In order to use the custom module, your PHP installation needs to include the "zip" extension. You have to activate the extension in your "php.ini" file.');
            $abort      = true;
        }
        else {
            $alert_type = self::ALERT_SUCCESS;

            if ($action === CustomModuleManager::ACTION_INSTALL) {
                if ($version === '' OR $version === CustomModuleManager::VERSION_LATEST) {
                    $alert .= I18N::translate('Installing version: %s', I18N::translate('Latest version'));
                }
                else {
                    $alert .= I18N::translate('Installing version: %s',e(CustomModuleManager::normalizeVersion($module_name, $version)));
                }
            }
            else {
                if ($version === '' OR $version === CustomModuleManager::VERSION_LATEST) {
                    $alert .= I18N::translate('Upgrading the module to version: %s', I18N::translate('Latest version'));
                }
                else {
                    $alert .= I18N::translate('Upgrading the module to version: %s', e(CustomModuleManager::normalizeVersion($module_name, $version)));
                }
            }
        }

        return $this->viewAlert($alert, $alert_type, '', $abort);
    }

    /**
     * Make sure the temporary folder exists.
     *
     * @param string $action The action to be performed, i.e. update or install
     *
     * @return ResponseInterface
     */
    private function wizardStepPrepare(string $action = CustomModuleManager::ACTION_UPDATE): ResponseInterface
    {
        $abort      = false;

        if (!in_array($action, [CustomModuleManager::ACTION_UPDATE, CustomModuleManager::ACTION_INSTALL])) {
            $action = CustomModuleManager::ACTION_UPDATE;
        }

        try {
            $root_filesystem = Registry::filesystem()->root();
            $root_filesystem->deleteDirectory(self::UPGRADE_FOLDER);
            $root_filesystem->createDirectory(self::UPGRADE_FOLDER);

            $alert = MoreI18N::xlate('The folder %s has been created.', e(self::UPGRADE_FOLDER));

            if ($action === CustomModuleManager::ACTION_UPDATE) {
                $root_filesystem->deleteDirectory(self::BACKUP_FOLDER);
                $root_filesystem->createDirectory(self::BACKUP_FOLDER);
                $alert.= "\n" . MoreI18N::xlate('The folder %s has been created.', e(self::BACKUP_FOLDER));
            }

            $alert_type = self::ALERT_SUCCESS;
        }
        catch (Throwable $exception) {
            $alert_type = self::ALERT_DANGER;
            $alert      = MoreI18N::xlate('Error during creating the temporary backup and update folders') . "\n\n" . $exception->getMessage() . "\n\n";
            $abort      = true;
        }

        return $this->viewAlert($alert, $alert_type, '', $abort);
    }

    /**
     * Create a backup of the current module
     *
     * @param array  $module_names         A list with all module names, which shall be updated
     *
     * @return ResponseInterface
     */
    private function wizardStepBackup(array $module_names): ResponseInterface
    {
        $module_update_service = $this->module_update_service;
        $start_time = (float) Registry::timeStampFactory()->now()->format('U.u');
        $abort      = false;

        try {
            foreach ($module_names as $module_name => $standard_module_name) {
                if ($module_update_service === null) {
                    $installation_folder = AbstractModuleUpdate::getInstallationFolderFromModuleName($module_name);
                }
                else {
                    /** @var AbstractModuleUpdate $module_update_service  To avoid IDE warnings */
                    $installation_folder = $module_update_service::getInstallationFolderFromModuleName($module_name);
                }
                $source_filesystem      = Registry::filesystem()->root(Webtrees::MODULES_PATH . $installation_folder);
                $destination_filesystem = Registry::filesystem()->root(self::BACKUP_FOLDER . Webtrees::MODULES_PATH . $installation_folder);

                $this->copyFiles($source_filesystem, $destination_filesystem);
            }

            $end_time   = (float) Registry::timeStampFactory()->now()->format('U.u');
            $seconds    = MoreI18N::number($end_time - $start_time, 2);
            $alert      = I18N::translate('A backup of the current module was created in %s seconds.', $seconds);
            $alert_type = self::ALERT_SUCCESS;
        }
        catch (Throwable $exception) {
            $alert_type = self::ALERT_DANGER;
            $alert      = I18N::translate('Failed to create a backup of the current module.') . "\n\n" . $exception->getMessage() . "\n\n";
            $abort      = true;
        }

        return $this->viewAlert($alert, $alert_type,'', $abort);
    }

    /**
     * @param string $download_url  The URL where we can download the module ZIP file
     *
     * @return ResponseInterface
     */
    private function wizardStepDownload(string $download_url): ResponseInterface
    {
        $root_filesystem = Registry::filesystem()->root();
        $start_time      = (float) Registry::timeStampFactory()->now()->format('U.u');
        $abort           = false;

        try {
            $bytes      = $this->webtrees_upgrade_service->downloadFile($download_url, $root_filesystem, self::ZIP_FILENAME);
            $kb         = I18N::number(intdiv($bytes + 1023, 1024));
            $end_time   = (float) Registry::timeStampFactory()->now()->format('U.u');
            $seconds    = I18N::number($end_time - $start_time, 2);
            $alert      = MoreI18N::xlate('%1$s KB were downloaded in %2$s seconds.', $kb, $seconds);
            $alert_type = self::ALERT_SUCCESS;
        }
        catch (Throwable $exception) {
            $alert      = I18N::translate('Error during downloading the module zip file.') . "\n\n" . $exception->getMessage() . "\n\n";
            $alert_type = self::ALERT_DANGER;
            $abort      = true;
        }

        return $this->viewAlert($alert, $alert_type, '', $abort);
    }

    /**
     * For performance reasons, we use direct filesystem access for this step.
     *
     * @param string $zip_file
     * @param string $unzip_folder
     *
     * @return ResponseInterface
     */
    private function wizardStepUnzip(string $zip_file, string $unzip_folder): ResponseInterface
    {
        $start_time = (float) Registry::timeStampFactory()->now()->format('U.u');
        $abort      = false;

        try{
            $this->webtrees_upgrade_service->extractWebtreesZip($zip_file, Webtrees::ROOT_DIR . self::UPGRADE_FOLDER . $unzip_folder);
            $count    = $this->customModuleZipContents($zip_file)->count();
            $end_time = (float) Registry::timeStampFactory()->now()->format('U.u');
            $seconds  = I18N::number($end_time - $start_time, 2);

            /* I18N: …from the .ZIP file, %2$s is a (fractional) number of seconds */
            $alert      = I18N::plural('%1$s file was extracted in %2$s seconds.', '%1$s files were extracted in %2$s seconds.', $count, I18N::number($count), $seconds);
            $alert_type = self::ALERT_SUCCESS;
        }
        catch (Throwable $exception) {
            $alert      = I18N::translate('Error during unzipping the module zip file.') . "\n\n" . $exception->getMessage() . "\n\n";
            $alert_type = self::ALERT_DANGER;
            $abort      = true;
        }

        return $this->viewAlert($alert, $alert_type, '', $abort);
    }

    /**
     * @param array                  $module_names         A list with all module names, which shall be updated
     * @param string                 $action               The action to be performed, i.e. update or install
     * @param string                 $version              The version to be installed or updated to
     *
     * @return ResponseInterface
     */
    private function wizardStepCopyAndCleanUp(
        array      $module_names,
        string     $action = CustomModuleManager::ACTION_UPDATE,
        string     $version = ''
    ): ResponseInterface {

        if (!in_array($action, [CustomModuleManager::ACTION_UPDATE, CustomModuleManager::ACTION_INSTALL])) {
            $action = CustomModuleManager::ACTION_UPDATE;
        }

        /** @var AbstractModuleUpdate $module_update_service  To avoid IDE warnings */
        $module_update_service = $this->module_update_service;

        $this->maintenance_mode_service->offline();

        try {
            foreach ($module_names as $module_name => $standard_module_name) {
                $installation_folder = $module_update_service::getInstallationFolderFromModuleName($module_name);
                $update_filesystem   = Registry::filesystem()->root(self::UPGRADE_FOLDER . Webtrees::MODULES_PATH);

                // If Vesta, take standard Vesta folder
                if ($module_update_service->name() === VestaModuleUpdate::NAME) {
                    $update_folder = $module_update_service::getInstallationFolderFromModuleName($standard_module_name);
                }
                // Otherwise get top level folder from unzipped file
                else {
                    $update_folder = self::getInstallationFolderFromUnzippedFile($update_filesystem, $installation_folder);
                }

                // If configured, clean all files in the installation folder before installation
                if ($module_update_service->installClean()) {

                    $modules_filesystem = Registry::filesystem()->root(Webtrees::MODULES_PATH);

                    if ($modules_filesystem->directoryExists($installation_folder)) {

                        $modules_filesystem->deleteDirectory($installation_folder);
                    }
                }

                // Copy files from upgrade folder to installation folder
                $source_filesystem      = Registry::filesystem()->root(self::UPGRADE_FOLDER . Webtrees::MODULES_PATH . $update_folder);
                $destination_filesystem = Registry::filesystem()->root(Webtrees::MODULES_PATH . $installation_folder);

                $this->webtrees_upgrade_service->moveFiles($source_filesystem, $destination_filesystem);

                // Log installation or update
                if (boolval($this->custom_module_manager->getPreference(CustomModuleManager::PREF_LOG_MODULE_INSTALLATION, '1'))) {

                    CustomModuleLog::addCustomModuleInstallationLog($this->custom_module_manager,
                        ($action === CustomModuleManager::ACTION_INSTALL ? 'Installed custom module: ' : 'Updated custom module: ') .
                        $this->module_update_service->title() .
                        ', installation folder within modules_v4: ' . $installation_folder .
                        ', version: ' . $version
                    );
                }
            }

            $alert      = MoreI18N::xlate('The upgrade is complete.');
            $alert_type = self::ALERT_SUCCESS;
        }
        catch (Throwable $exception) {
            //Rollback
            $this->maintenance_mode_service->online();
            return $this->wizardStepRollback($module_names, $action, $exception->getMessage());
        }

        $this->maintenance_mode_service->online();

        //If the module has just been installed, we can immediately test (i.e. load the code) and rollback in case of errors
        if ($action === CustomModuleManager::ACTION_INSTALL) {
            $test_result = $module_update_service->testModuleInstallation();

            if ($test_result !== '') {
                return $this->wizardStepRollback($module_names, $action, $test_result);
            }
        }

        //Remember the module name for a test (i.e. load and boot) and potential rollback at the next start of webtrees
        $this->custom_module_manager->setPreference(CustomModuleManager::PREF_LAST_UPDATED_MODULE, $this->module_update_service->getModuleName());
        $this->custom_module_manager->setPreference(CustomModuleManager::PREF_ROLLBACK_ONGOING, '0');

        $url = route(CustomModuleUpdatePage::class);
        return $this->viewAlert($alert, $alert_type, $url);
    }

    /**
     * @param array  $module_names  A list with all module names, which shall be rolled back
     * @param string $action        The action, which was performed or the modules, i.e. update or install
     * @param string $error         An error message to show
     *
     * @return ResponseInterface
     */
    private function wizardStepRollback(array $module_names,string $action, string $error = ''): ResponseInterface
    {
        if (!in_array($action, [CustomModuleManager::ACTION_UPDATE, CustomModuleManager::ACTION_INSTALL])) {
            $action = CustomModuleManager::ACTION_UPDATE;
        }

        /** @var AbstractModuleUpdate $module_update_service  To avoid IDE warnings */
        $module_update_service = $this->module_update_service;

        $this->maintenance_mode_service->offline();

        try {
            foreach ($module_names as $module_name => $standard_module_name) {
                $installation_folder = $module_update_service::getInstallationFolderFromModuleName($module_name);
                $this->rollback($installation_folder, $action === CustomModuleManager::ACTION_UPDATE);

                //Reset flash error messages for the module
                $module_update_service::pullFlashErrorMessage($module_name);
            }

            if ($action === CustomModuleManager::ACTION_UPDATE) {
                $alert = I18N::translate('The module %s was rolled back to the current version, because the update created errors.', $module_update_service->getModuleName());
            }
            else {
                $alert = I18N::translate('The installation of module %s was rolled back, because the module created errors.', $module_update_service->getModuleName());
            }

            if ($error !== '') {
                $alert .= "\n\n" . substr($error, 0, CustomModuleManager::ERROR_MAX_LENGTH) . "\n\n";
            }
        }
        catch (Throwable $exception) {
            $folder_name = $module_update_service::getInstallationFolderFromModuleName($module_update_service->getModuleName());
            if ($action === CustomModuleManager::ACTION_UPDATE) {
                $alert =    I18N::translate('A roll back of the module %s to the current version failed.', $module_update_service->getModuleName()) . "\n\n" .
                            $exception->getMessage() . "\n\n" .
                            I18N::translate('Please try to manually roll back by copying the files from "/data/tmp/backup/modules_4/%s" to "/modules_v4/%s".', $folder_name, $folder_name) . "\n\n";
            }
            else {
                $alert =    I18N::translate('A roll back of the installation of module %s failed.', $module_update_service->getModuleName()) . "\n\n" .
                            $exception->getMessage() . "\n\n" .
                            I18N::translate('Please try to manually roll back by deleting the folder "/modules_v4/%s"',$folder_name) . "\n\n";
            }
        }

        $this->maintenance_mode_service->online();

        //Reset update information
        $this->custom_module_manager->setPreference(CustomModuleManager::PREF_LAST_UPDATED_MODULE, '');
        $this->custom_module_manager->setPreference(CustomModuleManager::PREF_ROLLBACK_ONGOING, '0');

        $url = route(CustomModuleUpdatePage::class);

        return $this->viewAlert($alert, self::ALERT_DANGER, $url, true);
    }

    /**
     * Delete modules
     *
     * @param array $module_names
     *
     * @return ResponseInterface
     */
    private function wizardStepDelete(array $module_names): ResponseInterface
    {
        $start_time = (float) Registry::timeStampFactory()->now()->format('U.u');

        try {
            foreach ($module_names as $module_name => $standard_module_name) {

                $installation_folder = AbstractModuleUpdate::getInstallationFolderFromModuleName($module_name);

                // Delete module files
                $root_filesystem = Registry::filesystem()->root();
                $root_filesystem->deleteDirectory(Webtrees::MODULES_PATH . $installation_folder);

                // Log removal of module
                if (boolval($this->custom_module_manager->getPreference(CustomModuleManager::PREF_LOG_MODULE_INSTALLATION, '1'))) {

                    CustomModuleLog::addCustomModuleInstallationLog($this->custom_module_manager,
                        'Removed custom module: ' .
                        $this->module_update_service->title() .
                        ', folder: ' . $installation_folder
                    );
                }
            }

            $end_time   = (float) Registry::timeStampFactory()->now()->format('U.u');
            $seconds    = I18N::number($end_time - $start_time, 2);
            $alert      = I18N::translate('The module was successfully deleted in %s seconds.', $seconds);
            $alert_type = self::ALERT_SUCCESS;
            $abort      = false;
        }
        catch (Throwable $exception) {
            $alert      = I18N::translate('Error during deleting the module.') . "\n\n" . $exception->getMessage() . "\n\n";
            $alert_type = self::ALERT_DANGER;
            $abort      = true;
        }

        $url = route(CustomModuleUpdatePage::class);
        return $this->viewAlert($alert, $alert_type, $url, $abort);
    }

    /**
     * @return ResponseInterface
     */
    private function wizardStepError(string $message): ResponseInterface
    {
        $url    = route(CustomModuleUpdatePage::class);

        return $this->viewAlert($message, self::ALERT_DANGER, $url, true);
    }

    /**
     * Rollback the module to the backup (e.g. if a test failed)
     *
     * @param string $installation_folder The installation folder of the module, which shall be rolled back
     * @param bool   $restore             Whether to restore the module from a backup
     *
     * @return void
     */
    private function rollback(string $installation_folder, bool $restore = false): void
    {
        // Delete files of updated module
        $root_filesystem = Registry::filesystem()->root();
        $root_filesystem->deleteDirectory(Webtrees::MODULES_PATH . $installation_folder);

        // If requested, restore files from backup to modules_v4
        if ($restore) {
            $source_filesystem      = Registry::filesystem()->root(self::BACKUP_FOLDER . Webtrees::MODULES_PATH . $installation_folder);
            $destination_filesystem = Registry::filesystem()->root(Webtrees::MODULES_PATH . $installation_folder);
            $this->copyFiles($source_filesystem, $destination_filesystem);
        }

        return;
    }

    /**
     * Create a list of all the files in a webtrees .ZIP archive
     *
     * Code from: Fisharebest\Webtrees\Services\UpgradeService
     *
     * @param string $zip_file
     *
     * @return Collection<int,string>
     * @throws FilesystemException
     */
    public function customModuleZipContents(string $zip_file): Collection
    {
        $zip_provider   = new FilesystemZipArchiveProvider($zip_file, 0755);
        $zip_adapter    = new ZipArchiveAdapter($zip_provider);
        $zip_filesystem = new Filesystem($zip_adapter);

        $files = $zip_filesystem->listContents('', FilesystemReader::LIST_DEEP)
            ->filter(static fn (StorageAttributes $attributes): bool => $attributes->isFile())
            ->map(static fn (StorageAttributes $attributes): string => $attributes->path());

        return new Collection($files);
    }

    /**
     * Copy all files from one filesystem to another
     *
     * Code from: Fisharebest\Webtrees\Services\UpgradeService
     *
     * @param FilesystemOperator $source
     * @param FilesystemOperator $destination
     *
     * @return void
     * @throws FilesystemException
     */
    private function copyFiles(FilesystemOperator $source, FilesystemOperator $destination): void
    {
        foreach ($source->listContents('', FilesystemReader::LIST_DEEP) as $attributes) {
            if ($attributes->isFile()) {
                $destination->write($attributes->path(), $source->read($attributes->path()));

                if ($this->timeout_service->isTimeNearlyUp()) {
                    throw new HttpServerErrorException(MoreI18N::xlate('The server’s time limit has been reached.'));
                }
            }
        }
    }

    /**
     * Alert view as response
     *
     * @param string $alert       The alert text
     * @param string $alert_type  The alert type, e.g. danger, sucess
     * @param string $url         The URL to be called if button is pressed
     * @param bool   $abort       Whether the status of the update wizard shall be set to aborted
     *
     * @return ResponseInterface
     */
    private function viewAlert(string $alert, string $alert_type = self::ALERT_SUCCESS, string $url = '', bool $abort = false): ResponseInterface
    {
        if (!in_array($alert_type, [self::ALERT_DANGER, self::ALERT_SUCCESS])) {
            $alert_type = self::ALERT_SUCCESS;
        }

        if ($abort) {
            if (!Session::get($this->custom_module_manager->name() . CustomModuleManager::SESSION_WIZARD_ABORTED, false)) {

                //If first time to abort, add a button with an URL to continue
                $url = route(CustomModuleUpdatePage::class);
            }
            Session::put($this->custom_module_manager->name() . CustomModuleManager::SESSION_WIZARD_ABORTED, true);
        }

        //If URL is provided, include continue buttons
        if ($url !== '') {

            $button = '<a href="' . e($url) . '" class="btn btn-primary"';
            $button .= '>' . MoreI18N::xlate('continue') . '</a>';
            $alert .= ' ' . $button;
        }

        return response(view('components/' . $alert_type, [
            'alert' => $alert,
        ]));
    }

    /**
     * Get the installation folder from an unzipped module archive
     *
     * @param FilesystemOperator $file_system                   The filesystem of the unzipped module archive
     * @param string             $expected_installation_folder  The expected installation folder name
     *
     * @return string  The installation folder name, or empty string if no folder can be matched or a module.php file is found
     */
    public static function getInstallationFolderFromUnzippedFile(FilesystemOperator $file_system, string $expected_installation_folder): string
    {
        try {
            $listing = $file_system->listContents('');

            /** @var StorageAttributes $item */
            foreach ($listing as $item) {
                //If we find a directory that matches the expected installation folder, take it
                if ($item->isDir() && $item->path() === $expected_installation_folder) {
                    return $item->path();
                }
            }
            foreach ($listing as $item) {
                //If we find the module file, return with an empty folder name
                if ($item->isFile() && str_contains($item->path(), 'module.php')) {
                    return '';
                }
            }
            foreach ($listing as $item) {
                //If we find any directory
                if ($item->isDir()) {
                    $directory_name = $item->path();
                }
            }
        } catch (FilesystemException $exception) {
            // do nothing
        }

        return '';
    }
}
