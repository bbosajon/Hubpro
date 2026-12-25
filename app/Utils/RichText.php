<?php

namespace App\Utils;

use HTMLPurifier;
use HTMLPurifier_Config;
use Illuminate\Support\Facades\File;

final class RichText
{
    private const ALLOWED_ELEMENTS = 'p,br,b,strong,i,em,u,s,strike,h1,h2,h3,h4,h5,h6,ul,ol[start],li[data-list],blockquote,span,div[data-language],hr,pre,code,sub,sup,'
        .'a[href|title|target|rel],img[src|alt|width|height],'
        .'table,thead,tbody,tr[data-row],th[colspan|rowspan|data-row],td[colspan|rowspan|data-row],'
        .'iframe[src|width|height|frameborder|allowfullscreen|title|referrerpolicy],*[style|class]';

    private const ALLOWED_CLASSES = [
        'ql-align-center', 'ql-align-right', 'ql-align-justify',
        'ql-indent-1', 'ql-indent-2', 'ql-indent-3', 'ql-indent-4', 'ql-indent-5', 'ql-indent-6', 'ql-indent-7', 'ql-indent-8',
        'ql-size-small', 'ql-size-large', 'ql-size-huge',
        'ql-font-serif', 'ql-font-monospace',
        'ql-direction-rtl',
        'ql-video', 'ql-syntax', 'ql-code-block-container', 'ql-code-block', 'ql-ui',
    ];

    private const SAFE_IFRAME_PATTERN = '%^https://(www\.youtube(-nocookie)?\.com/embed/|player\.vimeo\.com/video/)%';

    private const DEFINITION_ID = 'rich_text';

    private const DEFINITION_REVISION = 2;

    private const ALLOWED_STYLES = 'text-align,color,background-color,font-weight,font-style,font-size,line-height,text-decoration';

    private const ALLOWED_SCHEMES = ['http' => true, 'https' => true, 'mailto' => true];

    private const CACHE_DIRECTORY = 'framework/cache/htmlpurifier';

    private static ?HTMLPurifier $purifier = null;

    public static function clean(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        return self::purifier()->purify($html);
    }

    public static function plain(?string $html): string
    {
        return trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode((string) $html))));
    }

    private static function purifier(): HTMLPurifier
    {
        if (self::$purifier === null) {
            self::$purifier = new HTMLPurifier(self::buildConfig());
        }

        return self::$purifier;
    }

    private static function buildConfig(): HTMLPurifier_Config
    {
        $cacheDirectory = storage_path(self::CACHE_DIRECTORY);

        File::ensureDirectoryExists($cacheDirectory);

        $config = HTMLPurifier_Config::createDefault();
        $config->set('Cache.SerializerPath', $cacheDirectory);
        $config->set('Core.Encoding', 'UTF-8');
        $config->set('HTML.Doctype', 'HTML 4.01 Transitional');
        $config->set('HTML.Allowed', self::ALLOWED_ELEMENTS);
        $config->set('CSS.AllowedProperties', explode(',', self::ALLOWED_STYLES));
        $config->set('URI.AllowedSchemes', self::ALLOWED_SCHEMES);
        $config->set('Attr.AllowedFrameTargets', ['_blank']);
        $config->set('Attr.AllowedRel', ['noopener', 'noreferrer', 'nofollow']);
        $config->set('HTML.TargetNoopener', true);
        $config->set('HTML.TargetNoreferrer', true);
        $config->set('AutoFormat.RemoveEmpty', false);
        $config->set('Attr.AllowedClasses', self::ALLOWED_CLASSES);
        $config->set('HTML.SafeIframe', true);
        $config->set('URI.SafeIframeRegexp', self::SAFE_IFRAME_PATTERN);
        $config->set('HTML.DefinitionID', self::DEFINITION_ID);
        $config->set('HTML.DefinitionRev', self::DEFINITION_REVISION);

        $definition = $config->maybeGetRawHTMLDefinition();

        if ($definition !== null) {
            $definition->addAttribute('li', 'data-list', 'Enum#bullet,ordered,checked,unchecked');
            $definition->addAttribute('tr', 'data-row', 'Text');
            $definition->addAttribute('th', 'data-row', 'Text');
            $definition->addAttribute('td', 'data-row', 'Text');
            $definition->addAttribute('div', 'data-language', 'Text');
            $definition->addAttribute('iframe', 'allowfullscreen', 'Bool#allowfullscreen');
            $definition->addAttribute('iframe', 'title', 'Text');
            $definition->addAttribute('iframe', 'referrerpolicy', 'Enum#strict-origin-when-cross-origin,no-referrer,origin,origin-when-cross-origin,same-origin');
        }

        return $config;
    }
}
