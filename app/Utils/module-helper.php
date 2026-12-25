<?php

use App\Enums\BusinessModule;
use App\Enums\DeliveryPartnerSetting;
use App\Events\AddFundToWalletEvent;
use App\Events\VendorCommissionDuePaymentReceivedEvent;
use App\Services\Courier\HostCourierOwnerResolver;
use App\Services\New\AddFundBonusCategoryService;
use App\Services\New\AddonService;
use App\Services\New\BusinessSettingService;
use App\Services\New\CustomerService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\OrderEditHistoryService;
use App\Services\New\OrderService;
use App\Services\New\PaymentRequestGuardService;
use App\Services\New\PaymentRequestService;
use App\Services\New\VendorCommissionDuePaymentService;
use App\Services\New\WalletTransactionService;
use App\Utils\Convert;
use App\Utils\OrderManager;
use App\Utils\RequestMemo;
use Carbon\Carbon;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Events\AuctionClaimPaymentReceivedEvent;
use Modules\Auction\app\Events\AuctionCommissionDuePaymentReceivedEvent;
use Modules\Auction\app\Events\AuctionCommissionPaymentReceivedEvent;
use Modules\Auction\app\Events\AuctionEntryFeePaymentReceivedEvent;
use Modules\Auction\app\Services\New\Transaction\TransactionService;
use Modules\Courier\app\Services\New\CourierService;
use Modules\TaxModule\app\Services\New\SystemTaxSetupService;

if (! function_exists('markUnappliedOrderEditDuePayment')) {
    function markUnappliedOrderEditDuePayment(mixed $paymentData, ?string $orderId, string $reason): void
    {
        $paymentRequestId = blank($paymentData['id'] ?? null) ? null : (string) $paymentData['id'];

        Log::error('Order edit due gateway payment captured but not applied', [
            'payment_request_id' => $paymentRequestId,
            'order_id' => $orderId,
            'reason' => $reason,
            'payment_method' => $paymentData['payment_method'] ?? null,
            'payment_amount' => $paymentData['payment_amount'] ?? null,
        ]);

        if ($paymentRequestId !== null) {
            app(PaymentRequestService::class)->markUnapplied(id: $paymentRequestId, reason: $reason);
        }
    }
}
if (! function_exists('isGatewaySettlementRefused')) {
    function isGatewaySettlementRefused(mixed $paymentData): bool
    {
        $paymentRequestId = blank($paymentData['id'] ?? null) ? null : (string) $paymentData['id'];
        $route = request()->route();
        $guardService = app(PaymentRequestGuardService::class);
        $creationSnapshot = (array) request()->attributes->get(PaymentRequestGuardService::CREATION_SNAPSHOT_ATTRIBUTE, []);
        $reason = $guardService->getSettlementHookRefusalReason(
            paymentRequestId: $paymentRequestId,
            routeName: $route instanceof Route ? $route->getName() : null,
            controllerClass: $route instanceof Route ? $guardService->normalizeControllerClass(controllerClass: $route->getControllerClass()) : null,
            controllerMethod: $route instanceof Route ? $route->getActionMethod() : null,
            verifiedSettlement: request()->attributes->get(PaymentRequestGuardService::VERIFIED_SETTLEMENT_ATTRIBUTE),
            creationSnapshot: $creationSnapshot,
        );

        if ($reason === null) {
            return false;
        }

        Log::error('Gateway payment settlement refused before its success hook', [
            'payment_request_id' => $paymentRequestId,
            'success_hook' => $paymentData['success_hook'] ?? null,
            'reason' => $reason,
            'payment_method' => $paymentData['payment_method'] ?? null,
            'route' => $route instanceof Route ? $route->getName() : null,
        ]);

        $isOwnedByThisRequest = $guardService->isUnpaidAtRequestStart(paymentRequestId: $paymentRequestId, creationSnapshot: $creationSnapshot);
        if ($isOwnedByThisRequest && $reason === PaymentRequestGuardService::REASON_SETTLEMENT_UNVERIFIED) {
            $guardService->markUnapplied(id: $paymentRequestId, reason: PaymentRequestService::UNAPPLIED_SETTLEMENT_UNVERIFIED);
        }

        return true;
    }
}

if (! function_exists('isGatewayFailureIgnored')) {
    function isGatewayFailureIgnored(mixed $paymentData): bool
    {
        if (! isset($paymentData) || ($paymentData['is_paid'] ?? 0) == 1) {
            return true;
        }

        $paymentRequestId = blank($paymentData['id'] ?? null) ? null : (string) $paymentData['id'];

        return $paymentRequestId !== null && app(PaymentRequestService::class)->isPaid(id: $paymentRequestId);
    }
}

if (! function_exists('applyOrderEditDueGatewayPayment')) {
    function applyOrderEditDueGatewayPayment(mixed $payment_data, OrderService $orderService): void
    {
        if (! isset($payment_data) || ($payment_data['is_paid'] ?? 0) != 1 || isGatewaySettlementRefused(paymentData: $payment_data)) {
            return;
        }
        $additionalData = json_decode($payment_data['additional_data'] ?? '{}', true);
        if (empty($additionalData['order_id'])) {
            markUnappliedOrderEditDuePayment(paymentData: $payment_data, orderId: null, reason: PaymentRequestService::UNAPPLIED_MISSING_REFERENCE);

            return;
        }
        $orderEditHistoryService = app(OrderEditHistoryService::class);
        $settlement = DB::transaction(function () use ($additionalData, $payment_data, $orderService, $orderEditHistoryService): array {
            $order = $orderService->lockForEditSettlement(id: $additionalData['order_id']);
            if ($order === null) {
                return ['isSettled' => false, 'unappliedReason' => PaymentRequestService::UNAPPLIED_MISSING_REFERENCE];
            }
            $latestEditHistory = $orderEditHistoryService->findLatestForOrder(orderId: $order['id']);
            if (! $orderService->canMarkEditDueAsPaid(order: $order, latestEditHistory: $latestEditHistory)) {
                $transactionId = $payment_data['transaction_id'] ?? null;
                $isReplayOfSettledPayment = $transactionId !== null && $latestEditHistory?->order_due_transaction_ref === $transactionId;

                return ['isSettled' => false, 'unappliedReason' => $isReplayOfSettledPayment ? null : PaymentRequestService::UNAPPLIED_NOTHING_DUE];
            }
            if (! $orderService->matchesEditDuePaymentOrderAmount(order: $order, paidOrderAmount: $additionalData['order_amount'] ?? null)) {
                return ['isSettled' => false, 'unappliedReason' => PaymentRequestService::UNAPPLIED_AMOUNT_MISMATCH];
            }
            $orderEditHistoryService->markUnpaidDuePaidByGateway(
                id: $latestEditHistory['id'],
                paymentMethod: $payment_data['payment_method'] ?? null,
                transactionRef: $payment_data['transaction_id'] ?? null,
                paymentNote: $additionalData['order_due_payment_note'] ?? null,
            );
            $orderService->settleEditDueAmount(order: $order);
            app(LedgerPostingService::class)->postOrderEditDueCollected(edit: [
                'id' => $latestEditHistory['id'],
                'order_id' => $order['id'],
                'customer_id' => $order['is_guest'] ? 'guest:'.$order['customer_id'] : (string) $order['customer_id'],
                'amount' => (string) $order['edit_due_amount'],
                'business_module' => $order['business_module'],
                'paid_at' => (string) now(),
                'payment_method' => $payment_data['payment_method'] ?? null,
            ]);

            return ['isSettled' => true, 'unappliedReason' => null];
        });
        if ($settlement['unappliedReason'] !== null) {
            markUnappliedOrderEditDuePayment(paymentData: $payment_data, orderId: (string) $additionalData['order_id'], reason: $settlement['unappliedReason']);
        }
        if ($settlement['isSettled']) {
            OrderManager::sendPushNotificationAfterDuePayment(order: $orderService->find(id: $additionalData['order_id']));
        }
    }
}

if (! function_exists('customer_order_edit_pay_due_amount_success')) {
    function customer_order_edit_pay_due_amount_success($payment_data): void
    {
        applyOrderEditDueGatewayPayment(payment_data: $payment_data, orderService: app(OrderService::class));
    }
}
if (! function_exists('customer_order_edit_pay_due_amount_failed')) {
    function customer_order_edit_pay_due_amount_failed($payment_data): void
    {
        if (isGatewayFailureIgnored(paymentData: $payment_data)) {
            return;
        }
        $additionalData = json_decode($payment_data['additional_data'] ?? '', true);
        if (empty($additionalData['order_id'])) {
            return;
        }
        app(OrderEditHistoryService::class)->markLatestDuePaymentFailed(orderId: $additionalData['order_id'], transactionRef: $payment_data['transaction_id'] ?? null);
    }
}

if (! function_exists('vendor_commission_due_success')) {
    function vendor_commission_due_success($payment_data): void
    {
        if (! isset($payment_data) || $payment_data['is_paid'] != 1 || isGatewaySettlementRefused(paymentData: $payment_data)) {
            return;
        }

        $additionalData = json_decode($payment_data['additional_data'] ?? '', true);
        $sellerId = (int) ($additionalData['seller_id'] ?? $payment_data['payer_id'] ?? 0);
        $paymentRequestId = blank($payment_data['id'] ?? null) ? null : (string) $payment_data['id'];

        if ($sellerId < 1 || $paymentRequestId === null) {
            app(PaymentRequestService::class)->markUnapplied(id: (string) ($payment_data['id'] ?? ''), reason: PaymentRequestService::UNAPPLIED_MISSING_REFERENCE);

            return;
        }

        $received = new VendorCommissionDuePaymentReceivedEvent(
            sellerId: $sellerId,
            orderAmount: (float) ($additionalData['order_amount'] ?? 0),
            auctionAmount: (float) ($additionalData['auction_amount'] ?? 0),
            paymentMethod: (string) ($payment_data['payment_method'] ?? ''),
            reference: app(VendorCommissionDuePaymentService::class)->makePaymentRequestReference(paymentRequestId: $paymentRequestId),
            transactionRef: $payment_data['transaction_id'] ?? null,
        );

        event($received);

        if (! in_array($received->outcome, [VendorCommissionDuePaymentService::OUTCOME_OK, VendorCommissionDuePaymentService::OUTCOME_ALREADY_RECORDED], true)) {
            app(PaymentRequestService::class)->markUnapplied(id: $paymentRequestId, reason: PaymentRequestService::UNAPPLIED_SETTLEMENT_FAILED);
        }
    }
}

if (! function_exists('vendor_commission_due_fail')) {
    function vendor_commission_due_fail($payment_data): void {}
}

if (! function_exists('add_fund_to_wallet_success')) {
    function add_fund_to_wallet_success($payment_data): void
    {
        if (! isset($payment_data) || $payment_data['is_paid'] != 1 || isGatewaySettlementRefused(paymentData: $payment_data)) {
            return;
        }

        $additionalData = json_decode($payment_data['additional_data'], true);
        session()->put('payment_mode', $additionalData['payment_mode'] ?? 'web');

        if (getWebConfig(name: BusinessSettingService::WALLET_STATUS) != 1) {
            return;
        }

        $creditAmount = (float) Convert::usdPaymentModule(floatval($payment_data['payment_amount']), $payment_data['currency_code']);
        $customerService = app(CustomerService::class);

        $credited = DB::transaction(function () use ($payment_data, $creditAmount, $customerService): ?array {
            $customer = $customerService->findForWalletUpdate(id: $payment_data['payer_id']);

            if ($customer === null) {
                return null;
            }

            $bonusAmount = (float) app(AddFundBonusCategoryService::class)->getApplicableBonusAmount(amount: $creditAmount);
            $topUp = app(WalletTransactionService::class)->recordPaymentMethodTopUp(
                customerId: $customer['id'],
                paymentId: (string) $payment_data['id'],
                currentBalance: (float) $customer['wallet_balance'],
                amount: $creditAmount,
                bonusAmount: $bonusAmount,
                paymentMethod: $payment_data['payment_method'] ?? null,
            );

            if ($topUp['postingResult'] !== LedgerPostingService::RESULT_POSTED) {
                return null;
            }

            $customerService->incrementWalletBalance(id: $customer['id'], amount: $bonusAmount + $creditAmount);

            return ['customer' => $customer, 'walletEntry' => $topUp['entry']];
        });

        if ($credited === null || blank($credited['customer']['email'])) {
            return;
        }

        try {
            event(new AddFundToWalletEvent(email: $credited['customer']['email'], data: [
                'walletTransaction' => (object) $credited['walletEntry'],
                'userName' => $credited['customer']['f_name'],
                'userType' => 'customer',
                'templateName' => 'add-fund-to-wallet',
                'subject' => translate('Add Fund To Wallet'),
                'title' => translate('Add Fund To Wallet'),
            ]));
        } catch (Exception $exception) {
            info($exception);
        }
    }
}

if (! function_exists('add_fund_to_wallet_fail')) {
    function add_fund_to_wallet_fail($payment_data) {}
}

if (! function_exists('markUnappliedAuctionPayment')) {
    function markUnappliedAuctionPayment(mixed $paymentData, string $reason): void
    {
        $paymentRequestId = blank($paymentData['id'] ?? null) ? null : (string) $paymentData['id'];

        Log::error('Auction gateway payment captured but not applied', [
            'payment_request_id' => $paymentRequestId,
            'success_hook' => $paymentData['success_hook'] ?? null,
            'reason' => $reason,
            'payment_method' => $paymentData['payment_method'] ?? null,
            'payment_amount' => $paymentData['payment_amount'] ?? null,
            'payer_id' => $paymentData['payer_id'] ?? null,
        ]);

        if ($paymentRequestId !== null) {
            app(PaymentRequestService::class)->markUnapplied(id: $paymentRequestId, reason: $reason);
        }
    }
}

if (! function_exists('auction_entry_fee_success')) {
    function auction_entry_fee_success($payment_data): void
    {
        if (! isset($payment_data) || $payment_data['is_paid'] != 1 || isGatewaySettlementRefused(paymentData: $payment_data)) {
            return;
        }
        if (! getCheckAddonPublishedStatus(moduleName: 'Auction')) {
            markUnappliedAuctionPayment(paymentData: $payment_data, reason: PaymentRequestService::UNAPPLIED_ADDON_UNPUBLISHED);

            return;
        }

        $additionalData = json_decode($payment_data['additional_data'], true);
        $auctionProductId = $additionalData['auction_product_id'] ?? null;
        $userId = $payment_data['payer_id'];

        if (! $auctionProductId || ! $userId) {
            markUnappliedAuctionPayment(paymentData: $payment_data, reason: PaymentRequestService::UNAPPLIED_MISSING_REFERENCE);

            return;
        }

        AuctionEntryFeePaymentReceivedEvent::dispatch(
            auctionProductId: $auctionProductId,
            customerId: (int) $userId,
            amount: (float) ($additionalData['base_amount'] ?? $payment_data['payment_amount']),
            paymentMethod: $payment_data['payment_method'] ?? null,
            transactionRef: $payment_data['transaction_id'] ?? null,
            paymentRequestId: blank($payment_data['id'] ?? null) ? null : (string) $payment_data['id'],
        );
    }
}

if (! function_exists('auction_entry_fee_fail')) {
    function auction_entry_fee_fail($payment_data): void {}
}

if (! function_exists('auction_claim_payment_success')) {
    function auction_claim_payment_success($payment_data): void
    {
        if (! isset($payment_data) || $payment_data['is_paid'] != 1 || isGatewaySettlementRefused(paymentData: $payment_data)) {
            return;
        }
        if (! getCheckAddonPublishedStatus(moduleName: 'Auction')) {
            markUnappliedAuctionPayment(paymentData: $payment_data, reason: PaymentRequestService::UNAPPLIED_ADDON_UNPUBLISHED);

            return;
        }

        $additionalData = json_decode($payment_data['additional_data'], true);
        $auctionProductId = $additionalData['auction_product_id'] ?? null;
        $userId = $payment_data['payer_id'];
        $winningBidId = $additionalData['winning_bid_id'] ?? null;

        if (! $auctionProductId || ! $userId || ! $winningBidId) {
            markUnappliedAuctionPayment(paymentData: $payment_data, reason: PaymentRequestService::UNAPPLIED_MISSING_REFERENCE);

            return;
        }

        AuctionClaimPaymentReceivedEvent::dispatch(
            auctionProductId: $auctionProductId,
            customerId: (int) $userId,
            winningBidId: $winningBidId,
            amount: (float) ($additionalData['base_amount'] ?? 0),
            paymentMethod: $payment_data['payment_method'] ?? null,
            transactionRef: $payment_data['transaction_id'] ?? null,
            addresses: [
                'shipping_address_id' => $additionalData['shipping_address_id'] ?? null,
                'shipping_address_info' => $additionalData['shipping_address_info'] ?? null,
                'billing_address_id' => $additionalData['billing_address_id'] ?? null,
                'billing_address_info' => $additionalData['billing_address_info'] ?? null,
            ],
            requestedAt: blank($payment_data['created_at'] ?? null) ? now() : Carbon::parse($payment_data['created_at']),
            paymentRequestId: blank($payment_data['id'] ?? null) ? null : (string) $payment_data['id'],
        );
    }
}

if (! function_exists('auction_claim_payment_fail')) {
    function auction_claim_payment_fail($payment_data): void {}
}

if (! function_exists('auction_cod_commission_success')) {
    function auction_cod_commission_success($payment_data): void
    {
        if (! isset($payment_data) || $payment_data['is_paid'] != 1 || isGatewaySettlementRefused(paymentData: $payment_data)) {
            return;
        }
        if (! getCheckAddonPublishedStatus(moduleName: 'Auction')) {
            markUnappliedAuctionPayment(paymentData: $payment_data, reason: PaymentRequestService::UNAPPLIED_ADDON_UNPUBLISHED);

            return;
        }

        $additionalData = json_decode($payment_data['additional_data'] ?? '', true);
        $auctionProductId = $additionalData['auction_product_id'] ?? null;
        $userId = $payment_data['payer_id'];

        if (! $auctionProductId || ! $userId) {
            markUnappliedAuctionPayment(paymentData: $payment_data, reason: PaymentRequestService::UNAPPLIED_MISSING_REFERENCE);

            return;
        }

        AuctionCommissionPaymentReceivedEvent::dispatch(
            auctionProductId: $auctionProductId,
            payerId: (int) $userId,
            payerType: $additionalData['payer_type'] ?? null,
            amount: (float) ($additionalData['base_amount'] ?? $payment_data['payment_amount']),
            paymentMethod: $payment_data['payment_method'] ?? null,
            transactionRef: $payment_data['transaction_id'] ?? null,
            paymentRequestId: blank($payment_data['id'] ?? null) ? null : (string) $payment_data['id'],
        );
    }
}

if (! function_exists('auction_cod_commission_fail')) {
    function auction_cod_commission_fail($payment_data): void
    {
        if (isGatewayFailureIgnored(paymentData: $payment_data) || ! getCheckAddonPublishedStatus(moduleName: 'Auction')) {
            return;
        }

        $additionalData = json_decode($payment_data['additional_data'] ?? '', true);
        $auctionProductId = $additionalData['auction_product_id'] ?? null;
        $userId = $payment_data['payer_id'] ?? null;

        if (! $auctionProductId || ! $userId) {
            return;
        }

        app(TransactionService::class)->recordCommissionPayment(
            auctionProductId: $auctionProductId,
            payerId: $userId,
            amount: (float) ($additionalData['base_amount'] ?? 0),
            paymentMethod: $payment_data['payment_method'] ?? null,
            paymentStatus: PaymentStatus::DENIED,
            transactionRef: $payment_data['transaction_id'] ?? null,
        );
    }
}

if (! function_exists('auction_commission_due_success')) {
    function auction_commission_due_success($payment_data): void
    {
        if (! isset($payment_data) || $payment_data['is_paid'] != 1 || isGatewaySettlementRefused(paymentData: $payment_data)) {
            return;
        }
        if (! getCheckAddonPublishedStatus(moduleName: 'Auction')) {
            markUnappliedAuctionPayment(paymentData: $payment_data, reason: PaymentRequestService::UNAPPLIED_ADDON_UNPUBLISHED);

            return;
        }

        $additionalData = json_decode($payment_data['additional_data'] ?? '', true);
        $payerType = $additionalData['payer_type'] ?? null;
        $payerId = $payment_data['payer_id'] ?? null;

        if (! $payerType || ! $payerId) {
            markUnappliedAuctionPayment(paymentData: $payment_data, reason: PaymentRequestService::UNAPPLIED_MISSING_REFERENCE);

            return;
        }

        AuctionCommissionDuePaymentReceivedEvent::dispatch(
            ownerType: (string) $payerType,
            ownerId: (int) $payerId,
            amount: (float) ($additionalData['base_amount'] ?? $payment_data['payment_amount']),
            paymentMethod: $payment_data['payment_method'] ?? null,
            transactionRef: $payment_data['transaction_id'] ?? null,
            paymentRequestId: blank($payment_data['id'] ?? null) ? null : (string) $payment_data['id'],
        );
    }
}

if (! function_exists('auction_commission_due_fail')) {
    function auction_commission_due_fail($payment_data): void {}
}

if (! function_exists('auction_commission_payment_success')) {
    function auction_commission_payment_success($payment_data): void
    {
        auction_cod_commission_success($payment_data);
    }
}

if (! function_exists('auction_commission_payment_fail')) {
    function auction_commission_payment_fail($payment_data): void
    {
        auction_cod_commission_fail($payment_data);
    }
}

if (! function_exists('config_settings')) {
    function config_settings($key, $settings_type)
    {
        try {
            $config = DB::table('addon_settings')->where('key_name', $key)
                ->where('settings_type', $settings_type)->first();
        } catch (Exception $exception) {
            return null;
        }

        return (isset($config)) ? $config : null;
    }
}

if (! function_exists('getAlwaysOnAddons')) {
    function getAlwaysOnAddons(): array
    {
        return ['AI', 'Blog', 'Courier', 'TaxModule'];
    }
}

if (! function_exists('getAddonModulePath')) {
    function getAddonModulePath(string $moduleName, string $relativePath = ''): string
    {
        $modulesRoot = rtrim((string) config('modules.paths.modules', base_path('Modules')), '/');

        return $modulesRoot.'/'.$moduleName.($relativePath === '' ? '' : '/'.ltrim($relativePath, '/'));
    }
}

if (! function_exists('getModuleStatusesFile')) {
    function getModuleStatusesFile(): string
    {
        return (string) config('modules.activators.file.statuses-file', base_path('modules_statuses.json'));
    }
}

if (! function_exists('getModuleStatuses')) {
    function getModuleStatuses(bool $refresh = false): array
    {
        if ($refresh) {
            RequestMemo::forget(key: 'module:statuses');
        }

        return RequestMemo::remember(key: 'module:statuses', resolver: function (): array {
            $statusFile = getModuleStatusesFile();
            $decodedStatuses = is_file($statusFile) ? json_decode((string) file_get_contents($statusFile), true) : null;

            return is_array($decodedStatuses) ? $decodedStatuses : [];
        });
    }
}

if (! function_exists('computeAddonPublishedStatus')) {
    function computeAddonPublishedStatus(string $moduleName): int
    {
        try {
            if (! is_file(getAddonModulePath(moduleName: $moduleName, relativePath: 'module.json'))) {
                return 0;
            }

            $isAlwaysOn = in_array($moduleName, getAlwaysOnAddons(), true);
            $statuses = getModuleStatuses();
            $isDisabledInStatuses = $isAlwaysOn
                ? array_key_exists($moduleName, $statuses) && $statuses[$moduleName] !== true
                : ($statuses[$moduleName] ?? false) !== true;

            if ($isDisabledInStatuses) {
                return 0;
            }

            if ($isAlwaysOn) {
                return 1;
            }

            $infoFile = getAddonModulePath(moduleName: $moduleName, relativePath: 'Addon/info.php');
            $info = is_file($infoFile) ? include $infoFile : null;

            if (! is_array($info)) {
                return 0;
            }

            $installedVersion = $info['version'] ?? null;

            if (! isAddonVersionSupported(moduleName: $moduleName, version: $installedVersion)
                || isAddonUpdatePending(moduleName: $moduleName, version: $installedVersion)) {
                return 0;
            }

            return ($info['is_published'] ?? 0) == 1 ? 1 : 0;
        } catch (Throwable $exception) {
            if (Cache::add('report-throttle:addon-published-status', 1, 3600)) {
                report($exception);
            }
        }

        return 0;
    }
}

if (! function_exists('forgetAddonPublishedStatuses')) {
    function forgetAddonPublishedStatuses(): void
    {
        RequestMemo::forgetPrefixed(prefix: 'module:addon-published-status:');

        getModuleStatuses(refresh: true);
        getAddonInstallationRecords(refresh: true);
    }
}

if (! function_exists('getCheckAddonPublishedStatus')) {
    function getCheckAddonPublishedStatus(string $moduleName): int
    {
        return RequestMemo::remember(
            key: 'module:addon-published-status:'.$moduleName,
            resolver: fn (): int => computeAddonPublishedStatus(moduleName: $moduleName),
        );
    }
}

if (! function_exists('getAddonAdminRouteGroups')) {
    function getAddonAdminRouteGroups(): array
    {
        $modulesWithoutAdminRoutes = ['Auction', 'Wholesale'];
        $moduleNames = array_unique(array_merge(array_keys(getModuleStatuses()), getAlwaysOnAddons()));
        sort($moduleNames);

        $routeGroups = [];

        foreach ($moduleNames as $moduleName) {
            $routesFile = getAddonModulePath(moduleName: $moduleName, relativePath: 'Addon/admin_routes.php');

            if (in_array($moduleName, $modulesWithoutAdminRoutes, true)
                || getCheckAddonPublishedStatus(moduleName: $moduleName) !== 1
                || ! is_file($routesFile)) {
                continue;
            }

            try {
                $routeGroups[] = include $routesFile;
            } catch (Throwable $exception) {
                if (Cache::add('report-throttle:addon-admin-route-groups', 1, 3600)) {
                    report($exception);
                }
            }
        }

        return $routeGroups;
    }
}

if (! function_exists('getPaymentGatewaysPublishedStatus')) {
    function getPaymentGatewaysPublishedStatus(): int
    {
        $infoFile = getAddonModulePath(moduleName: 'Gateways', relativePath: 'Addon/info.php');

        try {
            $info = is_file($infoFile) ? include $infoFile : null;
        } catch (Throwable $exception) {
            $info = null;
        }

        return is_array($info) ? (int) ($info['is_published'] ?? 0) : 0;
    }
}

if (! function_exists('getAddonSupportedVersionMap')) {
    function getAddonSupportedVersionMap(): array
    {
        return defined('ADDON_SUPPORTED_VERSIONS') && is_array(ADDON_SUPPORTED_VERSIONS) ? ADDON_SUPPORTED_VERSIONS : [];
    }
}

if (! function_exists('getAddonInstallationRecordFile')) {
    function getAddonInstallationRecordFile(): string
    {
        return storage_path(defined('ADDON_INSTALLATION_RECORD_FILE') ? ADDON_INSTALLATION_RECORD_FILE : 'app/addon-installations.json');
    }
}

if (! function_exists('isAddonVersionSupported')) {
    function isAddonVersionSupported(string $moduleName, mixed $version): bool
    {
        $supportedVersions = getAddonSupportedVersionMap()[$moduleName] ?? null;

        if ($supportedVersions === null) {
            return true;
        }

        if (! is_scalar($version)) {
            return false;
        }

        $installedVersion = (string) $version;

        foreach ($supportedVersions as $supportedVersion) {
            $isSameVersion = version_compare($installedVersion, $supportedVersion, '==');
            $isPatchOfSupportedVersion = str_starts_with($installedVersion, $supportedVersion.'.');

            if ($isSameVersion || $isPatchOfSupportedVersion) {
                return true;
            }
        }

        return false;
    }
}

if (! function_exists('getAddonSupportedVersions')) {
    function getAddonSupportedVersions(string $moduleName): ?string
    {
        $supportedVersions = getAddonSupportedVersionMap()[$moduleName] ?? null;

        return $supportedVersions === null ? null : implode(', ', $supportedVersions);
    }
}

if (! function_exists('getAddonInstallationRecords')) {
    function getAddonInstallationRecords(bool $refresh = false): array
    {
        if ($refresh) {
            RequestMemo::forget(key: 'module:addon-installation-records');
        }

        return RequestMemo::remember(key: 'module:addon-installation-records', resolver: function (): array {
            $recordFile = getAddonInstallationRecordFile();
            $decodedRecords = is_file($recordFile) ? json_decode((string) file_get_contents($recordFile), true) : null;

            return is_array($decodedRecords) ? $decodedRecords : [];
        });
    }
}

if (! function_exists('hasAddonInstallationRecordFile')) {
    function hasAddonInstallationRecordFile(): bool
    {
        return is_file(getAddonInstallationRecordFile());
    }
}

if (! function_exists('addonInstallationRecord')) {
    function addonInstallationRecord(array $info): array
    {
        return [
            'version' => isset($info['version']) ? (string) $info['version'] : null,
            'is_published' => (int) ($info['is_published'] ?? 0),
            'purchase_code' => $info['purchase_code'] ?? null,
            'username' => $info['username'] ?? null,
            'recorded_at' => now()->toDateTimeString(),
        ];
    }
}

if (! function_exists('writeAddonInstallationRecords')) {
    function writeAddonInstallationRecords(array $records): bool
    {
        $recordFile = getAddonInstallationRecordFile();
        $isWritable = is_file($recordFile) ? is_writable($recordFile) : is_dir(dirname($recordFile)) && is_writable(dirname($recordFile));

        if (! $isWritable) {
            return false;
        }

        $isWritten = file_put_contents($recordFile, json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false;

        forgetAddonPublishedStatuses();

        return $isWritten;
    }
}

if (! function_exists('recordAddonInstallation')) {
    function recordAddonInstallation(string $moduleName, array $info): bool
    {
        if (! hasAddonInstallationRecordFile() && ! app(AddonService::class)->recordShippedVersions()) {
            return false;
        }

        $records = getAddonInstallationRecords(refresh: true);
        $records[$moduleName] = addonInstallationRecord(info: $info);

        return writeAddonInstallationRecords(records: $records);
    }
}

if (! function_exists('isAddonUpdatePending')) {
    function isAddonUpdatePending(string $moduleName, mixed $version): bool
    {
        if (! array_key_exists($moduleName, getAddonSupportedVersionMap()) || ! hasAddonInstallationRecordFile()) {
            return false;
        }

        $recordedVersion = getAddonInstallationRecords()[$moduleName]['version'] ?? null;

        return ! is_scalar($version) || $recordedVersion !== (string) $version;
    }
}

if (! function_exists('addon_published_status')) {
    function addon_published_status(string $moduleName): bool
    {
        return getCheckAddonPublishedStatus(moduleName: $moduleName) === 1;
    }
}

if (! function_exists('moduleService')) {
    function moduleService(string $moduleName, string $serviceClass): ?object
    {
        return addon_published_status(moduleName: $moduleName) && class_exists($serviceClass)
            ? app($serviceClass)
            : null;
    }
}

if (! function_exists('getTaxModuleSystemTypesConfig')) {
    function getTaxModuleSystemTypesConfig($getTaxVatList = true, $tax_payer = 'vendor', $businessModule = BusinessModule::RETAIL): array
    {
        return app(SystemTaxSetupService::class)->getCachedSystemTaxConfig(
            includeTaxVatList: $getTaxVatList,
            taxPayer: $tax_payer,
            businessModule: $businessModule,
        );
    }
}

if (! function_exists('courierService')) {
    function courierService(): ?object
    {
        return addon_published_status('Courier')
            && class_exists(CourierService::class)
            && app()->bound(CourierService::class)
                ? app(CourierService::class)
                : null;
    }
}

if (! function_exists('deliveryPartnerServiceAvailable')) {
    function deliveryPartnerServiceAvailable(string $businessModule = BusinessModule::RETAIL): bool
    {
        return (bool) getWebConfig(name: DeliveryPartnerSetting::thirdPartyDeliveryKey(businessModule: $businessModule))
            && courierService() !== null;
    }
}

if (! function_exists('deliveryPartnerConfigAvailable')) {
    function deliveryPartnerConfigAvailable(): bool
    {
        return courierService() !== null;
    }
}

if (! function_exists('deliveryPartnerOrderBusinessModule')) {
    function deliveryPartnerOrderBusinessModule(object|array $order): string
    {
        $businessModule = $order['business_module'] ?? BusinessModule::RETAIL;

        return DeliveryPartnerSetting::supports(businessModule: (string) $businessModule)
            ? (string) $businessModule
            : BusinessModule::RETAIL;
    }
}

if (! function_exists('deliveryPartnerRequestBusinessModule')) {
    function deliveryPartnerRequestBusinessModule(): string
    {
        if (courierService() === null) {
            return BusinessModule::RETAIL;
        }

        return app(HostCourierOwnerResolver::class)->resolveBusinessModule();
    }
}

if (! function_exists('deliveryPartnerAvailable')) {
    function deliveryPartnerAvailable(object|array|null $order, string $panel): bool
    {
        if (empty($order)) {
            return false;
        }

        $businessModule = deliveryPartnerOrderBusinessModule(order: $order);

        $isVendorResponsible = ($order['shipping_responsibility'] ?? null) === 'sellerwise_shipping'
            && ($order['seller_is'] ?? null) === 'seller';

        if ($isVendorResponsible && ! vendorDeliveryPartnerSetupAvailable(businessModule: $businessModule)) {
            return false;
        }

        return deliveryPartnerServiceAvailable(businessModule: $businessModule)
            && $panel === ($isVendorResponsible ? 'vendor' : 'admin')
            && (bool) courierService()?->isEnabled();
    }
}

if (! function_exists('vendorDeliveryPartnerConfigAvailable')) {
    function vendorDeliveryPartnerConfigAvailable(string $businessModule = BusinessModule::RETAIL): bool
    {
        return deliveryPartnerConfigAvailable()
            && (bool) (getWebConfig(name: DeliveryPartnerSetting::vendorSetupKey(businessModule: $businessModule)) ?? 1);
    }
}

if (! function_exists('vendorDeliveryPartnerSetupAvailable')) {
    function vendorDeliveryPartnerSetupAvailable(string $businessModule = BusinessModule::RETAIL): bool
    {
        return deliveryPartnerServiceAvailable(businessModule: $businessModule)
            && vendorDeliveryPartnerConfigAvailable(businessModule: $businessModule);
    }
}

if (! function_exists('vendorDeliveryPartnerSetupModule')) {
    function vendorDeliveryPartnerSetupModule(): ?string
    {
        $preferred = function_exists('activeBusinessModule') ? activeBusinessModule()->key : BusinessModule::RETAIL;
        $candidates = array_unique([$preferred, BusinessModule::RETAIL, BusinessModule::WHOLESALE]);

        foreach ($candidates as $businessModule) {
            if ($businessModule !== BusinessModule::RETAIL
                && (! function_exists('businessModuleManager') || ! businessModuleManager()->isAvailableInPanel($businessModule))) {
                continue;
            }

            if (DeliveryPartnerSetting::supports(businessModule: $businessModule)
                && vendorDeliveryPartnerSetupAvailable(businessModule: $businessModule)) {
                return $businessModule;
            }
        }

        return null;
    }
}

if (! function_exists('deliveryPartnerShipment')) {
    function deliveryPartnerShipment(string|int $orderId): ?array
    {
        return courierService()?->summaryFor((string) $orderId);
    }
}

if (! function_exists('deliveryPartnerAssigned')) {
    function deliveryPartnerAssigned(object|array|null $order): bool
    {
        if (empty($order)) {
            return false;
        }

        if (! empty($order['id']) && deliveryPartnerShipment($order['id']) !== null) {
            return true;
        }

        return ($order['delivery_type'] ?? null) === 'third_party_delivery'
            && (filled($order['delivery_service_name'] ?? null) || filled($order['third_party_delivery_tracking_id'] ?? null));
    }
}

if (! function_exists('deliveryPartnerTrackingInfo')) {
    function deliveryPartnerTrackingInfo(?object $order): ?array
    {
        if (empty($order)) {
            return null;
        }

        $instruction = translate('Delivered by a courier. Track it on the courier website or app.').' '
            .translate('Contact the delivery partner directly with these tracking details.');

        $shipment = deliveryPartnerShipment($order->id);

        if ($shipment !== null) {
            return [
                'delivery_partner' => $shipment['provider_label'],
                'tracking_number' => $shipment['tracking_number'],
                'shipment_status' => $shipment['status'],
                'shipment_status_label' => $shipment['status_label'],
                'tracking_url' => $shipment['tracking_url'],
                'instruction' => $instruction,
            ];
        }

        if (blank($order->delivery_service_name) && blank($order->third_party_delivery_tracking_id)) {
            return null;
        }

        return [
            'delivery_partner' => $order->delivery_service_name,
            'tracking_number' => $order->third_party_delivery_tracking_id,
            'shipment_status' => null,
            'shipment_status_label' => null,
            'tracking_url' => null,
            'instruction' => $instruction,
        ];
    }
}

if (! function_exists('deliveryPartnerShipmentDetails')) {
    function deliveryPartnerShipmentDetails(string|int $orderId): ?array
    {
        return courierService()?->shipmentDetailsFor((string) $orderId);
    }
}

if (! function_exists('getModuleDynamicAsset')) {
    function getModuleDynamicAsset(string $path): string
    {
        if (getModuleAssetsProcessingDirectory() == 'public') {
            $position = strpos($path, 'public/');
            $result = $path;
            if ($position === 0) {
                $result = preg_replace('/public/', '', $path, 1);
            }
        } else {
            $result = $path;
        }

        return asset($result);
    }
}

if (! function_exists('getModuleDynamicStorage')) {
    function getModuleDynamicStorage(string $path): ?string
    {
        if (getModuleAssetsProcessingDirectory() == 'public') {
            $result = str_replace('storage/app/public', 'storage', $path);
        } else {
            $result = $path;
        }

        return is_file($result) ? asset($result) : '';
    }
}

if (! function_exists('getModuleAssetsProcessingDirectory')) {
    function getModuleAssetsProcessingDirectory(): string
    {
        return RequestMemo::remember(key: 'module-assets:processing-directory:'.$_SERVER['SCRIPT_FILENAME'], resolver: function (): string {
            $scriptPath = realpath(dirname($_SERVER['SCRIPT_FILENAME']));
            $basePath = realpath(base_path());
            $publicPath = realpath(public_path());

            if ($scriptPath === $publicPath) {
                return 'public';
            } elseif ($scriptPath === $basePath) {
                return 'root';
            }

            return 'public';
        });
    }
}
