<?php

namespace App\Traits;

trait ReportPageRedirectTrait
{
    private const EXPORT_PATH_PATTERN = '#/(export|pdf)(?=[?\#]|$)#';

    protected function getRedirectUrl(): string
    {
        return preg_replace(self::EXPORT_PATH_PATTERN, '', parent::getRedirectUrl(), 1);
    }
}
