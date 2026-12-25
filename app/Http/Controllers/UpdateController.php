<?php

namespace App\Http\Controllers;

use App\Http\Requests\Shared\System\PurchaseCodeUpdateRequest;
use App\Services\New\AddonService;
use App\Services\New\SoftwareUpdateService;
use App\Traits\ActivationClass;
use App\Traits\AddonListResponseTrait;
use App\Traits\UpdateClass;
use App\Utils\Helpers;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\URL;

class UpdateController extends Controller
{
    use ActivationClass;
    use AddonListResponseTrait;
    use UpdateClass;

    private const ADMIN_SOFTWARE_UPDATE_PATH = 'admin/settings/system-setup/software-update';

    private const DEFAULT_SESSION_LIFETIME = '60';

    private const SYNCHRONOUS_QUEUE_CONNECTIONS = ['sync', ''];

    public function __construct(
        private readonly SoftwareUpdateService $softwareUpdateService,
        private readonly AddonService $addonService,
    ) {}

    public function index(): View
    {
        return view('update.update-software', [
            'isUpdateUnfinished' => $this->softwareUpdateService->isUpdateUnfinished(installedVersion: envFileValue('SOFTWARE_VERSION')),
            'installedFilesVersion' => SOFTWARE_VERSION,
        ]);
    }

    public function updateSoftware(PurchaseCodeUpdateRequest $request): Redirector|RedirectResponse
    {
        $adminEmail = base64_encode(preg_replace('/\s+/', '', $request['email']));
        $username = preg_replace('/\s+/', '', $request['username']);
        $purchaseKey = preg_replace('/\s+/', '', $request['purchase_key']);

        Helpers::setEnvironmentValue('ADMIN_NAME', $request['name']);
        Helpers::setEnvironmentValue('ADMIN_IDENTIFIER', $adminEmail);
        Helpers::setEnvironmentValue('SOFTWARE_ID', 'MzE0NDg1OTc=');
        Helpers::setEnvironmentValue('BUYER_USERNAME', $username);
        Helpers::setEnvironmentValue('PURCHASE_CODE', $purchaseKey);
        Helpers::setEnvironmentValue('APP_MODE', 'live');
        Helpers::setEnvironmentValueWhenMissing(envKey: 'APP_NAME', envValue: '6valley'.time());
        Helpers::setEnvironmentValueWhenMissing(envKey: 'SESSION_LIFETIME', envValue: self::DEFAULT_SESSION_LIFETIME);

        $appUrl = URL::to('/');
        $hostDomain = parse_url($appUrl, PHP_URL_HOST) ?: '';
        $publicIp = $request->server('SERVER_ADDR') ?: (filter_var($hostDomain, FILTER_VALIDATE_IP) ? $hostDomain : '');

        Helpers::setEnvironmentValue('APP_HOST_DOMAIN', $hostDomain);
        Helpers::setEnvironmentValue('APP_HOST_BASE_DOMAIN', Helpers::getHostBaseDomain($hostDomain));
        Helpers::setEnvironmentValue('APP_PUBLIC_IP', $publicIp);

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
            $this->finishUpdate();

            return redirect(url('/'));
        }

        if (! empty($response['errors'])) {
            foreach ($response['errors'] as $error) {
                $message = is_array($error) ? ($error[0] ?? 'Unknown error') : $error;
                ToastMagic::error($message);
            }
        } else {
            ToastMagic::error(translate('Verification failed try again'));
        }

        return back();
    }

    public function completeUploadedUpdate(string $token): Redirector|RedirectResponse
    {
        if (! $this->softwareUpdateService->consumeCompletionToken(token: $token)) {
            return redirect(url('/'));
        }

        $this->finishUpdate();

        return redirect(url(self::ADMIN_SOFTWARE_UPDATE_PATH));
    }

    private function finishUpdate(): void
    {
        $release = $this->addonService->applyShippedReleaseInfo();
        $enabledModulePaths = $this->addonService->enableMissingAlwaysOnModules();

        if (! $release['status']) {
            ToastMagic::error($this->failureMessage(result: $release));
        }

        $this->softwareUpdateService->completeUpdate(
            moduleMigrationPaths: $this->addonService->getEnabledMigrationPaths(paths: [...$release['appliedPaths'], ...$enabledModulePaths]),
        );
        $this->moveQueueOffSynchronousDriver();
        $this->getProcessAllVersionsUpdates();
        $this->syncLedgerCurrencyEnvironment();
        Helpers::setEnvironmentValue('SOFTWARE_VERSION', SOFTWARE_VERSION);
        Helpers::setEnvironmentValueWhenMissing(envKey: 'APP_INSTALL', envValue: 'true');
        $this->normalizeLegacyEnvironmentKeys();
        $this->cleanupEnvFileContext();
        $this->softwareUpdateService->refreshApplicationCaches();
    }

    private function moveQueueOffSynchronousDriver(): void
    {
        if (in_array((string) envFileValue('QUEUE_CONNECTION', ''), self::SYNCHRONOUS_QUEUE_CONNECTIONS, true)) {
            Helpers::setEnvironmentValue('QUEUE_CONNECTION', 'database');
        }
    }
}
