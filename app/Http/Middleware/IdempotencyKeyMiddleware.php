<?php

namespace App\Http\Middleware;

use App\Traits\ApiResponseTrait;
use Closure;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class IdempotencyKeyMiddleware
{
    use ApiResponseTrait;

    public const HEADER = 'Idempotency-Key';

    public const FORM_FIELD = 'idempotency_key';

    public const REPLAY_HEADER = 'Idempotent-Replayed';

    private const KEY_PATTERN = '/^[A-Za-z0-9_\-:.]{8,128}$/';

    private const CACHE_PREFIX = '6v:idempotency:';

    private const RESPONSE_TTL_SECONDS = 86400;

    private const DEFAULT_LOCK_SECONDS = 30;

    private const DEFAULT_WAIT_SECONDS = 10;

    private const REPLAYED_HEADERS = ['Content-Type', 'Location'];

    private const RESPONSE_KEY_INVALID = 'idempotency_key_invalid';

    private const RESPONSE_KEY_REUSED = 'idempotency_key_reused';

    private const RESPONSE_KEY_IN_PROGRESS = 'idempotency_request_in_progress';

    public function handle(Request $request, Closure $next): Response
    {
        $identity = $this->getIdentity(request: $request);
        $idempotencyKey = $request->header(self::HEADER) ?: $request->input(self::FORM_FIELD);

        if ($identity === null || ($idempotencyKey === null && $request->hasSession())) {
            return $next($request);
        }

        if ($idempotencyKey !== null && (! is_string($idempotencyKey) || preg_match(self::KEY_PATTERN, $idempotencyKey) !== 1)) {
            return $this->refuse(request: $request, responseKey: self::RESPONSE_KEY_INVALID);
        }

        $scopedKey = hash('sha256', $identity.'|'.$request->route()->getName().'|'.$request->route()->uri().'|'.$idempotencyKey);

        try {
            return Cache::store(config('cache.lock_store'))
                ->lock(name: self::CACHE_PREFIX.'lock:'.$scopedKey, seconds: (int) ($request->route()->locksFor() ?? self::DEFAULT_LOCK_SECONDS))
                ->block(
                    seconds: (int) ($request->route()->waitsFor() ?? self::DEFAULT_WAIT_SECONDS),
                    callback: fn (): Response => $idempotencyKey === null
                        ? $next($request)
                        : $this->replayOrRun(request: $request, next: $next, scopedKey: $scopedKey),
                );
        } catch (LockTimeoutException) {
            return $this->refuse(request: $request, responseKey: self::RESPONSE_KEY_IN_PROGRESS);
        }
    }

    private function getIdentity(Request $request): ?string
    {
        $apiAccount = $request->attributes->get('seller') ?? $request->attributes->get('delivery_man');

        if ($apiAccount !== null) {
            return $apiAccount::class.':'.$apiAccount->id;
        }

        $guard = match (true) {
            $request->is('api/*') => 'api',
            $request->is('admin/*') => 'admin',
            default => 'seller',
        };
        $userId = auth($guard)->id();

        return $userId === null ? null : $guard.':'.$userId;
    }

    private function replayOrRun(Request $request, Closure $next, string $scopedKey): Response
    {
        $payloadHash = hash('sha256', (string) json_encode([$request->route()->parameters(), Arr::except($request->input(), ['_token', self::FORM_FIELD])]));
        $storedResponse = Cache::get(self::CACHE_PREFIX.'response:'.$scopedKey);

        if (is_array($storedResponse)) {
            if ($storedResponse['payload_hash'] !== $payloadHash) {
                return $this->refuse(request: $request, responseKey: self::RESPONSE_KEY_REUSED);
            }

            $replayedResponse = new Response(content: $storedResponse['content'], status: $storedResponse['status'], headers: $storedResponse['headers']);
            $replayedResponse->headers->set(self::REPLAY_HEADER, 'true');

            return $replayedResponse;
        }

        $response = $next($request);

        if ($this->isSuccessfulResponse(request: $request, response: $response)) {
            Cache::put(self::CACHE_PREFIX.'response:'.$scopedKey, [
                'payload_hash' => $payloadHash,
                'status' => $response->getStatusCode(),
                'headers' => Arr::only($response->headers->all(), array_map('strtolower', self::REPLAYED_HEADERS)),
                'content' => $response->getContent(),
            ], self::RESPONSE_TTL_SECONDS);
        }

        return $response;
    }

    private function isSuccessfulResponse(Request $request, Response $response): bool
    {
        return $response->getStatusCode() >= 200
            && $response->getStatusCode() < 400
            && is_string($response->getContent())
            && ! ($response instanceof JsonResponse && ! empty($response->getData(true)['errors'] ?? null))
            && ! ($request->hasSession() && $request->session()->has('errors'));
    }

    private function refuse(Request $request, string $responseKey): Response
    {
        if ($request->is('api/*')) {
            return $this->authError(config: config('response.'.$responseKey), errorCode: self::FORM_FIELD);
        }

        $message = match ($responseKey) {
            self::RESPONSE_KEY_INVALID => translate('The idempotency key is not valid'),
            self::RESPONSE_KEY_REUSED => translate('This idempotency key was already used for a different request'),
            default => translate('A request with this idempotency key is still being processed'),
        };

        if ($request->expectsJson()) {
            return response()->json(['errors' => [['error_code' => self::FORM_FIELD, 'message' => $message]]], config('response.'.$responseKey.'.http_response_code'));
        }

        ToastMagic::error($message);

        return redirect()->back();
    }
}
