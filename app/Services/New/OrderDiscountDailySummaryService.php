<?php

namespace App\Services\New;

use App\Models\OrderDiscountDailySummary;
use App\Services\BaseService;
use App\Traits\DailySummaryTrait;
use Illuminate\Support\Facades\DB;

class OrderDiscountDailySummaryService extends BaseService
{
    use DailySummaryTrait;

    public const DISCOUNT_KIND_PERCENT = 'percent';

    public const DISCOUNT_KIND_FLAT = 'flat';

    public const DISCOUNT_KIND_EXPRESSION = "CASE WHEN COALESCE(order_details.promotion_discount_type, JSON_UNQUOTE(JSON_EXTRACT(order_details.product_details, '$.discount_type'))) = '".self::DISCOUNT_KIND_PERCENT."' THEN '".self::DISCOUNT_KIND_PERCENT."' ELSE '".self::DISCOUNT_KIND_FLAT."' END";

    public const LINE_AMOUNT_EXPRESSION = 'order_details.price * order_details.qty - order_details.discount';

    public const ORDER_PROMOTION_AMOUNTS_INDEX = 'idx_order_details_order_promotion_amounts';

    public function __construct(OrderDiscountDailySummary $orderDiscountDailySummary)
    {
        parent::__construct($orderDiscountDailySummary);
    }

    public function getFirstSourceDay(): ?string
    {
        $firstCreatedAt = DB::table('orders')->where('created_at', '>=', self::EARLIEST_SUMMARY_DAY)->min('created_at');

        return $firstCreatedAt === null ? null : substr((string) $firstCreatedAt, 0, 10);
    }

    protected function getSourceRowsBetween(string $fromDay, string $untilDay): array
    {
        return array_map(fn (object $row): array => (array) $row, DB::select(
            "SELECT DATE(orders.created_at) AS summary_date, orders.business_module, COALESCE(orders.seller_is, '') AS seller_is, orders.order_status,
                ".self::DISCOUNT_KIND_EXPRESSION.' AS discount_kind,
                COUNT(DISTINCT order_details.order_id) AS order_count,
                SUM(order_details.discount) AS discount,
                SUM('.self::LINE_AMOUNT_EXPRESSION.') AS sales
             FROM orders
             JOIN order_details FORCE INDEX (`'.self::ORDER_PROMOTION_AMOUNTS_INDEX.'`) ON order_details.order_id = orders.id
             WHERE orders.created_at >= ? AND orders.created_at < ? AND order_details.discount > 0 AND '.OrderProductDailySummaryService::keptLineCondition().'
             GROUP BY DATE(orders.created_at), orders.business_module, COALESCE(orders.seller_is, \'\'), orders.order_status, discount_kind',
            [$fromDay, $untilDay],
        ));
    }

    protected function dayMarkerRow(): array
    {
        return ['order_status' => '', 'discount_kind' => '', 'order_count' => 0, 'discount' => 0, 'sales' => 0];
    }
}
