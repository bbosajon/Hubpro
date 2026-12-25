<?php

namespace Modules\AI\app\Traits;

use Illuminate\Support\Facades\Log;
use Modules\AI\app\Exceptions\ApiException;
use Throwable;

trait ReportsGenerationFailure
{
    protected function getPublicFailureMessage(Throwable $exception): string
    {
        if ($exception instanceof ApiException) {
            return $exception->getMessage();
        }

        Log::error('AI generation failed', ['exception' => $exception]);

        return translate('Something went wrong. Please try again');
    }
}
