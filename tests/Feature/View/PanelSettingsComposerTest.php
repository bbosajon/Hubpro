<?php

namespace Tests\Feature\View;

use App\View\Composers\PanelSettingsComposer;
use App\View\Composers\WebConfigComposer;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

class PanelSettingsComposerTest extends TestCase
{
    private const PANEL_KEYS = ['primary_color', 'secondary_color', 'panel_sidebar_color', 'fav_icon', 'firebase_otp_verification'];

    private function composeInto(PanelSettingsComposer $composer): array
    {
        $view = $this->app->make('view')->make('errors.503');
        $composer->compose($view);

        return $view->getData()['web_config'] ?? [];
    }

    public function test_shares_only_the_panel_keys(): void
    {
        $shared = $this->composeInto($this->app->make(PanelSettingsComposer::class));

        $this->assertSame(self::PANEL_KEYS, array_keys($shared));
    }

    public function test_panel_values_match_the_storefront_build(): void
    {
        $shared = $this->composeInto($this->app->make(PanelSettingsComposer::class));

        $storefront = $this->app->make(WebConfigComposer::class);
        $build = new ReflectionMethod($storefront, 'build');
        $full = $build->invoke($storefront);

        $this->assertSame(json_encode(array_intersect_key($full, array_flip(self::PANEL_KEYS))), json_encode($shared));
    }

    public function test_compose_adds_no_queries_on_a_warm_cache(): void
    {
        $this->composeInto($this->app->make(PanelSettingsComposer::class));

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->composeInto(new PanelSettingsComposer);

        $this->assertCount(0, $queries, json_encode($queries));
    }
}
