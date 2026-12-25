<?php

namespace Modules\Courier\app\Http\Controllers\Admin;

use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller;
use Modules\Courier\app\Http\Requests\SaveCourierProviderRequest;
use Modules\Courier\app\Http\Requests\TestCourierConnectionRequest;
use Modules\Courier\app\Services\New\CourierConfigService;
use Modules\Courier\app\Services\New\ProviderRegistry;
use Modules\Courier\app\Traits\ConnectionTestResponseTrait;

class CourierConfigController extends Controller
{
    use ConnectionTestResponseTrait;

    public function __construct(
        private readonly CourierConfigService $courierConfigService,
    ) {}

    public function index(): View
    {
        $businessModules = $this->courierConfigService->getBusinessModules();

        return view('courier::admin.config.index', [
            'providers' => $this->courierConfigService->getProviderCatalog(isRevealingSecrets: config('app.mode') !== 'demo'),
            'businessModules' => $businessModules,
            'activeBusinessModule' => $this->courierConfigService->getOwner()->businessModule,
            'showBusinessModuleTabs' => count($businessModules) > 1,
        ]);
    }

    public function testConnection(TestCourierConnectionRequest $request, ProviderRegistry $registry): JsonResponse
    {
        if (config('app.mode') === 'demo') {
            return $this->connectionTestDemoResponse();
        }

        return $this->connectionTestResponse(result: $registry->forOwner($request->testingOwner(registry: $registry))->testConnection(
            provider: (string) $request->input('provider'),
            credentials: (array) $request->input('credentials', []),
            environment: $request->input('environment'),
            country: $request->input('country'),
        ));
    }

    public function update(SaveCourierProviderRequest $request): RedirectResponse
    {
        if (config('app.mode') === 'demo') {
            ToastMagic::info(translate('Update option is disabled for demo'));

            return redirect()->route('admin.settings.courier.config.index');
        }

        $this->courierConfigService->save(
            data: $request->validated(),
            owner: $this->courierConfigService->getOwner(),
        );
        ToastMagic::success(translate(':item updated successfully', ['item' => translate('Delivery partner settings')]));

        return back();
    }
}
