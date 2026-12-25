<?php

namespace Modules\AI\app\Exceptions;

class AIProviderException extends ApiException
{
    public const FAILED_RESPONSE_STATUS = 502;

    public static function failedResponse(): self
    {
        return new self('The AI provider could not complete the request.', self::FAILED_RESPONSE_STATUS);
    }

    public function isFailedResponse(): bool
    {
        return $this->getStatusCode() === self::FAILED_RESPONSE_STATUS;
    }
}
