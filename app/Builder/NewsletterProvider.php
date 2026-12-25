<?php

namespace App\Builder;

use App\Services\New\SubscriptionService;
use Modules\Builder\app\Contracts\NewsletterProvider as NewsletterProviderContract;

class NewsletterProvider implements NewsletterProviderContract
{
    public function __construct(private readonly SubscriptionService $subscriptionService) {}

    public function subscribe(string $email): array
    {
        $email = strtolower(trim($email));

        if ($this->subscriptionService->exists(params: ['email' => $email])) {
            return ['success' => false, 'errors' => [[
                'code' => 'exists',
                'message' => translate('You are already subscribed') ?: 'You are already subscribed.',
            ]]];
        }

        try {
            $this->subscriptionService->create(data: ['email' => $email]);
        } catch (\Throwable) {
            return ['success' => false, 'errors' => [[
                'code' => 'persist',
                'message' => translate('Could not subscribe right now') ?: 'Could not subscribe right now.',
            ]]];
        }

        return ['success' => true];
    }
}
