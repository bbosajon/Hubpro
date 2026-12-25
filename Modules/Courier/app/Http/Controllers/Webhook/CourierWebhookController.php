<?php

namespace Modules\Courier\app\Http\Controllers\Webhook;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Modules\Courier\app\Services\New\CourierService;
use Modules\Courier\app\Services\New\ProviderRegistry;
use Modules\Courier\app\ValueObjects\CourierOwner;
use Modules\Courier\CourierProviders\CourierProvider;

class CourierWebhookController extends Controller
{
    public function __construct(
        private readonly CourierService $courier,
        private readonly ProviderRegistry $providers,
    ) {}

    public function handle(Request $request, string $provider, ?string $owner = null): Response
    {
        $providerId = $this->providers->resolveByRouteKey($provider);

        if ($providerId === null) {
            return response('Unknown provider', 404);
        }

        $handshakeDriver = $this->providers->driver($providerId);

        if ($handshakeDriver->isWebhookHandshake($request)) {
            return $this->acknowledge(driver: $handshakeDriver);
        }

        $courierOwner = CourierOwner::fromRouteKey($owner);

        if (! $this->providers->forOwner($courierOwner)->isProviderReady($providerId)) {
            return response('Provider not available', 403);
        }

        $event = $this->courier->handleWebhook($providerId, $request, $courierOwner);

        if ($event === null) {
            return response('Invalid signature', 401);
        }

        return $this->acknowledge(driver: $this->providers->forOwner($courierOwner)->driver($providerId));
    }

    private function acknowledge(CourierProvider $driver): Response
    {
        $ack = $driver->webhookAcknowledgement();

        return response($ack['body'] ?? '', $ack['status'] ?? 200, $ack['headers'] ?? []);
    }
}
