<?php

namespace App\Http\Controllers\RestAPI\v6\Customer;

use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Resources\V6\Customer\GuestIdentityResource;
use App\Services\New\GuestUserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\ApiPlayground\app\Attributes\ApiDoc;

class GuestController extends BaseApiController
{
    public function __construct(private readonly GuestUserService $guestUserService) {}

    #[ApiDoc(
        summary: 'Issue a guest id and guest token for an anonymous shopper',
        description: 'The guest_token is shown once. Send it as the X-Guest-Token header, with guest_id, on every guest call.',
        tag: 'Guest',
    )]
    public function create(Request $request): JsonResponse
    {
        $issued = $this->guestUserService->issue(ipAddress: $request->ip());

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: new GuestIdentityResource(resource: $issued),
        );
    }
}
