<?php

use App\Http\Controllers\FirebaseController;
use App\Http\Controllers\Vendor\AdvancedSearchController;
use App\Http\Controllers\Vendor\Analytics as VendorAnalytics;
use App\Http\Controllers\Vendor\Auth\ForgotPasswordController;
use App\Http\Controllers\Vendor\Auth\LoginController;
use App\Http\Controllers\Vendor\Auth\RegisterController;
use App\Http\Controllers\Vendor\BusinessModuleController;
use App\Http\Controllers\Vendor\ChattingController;
use App\Http\Controllers\Vendor\CommissionDuePaymentController;
use App\Http\Controllers\Vendor\Coupon\CouponController;
use App\Http\Controllers\Vendor\CustomerController;
use App\Http\Controllers\Vendor\DashboardController;
use App\Http\Controllers\Vendor\DeliveryMan\DeliveryManController;
use App\Http\Controllers\Vendor\DeliveryMan\DeliveryManWalletController;
use App\Http\Controllers\Vendor\DeliveryMan\DeliveryManWithdrawController;
use App\Http\Controllers\Vendor\DeliveryMan\EmergencyContactController;
use App\Http\Controllers\Vendor\NotificationController;
use App\Http\Controllers\Vendor\Order\OrderController;
use App\Http\Controllers\Vendor\Order\OrderEditController;
use App\Http\Controllers\Vendor\POS\CartController;
use App\Http\Controllers\Vendor\POS\POSController;
use App\Http\Controllers\Vendor\POS\POSOrderController;
use App\Http\Controllers\Vendor\Product\ProductController;
use App\Http\Controllers\Vendor\ProfileController;
use App\Http\Controllers\Vendor\Promotion\ClearanceSaleController;
use App\Http\Controllers\Vendor\RefundController;
use App\Http\Controllers\Vendor\Report\VatController as ReportVatController;
use App\Http\Controllers\Vendor\ReviewController;
use App\Http\Controllers\Vendor\Shipping\CategoryShippingCostController;
use App\Http\Controllers\Vendor\Shipping\ShippingMethodController;
use App\Http\Controllers\Vendor\Shipping\ShippingTypeController;
use App\Http\Controllers\Vendor\ShopController;
use App\Http\Controllers\Vendor\SystemController;
use App\Http\Controllers\Vendor\V2SidebarPinController;
use App\Http\Controllers\Vendor\VendorPaymentInfoController;
use App\Http\Controllers\Vendor\WithdrawController;
use App\Providers\RouteServiceProvider;
use Illuminate\Support\Facades\Route;

Route::group(['middleware' => ['maintenance_mode', 'actch:admin_panel']], function () {

    Route::group(['prefix' => 'vendor', 'as' => 'vendor.'], function () {
        Route::group(['prefix' => 'auth', 'as' => 'auth.'], function () {
            Route::controller(LoginController::class)->group(function () {
                Route::get('login', 'getLoginView');
                Route::post('login', 'login')->name('login')->middleware('throttle:v6-auth-login');
                Route::post('logout', 'logout')->name('logout');
            });
            Route::group(['prefix' => 'forgot-password', 'as' => 'forgot-password.'], function () {
                Route::controller(ForgotPasswordController::class)->group(function () {
                    Route::get('index', 'index')->name('index');
                    Route::post('index', 'getPasswordResetRequest')->middleware('throttle:v6-auth-otp-send');
                    Route::get('otp-verification', 'getOTPVerificationView')->name('otp-verification');
                    Route::post('otp-verification', 'submitOTPVerificationCode')->middleware('throttle:v6-auth-otp-verify');
                    Route::get('reset-password', 'getPasswordResetView')->name('reset-password');
                    Route::post('reset-password', 'resetPassword')->middleware('throttle:v6-auth-otp-verify');
                });
            });
            Route::group(['prefix' => 'registration', 'as' => 'registration.'], function () {
                Route::controller(RegisterController::class)->group(function () {
                    Route::get('index', 'index')->name('index');
                    Route::post('add', 'add')->name('add');
                });
            });
        });

        Route::group(['middleware' => ['seller']], function () {
            Route::controller(FirebaseController::class)->group(function () {
                Route::post('system/save-fcm-web-token', 'saveSellerWebToken')->name('system.save-fcm-web-token');
            });

            Route::post('business-module/switch/{module}', [BusinessModuleController::class, 'switch'])
                ->name('business-module.switch');

            Route::controller(AdvancedSearchController::class)->group(function () {
                Route::get('advanced-search', 'getSearch')->name('advanced-search')->middleware('throttle:'.RouteServiceProvider::LIMITER_ADVANCED_SEARCH);
                Route::post('advanced-search-recent', 'recentSearch')->name('advanced-search-recent');
            });

            Route::group(['prefix' => 'v2/sidebar-pins', 'as' => 'v2.sidebar-pins.'], function () {
                Route::get('/', [V2SidebarPinController::class, 'index'])->name('index');
                Route::post('toggle', [V2SidebarPinController::class, 'toggle'])->name('toggle');
                Route::post('replace', [V2SidebarPinController::class, 'replace'])->name('replace');
            });

            Route::get('dashboard', [BusinessModuleController::class, 'dashboard'])->name('dashboard-legacy');

            Route::group(['prefix' => 'retail/dashboard', 'as' => 'retail.dashboard.'], function () {
                Route::controller(DashboardController::class)->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::get('order-status/{type}', 'getOrderStatus')->name('order-status');
                    Route::get('earning-statistics', 'getEarningStatistics')->name('earning-statistics');
                    Route::get('real-time-activities', 'getRealTimeActivities')->name('real-time-activities');
                });
            });
            Route::group(['prefix' => 'retail/pos', 'as' => 'retail.pos.', 'middleware' => 'vendor_pos_enabled'], function () {
                Route::controller(POSController::class)->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::get('customer-search', 'getCustomerOptions')->middleware('throttle:30,1,pos-customer-lookup')->name('customer-search');
                    Route::any('change-customer', 'changeCustomer')->name('change-customer');
                    Route::post('update-discount', 'updateDiscount')->name('update-discount');
                    Route::post('remove-discount', 'removeDiscount')->name('remove-discount');
                    Route::post('coupon-discount', 'getCouponDiscount')->name('coupon-discount');
                    Route::get('quick-view', 'getQuickView')->name('quick-view');
                    Route::get('search-product', 'getSearchedProductsView')->name('search-product');
                    Route::get('product-list', 'getProductListView')->name('product-list');
                    Route::get('category-child-options', 'getCategoryChildOptions')->name('category-child-options');
                });
                Route::controller(CartController::class)->group(function () {
                    Route::post('get-variant-price', 'getVariantPrice')->name('get-variant-price');
                    Route::post('quantity-update', 'updateQuantity')->name('quantity-update');
                    Route::get('get-cart-ids', 'getCartIds')->name('get-cart-ids');
                    Route::get('clear-cart-ids', 'clearSessionCartIds')->name('clear-cart-ids');
                    Route::post('add-to-cart', 'addToCart')->name('add-to-cart');
                    Route::post('cart-remove', 'removeCart')->name('cart-remove');
                    Route::any('cart-empty', 'emptyCart')->name('cart-empty');
                    Route::any('change-cart', 'changeCart')->name('change-cart');
                    Route::get('new-cart-id', 'addNewCartId')->name('new-cart-id');
                });
                Route::controller(POSOrderController::class)->group(function () {
                    Route::post('order-details/{id}', 'index')->name('order-details');
                    Route::post('order-place', 'placeOrder')->name('order-place')->block(lockSeconds: 30, waitSeconds: 30);
                    Route::post('cancel-order', 'cancelOrder')->name('cancel-order');
                    Route::any('view-hold-orders', 'getAllHoldOrdersView')->name('view-hold-orders');
                });
            });
            Route::group(['prefix' => 'retail/refund', 'as' => 'retail.refund.'], function () {
                Route::controller(RefundController::class)->group(function () {
                    Route::get('index/{status}', 'index')->name('index');
                    Route::get('details/{id}', 'getDetailsView')->name('details');
                    Route::post('update-status', 'updateStatus')->name('update-status');
                    Route::get('export/{status}', 'exportList')->name('export');
                });
            });

            Route::group(['prefix' => 'retail/products', 'as' => 'retail.products.'], function () {
                Route::controller(ProductController::class)->group(function () {
                    Route::get('list/{type}', 'index')->name('list');
                    Route::get('add', 'getAddView')->name('add');
                    Route::post('add', 'add');
                    Route::get('get-categories', 'getCategories')->name('get-categories');
                    Route::get('category-child-options', 'getCategoryChildOptions')->name('category-child-options');
                    Route::post('sku-combination', 'getSkuCombinationView')->name('sku-combination');
                    Route::post('color-wise-images', 'getColorWiseImageView')->name('color-wise-images');
                    Route::post('digital-variation-combination', 'getDigitalVariationCombinationView')->name('digital-variation-combination');
                    Route::post('digital-variation-file-delete', 'deleteDigitalVariationFile')->name('digital-variation-file-delete');
                    Route::post('status-update', 'updateStatus')->name('status-update');
                    Route::get('export-excel/{type}', 'exportList')->name('export-excel');
                    Route::get('view/{id}', 'getView')->name('view');
                    Route::get('barcode/{id}', 'getBarcodeView')->name('barcode');
                    Route::delete('delete/{id}', 'delete')->name('delete');
                    Route::get('stock-limit-list', 'getStockLimitListView')->name('stock-limit-list');
                    Route::post('update-quantity', 'updateQuantity')->name('update-quantity');
                    Route::get('update/{id}', 'getUpdateView')->name('update');
                    Route::post('update/{id}', 'update');
                    Route::post('update-product-images/{id}', 'updateProductImages')->name('update-product-images');
                    Route::get('get-variations', 'getVariations')->name('get-variations');
                    Route::get('bulk-import', 'getBulkImportView')->name('bulk-import');
                    Route::post('bulk-import', 'importBulkProduct');
                    Route::get('search', 'getSearchedProductsView')->name('search-product');
                    Route::get('product-gallery', 'getProductGalleryView')->name('product-gallery');
                    Route::get('product-gallery-details/{id}', 'getProductGalleryDetailsView')->name('product-gallery-details');
                    Route::get('stock-limit-status', 'getStockLimitStatus')->name('stock-limit-status');
                    Route::post('delete-preview-file', 'deletePreviewFile')->name('delete-preview-file');
                    Route::get('request-restock-list', 'getRequestRestockListView')->name('request-restock-list');
                    Route::get('export-restock', 'exportRestockList')->name('restock-export');
                    Route::delete('delete-restock/{id}', 'deleteRestock')->name('restock-delete');

                    Route::post('load-more-brands', 'loadMoreBrands')->name('load-more-brands');
                });
            });

            Route::group(['prefix' => 'retail/orders', 'as' => 'retail.orders.'], function () {
                Route::controller(OrderController::class)->group(function () {
                    Route::get('list/{status}', 'index')->name('list');
                    Route::get('customers', 'getCustomers')->name('customers');
                    Route::get('export-excel/{status}', 'exportList')->name('export-excel');
                    Route::get('generate-invoice/{id}', 'generateInvoice')->name('generate-invoice');
                    Route::get('details/{id}', 'getView')->name('details');
                    Route::post('address-update', 'updateAddress')->name('address-update');
                    Route::post('payment-status', 'updatePaymentStatus')->name('payment-status');
                    Route::post('add-delivery-man/{order_id}/{d_man_id}', 'addDeliveryMan')->name('add-delivery-man');
                    Route::post('amount-date-update', 'updateAmountDate')->name('amount-date-update');
                    Route::post('digital-file-upload-after-sell', 'uploadDigitalFileAfterSell')->name('digital-file-upload-after-sell');
                    Route::post('status', 'updateStatus')->name('status');
                    Route::post('customer-return-amount', 'orderReturnAmountToCustomer')->name('customer-return-amount');
                    Route::post('customer-due-amount', 'orderDueAmountSwitchToCOD')->name('customer-due-amount');
                    Route::post('customer-due-amount-mark-as-paid', 'orderDueAmountMarkAsPaid')->name('customer-due-amount-mark-as-paid');
                });
                Route::controller(OrderEditController::class)->group(function () {
                    Route::get('search-for-edit-order-product', 'getSearchEditOrderProductsView')->name('search-for-edit-order-product');
                    Route::post('edit-order-product-modal-view', 'getEditOrderProductModalView')->name('edit-order-product-modal-view');
                    Route::post('edit-order-product-add', 'addEditOrderProduct')->name('edit-order-product-add');
                    Route::post('edit-order-product-variant-price', 'checkProductVariantPrice')->name('edit-order-product-variant-price');
                    Route::post('edit-order-product-list-update', 'updateEditOrderProductList')->name('edit-order-product-list-update');
                    Route::post('edit-order-product-remove', 'removeEditOrderProduct')->name('edit-order-product-remove');
                    Route::post('edit-order-generate', 'generateEditOrderByProductList')->name('edit-order-generate');
                });
            });

            Route::group(['prefix' => 'customer', 'as' => 'customer.'], function () {
                Route::controller(CustomerController::class)->group(function () {
                    Route::get('list', 'getList')->middleware('throttle:30,1,pos-customer-lookup')->name('list');
                    Route::post('add', 'add')->name('add');
                });
            });

            Route::group(['prefix' => 'reviews', 'as' => 'reviews.'], function () {
                Route::controller(ReviewController::class)->group(function () {
                    Route::get('index', 'index')->name('index');
                    Route::post('update-status/{id}', 'updateStatus')->whereNumber('id')->name('update-status');
                    Route::get('export', 'exportList')->name('export');
                    Route::post('add-review-reply', 'addReviewReply')->name('add-review-reply');
                });
            });

            Route::group(['prefix' => 'retail/coupon', 'as' => 'retail.coupon.'], function () {
                Route::controller(CouponController::class)->group(function () {
                    Route::get('index', 'index')->name('index');
                    Route::post('add', 'add')->name('add');
                    Route::get('update/{id}', 'getUpdateView')->name('update');
                    Route::post('update/{id}', 'update');
                    Route::post('update-status/{id}/{status}', 'updateStatus')->name('update-status');
                    Route::delete('delete/{id}', 'delete')->name('delete');
                    Route::get('quick-view', 'getQuickView')->name('quick-view');
                    Route::get('export', 'exportList')->name('export');
                });
            });

            Route::group(['prefix' => 'retail/clearance-sale', 'as' => 'retail.clearance-sale.'], function () {
                Route::controller(ClearanceSaleController::class)->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::post('status-update', 'updateStatus')->name('status-update');
                    Route::post('update-config', 'updateClearanceConfig')->name('update-config');
                    Route::post('update-seo-meta', 'updateClearanceSeoConfig')->name('update-seo-meta');
                    Route::get('search', 'getSearchedProductsView')->name('search-product-for-clearance');
                    Route::get('multiple-product-details', 'getMultipleProductDetailsView')->name('multiple-clearance-product-details');
                    Route::post('add-clearance-product', 'addClearanceProduct')->name('add-product');
                    Route::post('clearance-product-status-update', 'updateProductStatus')->name('product-status-update');
                    Route::delete('clearance-delete/{product_id}', 'deleteClearanceProduct')->name('clearance-delete');
                    Route::delete('clearance-products-delete', 'deleteClearanceAllProduct')->name('clearance-delete-all-product');
                    Route::post('update-discount', 'updateDiscountAmount')->name('update-discount');
                });
            });

            Route::group(['prefix' => 'messages', 'as' => 'messages.'], function () {
                Route::controller(ChattingController::class)->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::get('index/{type}', 'getChatView')->name('chat');
                    Route::get('message', 'getMessageByUser')->name('message');
                    Route::post('message', 'addVendorMessage');
                    Route::get('new-notification', 'getNewNotification')->name('new-notification');
                });
            });

            Route::group(['prefix' => 'retail/notification', 'as' => 'retail.notification.'], function () {
                Route::post('index', [NotificationController::class, 'getNotificationModalView'])->name('index');
                Route::get('list', [NotificationController::class, 'getDropdownView'])->name('list');
            });

            Route::group(['prefix' => 'delivery-man', 'as' => 'delivery-man.'], function () {
                Route::controller(DeliveryManController::class)->group(function () {
                    Route::get('index', 'index')->name('index');
                    Route::post('index', 'add');
                    Route::get('list', 'getListView')->name('list');
                    Route::get('export', 'exportList')->name('export');
                    Route::get('update/{id}', 'getUpdateView')->name('update');
                    Route::post('update/{id}', 'update');
                    Route::post('update-status/{id}', 'updateStatus')->name('update-status');
                    Route::delete('delete/{id}', 'delete')->name('delete');
                    Route::get('rating/{id}', 'getRatingView')->name('rating');
                });

                Route::group(['prefix' => 'wallet', 'as' => 'wallet.'], function () {
                    Route::controller(DeliveryManWalletController::class)->group(function () {
                        Route::get('index/{id}', 'index')->name('index');
                        Route::get('order-history/{id}', 'getOrderHistory')->name('order-history');
                        Route::get('order-history-status/{order}', 'getOrderStatusHistory')->name('order-status-history');
                        Route::get('earning/{id}', 'getEarningListView')->name('earning');
                        Route::get('cash-collect/{id}', 'getCashCollectView')->name('cash-collect');
                        Route::post('cash-collect/{id}', 'collectCash')->middleware('idempotency')->block();
                    });
                });

                Route::group(['prefix' => 'withdraw', 'as' => 'withdraw.'], function () {
                    Route::controller(DeliveryManWithdrawController::class)->group(function () {
                        Route::get('index', 'index')->name('index');
                        Route::post('index', 'getFiltered');
                        Route::get('details/{withdrawId}', 'getDetails')->name('details');
                        Route::post('update-status/{withdrawId}', 'updateStatus')->name('update-status');
                        Route::any('export', 'exportList')->name('export');
                    });
                });

                Route::group(['prefix' => 'emergency-contact', 'as' => 'emergency-contact.'], function () {
                    Route::controller(EmergencyContactController::class)->group(function () {
                        Route::get('index', 'index')->name('index');
                        Route::post('index', 'add');
                        Route::get('update/{id}', 'getUpdateView')->name('update');
                        Route::post('update/{id}', 'update');
                        Route::patch('index', 'updateStatus');
                        Route::delete('index', 'delete');
                    });
                });
            });

            Route::group(['prefix' => 'profile', 'as' => 'profile.'], function () {
                Route::controller(ProfileController::class)->group(function () {
                    Route::get('index', 'index')->name('index');
                    Route::get('update/{id}', 'getUpdateView')->name('update');
                    Route::post('update/{id}', 'update');
                    Route::patch('update/{id}', 'updatePassword');
                    Route::post('update-bank-info/{id}', 'updateBankInfo')->name('update-bank-info');
                });
            });

            Route::group(['prefix' => 'shop', 'as' => 'shop.'], function () {
                Route::controller(ShopController::class)->group(function () {
                    Route::get('index', 'index')->name('index');
                    Route::get('update/{id}', 'getUpdateView')->name('update');
                    Route::post('update/{id}', 'update');
                    Route::post('add-vacation', 'updateVacation')->name('update-vacation');
                    Route::post('availability', 'updateAvailability')->name('availability');
                    Route::post('update-other-settings', 'updateOtherSettings')->name('update-other-settings');

                    Route::get('other-setup', 'getOtherSetupView')->name('other-setup');
                });

                Route::group(['prefix' => 'payment-information', 'as' => 'payment-information.'], function () {
                    Route::controller(VendorPaymentInfoController::class)->group(function () {
                        Route::get('', 'index')->name('index');
                        Route::post('add', 'add')->name('add');
                        Route::post('update', 'update')->name('update');
                        Route::get('edit/{id?}', 'getUpdateView')->name('update-view');
                        Route::delete('delete/{id?}', 'delete')->name('delete');
                        Route::post('default', 'updateDefault')->name('default');
                        Route::post('status', 'updateStatus')->name('update-status');
                        Route::get('dynamic-fields', 'getDynamicPaymentInformationView')->name('dynamic-fields');
                    });
                });
            });

            Route::group(['prefix' => 'business-settings', 'as' => 'business-settings.'], function () {
                Route::group(['prefix' => 'shipping-method', 'as' => 'shipping-method.'], function () {
                    Route::controller(ShippingMethodController::class)->group(function () {
                        Route::get('retail', 'index')->name('index');
                        Route::post('retail', 'add');
                        Route::get('update/{id}', 'getUpdateView')->name('update');
                        Route::post('update/{id}', 'update');
                        Route::post('update-status', 'updateStatus')->name('update-status');
                        Route::post('delete', 'delete')->name('delete');
                    });
                });

                Route::group(['prefix' => 'shipping-type', 'as' => 'shipping-type.'], function () {
                    Route::post('index', [ShippingTypeController::class, 'addOrUpdate'])->name('index');
                });

                Route::group(['prefix' => 'category-wise-shipping-cost', 'as' => 'category-wise-shipping-cost.'], function () {
                    Route::post('index', [CategoryShippingCostController::class, 'update'])->name('index');
                });

                Route::group(['prefix' => 'withdraw', 'as' => 'withdraw.'], function () {
                    Route::controller(WithdrawController::class)->group(function () {
                        Route::get('index', 'index')->name('index');
                        Route::post('index', 'getListByStatus');
                        Route::post('add', 'add')->name('add');
                        Route::post('update', 'update')->name('update');
                        Route::post('close/{id}', 'closeWithdrawRequest')->name('close');
                        Route::get('export', 'exportList')->name('export-withdraw-list');
                        Route::post('render-withdraw-method-infos', 'renderInfosView')->name('render-withdraw-method-infos');
                    });
                    Route::post('pay-commission-due', [CommissionDuePaymentController::class, 'pay'])->name('pay-commission-due')->middleware('throttle:10,1,vendor-commission-due-pay');
                });
            });

            Route::controller(SystemController::class)->group(function () {
                Route::get('/get-order-data', 'getOrderData')->name('get-order-data');
            });

            Route::group(['prefix' => 'analytics', 'as' => 'analytics.'], function () {
                Route::get('store-overview', [VendorAnalytics\StoreOverviewController::class, 'index'])->name('store-overview');
                Route::get('store-overview/export', [VendorAnalytics\StoreOverviewController::class, 'exportList'])->name('store-overview.export');
                Route::get('sales', [VendorAnalytics\SalesController::class, 'index'])->name('sales');
                Route::get('sales/export', [VendorAnalytics\SalesController::class, 'exportList'])->name('sales.export');
                Route::get('sales/overview-export', [VendorAnalytics\SalesController::class, 'exportOverview'])->name('sales.overview-export');
                Route::get('orders', [VendorAnalytics\OrderController::class, 'index'])->name('orders');
                Route::get('orders/export', [VendorAnalytics\OrderController::class, 'exportList'])->name('orders.export');
                Route::get('orders/overview-export', [VendorAnalytics\OrderController::class, 'exportOverview'])->name('orders.overview-export');
                Route::get('products', [VendorAnalytics\ProductController::class, 'index'])->name('products');
                Route::get('products/export', [VendorAnalytics\ProductController::class, 'exportList'])->name('products.export');
                Route::get('products/overview-export', [VendorAnalytics\ProductController::class, 'exportOverview'])->name('products.overview-export');
                Route::get('stock-health', [VendorAnalytics\StockHealthController::class, 'index'])->name('stock-health');
                Route::get('stock-health/export', [VendorAnalytics\StockHealthController::class, 'exportList'])->name('stock-health.export');
                Route::get('stock-health/overview-export', [VendorAnalytics\StockHealthController::class, 'exportOverview'])->name('stock-health.overview-export');
                Route::get('earnings', [VendorAnalytics\EarningsController::class, 'index'])->name('earnings');
                Route::get('earnings/export', [VendorAnalytics\EarningsController::class, 'exportList'])->name('earnings.export');
                Route::get('earnings/overview-export', [VendorAnalytics\EarningsController::class, 'exportOverview'])->name('earnings.overview-export');
                Route::get('expenses', [VendorAnalytics\ExpenseController::class, 'index'])->name('expenses');
                Route::get('expenses/export', [VendorAnalytics\ExpenseController::class, 'exportList'])->name('expenses.export');
                Route::get('expenses/overview-export', [VendorAnalytics\ExpenseController::class, 'exportOverview'])->name('expenses.overview-export');
                Route::get('withdrawals', [VendorAnalytics\WithdrawalController::class, 'index'])->name('withdrawals');
                Route::get('withdrawals/export', [VendorAnalytics\WithdrawalController::class, 'exportList'])->name('withdrawals.export');
                Route::get('withdrawals/overview-export', [VendorAnalytics\WithdrawalController::class, 'exportOverview'])->name('withdrawals.overview-export');
                Route::get('promotions', [VendorAnalytics\PromotionController::class, 'index'])->name('promotions');
                Route::get('tax', [VendorAnalytics\TaxController::class, 'index'])->name('tax');
                Route::get('tax-report', [VendorAnalytics\TaxReportController::class, 'index'])->name('tax-report');
                Route::get('tax-report/export', [VendorAnalytics\TaxReportController::class, 'exportList'])->name('tax-report.export');
                Route::get('tax-report/pdf', [VendorAnalytics\TaxReportController::class, 'exportPdf'])->name('tax-report.pdf');
                Route::delete('tax-report', [VendorAnalytics\TaxReportController::class, 'destroyAll'])->name('tax-report.destroy-all');
                Route::delete('tax-report/{id}', [VendorAnalytics\TaxReportController::class, 'destroy'])->name('tax-report.destroy')->whereNumber('id');
                Route::get('modules', [VendorAnalytics\ModulePerformanceController::class, 'index'])->name('module-performance');
                Route::get('modules/export', [VendorAnalytics\ModulePerformanceController::class, 'exportList'])->name('module-performance.export');
            });

            Route::group(['prefix' => 'report/retail', 'as' => 'report.retail.'], function () {
                Route::controller(ReportVatController::class)->group(function () {
                    Route::get('get-vat-report-export', 'exportList')->name('get-vat-report-export');
                });
            });
        });
    });

});
