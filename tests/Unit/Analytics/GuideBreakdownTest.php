<?php

namespace Tests\Unit\Analytics;

use App\Traits\AnalyticsPresentationTrait;
use Tests\TestCase;

class GuideBreakdownTest extends TestCase
{
    public function test_lines_carry_their_operator_and_the_breakdown_adds_them_up(): void
    {
        $guide = $this->presenter();
        $breakdown = $guide->guideBreakdown(
            title: 'Orders',
            isMoney: false,
            lines: [
                $guide->guideLine(label: 'Placed', value: 10, operator: '', isMoney: false),
                $guide->guideLine(label: 'Canceled', value: 3, operator: $guide::GUIDE_MINUS, isMoney: false),
                $guide->guideLine(label: 'Auction', value: 2, isMoney: false),
            ],
            totalLabel: 'Total',
            total: 9,
        );

        $this->assertSame(['10', '− 3', '+ 2'], array_column($breakdown['lines'], 'amount'));
        $this->assertSame(9.0, $breakdown['check']['sum']);
        $this->assertSame('9', $breakdown['total']);
    }

    public function test_an_optional_zero_line_and_a_zero_remainder_are_hidden(): void
    {
        $guide = $this->presenter();

        $this->assertNull($guide->guideLine(label: 'Refunds', value: 0.001, operator: $guide::GUIDE_MINUS, isOptional: true));
        $this->assertNull($guide->guideRemainder(label: 'Other', total: 50, sumOfParts: 50, isMoney: false));
    }

    public function test_a_negative_remainder_flips_to_a_minus_line(): void
    {
        $guide = $this->presenter();
        $line = $guide->guideRemainder(label: 'Counted twice', total: 40, sumOfParts: 45, isMoney: false);

        $this->assertSame($guide::GUIDE_MINUS, $line['operator']);
        $this->assertSame(5.0, $line['value']);
        $this->assertSame('− 5', $line['amount']);
    }

    public function test_the_first_line_never_opens_with_a_plus(): void
    {
        $guide = $this->presenter();
        $breakdown = $guide->guideBreakdown(
            title: 'Payouts',
            isMoney: false,
            lines: [
                $guide->guideLine(label: 'Disbursed', value: 4, isMoney: false),
                $guide->guideLine(label: 'Pending', value: 1, isMoney: false),
            ],
            totalLabel: 'Total',
            total: 5,
        );

        $this->assertSame(['4', '+ 1'], array_column($breakdown['lines'], 'amount'));
        $this->assertSame(5.0, $breakdown['check']['sum']);
    }

    public function test_a_ratio_total_keeps_two_decimals(): void
    {
        $guide = $this->presenter();
        $breakdown = $guide->guideBreakdown(
            title: 'Per day',
            isMoney: false,
            isFormula: true,
            lines: [
                $guide->guideLine(label: 'Delivered', value: 19, operator: '', isMoney: false),
                $guide->guideLine(label: 'Days', value: 2119, operator: $guide::GUIDE_DIVIDE, isMoney: false),
            ],
            totalLabel: 'Average',
            total: 0.0,
        );

        $this->assertSame('0.00', $breakdown['total']);
    }

    public function test_subtotal_lines_are_not_counted_twice(): void
    {
        $guide = $this->presenter();
        $breakdown = $guide->guideBreakdown(
            title: 'Earnings',
            isMoney: false,
            lines: [
                $guide->guideLine(label: 'Goods', value: 100, operator: '', isMoney: false),
                $guide->guideLine(label: 'Commission', value: 10, operator: $guide::GUIDE_MINUS, isMoney: false),
                $guide->guideLine(label: 'Before tax', value: 90, operator: '', isMoney: false, isSubtotal: true),
                $guide->guideLine(label: 'Tax', value: 5, isMoney: false),
            ],
            totalLabel: 'Total',
            total: 95,
        );

        $this->assertSame(95.0, $breakdown['check']['sum']);
    }

    private function presenter(): object
    {
        return new class
        {
            use AnalyticsPresentationTrait;
        };
    }
}
