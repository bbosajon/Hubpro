<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\LedgerEvent;
use App\Http\Controllers\Admin\Analytics\TransactionOverviewController;
use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClassConstant;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class FailRowsReview16NovTransactionCategoryColourTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    #[Test]
    public function every_category_has_its_own_colour_for_the_split_the_legend_and_the_value_bars(): void
    {
        $tones = (new ReflectionClassConstant(TransactionOverviewController::class, 'CATEGORY_TONES'))->getValue();
        $stylesheet = file_get_contents(public_path('assets/back-end/css/admin/analytics.css'));
        $colours = [];

        $this->assertEqualsCanonicalizing(array_keys(LedgerEvent::categoryLabels()), array_keys($tones));
        $this->assertCount(count($tones), array_unique($tones));

        foreach ($tones as $tone) {
            $pattern = '/\.bo-finance \.bo-split__part--'.preg_quote($tone, '/').', \.bo-finance \.bo-dot--'.preg_quote($tone, '/').', \.bo-finance \.bo-bar__fill--'.preg_quote($tone, '/').' \{ background: (#[0-9a-f]{6}); \}/';
            $this->assertSame(1, preg_match($pattern, $stylesheet, $matches), $tone);
            $colours[] = $matches[1];
        }

        $this->assertCount(count($tones), array_unique($colours));
    }

    #[Test]
    public function the_transactions_page_paints_categories_with_their_own_classes(): void
    {
        $this->skipWhenApiDatabaseUnavailable();
        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');

        $page = $this->withSession(['local' => 'en'])->get(route('admin.analytics.transaction-overview', ['period' => AnalyticsPeriod::CUSTOM, 'from' => '2001-05-01', 'to' => '2001-05-31']))->assertOk();

        foreach ($page->viewData('statuses') as $row) {
            $this->assertStringStartsWith('txn-', $row['key']);
            $page->assertSee('bo-dot--'.$row['key'], false);
        }
    }
}
