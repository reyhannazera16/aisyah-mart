<?php

use App\Domain\Catalog\MasterRegistry;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\BusinessSettingController;
use App\Http\Controllers\Admin\SidebarController;
use App\Http\Controllers\Admin\SystemController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Finance\AccountingController;
use App\Http\Controllers\Finance\AdjustmentNoteController;
use App\Http\Controllers\Finance\BankReconciliationController;
use App\Http\Controllers\Finance\DownPaymentController;
use App\Http\Controllers\Finance\FinanceController;
use App\Http\Controllers\Finance\FixedAssetController;
use App\Http\Controllers\Finance\GiroController;
use App\Http\Controllers\Finance\PaymentBatchController;
use App\Http\Controllers\Finance\RecurringController;
use App\Http\Controllers\Inventory\InventoryController;
use App\Http\Controllers\Inventory\ProductionController;
use App\Http\Controllers\Inventory\SerialController;
use App\Http\Controllers\Inventory\StockDocumentController;
use App\Http\Controllers\Inventory\StockOpnameController;
use App\Http\Controllers\Inventory\StockRequestController;
use App\Http\Controllers\Inventory\StockTransferController;
use App\Http\Controllers\Master\PartnerController;
use App\Http\Controllers\Master\ProductController;
use App\Http\Controllers\Master\SimpleMasterController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Proofs\ProofController;
use App\Http\Controllers\Purchasing\ConsignmentController;
use App\Http\Controllers\Purchasing\PurchaseController;
use App\Http\Controllers\Purchasing\PurchaseRequestController;
use App\Http\Controllers\QrisController;
use App\Http\Controllers\RealtimeController;
use App\Http\Controllers\Reports\QueryController;
use App\Http\Controllers\Reports\ReportController;
use App\Http\Controllers\Sales\PosController;
use App\Http\Controllers\Sales\PosToolsController;
use App\Http\Controllers\Sales\PromotionController;
use App\Http\Controllers\Sales\ReceiptController;
use App\Http\Controllers\Sales\ReturnListController;
use App\Http\Controllers\Sales\SaleController;
use App\Http\Controllers\Sales\SalesOrderController;
use App\Models\LabelPaper;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Pemantauan uptime (tanpa login)
Route::get('health', [SystemController::class, 'health'])->middleware('throttle:60,1')->name('health');

Route::get('/', fn () => auth()->check() ? redirect(auth()->user()->homeUrl()) : redirect()->route('login'))->name('home');

Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    // Produk
    Route::get('products/lookup', [ProductController::class, 'lookup'])->name('products.lookup');
    Route::post('products-bulk', [ProductController::class, 'bulk'])->name('products.bulk');
    Route::get('products/{product}/barcode', [ProductController::class, 'barcode'])->name('products.barcode');
    Route::get('products/{product}/qrcode', [ProductController::class, 'qrcode'])->name('products.qrcode');
    Route::post('products/{product}', [ProductController::class, 'update'])->name('products.update.multipart'); // multipart upload
    Route::resource('products', ProductController::class);

    // Supplier & pelanggan
    Route::prefix('partners/{type}')->whereIn('type', ['suppliers', 'customers'])->name('partners.')->group(function () {
        Route::get('/', [PartnerController::class, 'index'])->name('index');
        Route::post('/', [PartnerController::class, 'store'])->name('store');
        Route::put('{id}', [PartnerController::class, 'update'])->whereNumber('id')->name('update');
        Route::delete('{id}', [PartnerController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });

    // Data master sederhana (izin dicek per entitas di controller)
    Route::prefix('master/{entity}')->whereIn('entity', array_keys(MasterRegistry::all()))->name('master.')->group(function () {
        Route::get('/', [SimpleMasterController::class, 'index'])->name('index');
        Route::post('/', [SimpleMasterController::class, 'store'])->name('store');
        Route::put('{id}', [SimpleMasterController::class, 'update'])->whereNumber('id')->name('update');
        Route::delete('{id}', [SimpleMasterController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });

    // Administrasi
    Route::prefix('admin')->name('admin.')->group(function () {
        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::post('users/{user}/reset-2fa', [UserController::class, 'resetTwoFactor'])->name('users.reset-2fa');
        Route::get('roles', [UserController::class, 'roles'])->name('roles.index');
        Route::put('roles/{role}', [UserController::class, 'updateRole'])->name('roles.update');
        Route::get('sidebar', [SidebarController::class, 'index'])->name('sidebar.index');
        Route::put('sidebar/{role}', [SidebarController::class, 'update'])->name('sidebar.update');
        Route::get('audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
        Route::get('audit-logs/export', [AuditLogController::class, 'export'])->middleware('throttle:10,1')->name('audit-logs.export');
        Route::get('system', [SystemController::class, 'index'])->name('system.index');
        Route::post('system/backups', [SystemController::class, 'runBackup'])->middleware('throttle:5,1')->name('system.backups.store');
        Route::post('system/backups/{backup}/verify', [SystemController::class, 'verify'])->middleware('throttle:5,1')->name('system.backups.verify');
        Route::get('system/backups/{backup}/download', [SystemController::class, 'download'])->middleware('throttle:10,1')->name('system.backups.download');
        Route::delete('system/backups/{backup}', [SystemController::class, 'destroy'])->name('system.backups.destroy');
        Route::get('settings', [BusinessSettingController::class, 'edit'])->name('settings.edit');
        Route::post('settings/business', [BusinessSettingController::class, 'updateBusiness'])->name('settings.business');
        Route::put('settings', [BusinessSettingController::class, 'updateSettings'])->name('settings.update');
        Route::put('settings/costing', [BusinessSettingController::class, 'updateCosting'])->name('settings.costing');
        Route::post('settings/qris', [QrisController::class, 'store'])->name('settings.qris.store');
        Route::delete('settings/qris', [QrisController::class, 'destroy'])->name('settings.qris.destroy');
    });

    // Inventory
    Route::prefix('inventory')->name('inventory.')->group(function () {
        Route::get('/', [InventoryController::class, 'stock'])->name('stock');
        Route::get('card/{product}', [InventoryController::class, 'card'])->name('card');
        Route::get('movements', [InventoryController::class, 'movements'])->name('movements');
        Route::get('cost-history', [InventoryController::class, 'costHistory'])->name('cost-history');
        Route::get('serials', [SerialController::class, 'index'])->name('serials');
        Route::get('serials/available', [SerialController::class, 'available'])->name('serials.available');
        Route::get('serials/{serial}', [SerialController::class, 'show'])->name('serials.show');
        Route::get('analysis', [InventoryController::class, 'analysis'])->name('analysis');

        // Barang masuk (in) & keluar (out)
        Route::prefix('{direction}')->whereIn('direction', ['in', 'out'])->name('documents.')->group(function () {
            Route::get('/', [StockDocumentController::class, 'index'])->name('index');
            Route::get('create', [StockDocumentController::class, 'create'])->name('create');
            Route::post('/', [StockDocumentController::class, 'store'])->middleware('idempotent')->name('store');
            Route::get('{document}', [StockDocumentController::class, 'show'])->name('show');
            Route::get('{document}/edit', [StockDocumentController::class, 'edit'])->name('edit');
            Route::post('{document}', [StockDocumentController::class, 'update'])->middleware('idempotent')->name('update');
            Route::post('{document}/post', [StockDocumentController::class, 'post'])->middleware('idempotent')->name('post');
            Route::post('{document}/void', [StockDocumentController::class, 'void'])->middleware('idempotent')->name('void');
            Route::delete('{document}', [StockDocumentController::class, 'destroy'])->name('destroy');
        });

        Route::get('requests', [StockRequestController::class, 'index'])->name('requests.index');
        Route::post('requests', [StockRequestController::class, 'store'])->middleware('idempotent')->name('requests.store');
        Route::post('requests/{stockRequest}/{action}', [StockRequestController::class, 'action'])->whereIn('action', ['submit', 'approve', 'reject', 'cancel'])->middleware('idempotent')->name('requests.action');
        Route::get('transfers', [StockTransferController::class, 'index'])->name('transfers.index');
        Route::get('transfers/create', [StockTransferController::class, 'create'])->name('transfers.create');
        Route::post('transfers', [StockTransferController::class, 'store'])->middleware('idempotent')->name('transfers.store');
        Route::get('transfers/{transfer}', [StockTransferController::class, 'show'])->name('transfers.show');
        Route::get('transfers/{transfer}/edit', [StockTransferController::class, 'edit'])->name('transfers.edit');
        Route::put('transfers/{transfer}', [StockTransferController::class, 'update'])->name('transfers.update');
        Route::post('transfers/{transfer}/{action}', [StockTransferController::class, 'action'])
            ->whereIn('action', ['submit', 'approve', 'reject', 'cancel', 'ship', 'receive', 'reconcile'])->middleware('idempotent')->name('transfers.action');

        Route::get('opnames', [StockOpnameController::class, 'index'])->name('opnames.index');
        Route::post('opnames', [StockOpnameController::class, 'store'])->middleware('idempotent')->name('opnames.store');
        Route::get('opnames/{opname}', [StockOpnameController::class, 'show'])->name('opnames.show');
        Route::put('opnames/{opname}/counts', [StockOpnameController::class, 'saveCounts'])->name('opnames.counts');
        Route::post('opnames/{opname}/approve', [StockOpnameController::class, 'approve'])->middleware('idempotent')->name('opnames.approve');
        Route::post('opnames/{opname}/reject', [StockOpnameController::class, 'reject'])->name('opnames.reject');
        Route::delete('opnames/{opname}', [StockOpnameController::class, 'destroy'])->name('opnames.destroy');
    });

    Route::get('attachments/{attachment}', [AttachmentController::class, 'show'])->name('attachments.show');

    // POS (kasir)
    Route::get('pos', [PosController::class, 'index'])->name('pos');
    Route::post('pos/open', [PosController::class, 'open'])->middleware('idempotent')->name('pos.open');
    Route::post('pos/quote', [PosController::class, 'quote'])->middleware('throttle:240,1')->name('pos.quote');
    Route::post('pos/checkout', [PosController::class, 'checkout'])->middleware('idempotent')->name('pos.checkout');
    Route::post('pos/drawer-opened', [PosController::class, 'drawerOpened'])->middleware('throttle:60,1')->name('pos.drawer');
    Route::get('pos/held', [PosToolsController::class, 'held'])->name('pos.held');
    Route::post('pos/held', [PosToolsController::class, 'hold'])->name('pos.hold');
    Route::post('pos/held/{cart}/recall', [PosToolsController::class, 'recall'])->name('pos.recall');
    Route::get('pos/cash', [PosToolsController::class, 'cashOptions'])->name('pos.cash.options');
    Route::post('pos/cash', [PosToolsController::class, 'cash'])->middleware('idempotent')->name('pos.cash');
    Route::get('pos/transactions', [PosToolsController::class, 'transactions'])->name('pos.transactions');
    Route::get('pos/catalog', [PosController::class, 'catalog'])->name('pos.catalog');
    Route::get('pos/qris', [QrisController::class, 'generate'])->middleware('throttle:120,1')->name('pos.qris');
    Route::get('pos/qris-preview', [QrisController::class, 'preview'])->name('pos.qris.preview');
    Route::post('pos/offline-sync', [PosController::class, 'offlineSync'])->middleware('throttle:120,1')->name('pos.offline-sync');
    Route::get('pos/display', [PosController::class, 'display'])->name('pos.display');
    Route::get('pos/customers', [PosController::class, 'customers'])->name('pos.customers');
    Route::get('pos/sessions', [PosController::class, 'sessions'])->name('pos.sessions');
    Route::get('pos/terminals', [PosController::class, 'terminals'])->name('pos.terminals');
    Route::get('pos/sessions/{session}', [PosController::class, 'showSession'])->name('pos.sessions.show');
    Route::post('pos/sessions/{session}/close', [PosController::class, 'close'])->middleware('idempotent')->name('pos.close');

    // Penjualan
    Route::get('sales-returns', [ReturnListController::class, 'sales'])->name('sales-returns.index');
    Route::get('purchase-returns', [ReturnListController::class, 'purchases'])->name('purchase-returns.index');
    Route::get('sales', [SaleController::class, 'index'])->name('sales.index');
    Route::get('sales/create', [SaleController::class, 'create'])->name('sales.create');
    Route::post('sales', [SaleController::class, 'store'])->middleware('idempotent')->name('sales.store');
    Route::get('sales/{sale}', [SaleController::class, 'show'])->name('sales.show');
    Route::get('sales/{sale}/print', [SaleController::class, 'print'])->name('sales.print');
    Route::get('sales/{sale}/receipt-text', [SaleController::class, 'receiptText'])->name('sales.receipt-text');
    Route::post('sales/{sale}/void', [SaleController::class, 'void'])->middleware('idempotent')->name('sales.void');
    Route::post('sales/{sale}/pay', [SaleController::class, 'pay'])->middleware('idempotent')->name('sales.pay');
    Route::post('sales/{sale}/returns', [SaleController::class, 'storeReturn'])->middleware('idempotent')->name('sales.returns.store');
    Route::get('promotions', [PromotionController::class, 'index'])->name('promotions.index');
    Route::post('promotions', [PromotionController::class, 'store'])->name('promotions.store');
    Route::put('promotions/{promotion}', [PromotionController::class, 'store'])->name('promotions.update');
    Route::delete('promotions/{promotion}', [PromotionController::class, 'destroy'])->name('promotions.destroy');

    // Resi
    Route::get('receipts', [ReceiptController::class, 'index'])->name('receipts.index');
    Route::get('receipts/scan', [ReceiptController::class, 'scan'])->name('receipts.scan');
    Route::get('receipts/lookup', [ReceiptController::class, 'lookup'])->middleware('throttle:120,1')->name('receipts.lookup');
    Route::put('receipts/{receipt}/status', [ReceiptController::class, 'updateStatus'])->name('receipts.status');

    // Pembelian
    Route::prefix('purchases')->name('purchases.')->group(function () {
        Route::get('orders', [PurchaseController::class, 'orders'])->name('orders.index');
        Route::get('orders/create', [PurchaseController::class, 'createOrder'])->name('orders.create');
        Route::post('orders', [PurchaseController::class, 'storeOrder'])->middleware('idempotent')->name('orders.store');
        Route::get('orders/{order}', [PurchaseController::class, 'showOrder'])->name('orders.show');
        Route::get('orders/{order}/edit', [PurchaseController::class, 'editOrder'])->name('orders.edit');
        Route::put('orders/{order}', [PurchaseController::class, 'storeOrder'])->name('orders.update');
        Route::post('orders/{order}/approve', [PurchaseController::class, 'approveOrder'])->name('orders.approve');
        Route::post('orders/{order}/cancel', [PurchaseController::class, 'cancelOrder'])->name('orders.cancel');
        Route::get('receipts', [PurchaseController::class, 'receipts'])->name('receipts.index');
        Route::get('receipts/create', [PurchaseController::class, 'createReceipt'])->name('receipts.create');
        Route::post('receipts', [PurchaseController::class, 'storeReceipt'])->middleware('idempotent')->name('receipts.store');
        Route::post('receipts/{receipt}/void', [PurchaseController::class, 'voidReceipt'])->middleware('idempotent')->name('receipts.void');
        Route::get('invoices', [PurchaseController::class, 'invoices'])->name('invoices.index');
        Route::get('invoices/{invoice}', [PurchaseController::class, 'showInvoice'])->name('invoices.show');
        Route::post('invoices/{invoice}/pay', [PurchaseController::class, 'pay'])->middleware('idempotent')->name('invoices.pay');
        Route::post('invoices/{invoice}/returns', [PurchaseController::class, 'storeReturn'])->middleware('idempotent')->name('invoices.returns');
    });

    // Keuangan
    Route::get('notifications', NotificationController::class)->name('notifications');
    Route::prefix('finance')->name('finance.')->group(function () {
        Route::get('/', [FinanceController::class, 'index'])->name('index');
        Route::get('cash/{account}', [FinanceController::class, 'cashCard'])->name('cash');
        Route::get('vouchers', [FinanceController::class, 'vouchers'])->name('vouchers.index');
        Route::post('vouchers', [FinanceController::class, 'storeVoucher'])->middleware('idempotent')->name('vouchers.store');
        Route::get('vouchers/{voucher}', [FinanceController::class, 'showVoucher'])->name('vouchers.show');
        Route::post('vouchers/{voucher}/{action}', [FinanceController::class, 'voucherAction'])->whereIn('action', ['approve', 'reject', 'void'])->middleware('idempotent')->name('vouchers.action');
        Route::get('aging/{kind}', [FinanceController::class, 'aging'])->whereIn('kind', ['receivable', 'payable'])->name('aging');
    });
    Route::prefix('accounting')->name('accounting.')->group(function () {
        Route::get('accounts', [AccountingController::class, 'accounts'])->name('accounts');
        Route::post('accounts', [AccountingController::class, 'saveAccount'])->name('accounts.store');
        Route::put('accounts/{account}', [AccountingController::class, 'saveAccount'])->name('accounts.update');
        Route::get('journals', [AccountingController::class, 'journals'])->name('journals');
        Route::post('journals', [AccountingController::class, 'storeJournal'])->middleware('idempotent')->name('journals.store');
        Route::post('journals/{journal}/reverse', [AccountingController::class, 'reverseJournal'])->middleware('idempotent')->name('journals.reverse');
        Route::get('profit-loss', [AccountingController::class, 'profitLoss'])->name('profit-loss');
        Route::get('balance-sheet', [AccountingController::class, 'balanceSheet'])->name('balance-sheet');
        Route::get('trial-balance', [AccountingController::class, 'trialBalance'])->name('trial-balance');
        Route::get('ledger', [AccountingController::class, 'ledger'])->name('ledger');
        Route::get('cashflow', [AccountingController::class, 'cashflow'])->name('cashflow');
        Route::get('tax', [AccountingController::class, 'tax'])->name('tax');
        Route::get('closing', [AccountingController::class, 'closing'])->name('closing');
        Route::post('closing', [AccountingController::class, 'close'])->name('closing.store');
    });

    // Penawaran, Sales Order, Pengiriman
    Route::get('sales-docs/{kind}', [SalesOrderController::class, 'index'])->whereIn('kind', ['quotations', 'orders'])->name('sales-orders.index');
    Route::get('sales-docs/{kind}/create', [SalesOrderController::class, 'form'])->whereIn('kind', ['quotations', 'orders'])->name('sales-orders.create');
    Route::post('sales-docs/{kind}', [SalesOrderController::class, 'store'])->whereIn('kind', ['quotations', 'orders'])->middleware('idempotent')->name('sales-orders.store');
    Route::get('sales-orders/{order}', [SalesOrderController::class, 'show'])->name('sales-orders.show');
    Route::get('sales-orders/{order}/edit', [SalesOrderController::class, 'form'])->name('sales-orders.edit');
    Route::put('sales-orders/{order}', [SalesOrderController::class, 'store'])->name('sales-orders.update');
    Route::post('sales-orders/{order}/deliver', [SalesOrderController::class, 'deliver'])->middleware('idempotent')->name('sales-orders.deliver');
    Route::post('sales-orders/{order}/{action}', [SalesOrderController::class, 'action'])->whereIn('action', ['send', 'reject', 'convert', 'cancel', 'approve'])->middleware('idempotent')->name('sales-orders.action');
    Route::get('deliveries', [SalesOrderController::class, 'deliveries'])->name('deliveries.index');
    Route::get('deliveries/{delivery}', [SalesOrderController::class, 'showDelivery'])->name('deliveries.show');
    Route::post('deliveries/{delivery}/invoice', [SalesOrderController::class, 'invoiceDelivery'])->middleware('idempotent')->name('deliveries.invoice');
    Route::post('deliveries/{delivery}/void', [SalesOrderController::class, 'voidDelivery'])->middleware('idempotent')->name('deliveries.void');
    Route::get('print/{type}/{id}', [SalesOrderController::class, 'print'])->whereIn('type', ['order', 'delivery'])->name('sales-docs.print');

    // Uang muka
    // Penerimaan piutang & pembayaran hutang banyak faktur sekaligus
    foreach (['receipts' => 'receivable', 'payments' => 'payable'] as $path => $kind) {
        Route::get("finance/{$path}", [PaymentBatchController::class, 'index'])->defaults('type', $kind)->name("payment-batches.{$kind}");
        Route::get("finance/{$path}/invoices", [PaymentBatchController::class, 'invoices'])->defaults('type', $kind)->name("payment-batches.{$kind}.invoices");
        Route::post("finance/{$path}", [PaymentBatchController::class, 'store'])->defaults('type', $kind)->middleware('idempotent')->name("payment-batches.{$kind}.store");
    }
    Route::get('finance/down-payments', [DownPaymentController::class, 'index'])->name('down-payments.index');
    Route::post('finance/down-payments', [DownPaymentController::class, 'store'])->middleware('idempotent')->name('down-payments.store');
    Route::get('finance/down-payments/{downPayment}/invoices', [DownPaymentController::class, 'openInvoices'])->name('down-payments.invoices');
    Route::post('finance/down-payments/{downPayment}/apply', [DownPaymentController::class, 'apply'])->middleware('idempotent')->name('down-payments.apply');
    Route::post('finance/down-payments/{downPayment}/void', [DownPaymentController::class, 'void'])->name('down-payments.void');

    // Aset tetap
    Route::get('finance/assets', [FixedAssetController::class, 'index'])->name('assets.index');
    Route::post('finance/assets', [FixedAssetController::class, 'store'])->middleware('idempotent')->name('assets.store');
    Route::post('finance/assets/depreciate', [FixedAssetController::class, 'depreciate'])->name('assets.depreciate');
    Route::get('finance/assets/{asset}', [FixedAssetController::class, 'show'])->name('assets.show');
    Route::post('finance/assets/{asset}/dispose', [FixedAssetController::class, 'dispose'])->name('assets.dispose');

    // Transaksi berulang, cek/giro, rekonsiliasi bank, nota potong
    Route::get('finance/recurring', [RecurringController::class, 'index'])->name('recurring.index');
    Route::post('finance/recurring', [RecurringController::class, 'store'])->name('recurring.store');
    Route::put('finance/recurring/{recurring}', [RecurringController::class, 'store'])->name('recurring.update');
    Route::post('finance/recurring/{recurring}/toggle', [RecurringController::class, 'toggle'])->name('recurring.toggle');
    Route::post('finance/recurring/{recurring}/run', [RecurringController::class, 'run'])->middleware('idempotent')->name('recurring.run');
    Route::delete('finance/recurring/{recurring}', [RecurringController::class, 'destroy'])->name('recurring.destroy');
    Route::get('finance/giros', [GiroController::class, 'index'])->name('giros.index');
    Route::get('finance/giros/invoices', [GiroController::class, 'invoices'])->name('giros.invoices');
    Route::post('finance/giros', [GiroController::class, 'store'])->middleware('idempotent')->name('giros.store');
    Route::post('finance/giros/{giro}/{action}', [GiroController::class, 'action'])->whereIn('action', ['clear', 'bounce', 'void'])->middleware('idempotent')->name('giros.action');
    Route::get('finance/reconciliations', [BankReconciliationController::class, 'index'])->name('reconciliations.index');
    Route::post('finance/reconciliations', [BankReconciliationController::class, 'store'])->name('reconciliations.store');
    Route::get('finance/reconciliations/{reconciliation}', [BankReconciliationController::class, 'show'])->name('reconciliations.show');
    Route::put('finance/reconciliations/{reconciliation}', [BankReconciliationController::class, 'update'])->name('reconciliations.update');
    Route::post('finance/reconciliations/{reconciliation}/adjust', [BankReconciliationController::class, 'adjust'])->middleware('idempotent')->name('reconciliations.adjust');
    Route::post('finance/reconciliations/{reconciliation}/complete', [BankReconciliationController::class, 'complete'])->name('reconciliations.complete');
    Route::post('finance/reconciliations/{reconciliation}/reopen', [BankReconciliationController::class, 'reopen'])->name('reconciliations.reopen');
    Route::delete('finance/reconciliations/{reconciliation}', [BankReconciliationController::class, 'destroy'])->name('reconciliations.destroy');
    Route::get('finance/notes', [AdjustmentNoteController::class, 'index'])->name('adjustment-notes.index');
    Route::post('finance/notes', [AdjustmentNoteController::class, 'store'])->middleware('idempotent')->name('adjustment-notes.store');
    Route::post('finance/notes/{note}/void', [AdjustmentNoteController::class, 'void'])->middleware('idempotent')->name('adjustment-notes.void');

    // Permintaan pembelian & konsinyasi
    Route::get('purchases/requests', [PurchaseRequestController::class, 'index'])->name('purchase-requests.index');
    Route::get('purchases/requests/create', [PurchaseRequestController::class, 'form'])->name('purchase-requests.create');
    Route::post('purchases/requests', [PurchaseRequestController::class, 'store'])->middleware('idempotent')->name('purchase-requests.store');
    Route::get('purchases/requests/{purchaseRequest}', [PurchaseRequestController::class, 'show'])->name('purchase-requests.show');
    Route::get('purchases/requests/{purchaseRequest}/edit', [PurchaseRequestController::class, 'form'])->name('purchase-requests.edit');
    Route::put('purchases/requests/{purchaseRequest}', [PurchaseRequestController::class, 'store'])->name('purchase-requests.update');
    Route::post('purchases/requests/{purchaseRequest}/{action}', [PurchaseRequestController::class, 'action'])->middleware('idempotent')->name('purchase-requests.action');
    Route::get('purchases/consignments', [ConsignmentController::class, 'index'])->name('consignments.index');
    Route::post('purchases/consignments/{type}', [ConsignmentController::class, 'store'])->whereIn('type', ['receipt', 'return', 'settlement'])->middleware('idempotent')->name('consignments.store');

    // Produksi
    Route::get('production/boms', [ProductionController::class, 'boms'])->name('boms.index');
    Route::post('production/boms', [ProductionController::class, 'saveBom'])->name('boms.store');
    Route::put('production/boms/{bom}', [ProductionController::class, 'saveBom'])->name('boms.update');
    Route::get('production', [ProductionController::class, 'index'])->name('productions.index');
    Route::post('production', [ProductionController::class, 'store'])->middleware('idempotent')->name('productions.store');
    Route::get('production/{production}', [ProductionController::class, 'show'])->name('productions.show');
    Route::post('production/{production}/{action}', [ProductionController::class, 'action'])->whereIn('action', ['post', 'void'])->middleware('idempotent')->name('productions.action');

    // Bukti transaksi
    Route::get('proofs', [ProofController::class, 'index'])->name('proofs.index');
    Route::post('proofs', [ProofController::class, 'store'])->middleware('throttle:30,1')->name('proofs.store');
    Route::get('proofs/status', [ProofController::class, 'status'])->name('proofs.status');
    Route::get('proofs/{proof}', [ProofController::class, 'show'])->name('proofs.show');
    Route::get('proofs/{proof}/image/{variant?}', [ProofController::class, 'image'])->whereIn('variant', ['view', 'original'])->name('proofs.image');
    Route::post('proofs/{proof}/confirm', [ProofController::class, 'confirm'])->name('proofs.confirm');
    Route::post('proofs/{proof}/reject', [ProofController::class, 'reject'])->name('proofs.reject');
    Route::post('proofs/{proof}/link', [ProofController::class, 'link'])->name('proofs.link');
    Route::post('proofs/{proof}/unlink', [ProofController::class, 'unlink'])->name('proofs.unlink');
    Route::post('proofs/{proof}/reprocess', [ProofController::class, 'reprocess'])->middleware('throttle:10,1')->name('proofs.reprocess');

    // Pusat laporan
    Route::get('realtime', RealtimeController::class)->middleware('throttle:120,1')->name('realtime');
    Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('query', [QueryController::class, 'index'])->name('query.index');
    Route::post('query/run', [QueryController::class, 'run'])->middleware('throttle:60,1')->name('query.run');
    Route::get('query/export/{format}', [QueryController::class, 'export'])->middleware('throttle:30,1')->name('query.export');
    Route::post('query/saved', [QueryController::class, 'store'])->name('query.saved.store');
    Route::delete('query/saved/{savedQuery}', [QueryController::class, 'destroy'])->name('query.saved.destroy');
    Route::get('reports/{key}', [ReportController::class, 'show'])->where('key', '[a-z0-9-]+')->name('reports.show');
    Route::get('reports/{key}/export/{format}', [ReportController::class, 'export'])->where('key', '[a-z0-9-]+')->middleware('throttle:30,1')->name('reports.export');

    Route::get('products-labels', fn () => Inertia::render('products/labels', [
        'papers' => LabelPaper::where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'type', 'label_width', 'label_height', 'columns', 'gap', 'margin']),
        'can' => ['manage_papers' => Gate::allows('master.manage')],
    ]))->middleware('can:product.view')->name('products.labels');
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
