<?php

use App\Http\Controllers\Api\Admin\BulkOrderController;
use App\Http\Controllers\Api\Admin\HomePageBannerController;
use App\Http\Controllers\Api\Admin\HomePageLogoController;
use App\Http\Controllers\Api\Admin\HomePagePolicyController;
use App\Http\Controllers\Api\Admin\HomePageTeamMemberController;
use App\Http\Controllers\Api\Admin\HomePageVisionController;
use App\Http\Controllers\Api\Admin\OfferCodeController;
use App\Http\Controllers\Api\Admin\Finance\ExpensePaymentController;
use App\Http\Controllers\Api\Admin\Finance\FinanceAccountController;
use App\Http\Controllers\Api\Admin\Finance\FinanceLoanController;
use App\Http\Controllers\Api\Admin\Finance\FinanceOverviewController;
use App\Http\Controllers\Api\Admin\Finance\FinancePartnerController;
use App\Http\Controllers\Api\Admin\Finance\PartnerExpenseController;
use App\Http\Controllers\Api\Admin\Finance\PartnerTransactionController;
use App\Http\Controllers\Api\Admin\Finance\FinanceProfitAllocationController;
use App\Http\Controllers\Api\Admin\Finance\FinanceReportController;
use App\Http\Controllers\Api\Admin\Finance\FinanceShareRuleController;
use App\Http\Controllers\Api\Admin\Finance\FinanceTestingSettingController;
use App\Http\Controllers\Api\Admin\Finance\FinanceTransactionController;
use App\Http\Controllers\Api\Admin\Finance\OrderRefundController;
use App\Http\Controllers\Api\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Api\Admin\OrderStatusController as AdminOrderStatusController;
use App\Http\Controllers\Api\Admin\PaymentStatusController as AdminPaymentStatusController;
use App\Http\Controllers\Api\Admin\ProductCategoryController;
use App\Http\Controllers\Api\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Api\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\Admin\CustomerController;
use App\Http\Controllers\Api\Admin\DesignationController;
use App\Http\Controllers\Api\Admin\EmployeeController;
use App\Http\Controllers\Api\Admin\PermissionController;
use App\Http\Controllers\Api\Admin\RoleController;
use App\Http\Controllers\Api\Admin\RolePermissionController;
use App\Http\Controllers\Api\Admin\UserRoleController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\CheckoutController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\MediaController;
use App\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Phase 1 (foundation): health, media serving, and Sanctum bearer-token auth.
| Catalog / homepage, cart, orders and payments routes are added in later phases.
|
*/

Route::get('/test', function () {
    return response()->json([
        'success' => true,
        'message' => 'Sutantra Foods Laravel API is working!',
        'application' => 'Sutantra Foods',
        'framework' => 'Laravel 13',
    ]);
});

// Shared media (public image serving from D:\Sutantra\uploads)
Route::get('/media/{path}', [MediaController::class, 'show'])->where('path', '.*');

// Public catalog (homepage + product listing, read-only)
Route::prefix('catalog')->group(function () {
    Route::get('/categories', [CatalogController::class, 'categories']);
    Route::get('/banners', [CatalogController::class, 'banners']);
    Route::get('/vision', [CatalogController::class, 'vision']);
    Route::get('/logo', [CatalogController::class, 'logo']);
    Route::get('/team', [CatalogController::class, 'team']);
    Route::get('/policies', [CatalogController::class, 'policies']);
    Route::get('/policies/{slug}', [CatalogController::class, 'policy']);
    Route::get('/offers', [CatalogController::class, 'offers']);
    Route::get('/products', [CatalogController::class, 'products']);
    // Read-only status masters for dynamic display (no modification APIs exposed).
    Route::get('/order-statuses', [CatalogController::class, 'orderStatuses']);
    Route::get('/payment-statuses', [CatalogController::class, 'paymentStatuses']);
});

// Authentication (password-only; identifier is email OR phone)
Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:login');

    // Step 1 of the two-step login UI ("Get Verification Code"). Validates the
    // identifier only; no code is generated or sent yet.
    Route::post('/request-code', [AuthController::class, 'requestVerificationCode'])->middleware('throttle:login');
    Route::post('/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:login');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::put('/profile', [AuthController::class, 'updateProfile']);
        Route::post('/logout', [AuthController::class, 'logout']);
    });
});

// ── Authenticated cart (the cart always belongs to the token's user) ──
Route::middleware('auth:sanctum')->prefix('cart')->group(function () {
    Route::get('/', [CartController::class, 'show']);
    Route::post('/items', [CartController::class, 'addItem']);
    Route::patch('/items/{item}/increase', [CartController::class, 'increase']);
    Route::patch('/items/{item}/decrease', [CartController::class, 'decrease']);
    Route::delete('/items/{item}', [CartController::class, 'remove']);
    Route::delete('/', [CartController::class, 'clear']);
});

// ── Authenticated checkout & order creation ──────────────────────────
// The client sends only address fields + the PIN code; every amount is
// recalculated on the server from the database.
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/checkout/quote', [CheckoutController::class, 'quote']);
    Route::post('/checkout/pay', [CheckoutController::class, 'pay']);
    Route::post('/orders', [CheckoutController::class, 'store']);
    Route::get('/orders', [OrderController::class, 'index']);
    Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel']);
    Route::get('/orders/{order}', [OrderController::class, 'show']);
    // Invoice endpoints use distinct names so the existing WhatsApp invoice-link
    // check for Route::has('orders.invoice') remains false and unchanged.
    Route::get('/orders/{order}/invoice', [InvoiceController::class, 'show'])->name('orders.invoice.data');
    Route::get('/orders/{order}/invoice/download', [InvoiceController::class, 'download'])->name('orders.invoice.download');
    Route::get('/addresses', [App\Http\Controllers\Api\UserAddressController::class, 'index']);
    Route::post('/addresses', [App\Http\Controllers\Api\UserAddressController::class, 'store']);
    Route::put('/addresses/{userAddress}', [App\Http\Controllers\Api\UserAddressController::class, 'update']);
    Route::delete('/addresses/{userAddress}', [App\Http\Controllers\Api\UserAddressController::class, 'destroy']);
});

// ── Admin: catalogue management (authenticated, ADMIN + SUPER_ADMIN) ──
Route::middleware('auth:sanctum')->prefix('admin')->group(function () {
    Route::middleware('role:ADMIN,SUPER_ADMIN')->group(function () {
        Route::get('/products', [AdminProductController::class, 'index']);
        Route::post('/products', [AdminProductController::class, 'store']);
        // POST is accepted alongside PUT/PATCH so multipart image uploads work
        // (PHP does not parse multipart bodies for real PUT requests).
        Route::match(['put', 'patch', 'post'], '/products/{product}', [AdminProductController::class, 'update']);
        Route::delete('/products/{product}', [AdminProductController::class, 'destroy']);

        Route::get('/categories', [ProductCategoryController::class, 'index']);
        Route::post('/categories', [ProductCategoryController::class, 'store']);
        Route::match(['put', 'patch', 'post'], '/categories/{category}', [ProductCategoryController::class, 'update']);
        Route::delete('/categories/{category}', [ProductCategoryController::class, 'destroy']);

        // Offer codes (Phase 1: admin management only; no delete by design).
        Route::get('/offers', [OfferCodeController::class, 'index']);
        Route::post('/offers', [OfferCodeController::class, 'store']);
        Route::get('/offers/{offer}', [OfferCodeController::class, 'show']);
        Route::match(['put', 'patch', 'post'], '/offers/{offer}', [OfferCodeController::class, 'update']);
        Route::patch('/offers/{offer}/activate', [OfferCodeController::class, 'activate']);
        Route::patch('/offers/{offer}/deactivate', [OfferCodeController::class, 'deactivate']);

        // Order status definitions used by the order workflow (DB-driven master).
        Route::get('/order-statuses', [AdminOrderStatusController::class, 'index']);
        Route::post('/order-statuses', [AdminOrderStatusController::class, 'store']);
        Route::get('/order-statuses/{orderStatus}', [AdminOrderStatusController::class, 'show']);
        Route::match(['put', 'patch'], '/order-statuses/{orderStatus}', [AdminOrderStatusController::class, 'update']);
        Route::patch('/order-statuses/{orderStatus}/active', [AdminOrderStatusController::class, 'setActive']);
        Route::delete('/order-statuses/{orderStatus}', [AdminOrderStatusController::class, 'destroy']);

        // Payment status definitions (DB-driven master, independent of order status).
        Route::get('/payment-statuses', [AdminPaymentStatusController::class, 'index']);
        Route::post('/payment-statuses', [AdminPaymentStatusController::class, 'store']);
        Route::get('/payment-statuses/{paymentStatus}', [AdminPaymentStatusController::class, 'show']);
        Route::match(['put', 'patch'], '/payment-statuses/{paymentStatus}', [AdminPaymentStatusController::class, 'update']);
        Route::patch('/payment-statuses/{paymentStatus}/active', [AdminPaymentStatusController::class, 'setActive']);

        // Order management: the analytics route must precede /orders/{order}
        // so "analytics" is never treated as an order id.
        Route::get('/orders/analytics', [AdminOrderController::class, 'analytics']);
        Route::get('/orders', [AdminOrderController::class, 'index']);
        Route::get('/orders/{order}', [AdminOrderController::class, 'show']);
        Route::patch('/orders/{order}/status', [AdminOrderController::class, 'updateStatus']);

        // Bulk Orders: corporate/company orders entered manually by staff.
        // Completely separate from customer checkout orders and payments.
        Route::get('/bulk-orders', [BulkOrderController::class, 'index']);
        Route::post('/bulk-orders', [BulkOrderController::class, 'store']);
        Route::get('/bulk-orders/{bulkOrder}/invoice/pdf', [BulkOrderController::class, 'invoicePdf']);
        Route::get('/bulk-orders/{bulkOrder}/invoice/download', [BulkOrderController::class, 'invoiceDownload']);
        Route::get('/bulk-orders/{bulkOrder}/invoice', [BulkOrderController::class, 'invoice']);
        Route::get('/bulk-orders/{bulkOrder}', [BulkOrderController::class, 'show']);
        Route::match(['put', 'patch'], '/bulk-orders/{bulkOrder}', [BulkOrderController::class, 'update']);
        Route::delete('/bulk-orders/{bulkOrder}', [BulkOrderController::class, 'destroy']);

        // User management is reachable by both administrators, but the
        // controller enforces the finer rules: an ADMIN may only manage
        // customer (USER) accounts and may never change passwords or grant
        // privileged roles (§4, §5).

        // Active application roles for the Users role dropdown. Reuses the
        // roles index action without the separate roles.view permission so
        // both administrators can populate the same dropdown they may assign.
        Route::get('/users/available-roles', [RoleController::class, 'index']);

        Route::get('/users', [AdminUserController::class, 'index']);
        Route::post('/users', [AdminUserController::class, 'store']);
        Route::match(['put', 'patch', 'post'], '/users/{user}', [AdminUserController::class, 'update']);
        Route::delete('/users/{user}', [AdminUserController::class, 'destroy']);

        // Business profiles. Customer, employee and partner identities are
        // independent of users.role and of each other. These endpoints only
        // link existing users; they never create an account or grant a role.
        Route::get('/customers', [CustomerController::class, 'index']);
        Route::post('/customers', [CustomerController::class, 'store']);
        Route::get('/customers/{customer}', [CustomerController::class, 'show']);
        Route::match(['put', 'patch', 'post'], '/customers/{customer}', [CustomerController::class, 'update']);
        Route::patch('/customers/{customer}/status', [CustomerController::class, 'setStatus']);

        // Employee designation is job responsibility data. Permission checks
        // are additive to the untouched legacy role gate on this group.
        Route::get('/employees', [EmployeeController::class, 'index'])
            ->middleware('permission:employees.view');
        Route::post('/employees', [EmployeeController::class, 'store'])
            ->middleware('permission:employees.create');
        Route::get('/employees/{employee}', [EmployeeController::class, 'show'])
            ->middleware('permission:employees.view');
        Route::match(['put', 'patch', 'post'], '/employees/{employee}', [EmployeeController::class, 'update'])
            ->middleware('permission:employees.update');
        Route::patch('/employees/{employee}/designation', [EmployeeController::class, 'changeDesignation'])
            ->middleware('permission:employees.update');
        Route::post('/employees/{employee}/status', [EmployeeController::class, 'changeStatus'])
            ->middleware('permission:employees.update');
        Route::get('/employees/{employee}/history', [EmployeeController::class, 'history'])
            ->middleware('permission:employees.view');

        // ── DB-driven employee designations ─────────────────────────────
        // Deactivation is used instead of deletion so referenced employees
        // always keep a valid designation link.
        Route::get('/designations', [DesignationController::class, 'index'])
            ->middleware('permission:designations.view');
        Route::post('/designations', [DesignationController::class, 'store'])
            ->middleware('permission:designations.create');
        Route::get('/designations/{designation}', [DesignationController::class, 'show'])
            ->middleware('permission:designations.view');
        Route::match(['put', 'patch'], '/designations/{designation}', [DesignationController::class, 'update'])
            ->middleware('permission:designations.update');
        Route::patch('/designations/{designation}/active', [DesignationController::class, 'setActive'])
            ->middleware('permission:designations.activate');

        // ── Dynamic application roles and permissions ───────────────────
        // These endpoints are additive. Existing modules keep their current
        // users.role checks; no module was rewritten to use this layer.
        Route::get('/roles', [RoleController::class, 'index'])
            ->middleware('permission:roles.view');
        Route::post('/roles', [RoleController::class, 'store'])
            ->middleware('permission:roles.create');
        Route::get('/roles/{role}/permissions', [RolePermissionController::class, 'index'])
            ->middleware('permission:roles.view');
        Route::put('/roles/{role}/permissions', [RolePermissionController::class, 'sync'])
            ->middleware('permission:roles.assign_permissions');
        Route::get('/roles/{role}/users', [RoleController::class, 'users'])
            ->middleware('permission:roles.view');
        Route::get('/roles/{role}', [RoleController::class, 'show'])
            ->middleware('permission:roles.view');
        Route::match(['put', 'patch'], '/roles/{role}', [RoleController::class, 'update'])
            ->middleware('permission:roles.update');
        Route::patch('/roles/{role}/active', [RoleController::class, 'setActive'])
            ->middleware('permission:roles.activate');

        Route::get('/permissions', [PermissionController::class, 'index'])
            ->middleware('permission:permissions.view');
        Route::post('/permissions', [PermissionController::class, 'store'])
            ->middleware('permission:permissions.create');
        Route::get('/permissions/{permission}', [PermissionController::class, 'show'])
            ->middleware('permission:permissions.view');
        Route::match(['put', 'patch'], '/permissions/{permission}', [PermissionController::class, 'update'])
            ->middleware('permission:permissions.update');
        Route::patch('/permissions/{permission}/active', [PermissionController::class, 'setActive'])
            ->middleware('permission:permissions.activate');

        Route::get('/users/{user}/roles', [UserRoleController::class, 'index'])
            ->middleware('permission:users.view_roles');
        Route::put('/users/{user}/roles', [UserRoleController::class, 'sync'])
            ->middleware('permission:users.assign_roles');

        // Additive financial management (Phase 2). Reads and day-to-day entry
        // are available to both administrator roles; master data, share rules
        // and reversals are restricted further in the Super Admin group below.
        Route::prefix('finance')->group(function () {
            Route::get('/overview', [FinanceOverviewController::class, 'index']);

            Route::get('/partners', [FinancePartnerController::class, 'index']);
            Route::get('/partners/{partner}', [FinancePartnerController::class, 'show']);

            Route::get('/accounts', [FinanceAccountController::class, 'index']);
            Route::get('/accounts/{account}', [FinanceAccountController::class, 'show']);

            Route::get('/transactions', [FinanceTransactionController::class, 'index']);
            Route::get('/transactions/{transaction}', [FinanceTransactionController::class, 'show']);
            Route::post('/transactions', [FinanceTransactionController::class, 'store']);

            // Order Refunds: orders and payments stay untouched. The eligible
            // order routes must precede /order-refunds/{refund} so "orders" is
            // never bound as a refund id.
            Route::get('/order-refunds/orders', [OrderRefundController::class, 'eligibleOrders']);
            Route::get('/order-refunds/orders/{order}', [OrderRefundController::class, 'eligibleOrder']);
            Route::get('/order-refunds', [OrderRefundController::class, 'index']);
            Route::get('/order-refunds/{refund}', [OrderRefundController::class, 'show']);
            Route::post('/order-refunds', [OrderRefundController::class, 'store']);

            // TEMPORARY finance testing controls. Readable by finance admins;
            // the write route below is Super-Admin-only.
            Route::get('/testing-settings', [FinanceTestingSettingController::class, 'show']);

            // Partner expenses (accrual-lite): in-app approval by the other active
            // partner recognizes expense + payable with no cash movement; settlement
            // is a separate non-expense cash posting. Authorization is enforced in
            // the service for every request, not by the UI.
            Route::get('/partner-expense-categories', [PartnerExpenseController::class, 'expenseCategories']);
            Route::get('/partner-expenses/export', [PartnerExpenseController::class, 'export']);
            Route::post('/partner-expenses/import-preview', [PartnerExpenseController::class, 'importPreview']);
            Route::post('/partner-expenses/import-confirm', [PartnerExpenseController::class, 'importConfirm']);
            Route::get('/partner-expenses/import-error-report/{token}', [PartnerExpenseController::class, 'importErrorReport']);
            Route::get('/partner-expenses', [PartnerExpenseController::class, 'index']);
            Route::get('/partner-expenses/{expense}', [PartnerExpenseController::class, 'show']);
            Route::post('/partner-expenses', [PartnerExpenseController::class, 'store']);
            Route::post('/partner-expenses/{expense}/approve', [PartnerExpenseController::class, 'approve']);
            Route::post('/partner-expenses/{expense}/reject', [PartnerExpenseController::class, 'reject']);
            Route::post('/partner-expenses/{expense}/settle', [PartnerExpenseController::class, 'settle']);
            Route::post('/partner-expenses/{expense}/cancel', [PartnerExpenseController::class, 'cancel']);
            Route::post('/partner-expense-settlements/{settlement}/reverse', [PartnerExpenseController::class, 'reverseSettlement']);
            Route::post('/partner-expenses/{expense}/reverse', [PartnerExpenseController::class, 'reverseLegacy']);

            // Expense Payments module. Reads expenses for identity/approval only;
            // all writes are confined to expense_payments through its own service.
            Route::get('/expense-payments', [ExpensePaymentController::class, 'index']);
            Route::get('/expense-payments/expenses/{expense}', [ExpensePaymentController::class, 'show']);
            Route::post('/expense-payments', [ExpensePaymentController::class, 'store']);
            Route::post('/expense-payments/{payment}/reverse', [ExpensePaymentController::class, 'reverse']);

            // Partner Transactions: one module, three workflows (contribution,
            // withdrawal, reimbursement). Static routes precede the bound one.
            Route::get('/partner-transactions/options', [PartnerTransactionController::class, 'options']);
            Route::get('/partner-transactions/eligible-expenses', [PartnerTransactionController::class, 'eligibleExpenses']);
            Route::get('/partner-transactions/partner-history', [PartnerTransactionController::class, 'partnerHistory']);
            Route::get('/partner-transactions/reimbursement-summary', [PartnerTransactionController::class, 'reimbursementSummary']);
            Route::get('/partner-transactions/reimbursements/payments', [PartnerTransactionController::class, 'reimbursementPayments']);
            Route::post('/partner-transactions/reimbursements/payments/{payment}/cancel', [PartnerTransactionController::class, 'cancelReimbursementPayment']);
            Route::get('/partner-transactions', [PartnerTransactionController::class, 'index']);
            Route::post('/partner-transactions/contributions', [PartnerTransactionController::class, 'storeContribution']);
            Route::post('/partner-transactions/withdrawals', [PartnerTransactionController::class, 'storeWithdrawal']);
            Route::post('/partner-transactions/reimbursements', [PartnerTransactionController::class, 'storeReimbursement']);
            Route::get('/partner-transactions/{transaction}', [PartnerTransactionController::class, 'show']);
            Route::get('/partner-transactions/{transaction}/payments', [PartnerTransactionController::class, 'payments']);
            Route::post('/partner-transactions/{transaction}/approve', [PartnerTransactionController::class, 'approve']);
            Route::post('/partner-transactions/{transaction}/reject', [PartnerTransactionController::class, 'reject']);
            Route::post('/partner-transactions/{transaction}/payments', [PartnerTransactionController::class, 'storePayment']);

            Route::get('/loans', [FinanceLoanController::class, 'index']);
            Route::get('/loans/{loan}', [FinanceLoanController::class, 'show']);
            Route::post('/loans', [FinanceLoanController::class, 'store']);

            Route::get('/share-rules', [FinanceShareRuleController::class, 'index']);

            Route::get('/allocations', [FinanceProfitAllocationController::class, 'index']);
            Route::get('/allocations/{allocation}', [FinanceProfitAllocationController::class, 'show']);

            // Read-only reports. format=csv streams an Excel-compatible file;
            // the default response is the same data as JSON.
            Route::get('/reports/pnl', [FinanceReportController::class, 'pnl']);
            Route::get('/reports/balance-sheet', [FinanceReportController::class, 'balanceSheet']);
            Route::get('/reports/cash-flow', [FinanceReportController::class, 'cashFlow']);
            Route::get('/reports/ledger', [FinanceReportController::class, 'ledger']);
            Route::get('/reports/partners', [FinanceReportController::class, 'partners']);
            Route::get('/reports/customers', [FinanceReportController::class, 'customers']);
        });
    });

    // Super Admin dashboard: home page content. Banners, vision and policies
    // used to be ADMIN + SUPER_ADMIN, but they are now Super-Admin-only modules
    // managed through Home Page Administration.
    Route::middleware('role:SUPER_ADMIN')->group(function () {
        Route::get('/banners', [HomePageBannerController::class, 'index']);
        Route::post('/banners', [HomePageBannerController::class, 'store']);
        Route::match(['put', 'patch', 'post'], '/banners/{banner}', [HomePageBannerController::class, 'update']);
        Route::delete('/banners/{banner}', [HomePageBannerController::class, 'destroy']);

        Route::get('/policies', [HomePagePolicyController::class, 'index']);
        Route::post('/policies', [HomePagePolicyController::class, 'store']);
        Route::match(['put', 'patch', 'post'], '/policies/{policy}', [HomePagePolicyController::class, 'update']);
        Route::delete('/policies/{policy}', [HomePagePolicyController::class, 'destroy']);

        Route::get('/vision', [HomePageVisionController::class, 'show']);
        Route::match(['put', 'patch', 'post'], '/vision', [HomePageVisionController::class, 'update']);

        // Home Page Administration: logo + "Our Team".
        Route::get('/home-page/logo', [HomePageLogoController::class, 'show']);
        Route::match(['put', 'patch', 'post'], '/home-page/logo', [HomePageLogoController::class, 'update']);

        Route::get('/home-page/team', [HomePageTeamMemberController::class, 'index']);
        Route::post('/home-page/team', [HomePageTeamMemberController::class, 'store']);
        Route::match(['put', 'patch', 'post'], '/home-page/team/{teamMember}', [HomePageTeamMemberController::class, 'update']);
        Route::delete('/home-page/team/{teamMember}', [HomePageTeamMemberController::class, 'destroy']);

        // Finance master data, share configuration, distributions and
        // reversals are deliberately Super-Admin-only.
        Route::prefix('finance')->group(function () {
            Route::post('/partners', [FinancePartnerController::class, 'store']);
            Route::match(['put', 'patch'], '/partners/{partner}', [FinancePartnerController::class, 'update']);
            Route::patch('/partners/{partner}/status', [FinancePartnerController::class, 'setStatus']);

            Route::post('/accounts', [FinanceAccountController::class, 'store']);
            Route::match(['put', 'patch'], '/accounts/{account}', [FinanceAccountController::class, 'update']);
            Route::patch('/accounts/{account}/active', [FinanceAccountController::class, 'setActive']);

            Route::post('/transactions/{transaction}/reverse', [FinanceTransactionController::class, 'reverse']);

            // Only a Super Admin may complete a refund; completion updates
            // order_refunds only and never posts to finance_transactions.
            Route::post('/order-refunds/{refund}/complete', [OrderRefundController::class, 'complete']);
            Route::post('/order-refunds/{refund}/fail', [OrderRefundController::class, 'fail']);
            Route::post('/order-refunds/{refund}/cancel', [OrderRefundController::class, 'cancel']);

            // TEMPORARY: Super-Admin-only write access to the testing controls.
            Route::match(['put', 'patch'], '/testing-settings', [FinanceTestingSettingController::class, 'update']);

            Route::post('/share-rules', [FinanceShareRuleController::class, 'store']);
            Route::patch('/share-rules/{ruleKey}/retire', [FinanceShareRuleController::class, 'retire']);

            Route::post('/allocations', [FinanceProfitAllocationController::class, 'store']);
            Route::post('/allocations/{allocation}/finalize', [FinanceProfitAllocationController::class, 'finalize']);
            Route::post('/allocations/{allocation}/reverse', [FinanceProfitAllocationController::class, 'reverse']);
            Route::delete('/allocations/{allocation}', [FinanceProfitAllocationController::class, 'destroy']);
        });
    });
});

// Backwards-compatible authenticated user endpoint
Route::get('/user', function (Request $request) {
    return new UserResource($request->user());
})->middleware('auth:sanctum');