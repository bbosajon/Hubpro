<?php

namespace App\Http\Controllers;

use App\Http\Requests\Shared\System\PurchaseCodeUpdateRequest;
use App\Services\New\SoftwareUpdateService;
use App\Traits\ActivationClass;
use App\Traits\EmailTemplateTrait;
use App\Traits\InstallationTrail;
use App\Traits\SettingsTrait;
use App\Traits\UpdateClass;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Exception;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

class InstallController extends Controller
{
    use ActivationClass, EmailTemplateTrait, InstallationTrail, SettingsTrait, UpdateClass;

    private const CONNECTION_LIMIT_ERROR = 'Operation not permitted';

    private const CONNECTION_RETRY_WAIT_SECONDS = [0, 1, 2];

    public const INSTALLATION_DUMP = 'installation/backup/database.sql';

    private const DEFINER_CLAUSE = '/\sDEFINER\s*=\s*(`[^`]*`|\'[^\']*\'|[^\s@]+)@(`[^`]*`|\'[^\']*\'|[^\s]+)/i';

    private const REMEMBERED_DATABASE_FIELDS = ['DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'];

    public function __construct(
        private readonly SoftwareUpdateService $softwareUpdateService,
    ) {}

    public function step0(): View
    {
        return view('installation.step0');
    }

    public function step1(): View
    {
        $permission['curl_enabled'] = function_exists('curl_version');
        $permission['db_file_write_perm'] = is_writable(base_path('.env'));
        $permission['routes_file_write_perm'] = is_writable(base_path('app/Providers/RouteServiceProvider.php'));

        return view('installation.step1', compact('permission'));
    }

    public function step2(): View
    {
        return view('installation.step2');
    }

    public function step3(): View
    {
        return view('installation.step3');
    }

    public function step4(): View
    {
        return view('installation.step4');
    }

    public function step5(): View
    {
        if (DOMAIN_POINTED_DIRECTORY == 'public') {
            if (! file_exists(public_path('themes'))) {
                @symlink('../resources/themes', public_path('themes'));
            }

            Artisan::call('storage:link');
        }

        try {
            $this->setEnvironmentValue(envKey: 'APP_URL', envValue: url('/'));
        } catch (Exception $exception) {
            report($exception);
        }

        $this->updateRobotTexFile();
        Artisan::call('file:permission');
        Artisan::call('config:clear');

        return view('installation.step5');
    }

    public function updatePurchaseCode(PurchaseCodeUpdateRequest $request): RedirectResponse
    {
        $this->setEnvironmentValue(envKey: 'SOFTWARE_ID', envValue: 'MzE0NDg1OTc=');

        $adminEmail = base64_encode(preg_replace('/\s+/', '', $request['email']));
        $username = preg_replace('/\s+/', '', $request['username']);
        $purchaseKey = preg_replace('/\s+/', '', $request['purchase_key']);

        $this->setEnvironmentValue(envKey: 'BUYER_USERNAME', envValue: $username);
        $this->setEnvironmentValue(envKey: 'PURCHASE_CODE', envValue: $purchaseKey);

        session()->put('admin_name', $request['name']);
        session()->put('admin_email', $adminEmail);
        session()->put('username', $username);
        session()->put('purchase_key', $purchaseKey);

        $response = $this->getRequestConfig(
            username: $username,
            purchaseKey: $purchaseKey,
            softwareId: SOFTWARE_ID,
            softwareType: base64_decode('cHJvZHVjdA=='),
            name: $request['name'],
            identifier: $request['email'],
        );
        $this->updateActivationConfig(app: 'admin_panel', response: $response);
        $status = $response['active'] ?? 0;

        if ((int) $status) {
            return redirect(base64_decode('c3RlcDM=').'?token='.bcrypt('step_3'));
        }

        if (! empty($response['errors'])) {
            foreach ($response['errors'] as $error) {
                $message = is_array($error) ? ($error[0] ?? 'Unknown error') : $error;
                ToastMagic::error($message);
            }
        } else {
            ToastMagic::error('Verification Failed Try Again');
        }

        return back();
    }

    public function updateSystemSettings(Request $request): View
    {
        $this->addSystemPrimaryData(request: $request);
        $this->syncLedgerCurrencyEnvironment();

        try {
            if (! Schema::hasTable('addon_settings')) {
                DB::unprepared(File::get(base_path('database/migrations/addon_settings.sql')));
            }

            if (! Schema::hasTable('payment_requests')) {
                DB::unprepared(File::get(base_path('database/migrations/payment_requests.sql')));
            }
        } catch (Exception $exception) {
            report($exception);
        }

        Artisan::call('cache:clear');

        $this->setEnvironmentValue(envKey: 'APP_INSTALL', envValue: 'true');

        $previousRouteServiceProvider = base_path('app/Providers/RouteServiceProvider.php');
        $newRouteServiceProvider = base_path('app/Providers/RouteServiceProvider.txt');
        copy($newRouteServiceProvider, $previousRouteServiceProvider);

        Artisan::call('route:clear');
        SoftwareUpdateService::discardCompiledPhpCache();

        return view('installation.step6');
    }

    public function checkDatabaseConnection($db_host = '', $db_name = '', $db_user = '', $db_pass = ''): bool
    {
        try {
            return (bool) (@mysqli_connect($db_host, $db_user, $db_pass, $db_name));
        } catch (Exception $exception) {
            return false;
        }
    }

    public function checkPersistentDatabaseConnection($db_host = '', $db_name = '', $db_user = '', $db_pass = ''): bool
    {
        foreach (self::CONNECTION_RETRY_WAIT_SECONDS as $waitSeconds) {
            sleep($waitSeconds);

            try {
                return (bool) (@mysqli_connect('p:'.$db_host, $db_user, $db_pass, $db_name));
            } catch (Exception $exception) {
                if (! str_contains($exception->getMessage(), self::CONNECTION_LIMIT_ERROR)) {
                    return false;
                }
            }
        }

        return false;
    }

    public function databaseInstallation(Request $request): RedirectResponse
    {
        if (self::checkDatabaseConnection($request['DB_HOST'], $request['DB_DATABASE'], $request['DB_USERNAME'], $request['DB_PASSWORD'])) {
            $this->updateEnvironmentFile(request: $request);
            $this->cleanupEnvFileContext();

            if (file_exists(base_path('.env'))) {
                return redirect('step4');
            }
        }

        session()->flash('error', 'Database error!');

        return redirect('step3')->withInput($request->only(self::REMEMBERED_DATABASE_FIELDS));
    }

    public function importSQL(): RedirectResponse
    {
        try {
            $this->importInstallationDump();
        } catch (Exception $exception) {
            report($exception);
            session()->flash('error', 'Your database is not clean, do you want to clean database then import?');

            return back();
        }

        return $this->migrateImportedDatabase();
    }

    public function forceImportSQL(): RedirectResponse
    {
        try {
            Artisan::call('db:wipe', ['--drop-views' => true, '--force' => true]);
            $this->importInstallationDump();
        } catch (Exception $exception) {
            report($exception);
            session()->flash('error', 'Check your database permission!');

            return back();
        }

        return $this->migrateImportedDatabase();
    }

    public static function installationDumpSql(): string
    {
        return preg_replace(self::DEFINER_CLAUSE, '', file_get_contents(base_path(self::INSTALLATION_DUMP)));
    }

    private function importInstallationDump(): void
    {
        DB::unprepared(self::installationDumpSql());
    }

    private function migrateImportedDatabase(): RedirectResponse
    {
        try {
            DB::reconnect();
            $exitCode = Artisan::call('migrate', ['--force' => true]);
        } catch (Exception $exception) {
            report($exception);
            $exitCode = 1;
        }

        if ($exitCode !== 0) {
            session()->flash('error', 'The database was imported but its migrations failed, check the log and import again.');

            return back();
        }

        rescue(callback: fn (): int => Artisan::call('advanced-search:rebuild'), rescue: 1);

        if (! rescue(callback: fn (): bool => $this->softwareUpdateService->regeneratePassportKeys(), rescue: false)) {
            session()->flash('error', 'The database was imported but the API keys could not be created, make the storage folder writable and import again.');

            return back();
        }

        return redirect('step5');
    }
}
