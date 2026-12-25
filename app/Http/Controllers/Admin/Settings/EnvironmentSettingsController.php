<?php

namespace App\Http\Controllers\Admin\Settings;

use App\Http\Controllers\BaseController;
use App\Http\Requests\Admin\Setting\System\EnvironmentUpdateRequest;
use App\Services\Cache\AppCache;
use App\Traits\SettingsTrait;
use App\Traits\UpdateClass;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Exception;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

class EnvironmentSettingsController extends BaseController
{
    use SettingsTrait, UpdateClass;

    private const MINIMUM_ACCELERATED_FILES = 20000;

    private const BYTES_PER_MEGABYTE = 1048576;

    public function index(?Request $request, ?string $type = null): View
    {
        return view('admin-views.system-setup.environment-index', ['opcache' => $this->getOpcacheReport()]);
    }

    protected function getOpcacheStatus(): array|false
    {
        return function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
    }

    protected function getMaxAcceleratedFiles(): int
    {
        return (int) ini_get('opcache.max_accelerated_files');
    }

    protected function isOpcacheConfigured(): bool
    {
        return extension_loaded('Zend OPcache') && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN);
    }

    private function getOpcacheReport(): array
    {
        $status = $this->getOpcacheStatus();
        $isStatusAvailable = is_array($status);
        $isEnabled = $isStatusAvailable && ($status['opcache_enabled'] ?? false);
        $isDisabled = $isStatusAvailable ? ! $isEnabled : ! $this->isOpcacheConfigured();
        $maxAcceleratedFiles = $this->getMaxAcceleratedFiles();
        $isFileLimitLow = ! $isDisabled && $maxAcceleratedFiles < self::MINIMUM_ACCELERATED_FILES;

        return [
            'is_enabled' => $isEnabled,
            'is_disabled' => $isDisabled,
            'max_accelerated_files' => $maxAcceleratedFiles,
            'used_memory_mb' => $isEnabled ? round(($status['memory_usage']['used_memory'] ?? 0) / self::BYTES_PER_MEGABYTE, 1) : null,
            'free_memory_mb' => $isEnabled ? round(($status['memory_usage']['free_memory'] ?? 0) / self::BYTES_PER_MEGABYTE, 1) : null,
            'validate_timestamps' => filter_var(ini_get('opcache.validate_timestamps'), FILTER_VALIDATE_BOOLEAN),
            'is_file_limit_low' => $isFileLimitLow,
            'has_warning' => $isDisabled || $isFileLimitLow,
        ];
    }

    public function update(EnvironmentUpdateRequest $request): RedirectResponse
    {
        if (config('app.mode') == 'demo') {
            ToastMagic::info(translate('You cannot update this on demo mode'));

            return back();
        }

        try {
            $this->setEnvironmentValue(envKey: 'APP_DEBUG', envValue: $request['app_debug'] ?? envFileValue('APP_DEBUG'));
            $this->setEnvironmentValue(envKey: 'APP_MODE', envValue: $request['app_mode'] ?? config('app.mode'));
            ToastMagic::success(translate('Environment variables updated successfully'));
        } catch (Exception $exception) {
            ToastMagic::error(translate('Environment variables update failed'));
        }

        return back();
    }

    public function updateForceHttps(Request $request): RedirectResponse
    {
        if (config('app.mode') == 'demo') {
            ToastMagic::info(translate('You cannot update this on demo mode'));

            return back();
        }

        try {
            $this->setEnvironmentValue(envKey: 'FORCE_HTTPS', envValue: $request['force_https'] ?? envFileValue('FORCE_HTTPS', false));
            ToastMagic::success(translate('Environment variables updated successfully'));
        } catch (Exception $exception) {
            ToastMagic::error(translate('Environment variables update failed'));
        }

        return back();
    }

    public function optimizeSystem(Request $request): RedirectResponse
    {
        if (config('app.mode') == 'demo') {
            ToastMagic::info(translate('You cannot update this on demo mode'));

            return back();
        }

        if ($request['optimize_type'] == 'cache') {
            Artisan::call('optimize:clear', ['--except' => 'cache']);
            AppCache::forgetAll();
            ToastMagic::success(translate('Cache cleared successfully'));
        } elseif ($request['optimize_type'] == 'migrate') {
            Artisan::call('migrate', ['--force' => true]);
            ToastMagic::success(translate('Database migrated successfully'));
        } elseif ($request['optimize_type'] == 'update') {
            $this->getProcessAllVersionsUpdates();
            ToastMagic::success(translate('Database updated successfully'));
        }

        return back();
    }

    public function installPassport(Request $request): RedirectResponse
    {
        if (config('app.mode') == 'demo') {
            ToastMagic::info(translate('You cannot update this on demo mode'));

            return back();
        }

        shell_exec('php ../artisan passport:install');
        ToastMagic::success(translate('Passport installed successfully'));

        return back();
    }
}
