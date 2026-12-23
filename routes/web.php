<?php

/*
 * Route registry of contracts/actions.json. Each route carries its contract
 * permission string through the perm middleware (or auth/guest/public);
 * FT-CONTRACT-01 compares this file's result with the contract.
 */

use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\BackupController;
use App\Http\Controllers\Admin\BackupKeyController;
use App\Http\Controllers\Admin\BackupTransferController;
use App\Http\Controllers\Admin\BackupUploadController;
use App\Http\Controllers\Admin\OutletController;
use App\Http\Controllers\Admin\PaymentMethodController;
use App\Http\Controllers\Admin\RecoveryController;
use App\Http\Controllers\Admin\UnitController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Approvals\ApprovalController;
use App\Http\Controllers\Auth\RequiredPasswordController;
use App\Http\Controllers\BrandLogoController;
use App\Http\Controllers\Catalog\CatalogController;
use App\Http\Controllers\Catalog\CategoryController;
use App\Http\Controllers\Catalog\ProductController;
use App\Http\Controllers\Catalog\ProductImportController;
use App\Http\Controllers\Catalog\ProductLabelController;
use App\Http\Controllers\Catalog\ProductPhotoController;
use App\Http\Controllers\Catalog\ProductQuickController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\Pos\CheckoutController;
use App\Http\Controllers\Pos\PosController;
use App\Http\Controllers\RecoveryStatusController;
use App\Http\Controllers\Reports\DashboardController;
use App\Http\Controllers\Reports\ReportController;
use App\Http\Controllers\Sales\SaleController;
use App\Http\Controllers\Sales\SaleReturnController;
use App\Http\Controllers\Sales\SaleVoidController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\Settings\DeviceController;
use App\Http\Controllers\Shifts\CashMovementController;
use App\Http\Controllers\Shifts\ShiftCloseController;
use App\Http\Controllers\Shifts\ShiftController;
use App\Http\Controllers\Stock\ReceiptCancelController;
use App\Http\Controllers\Stock\StockController;
use App\Http\Controllers\Stock\StockCorrectionController;
use App\Http\Controllers\Stock\StockCountController;
use App\Http\Controllers\Stock\StockCountLineController;
use App\Http\Controllers\Stock\StockDocumentController;
use App\Http\Controllers\Stock\StockIssueController;
use App\Http\Controllers\Stock\StockReceiveController;
use App\Http\Controllers\VersionController;
use Illuminate\Support\Facades\Route;

Route::get('/version', VersionController::class)->name('version');
Route::get('/media/brand/{variant}', BrandLogoController::class)
    ->whereIn('variant', ['lockup', 'mark'])->withoutMiddleware(['web'])->name('brand.logo');

// The progress page of a recovery (docs/09 §9 step 6): public, outside the web group, because it must work while the
// database and the sessions are being replaced.
Route::get('/pemulihan', RecoveryStatusController::class)->withoutMiddleware(['web'])->name('recovery.status');

Route::middleware('auth')->group(function () {
    Route::get('/', LandingController::class)->name('landing');

    Route::get('/password/required', [RequiredPasswordController::class, 'edit'])->name('password.required.edit');
    Route::put('/password/required', [RequiredPasswordController::class, 'update'])
        ->middleware('throttle:6,1')->name('password.required.update');

    Route::get('/search', SearchController::class)->middleware('throttle:search')->name('search');

    Route::get('/admin', AdminController::class)->middleware('perm:settings.manage|users.manage|audit.view')->name('admin.index');

    // Catalog (VS2).
    Route::get('/catalog', [CatalogController::class, 'index'])->middleware('perm:pos.sell|stock.view|products.view')->name('catalog.index');
    Route::get('/catalog/lookup', [CatalogController::class, 'lookup'])->middleware(['perm:pos.sell|stock.view|products.view', 'throttle:search'])->name('catalog.lookup');
    Route::get('/media/products/{file}', ProductPhotoController::class)->name('products.photo');
    Route::get('/products', [ProductController::class, 'index'])->middleware('perm:products.view')->name('products.index');
    // CAP-11: quick registration; the perm string is the contract's, a Kasir passes it through the approval path.
    Route::post('/products/quick', ProductQuickController::class)->middleware('perm:products.manage|approval:products.quick_register')->name('products.quick-store');
    // CAP-16: label print view (the dialog of the product form); CAP-12: product import (SCR-IMPORT).
    Route::get('/products/{product}/labels', [ProductLabelController::class, 'show'])->whereNumber('product')->middleware('perm:products.view')->name('products.labels');
    Route::middleware('perm:products.import')->group(function () {
        Route::get('/products/import', [ProductImportController::class, 'create'])->name('products.import.create');
        Route::get('/products/import/template', [ProductImportController::class, 'template'])->name('products.import.template');
        Route::post('/products/import/preview', [ProductImportController::class, 'preview'])->middleware('throttle:30,1')->name('products.import.preview');
        Route::post('/products/import', [ProductImportController::class, 'store'])->name('products.import.store');
    });
    Route::middleware('perm:products.manage')->group(function () {
        Route::get('/products/create', [ProductController::class, 'create'])->name('products.create');
        Route::post('/products', [ProductController::class, 'store'])->name('products.store');
        Route::get('/products/{product}/edit', [ProductController::class, 'edit'])->name('products.edit');
        Route::put('/products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::post('/products/{product}/toggle', [ProductController::class, 'toggle'])->name('products.toggle');
    });
    Route::middleware('perm:categories.manage')->group(function () {
        Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
        Route::put('/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
        Route::post('/categories/{category}/toggle', [CategoryController::class, 'toggle'])->name('categories.toggle');
    });

    // Selling (VS3).
    Route::middleware('perm:pos.sell')->group(function () {
        Route::get('/pos', [PosController::class, 'index'])->name('pos.index');
        Route::post('/pos/checkout', [CheckoutController::class, 'store'])->name('pos.checkout');
        Route::get('/pos/checkout/{clientUuid}', [CheckoutController::class, 'status'])->name('pos.checkout.status');
    });
    Route::post('/approvals', [ApprovalController::class, 'store'])->middleware('throttle:approvals')->name('approvals.store');
    Route::post('/shifts', [ShiftController::class, 'store'])->middleware('perm:shift.own')->name('shifts.store');
    Route::middleware('perm:shift.own|shift.manage')->group(function () {
        Route::get('/shifts', [ShiftController::class, 'index'])->name('shifts.index');
        Route::get('/shifts/{shift}', [ShiftController::class, 'show'])->whereNumber('shift')->name('shifts.show');
        Route::get('/shifts/{shift}/print', [ShiftController::class, 'print'])->whereNumber('shift')->name('shifts.print');
        Route::get('/shifts/{shift}/close', [ShiftCloseController::class, 'edit'])->whereNumber('shift')->name('shifts.close.edit');
        Route::post('/shifts/{shift}/count', [ShiftCloseController::class, 'count'])->whereNumber('shift')->name('shifts.count');
        Route::post('/shifts/{shift}/resume', [ShiftCloseController::class, 'resume'])->whereNumber('shift')->name('shifts.resume');
        Route::post('/shifts/{shift}/close', [ShiftCloseController::class, 'close'])->whereNumber('shift')->name('shifts.close');
    });
    Route::post('/shifts/{shift}/cash-movements', [CashMovementController::class, 'store'])->whereNumber('shift')->middleware('perm:shift.own')->name('shifts.cash-movements.store');
    // Sales (VS3 receipt, VS7 list, detail, void and returns). R-VIEW is applied in the controllers.
    Route::middleware('perm:pos.sell|sales.view_all')->group(function () {
        Route::get('/sales', [SaleController::class, 'index'])->name('sales.index');
        Route::get('/sales/{number}', [SaleController::class, 'show'])->name('sales.show');
        Route::get('/sales/{number}/receipt', [SaleController::class, 'receipt'])->name('sales.receipt');
        Route::get('/returns/{number}/receipt', [SaleReturnController::class, 'receipt'])->name('returns.receipt');
    });
    Route::post('/sales/{number}/void', SaleVoidController::class)->middleware('perm:sales.void|approval:sales.void')->name('sales.void');
    Route::middleware('perm:sales.return|approval:sales.return')->group(function () {
        Route::get('/sales/{number}/return', [SaleReturnController::class, 'create'])->name('sales.returns.create');
        Route::post('/sales/{number}/returns', [SaleReturnController::class, 'store'])->name('sales.returns.store');
    });

    // Stock (VS4): balances, stock card, receiving and documents.
    Route::middleware('perm:stock.view')->group(function () {
        Route::get('/stock', [StockController::class, 'index'])->name('stock.index');
        Route::get('/stock/items/{product}', [StockController::class, 'item'])->name('stock.items.show');
        Route::get('/stock/documents', [StockDocumentController::class, 'index'])->name('stock.documents.index');
        Route::get('/stock/documents/{number}', [StockDocumentController::class, 'show'])->name('stock.documents.show');
    });
    Route::middleware('perm:stock.receive')->group(function () {
        Route::get('/stock/receive', [StockReceiveController::class, 'create'])->name('stock.receive.create');
        Route::post('/stock/receive', [StockReceiveController::class, 'store'])->name('stock.receive.store');
    });
    // KASIR-GAP-002: cancelling a receipt needs the Owner (directly or by PIN approval).
    Route::post('/stock/documents/{number}/cancel', ReceiptCancelController::class)->middleware('perm:stock.receive_cancel|approval:stock.receive_cancel')->name('stock.documents.cancel');
    // Issue and count (VS8).
    Route::middleware('perm:stock.issue')->group(function () {
        Route::get('/stock/issue', [StockIssueController::class, 'create'])->name('stock.issue.create');
        Route::post('/stock/issue', [StockIssueController::class, 'store'])->name('stock.issue.store');
    });
    Route::middleware('perm:stock.count')->group(function () {
        Route::get('/stock/counts', [StockCountController::class, 'index'])->name('stock.counts.index');
        Route::post('/stock/counts', [StockCountController::class, 'store'])->name('stock.counts.store');
        Route::get('/stock/counts/{count}', [StockCountController::class, 'show'])->whereNumber('count')->name('stock.counts.show');
        Route::put('/stock/counts/{count}/lines', [StockCountLineController::class, 'upsert'])->whereNumber('count')->name('stock.counts.lines.upsert');
        Route::delete('/stock/counts/{count}/lines/{line}', [StockCountLineController::class, 'destroy'])->whereNumber(['count', 'line'])->name('stock.counts.lines.destroy');
        Route::post('/stock/counts/{count}/cancel', [StockCountController::class, 'cancel'])->whereNumber('count')->name('stock.counts.cancel');
    });
    // CAP-42 (P2): the one-line correction of a flagged Kasir line, posted in the same commit.
    Route::post('/stock/corrections', StockCorrectionController::class)->middleware('perm:stock.count+stock.count_post')->name('stock.corrections.store');
    Route::post('/stock/counts/{count}/review', [StockCountController::class, 'review'])->whereNumber('count')->middleware('perm:stock.count_post')->name('stock.counts.review');
    Route::post('/stock/counts/{count}/post', [StockCountController::class, 'post'])->whereNumber('count')->middleware('perm:stock.count_post')->name('stock.counts.post');

    // Beranda and reports (VS9).
    Route::middleware('perm:reports.view')->group(function () {
        Route::get('/dashboard', DashboardController::class)->name('dashboard');
        Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('/reports/export', [ReportController::class, 'export'])->name('reports.export');
    });

    // Administration and device (VS10): outlet and receipt, payment methods, units, the audit log (R2) and this device.
    Route::middleware('perm:settings.manage')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/outlet', [OutletController::class, 'edit'])->name('outlet.edit');
        Route::put('/outlet', [OutletController::class, 'update'])->name('outlet.update');
        Route::get('/payment-methods', [PaymentMethodController::class, 'index'])->name('payment-methods.index');
        Route::post('/payment-methods', [PaymentMethodController::class, 'store'])->name('payment-methods.store');
        Route::put('/payment-methods/{method}', [PaymentMethodController::class, 'update'])->whereNumber('method')->name('payment-methods.update');
        Route::post('/payment-methods/{method}/toggle', [PaymentMethodController::class, 'toggle'])->whereNumber('method')->name('payment-methods.toggle');
        Route::get('/units', [UnitController::class, 'index'])->name('units.index');
        Route::post('/units', [UnitController::class, 'store'])->name('units.store');
        Route::put('/units/{unit}', [UnitController::class, 'update'])->whereNumber('unit')->name('units.update');
    });
    Route::get('/admin/audit', AuditController::class)->middleware('perm:audit.view')->name('admin.audit.index');

    // Backup & pemulihan (VS12, docs/09 §7, §11): Owner only. The key page needs a recent password confirmation;
    // the download needs a signed URL and the Owner session.
    Route::middleware('perm:backup.manage')->prefix('admin/backup')->name('admin.backup.')->group(function () {
        Route::get('/', [BackupController::class, 'index'])->name('index');
        Route::post('/', [BackupController::class, 'store'])->name('store');
        Route::middleware('password.confirm')->group(function () {
            Route::get('/key', [BackupKeyController::class, 'edit'])->name('key.edit');
            Route::post('/key', [BackupKeyController::class, 'store'])->name('key.store');
        });
        Route::post('/{run}/link', [BackupController::class, 'link'])->whereUuid('run')->middleware('throttle:30,1')->name('link');
        Route::get('/{run}/download', [BackupController::class, 'download'])->whereUuid('run')->middleware('signed:relative')->name('download');
        Route::post('/{run}/transfers', [BackupTransferController::class, 'store'])->whereUuid('run')->name('transfers.store');

        // A package from a drive, uploaded in resumable chunks (docs/09 §9): the fixed segments above never clash with these.
        Route::post('/uploads', [BackupUploadController::class, 'store'])->middleware('throttle:30,1')->name('uploads.store');
        Route::put('/uploads/{upload}/chunks/{index}', [BackupUploadController::class, 'chunk'])
            ->whereUuid('upload')->whereNumber('index')->middleware('throttle:600,1')->name('uploads.chunk');
        Route::post('/uploads/{upload}/complete', [BackupUploadController::class, 'complete'])
            ->whereUuid('upload')->middleware('throttle:30,1')->name('uploads.complete');
    });

    // Recovery (docs/09 §9, §9.1): Owner only. A request needs a recent password; confirming it, within five minutes.
    Route::middleware('perm:backup.manage')->prefix('admin/recovery')->name('admin.recovery.')->group(function () {
        Route::post('/', [RecoveryController::class, 'store'])->middleware(['password.confirm', 'throttle:20,1'])->name('store');
        Route::get('/{request}', [RecoveryController::class, 'show'])->whereUuid('request')->name('show');
        Route::post('/{request}/confirm', [RecoveryController::class, 'confirm'])
            ->whereUuid('request')->middleware('password.confirm:password.confirm,'.RecoveryController::PASSWORD_SECONDS)->name('confirm');
        Route::post('/{request}/cancel', [RecoveryController::class, 'cancel'])->whereUuid('request')->name('cancel');
    });
    Route::get('/settings/device', [DeviceController::class, 'edit'])->name('device.test');
    Route::get('/settings/device/test-receipt', [DeviceController::class, 'testReceipt'])->name('device.test-receipt');

    // R2: users are managed by the Owner alone (users.manage is owner-only in permissions.json).
    Route::middleware('perm:users.manage')->prefix('admin/users')->name('admin.users.')->group(function () {
        Route::get('/', [UserController::class, 'index'])->name('index');
        Route::get('/create', [UserController::class, 'create'])->name('create');
        Route::post('/', [UserController::class, 'store'])->name('store');
        Route::get('/{user}/edit', [UserController::class, 'edit'])->name('edit');
        Route::put('/{user}', [UserController::class, 'update'])->name('update');
        Route::post('/{user}/reset-password', [UserController::class, 'resetPassword'])->name('reset-password');
        Route::post('/{user}/toggle', [UserController::class, 'toggle'])->name('toggle');
    });
});

require __DIR__.'/auth.php';
require __DIR__.'/settings.php';
