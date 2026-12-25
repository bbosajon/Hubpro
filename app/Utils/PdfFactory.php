<?php

namespace App\Utils;

use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

class PdfFactory
{
    public const BENGALI_FONT = 'hindsiliguri';

    public static function make(): Mpdf
    {
        $fontDirectories = (new ConfigVariables)->getDefaults()['fontDir'];
        $fontData = (new FontVariables)->getDefaults()['fontdata'];

        $mpdf = new Mpdf([
            'default_font' => 'FreeSerif',
            'mode' => 'utf-8',
            'format' => [190, 250],
            'autoLangToFont' => true,
            'languageToFont' => new PdfLanguageToFont,
            'fontDir' => array_merge($fontDirectories, [resource_path('fonts/pdf')]),
            'fontdata' => $fontData + [
                self::BENGALI_FONT => [
                    'R' => 'HindSiliguri-Regular.ttf',
                    'B' => 'HindSiliguri-Bold.ttf',
                    'useOTL' => 0xFF,
                ],
            ],
        ]);
        $mpdf->autoScriptToLang = true;
        $mpdf->autoLangToFont = true;

        return $mpdf;
    }
}
