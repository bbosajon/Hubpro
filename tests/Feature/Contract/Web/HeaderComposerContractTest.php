<?php

namespace Tests\Feature\Contract\Web;

use App\View\Composers\WebConfigComposer;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\ContractTestCase;

class HeaderComposerContractTest extends ContractTestCase
{
    private const HEADER_KEYS = ['headerCategories', 'headerBrands', 'headerFeaturedDealCount', 'headerInHouseShop'];

    #[Test]
    public function header_composer_shares_the_header_menu_data(): void
    {
        $data = $this->composedHeaderData();

        foreach (self::HEADER_KEYS as $key) {
            $this->assertArrayHasKey($key, $data, "composer did not share {$key}");
        }

        $this->assertIsInt($data['headerFeaturedDealCount']);
    }

    #[Test]
    public function the_header_reads_active_currencies_from_the_shared_web_config(): void
    {
        $view = app('view')->make('layouts.front-end.partials._header');
        app(WebConfigComposer::class)->compose($view);
        $data = $view->getData();

        $this->assertArrayHasKey('web_config', $data, 'the web config composer did not share web_config');
        $this->assertArrayHasKey('currencies', $data['web_config']);
        $this->assertInstanceOf(Collection::class, $data['web_config']['currencies']);
        $this->assertGreaterThan(0, $data['web_config']['currencies']->count());
    }

    private function composedHeaderData(): array
    {
        $factory = app('view');
        $view = $factory->make('layouts.front-end.partials._header');
        $factory->callComposer($view);

        return $view->getData();
    }
}
