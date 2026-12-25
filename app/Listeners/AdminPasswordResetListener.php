<?php

namespace App\Listeners;

use App\Events\AdminPasswordResetEvent;
use App\Exceptions\OtpDeliveryFailedException;
use App\Mail\AdminPasswordResetMail;
use Illuminate\Support\Facades\Mail;
use Throwable;

class AdminPasswordResetListener
{
    public function handle(AdminPasswordResetEvent $event): void
    {
        try {
            useContentLanguage(getSystemDefaultLanguage(), function () use ($event): void {
                Mail::to($event->email)->send(new AdminPasswordResetMail(url: $event->resetUrl));
            });
        } catch (Throwable $exception) {
            throw new OtpDeliveryFailedException(message: 'Admin password reset mail could not be sent', previous: $exception);
        }
    }
}
