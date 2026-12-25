<?php

namespace App\Http\Controllers\Admin\ThirdParty;

use App\Http\Controllers\BaseController;
use App\Http\Requests\Admin\Setting\ThirdParty\MapApi\ConnectionTestRequest;
use App\Http\Requests\Admin\Setting\ThirdParty\MapApiUpdateRequest;
use App\Services\New\BusinessSettingService;
use App\Services\New\MapApiService;
use App\Traits\ConnectionTestResponseTrait;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class GoogleMapAPIController extends BaseController
{
    use ConnectionTestResponseTrait;

    private const MAP_API_KEY = 'map_api_key';

    private const MAP_API_KEY_SERVER = 'map_api_key_server';

    private const MAP_API_STATUS = 'map_api_status';

    public function __construct(
        private readonly BusinessSettingService $businessSettingService,
        private readonly MapApiService $mapApiService,
    ) {}

    public function index(?Request $request, ?string $type = null): View
    {
        $settings = $this->settingValues(settingKeys: [self::MAP_API_KEY, self::MAP_API_KEY_SERVER, self::MAP_API_STATUS]);

        return view('admin-views.third-party.map-api.index', [
            'mapAPIKey' => $settings[self::MAP_API_KEY] ?? null,
            'mapAPIKeyServer' => $settings[self::MAP_API_KEY_SERVER] ?? null,
            'mapAPIStatus' => ($settings[self::MAP_API_STATUS] ?? 0) == 1,
        ]);
    }

    public function update(MapApiUpdateRequest $request): RedirectResponse
    {
        if (config('app.mode') === 'demo') {
            ToastMagic::info(translate('Update option is disabled for demo'));

            return redirect()->route('admin.settings.third-party.map-api');
        }

        $this->businessSettingService->updateOrInsert(
            params: ['type' => self::MAP_API_KEY],
            data: ['value' => $request['map_api_key'] ?? ''],
        );
        $this->businessSettingService->updateOrInsert(
            params: ['type' => self::MAP_API_KEY_SERVER],
            data: ['value' => $request['map_api_key_server'] ?? ''],
        );
        $this->businessSettingService->updateOrInsert(
            params: ['type' => self::MAP_API_STATUS],
            data: ['value' => $request->get('status', 0)],
        );

        updateSetupGuideCacheKey(key: 'google_map_apis', panel: 'admin');
        ToastMagic::success(translate('Config data updated'));

        return redirect()->route('admin.settings.third-party.map-api');
    }

    public function testConnection(ConnectionTestRequest $request): JsonResponse
    {
        if (config('app.mode') === 'demo') {
            return $this->connectionTestDemoResponse();
        }

        return $this->connectionTestResponse(
            result: $this->mapApiService->testServerKey(apiKey: (string) $request['map_api_key_server']),
            checkLabels: [
                MapApiService::CHECK_GEOCODING => translate('Address lookup (Geocoding API)'),
                MapApiService::CHECK_PLACES => translate('Address search (Places API)'),
                MapApiService::CHECK_ROUTES => translate('Delivery distance (Routes API)'),
            ],
            successMessage: translate('The server key works for address lookup, address search and delivery distance. Use Test map view to check the client key.'),
        );
    }

    /**
     * @param  array<int, string>  $settingKeys
     * @return array<string, mixed>
     */
    private function settingValues(array $settingKeys): array
    {
        return $this->businessSettingService
            ->getList(dataLimit: 'all', filters: ['type' => $settingKeys])
            ->pluck('value', 'type')
            ->toArray();
    }
}
