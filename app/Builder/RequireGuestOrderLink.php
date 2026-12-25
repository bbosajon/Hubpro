<?php

namespace App\Builder;

use App\Services\New\OrderDetailService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RequireGuestOrderLink
{
    public const PARAMETER_ORDER_DETAIL = 'order-detail';

    public function __construct(
        private readonly GuestOrderLinkSigner $signer,
        private readonly OrderDetailService $orderDetailService,
    ) {}

    public function handle(Request $request, Closure $next, string $subject = 'order'): Response
    {
        if (Auth::guard('customer')->check()) {
            return $next($request);
        }

        $orderId = $this->resolveOrderId(subjectId: (int) $request->route('id'), subject: $subject);

        $phone = $request->input('phone');
        $token = $request->input(GuestOrderLinkSigner::PARAMETER);

        $isValid = $orderId !== null && $this->signer->verify(orderId: $orderId, phone: is_string($phone) ? $phone : null, token: is_string($token) ? $token : null);

        if ($isValid) {
            return $next($request);
        }

        if ($request->header('X-Inertia')) {
            return back()->withErrors(['order_action' => translate('This order link is invalid or has expired')]);
        }

        abort(403);
    }

    private function resolveOrderId(int $subjectId, string $subject): ?int
    {
        if ($subject !== self::PARAMETER_ORDER_DETAIL) {
            return $subjectId;
        }

        $detail = $this->orderDetailService->find(id: $subjectId);

        return $detail === null ? null : (int) $detail->order_id;
    }
}
