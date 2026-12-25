<?php

namespace Tests\Feature\Cache;

use App\Models\Scopes\RememberScope;
use App\Models\Translation;
use App\Observers\BusinessSettingsObserver;
use App\Observers\Cache\CacheGroupObserver;
use App\Observers\CurrencyObserver;
use App\Observers\TranslationObserver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class DeadCacheObserversRemovedTest extends TestCase
{
    use DatabaseTransactions;

    public function test_dead_cache_observer_and_scope_classes_no_longer_exist(): void
    {
        $this->assertFalse(class_exists(CurrencyObserver::class));
        $this->assertFalse(class_exists(TranslationObserver::class));
        $this->assertFalse(class_exists(BusinessSettingsObserver::class));
        $this->assertFalse(class_exists(RememberScope::class));
    }

    public function test_per_group_cache_observers_are_replaced_by_the_single_group_observer(): void
    {
        foreach (['Catalog', 'Content', 'Locale', 'Settings', 'Shipping'] as $legacyGroup) {
            $this->assertFalse(class_exists('App\\Observers\\Cache\\'.$legacyGroup.'CacheObserver'), "{$legacyGroup}CacheObserver must be deleted.");
        }

        $this->assertTrue(class_exists(CacheGroupObserver::class));
    }

    public function test_no_provider_registers_a_deleted_cache_observer(): void
    {
        $providerFiles = [app_path('Providers/ObserverServiceProvider.php'), ...glob(base_path('Modules/*/app/Providers/*.php'))];

        foreach ($providerFiles as $providerFile) {
            $this->assertDoesNotMatchRegularExpression('/(Catalog|Content|Locale|Settings|Shipping)CacheObserver/', (string) file_get_contents($providerFile), basename($providerFile).' still references a deleted cache observer.');
        }
    }

    public function test_translation_model_has_no_global_scopes(): void
    {
        $this->assertEmpty((new Translation)->getGlobalScopes());
    }

    public function test_translation_model_persists_and_reads_without_a_remember_scope(): void
    {
        $translation = Translation::create([
            'translationable_type' => Translation::class,
            'translationable_id' => 1,
            'locale' => 'en',
            'key' => 'dead_cache_observers_removed_test',
            'value' => 'Dead cache observers removed test',
        ]);

        $this->assertDatabaseHas('translations', [
            'id' => $translation->id,
            'key' => 'dead_cache_observers_removed_test',
        ]);

        $this->assertSame(
            'Dead cache observers removed test',
            Translation::query()->findOrFail($translation->id)->value,
        );
    }
}
