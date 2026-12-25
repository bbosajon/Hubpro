<?php

namespace App\Http\Controllers\Admin\Settings;

use App\Enums\LanguageList;
use App\Http\Controllers\BaseController;
use App\Http\Requests\Admin\Setting\System\LanguageAddRequest;
use App\Http\Requests\Admin\Setting\System\LanguageConvertRequest;
use App\Http\Requests\Admin\Setting\System\LanguageUpdateRequest;
use App\Jobs\SyncLanguagesWithMasterJob;
use App\Jobs\TranslateLanguageJob;
use App\Services\Cache\AppCache;
use App\Services\New\BusinessSettingService;
use App\Services\New\Language\LanguageChangeNotifyService;
use App\Services\New\Language\LanguageCodeConversionService;
use App\Services\New\Language\LanguageDefaultRebaseService;
use App\Services\New\Language\LanguageService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LanguageController extends BaseController
{
    private const LANGUAGE_SETTING = 'language';

    private const SUPPORTED_CODES_SETTING = 'pnc_language';

    private const SETUP_GUIDE_KEY = 'language_setup';

    public function __construct(
        private readonly BusinessSettingService $businessSettingService,
        private readonly LanguageService $languageService,
        private readonly LanguageDefaultRebaseService $languageDefaultRebaseService,
        private readonly LanguageCodeConversionService $languageCodeConversionService,
        private readonly LanguageChangeNotifyService $languageChangeNotifyService,
    ) {}

    public function index(?Request $request, ?string $type = null): View
    {
        $languageList = $this->languageService->getList(searchValue: $request['search']);
        $languages = $languageList->all();
        $conversionReport = $this->languageCodeConversionService->getConversionReport();

        return view('admin-views.system-setup.language.index', [
            'languageList' => $languageList,
            'languageLocaleList' => $this->languageService->getLocaleOptions(),
            'storedLanguageOptions' => $this->languageService->getStoredLocaleOptions(),
            'languageStats' => $this->getLanguageStats(languages: $languages),
            'overview' => $this->getLanguageOverview(languages: $languages),
            'languageCodesNeedingReview' => $this->getCodesNeedingReview(report: $conversionReport),
            'pendingLanguageCodeConversions' => array_values(array_filter(
                $this->languageCodeConversionService->buildLegacyCodeMap(),
                fn (array $entry): bool => $entry['to'] !== null,
            )),
            'standardLanguageOptions' => LanguageList::all(),
        ]);
    }

    public function convertCode(LanguageConvertRequest $request): RedirectResponse
    {
        $reason = $this->languageCodeConversionService->convertCode(from: $request['from'], to: $request['to']);

        if ($reason === null) {
            ToastMagic::success(translate('Language code converted successfully'));
        } else {
            ToastMagic::error($this->conversionFailedMessage(reason: $reason));
        }

        return back();
    }

    public function convertAll(): RedirectResponse
    {
        $result = $this->languageCodeConversionService->convertAll();

        if ($result['needs_review'] === []) {
            ToastMagic::success(translate('Converted :count language codes', ['count' => count($result['converted'])]));
        } else {
            ToastMagic::warning(translate('Converted :converted language codes, :review need your review', [
                'converted' => count($result['converted']),
                'review' => count($result['needs_review']),
            ]));
        }

        return back();
    }

    public function add(LanguageAddRequest $request): RedirectResponse
    {
        $added = $this->languageService->create(data: $request->all(), languages: $this->getStoredLanguages());

        $this->storeLanguages(languages: $added['languages']);
        $this->storeSupportedCodes(codes: $this->languageService->orderSupportedCodes(codes: $added['codes'], languages: $added['languages']));
        updateSetupGuideCacheKey(key: self::SETUP_GUIDE_KEY, panel: 'admin');
        ToastMagic::success(translate('Language Added'));

        return back();
    }

    public function updateStatus(Request $request): JsonResponse
    {
        $storedLanguages = $this->getStoredLanguages();
        $languages = $this->languageService->updateStatus(
            id: $request['code'],
            status: (bool) $request['status'],
            languages: $storedLanguages,
        );
        $this->storeLanguages(languages: $languages);
        updateSetupGuideCacheKey(key: self::SETUP_GUIDE_KEY, panel: 'admin');
        $this->notifyLanguageChanged(previousLanguages: $storedLanguages, currentLanguages: $languages);

        return response()->json([
            'status' => 1,
            'message' => translate('Language Status Updated'),
        ]);
    }

    public function updateDefaultStatus(Request $request): RedirectResponse
    {
        $storedLanguages = $this->getStoredLanguages();
        $currentDefault = collect($storedLanguages)->first(fn (array $language): bool => ! empty($language['default']))['code'] ?? LanguageService::SOURCE_LANGUAGE_CODE;

        $languages = $storedLanguages;
        $summary = DB::transaction(function () use ($request, $storedLanguages, $currentDefault, &$languages): array {
            $summary = collect($storedLanguages)->contains('code', $request['code'])
                ? $this->languageDefaultRebaseService->rebase(from: $currentDefault, to: (string) $request['code'])
                : [];
            $languages = $this->languageService->markAsDefault(
                id: $request['code'],
                languages: $storedLanguages,
            );
            $this->storeLanguages(languages: $languages);
            $this->storeSupportedCodes(codes: $this->languageService->orderSupportedCodes(
                codes: $this->getStoredSetting(type: self::SUPPORTED_CODES_SETTING),
                languages: $languages,
            ));

            return $summary;
        });

        AppCache::forgetAll();
        $this->notifyLanguageChanged(previousLanguages: $storedLanguages, currentLanguages: $languages);
        ToastMagic::success(translate('Default Language Changed'));

        if ($summary !== []) {
            ToastMagic::info(translate('Main values updated: :updated. Language rows added: :added.', [
                'updated' => array_sum(array_column($summary, 'updated')),
                'added' => array_sum(array_column($summary, 'kept')) + array_sum(array_column($summary, 'copied')),
            ]));
        }

        $renamed = array_sum(array_column($summary, 'renamed'));

        if ($renamed > 0) {
            ToastMagic::warning(translate('Renamed :count duplicate names by adding the language code', ['count' => $renamed]));
        }

        return back();
    }

    public function update(LanguageUpdateRequest $request): RedirectResponse
    {
        $this->storeLanguages(languages: $this->languageService->update(
            id: $request['code'],
            data: $request->all(),
            languages: $this->getStoredLanguages(),
        ));
        updateSetupGuideCacheKey(key: self::SETUP_GUIDE_KEY, panel: 'admin');
        ToastMagic::success(translate('Language updated'));

        return back();
    }

    public function getTranslateView(Request $request, string $lang): View|RedirectResponse
    {
        $language = $this->languageService->find(id: $lang);

        if ($language === null) {
            ToastMagic::error(translate('Not found'));

            return redirect()->route('admin.settings.system-setup.language.index');
        }

        return view('admin-views.system-setup.language.translate', [
            'lang' => $lang,
            'languageName' => $language['name'] ?? '',
            'totalMessages' => $this->languageService->getPendingMessageCount(language: $lang),
            'messageGroup' => LanguageService::TRANSLATE_BATCH_SIZE,
            'stats' => $this->languageService->getTranslationStats(language: $lang),
            'translations' => $this->languageService->getTranslatePaginatedList(
                language: $lang,
                searchValue: $request['searchValue'],
                status: $request['status'],
                dataLimit: (int) ($this->businessSettingService->findBy(params: ['type' => 'pagination_limit'])?->value ?: DEFAULT_DATA_LIMIT),
                page: (int) $request->input('page', 1),
            ),
        ]);
    }

    public function getUnusedKeys(Request $request, string $lang): JsonResponse
    {
        return response()->json($this->languageService->getUnusedTranslationKeys(language: $lang, rescan: $request->boolean('rescan')));
    }

    public function removeUnusedKeys(Request $request, string $lang): JsonResponse|RedirectResponse
    {
        if (config('app.mode') == 'demo') {
            ToastMagic::info(translate('This option is disabled for demo'));

            return back();
        }

        $request->validate(['keys' => 'required|array|min:1', 'keys.*' => 'required|string']);
        $removed = $this->languageService->removeUnusedTranslationKeysAcrossLocales(keys: $request['keys']);

        return response()->json([
            'removed' => $removed,
            'message' => $removed > 0
                ? $removed.' '.translate(':item removed successfully', ['item' => translate('Unused keys')])
                : translate('No unused keys found'),
            'stats' => $this->languageService->getTranslationStats(language: $lang),
        ]);
    }

    public function syncSystemKeys(): JsonResponse|RedirectResponse
    {
        if (config('app.mode') == 'demo') {
            ToastMagic::info(translate('This option is disabled for demo'));

            return back();
        }

        $started = $this->languageService->startBulkTask(
            task: LanguageService::TASK_SYNC,
            scope: LanguageService::TASK_SCOPE_ALL,
            total: count($this->languageService->getSyncableLanguageCodes()),
        );

        if ($started) {
            SyncLanguagesWithMasterJob::dispatch();
        }

        return response()->json($this->bulkProgressResponse(task: LanguageService::TASK_SYNC, scope: LanguageService::TASK_SCOPE_ALL) + ['started' => $started]);
    }

    public function getBulkProgress(string $task, string $lang): JsonResponse
    {
        abort_unless(in_array($task, [LanguageService::TASK_TRANSLATE, LanguageService::TASK_SYNC], true), 404);

        return response()->json($this->bulkProgressResponse(task: $task, scope: $lang));
    }

    public function deleteTranslateKey(Request $request, string $lang): void
    {
        $this->languageService->deleteTranslationKey(language: $lang, key: $request['key']);
    }

    public function updateTranslate(Request $request, string $lang): JsonResponse
    {
        $saved = $this->languageService->saveTranslation(
            language: $lang,
            key: $this->decodedKey($request),
            value: (string) $request['value'],
        );

        if ($saved['reason'] === LanguageService::REASON_PLACEHOLDERS_CHANGED) {
            return response()->json(['message' => $this->placeholdersChangedMessage(missing: $saved['missing'])], 422);
        }

        return response()->json([
            'message' => translate('Message Updated'),
            'promoted' => $saved['promoted'],
            'stats' => $this->languageService->getTranslationStats(language: $lang),
        ]);
    }

    public function getAutoTranslate(Request $request, string $lang): JsonResponse
    {
        $translation = $this->languageService->translateKey(language: $lang, key: $this->decodedKey($request));

        if ($translation['reason'] === LanguageService::REASON_PROVIDER_UNAVAILABLE) {
            return response()->json([
                'message' => translate('Translation service is unavailable. Please try again in a few minutes.'),
            ], 503);
        }

        if ($translation['reason'] === LanguageService::REASON_PLACEHOLDERS_CHANGED) {
            return response()->json(['message' => translate('The translation service changed a placeholder in this text. Please translate it by hand.')], 422);
        }

        if ($translation['reason'] !== null) {
            return response()->json(['message' => 'empty_data']);
        }

        return response()->json([
            'translated_data' => $translation['value'],
            'promoted' => $translation['promoted'],
            'stats' => $this->languageService->getTranslationStats(language: $lang),
        ]);
    }

    public function getAutoTranslateAllMessages(string $lang): JsonResponse|RedirectResponse
    {
        if (config('app.mode') == 'demo') {
            ToastMagic::info(translate('This option is disabled for demo'));

            return back();
        }

        $pending = $this->languageService->getPendingMessageCount(language: $lang);
        $started = $pending > 0 && $this->languageService->startBulkTask(task: LanguageService::TASK_TRANSLATE, scope: $lang, total: $pending);

        if ($started) {
            TranslateLanguageJob::dispatch(locale: $lang);
        }

        return response()->json($this->bulkProgressResponse(task: LanguageService::TASK_TRANSLATE, scope: $lang) + [
            'started' => $started,
            'pending' => $pending,
        ]);
    }

    public function delete(string $lang): RedirectResponse
    {
        $storedLanguages = $this->getStoredLanguages();
        $blockReason = $this->languageService->getDeleteBlockReason(code: $lang, languages: $storedLanguages);

        if ($blockReason !== null) {
            ToastMagic::error(translate('The default language cannot be deleted').' ! '.translate('To delete it you must first change the default language.'));

            return back();
        }

        $languages = $this->languageService->delete(id: $lang, languages: $storedLanguages);
        $this->storeLanguages(languages: $languages);
        $this->storeSupportedCodes(codes: $this->languageService->orderSupportedCodes(
            codes: $this->getStoredSetting(type: self::SUPPORTED_CODES_SETTING),
            languages: $languages,
            excludedCode: $lang,
        ));
        $this->notifyLanguageChanged(previousLanguages: $storedLanguages, currentLanguages: $languages);

        ToastMagic::success(translate('Removed successfully'));

        return back();
    }

    /** @return array<string, array<string, int>> */
    private function getLanguageStats(array $languages): array
    {
        $stats = [];

        foreach ($languages as $language) {
            $code = $language['code'] ?? '';

            if ($code === '') {
                continue;
            }

            $stat = $this->languageService->getTranslationStats(language: $code);
            $stats[$code] = $stat + [
                'completion' => $stat['total'] > 0 ? (int) round(($stat['translated'] / $stat['total']) * 100) : 0,
            ];
        }

        return $stats;
    }

    /** @return array<string, mixed> */
    private function getLanguageOverview(array $languages): array
    {
        $active = 0;
        $default = '';

        foreach ($languages as $language) {
            $code = $language['code'] ?? '';

            if ($code === '') {
                continue;
            }

            if (($language['status'] ?? 0) == 1) {
                $active++;
            }

            if ($language['default'] ?? $code === LanguageService::SOURCE_LANGUAGE_CODE) {
                $default = $language['name'] ?? $code;
            }
        }

        $total = count($languages);

        return [
            'total' => $total,
            'active' => $active,
            'inactive' => $total - $active,
            'default' => $default,
        ];
    }

    /** @return array<string, mixed> */
    private function bulkProgressResponse(string $task, string $scope): array
    {
        $progress = $this->languageService->getBulkProgress(task: $task, scope: $scope);

        return $progress + ['message' => $this->bulkProgressMessage(task: $task, progress: $progress)];
    }

    private function bulkProgressMessage(string $task, array $progress): ?string
    {
        if ($progress['status'] === LanguageService::PROGRESS_FAILED) {
            return match ($progress['reason']) {
                LanguageService::REASON_PROVIDER_UNAVAILABLE => translate('Translation service stopped responding. Some messages are untranslated; try again shortly.'),
                LanguageService::REASON_KEYS_UNTRANSLATABLE => translate('Some messages could not be translated and were left as they are.'),
                default => translate('Something went wrong. Please try again.'),
            };
        }

        if ($progress['status'] !== LanguageService::PROGRESS_DONE) {
            return null;
        }

        return $task === LanguageService::TASK_SYNC
            ? translate('Base language: :base keys added. Languages: :languages keys added.', ['base' => $progress['added_to_base'], 'languages' => $progress['added']])
            : translate('Translate successful');
    }

    private function placeholdersChangedMessage(array $missing): string
    {
        return translate('Keep these placeholders exactly as they are in the translation: :placeholders', [
            'placeholders' => implode(', ', array_map(fn (string $placeholder): string => ':'.$placeholder, $missing)),
        ]);
    }

    private function decodedKey(Request $request): string
    {
        return empty($request['key']) ? '' : base64_decode($request['key']);
    }

    private function notifyLanguageChanged(array $previousLanguages, array $currentLanguages): void
    {
        if (! $this->languageChangeNotifyService->hasChanged(previousLanguages: $previousLanguages, currentLanguages: $currentLanguages)) {
            return;
        }

        app()->terminating(fn () => $this->languageChangeNotifyService->notifyChanged(languages: $currentLanguages));
    }

    /** @return array<int, array<string, mixed>> */
    private function getStoredLanguages(): array
    {
        return $this->getStoredSetting(type: self::LANGUAGE_SETTING);
    }

    private function storeLanguages(array $languages): void
    {
        $this->businessSettingService->updateOrInsert(params: ['type' => self::LANGUAGE_SETTING], data: ['value' => json_encode($languages)]);
    }

    /** @return array<int, mixed> */
    private function getStoredSetting(string $type): array
    {
        return json_decode($this->businessSettingService->findBy(params: ['type' => $type])?->value ?? '[]', true) ?? [];
    }

    private function storeSupportedCodes(array $codes): void
    {
        $this->businessSettingService->updateOrInsert(params: ['type' => self::SUPPORTED_CODES_SETTING], data: ['value' => json_encode($codes)]);
    }

    /** @return array<int, array<string, mixed>> */
    private function getCodesNeedingReview(array $report): array
    {
        $storedCodes = $this->languageService->getList()->pluck('code')->all();

        return array_values(array_filter(
            $report['needs_review'] ?? [],
            fn (array $entry): bool => in_array($entry['from'] ?? null, $storedCodes, true),
        ));
    }

    private function conversionFailedMessage(string $reason): string
    {
        return match ($reason) {
            LanguageCodeConversionService::REASON_TAKEN => translate('The chosen language has already been added'),
            LanguageCodeConversionService::REASON_FILES_NOT_WRITABLE => translate('Language files are not writable. Check folder permissions and try again.'),
            default => translate('This language cannot be converted to the chosen language'),
        };
    }
}
