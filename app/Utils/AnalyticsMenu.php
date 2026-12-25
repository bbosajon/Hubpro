<?php

namespace App\Utils;

use Illuminate\Support\Facades\Route;

class AnalyticsMenu
{
    public const SECTION_OVERVIEW = 'analytics-overview';

    public const SECTION_SALES = 'analytics-sales';

    public const SECTION_PEOPLE = 'analytics-people';

    public const SECTION_FINANCE = 'analytics-finance';

    public const SECTION_MARKETING = 'analytics-marketing';

    public const SECTION_TAX = 'analytics-tax';

    public const SECTION_VENDOR_OVERVIEW = 'vendor-analytics-overview';

    public const SECTION_VENDOR_SALES = 'vendor-analytics-sales';

    public const SECTION_VENDOR_FINANCE = 'vendor-analytics-finance';

    public const SECTION_VENDOR_MARKETING = 'vendor-analytics-marketing';

    public const SECTION_VENDOR_TAX = 'vendor-analytics-tax';

    public const PANEL_ADMIN = 'admin';

    public const PANEL_VENDOR = 'vendor';

    private const ROUTE_PREFIXES = [self::PANEL_ADMIN => 'admin.analytics.', self::PANEL_VENDOR => 'vendor.analytics.'];

    private const URL_PREFIXES = [self::PANEL_ADMIN => 'admin/analytics/', self::PANEL_VENDOR => 'vendor/analytics/'];

    public static function definitions(string $panel = self::PANEL_ADMIN): array
    {
        if ($panel === self::PANEL_VENDOR) {
            return self::vendorDefinitions();
        }

        return [
            [
                'key' => self::SECTION_OVERVIEW,
                'permission' => 'reports.finance',
                'title' => 'Overview',
                'items' => [
                    ['key' => 'business-overview', 'label' => 'Business overview', 'path' => 'business'],
                    ['key' => 'module-performance', 'label' => 'Module performance', 'path' => 'modules'],
                ],
            ],
            [
                'key' => self::SECTION_SALES,
                'permission' => 'reports.operations',
                'title' => 'Sales and products',
                'items' => [
                    ['key' => 'sales-overview', 'label' => 'Sales overview', 'path' => 'sales'],
                    ['key' => 'order-overview', 'label' => 'Order overview', 'path' => 'orders'],
                    ['key' => 'product-overview', 'label' => 'Product overview', 'path' => 'products'],
                    ['key' => 'stock-health', 'label' => 'Stock health', 'path' => 'stock'],
                ],
            ],
            [
                'key' => self::SECTION_PEOPLE,
                'permission' => 'reports.operations',
                'title' => 'People',
                'items' => [
                    ['key' => 'user-overview', 'label' => 'User overview', 'path' => 'users'],
                    ['key' => 'customer-report', 'label' => 'Customer report', 'path' => 'customers'],
                    ['key' => 'vendor-report', 'label' => 'Vendor report', 'path' => 'vendors'],
                    ['key' => 'deliveryman-report', 'label' => 'Deliveryman report', 'path' => 'deliverymen'],
                ],
            ],
            [
                'key' => self::SECTION_FINANCE,
                'permission' => 'reports.finance',
                'title' => 'Finance',
                'items' => [
                    ['key' => 'financial-overview', 'label' => 'Financial overview', 'path' => 'financial'],
                    ['key' => 'earnings-overview', 'label' => 'Earnings', 'path' => 'earnings'],
                    ['key' => 'expenses-overview', 'label' => 'Expenses', 'path' => 'expenses'],
                    ['key' => 'profit-loss-overview', 'label' => 'Profit and loss', 'path' => 'profit-loss'],
                    ['key' => 'transaction-overview', 'label' => 'Transactions', 'path' => 'transactions'],
                    [
                        'key' => 'disbursement',
                        'label' => 'Disbursement',
                        'children' => [
                            ['key' => 'disbursement-overview', 'label' => 'Overview', 'path' => 'disbursement'],
                            ['key' => 'vendor-disbursement', 'label' => 'Vendor', 'path' => 'vendor-disbursement'],
                            ['key' => 'deliveryman-disbursement', 'label' => 'Deliveryman', 'path' => 'deliveryman-disbursement'],
                        ],
                    ],
                ],
            ],
            [
                'key' => self::SECTION_MARKETING,
                'permission' => 'reports.operations',
                'title' => 'Marketing',
                'items' => [
                    ['key' => 'marketing-overview', 'label' => 'Marketing overview', 'path' => 'marketing'],
                    ['key' => 'promotional-deals', 'label' => 'Promotional deals', 'path' => 'deals'],
                    ['key' => 'coupon-performance', 'label' => 'Coupon performance', 'path' => 'coupons'],
                    ['key' => 'discount-performance', 'label' => 'Discount performance', 'path' => 'discounts'],
                ],
            ],
            [
                'key' => self::SECTION_TAX,
                'permission' => 'reports.tax',
                'title' => 'Tax',
                'items' => [
                    ['key' => 'tax-overview', 'label' => 'Tax overview', 'path' => 'tax'],
                    ['key' => 'tax-report', 'label' => 'Generate tax report', 'path' => 'tax-report', 'url_patterns' => ['admin/analytics/tax-report', 'admin/analytics/tax-report/*', 'admin/report/retail/get-tax-details', 'admin/report/auction/get-tax-details']],
                ],
            ],
        ];
    }

    public static function sections(string $panel = self::PANEL_ADMIN): array
    {
        $sections = [];
        $resolve = fn (array $item): ?array => self::resolve(item: $item, panel: $panel);

        foreach (self::definitions(panel: $panel) as $definition) {
            $items = [];

            foreach ($definition['items'] as $item) {
                if (isset($item['children'])) {
                    $children = array_values(array_filter(array_map($resolve, $item['children'])));

                    if ($children !== []) {
                        $items[] = ['key' => $item['key'], 'label' => $item['label'], 'url' => $children[0]['url'], 'patterns' => array_merge(...array_column($children, 'patterns')), 'children' => $children];
                    }

                    continue;
                }

                $resolved = $resolve($item);

                if ($resolved !== null) {
                    $items[] = $resolved + ['children' => []];
                }
            }

            if ($items !== []) {
                $sections[] = ['key' => $definition['key'], 'permission' => $definition['permission'], 'title' => $definition['title'], 'items' => $items];
            }
        }

        return $sections;
    }

    private static function vendorDefinitions(): array
    {
        return [
            [
                'key' => self::SECTION_VENDOR_OVERVIEW,
                'permission' => null,
                'title' => 'Overview',
                'items' => [
                    ['key' => 'store-overview', 'label' => 'Store overview', 'path' => 'store-overview'],
                    ['key' => 'module-performance', 'label' => 'Module performance', 'path' => 'modules'],
                ],
            ],
            [
                'key' => self::SECTION_VENDOR_SALES,
                'permission' => null,
                'title' => 'Sales and products',
                'items' => [
                    ['key' => 'sales', 'label' => 'Sales overview', 'path' => 'sales'],
                    ['key' => 'orders', 'label' => 'Order overview', 'path' => 'orders'],
                    ['key' => 'products', 'label' => 'Product overview', 'path' => 'products'],
                    ['key' => 'stock-health', 'label' => 'Stock health', 'path' => 'stock-health'],
                ],
            ],
            [
                'key' => self::SECTION_VENDOR_FINANCE,
                'permission' => null,
                'title' => 'Finance',
                'items' => [
                    ['key' => 'earnings', 'label' => 'My earnings', 'path' => 'earnings'],
                    ['key' => 'expenses', 'label' => 'Expense report', 'path' => 'expenses'],
                    ['key' => 'withdrawals', 'label' => 'My withdrawals', 'path' => 'withdrawals'],
                ],
            ],
            [
                'key' => self::SECTION_VENDOR_MARKETING,
                'permission' => null,
                'title' => 'Marketing',
                'items' => [
                    ['key' => 'promotions', 'label' => 'My promotions', 'path' => 'promotions'],
                ],
            ],
            [
                'key' => self::SECTION_VENDOR_TAX,
                'permission' => null,
                'title' => 'Tax',
                'items' => [
                    ['key' => 'tax', 'label' => 'Tax report', 'path' => 'tax'],
                    ['key' => 'tax-report', 'label' => 'Generate tax report', 'path' => 'tax-report'],
                ],
            ],
        ];
    }

    private static function resolve(array $item, string $panel): ?array
    {
        $routeName = $item['route'] ?? self::ROUTE_PREFIXES[$panel].$item['key'];

        if (! Route::has($routeName)) {
            return null;
        }

        $urlPrefix = self::URL_PREFIXES[$panel];
        $paths = isset($item['path']) ? [$item['path'], ...($item['related_paths'] ?? [])] : [];

        return [
            'key' => $item['key'],
            'label' => $item['label'],
            'tone' => 'primary',
            'url' => route($routeName),
            'patterns' => $item['url_patterns'] ?? array_merge(...array_map(fn (string $path): array => [$urlPrefix.$path, $urlPrefix.$path.'/*'], $paths)),
        ];
    }
}
