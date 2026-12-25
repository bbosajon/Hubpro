<?php

namespace App\Services\New;

use App\Models\OrderProductDailySummary;
use App\Services\BaseService;
use App\Traits\DailySummaryTrait;
use Illuminate\Support\Facades\DB;

class OrderProductDailySummaryService extends BaseService
{
    use DailySummaryTrait;

    public const LINE_AMOUNT_EXPRESSION = 'order_details.price * order_details.qty - order_details.discount';

    public const SNAPSHOT_NAME_EXPRESSION = "JSON_UNQUOTE(JSON_EXTRACT(order_details.product_details, '$.name'))";

    public const LINE_COST_EXPRESSION = "COALESCE(JSON_EXTRACT(order_details.product_details, '$.purchase_price'), 0) * order_details.qty";

    public function __construct(OrderProductDailySummary $orderProductDailySummary)
    {
        parent::__construct($orderProductDailySummary);
    }

    public static function lineRevenueExpression(string $orderGoodsColumn): string
    {
        return "CASE WHEN orders.seller_is = '".OrderService::SELLER_IS_ADMIN."' THEN ".self::LINE_AMOUNT_EXPRESSION.' ELSE ('.self::LINE_AMOUNT_EXPRESSION.") / NULLIF({$orderGoodsColumn}, 0) * orders.admin_commission END";
    }

    public static function keptLineCondition(): string
    {
        return 'order_details.refund_request NOT IN ('.implode(', ', OrderDetailService::REFUND_REQUESTS_ACCEPTED).')';
    }

    public function getFirstSourceDay(): ?string
    {
        $firstCreatedAt = DB::table('orders')->where('created_at', '>=', self::EARLIEST_SUMMARY_DAY)->min('created_at');

        return $firstCreatedAt === null ? null : substr((string) $firstCreatedAt, 0, 10);
    }

    protected function getSourceRowsBetween(string $fromDay, string $untilDay): array
    {
        $lineAmount = self::LINE_AMOUNT_EXPRESSION;

        return array_map(fn (object $row): array => (array) $row, DB::select(
            "SELECT DATE(orders.created_at) AS summary_date, orders.business_module, COALESCE(orders.seller_is, '') AS seller_is, COALESCE(orders.seller_id, 0) AS seller_id,
                orders.order_status, COALESCE(order_details.product_id, 0) AS product_id,
                MAX(".self::SNAPSHOT_NAME_EXPRESSION.') AS product_name,
                MAX(order_details.seller_id) AS line_seller_id,
                COUNT(DISTINCT order_details.order_id) AS order_count,
                SUM(order_details.qty) AS quantity,
                SUM('.$lineAmount.') AS sales,
                COALESCE(SUM('.self::lineRevenueExpression(orderGoodsColumn: 'order_goods.goods').'), 0) AS revenue,
                COALESCE(SUM('.self::LINE_COST_EXPRESSION.'), 0) AS cost
             FROM order_details
             JOIN orders ON orders.id = order_details.order_id
             JOIN (
                SELECT order_details.order_id, SUM('.$lineAmount.') AS goods
                FROM order_details
                WHERE order_details.order_id IN (SELECT orders.id FROM orders WHERE orders.created_at >= ? AND orders.created_at < ?)
                GROUP BY order_details.order_id
             ) AS order_goods ON order_goods.order_id = order_details.order_id
             WHERE orders.created_at >= ? AND orders.created_at < ? AND '.self::keptLineCondition().'
             GROUP BY DATE(orders.created_at), orders.business_module, COALESCE(orders.seller_is, \'\'), COALESCE(orders.seller_id, 0), orders.order_status, COALESCE(order_details.product_id, 0)',
            [$fromDay, $untilDay, $fromDay, $untilDay],
        ));
    }

    protected function dayMarkerRow(): array
    {
        return ['seller_id' => 0, 'order_status' => '', 'product_id' => 0, 'product_name' => null, 'line_seller_id' => null, 'order_count' => 0, 'quantity' => 0, 'sales' => 0, 'revenue' => 0, 'cost' => 0];
    }
}
