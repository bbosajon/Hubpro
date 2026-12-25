<?php

namespace Modules\Blog\app\Services\Frontend;

use DOMDocument;
use Illuminate\Support\Facades\App;

class FrontendBlogService
{
    public function getCheckLocale(object|array $request): void
    {
        if ($request->has('locale') && ! empty($request['locale'])) {
            $languageCode = normalizeLanguageCode((string) $request['locale']);

            if (in_array($languageCode, getActiveLanguageCodes(), true)) {
                session()->put('local', $languageCode);
                session()->put('direction', getLanguageDirection($languageCode));
                App::setLocale($languageCode);
            }
        }
    }

    public function getModifiedDescription(?string $description): bool|string
    {
        if ($description) {
            $domDocument = new DOMDocument('1.0', 'UTF-8');
            libxml_use_internal_errors(true);
            $domDocument->loadHTML(mb_convert_encoding($description, 'HTML-ENTITIES', 'UTF-8'));
            libxml_clear_errors();

            foreach ($domDocument->getElementsByTagName('h2') as $index => $blogTag) {
                $blogTag->setAttribute('id', 'article-section-'.$index);
            }

            return $domDocument->saveHTML();
        }

        return $description;
    }

    public function getModifiedDescriptionLinks($description): array
    {
        $blogLinks = [];
        if ($description) {
            $domDocument = new DOMDocument('1.0', 'UTF-8');
            libxml_use_internal_errors(true);
            $domDocument->loadHTML(mb_convert_encoding($description, 'HTML-ENTITIES', 'UTF-8'));
            libxml_clear_errors();

            foreach ($domDocument->getElementsByTagName('h2') as $index => $blogTag) {
                $blogLinks[] = [
                    'id' => 'article-section-'.$index,
                    'text' => $blogTag->textContent,
                ];
            }
        }

        return $blogLinks;
    }
}
