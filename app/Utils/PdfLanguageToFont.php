<?php

namespace App\Utils;

use Mpdf\Language\LanguageToFont;

class PdfLanguageToFont extends LanguageToFont
{
    public function getLanguageOptions($llcc, $adobeCJK)
    {
        if (in_array(strtolower(substr((string) $llcc, 0, 3)), ['bn', 'ben'], true) || strtolower(substr((string) $llcc, 0, 2)) === 'bn') {
            return [false, PdfFactory::BENGALI_FONT];
        }

        return parent::getLanguageOptions($llcc, $adobeCJK);
    }
}
