<?php

use App\Http\Controllers\AboutPageController;
use App\Http\Controllers\Admin\AllergyController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\BannerController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\EnquiryController;
use App\Http\Controllers\Admin\GalleryController;
use App\Http\Controllers\Admin\GatewaySettingController;
use App\Http\Controllers\Admin\GeneralSettingController;
use App\Http\Controllers\Admin\InventoryController;
use App\Http\Controllers\Admin\InventoryDashboardController;
use App\Http\Controllers\Admin\WarehouseController;
use App\Http\Controllers\Admin\StockCountController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\PaymentReportController;
use App\Http\Controllers\Admin\PasswordVaultController;
use App\Http\Controllers\Admin\PosController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\ProductImportController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Middleware\AdminAccess;
use App\Http\Middleware\PasswordVaultHeaders;
use App\Http\Middleware\SuperAdminOnly;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login', [AuthController::class, 'store'])->middleware('throttle:10,1')->name('login.store');
    Route::middleware(['auth', 'auth.session', AdminAccess::class])->group(function () {
        Route::middleware([SuperAdminOnly::class, PasswordVaultHeaders::class])->prefix('password-vault')->name('password-vault.')->group(function () {
            Route::get('/', [PasswordVaultController::class, 'index'])->name('index');
            Route::post('/setup', [PasswordVaultController::class, 'setup'])->middleware('throttle:6,10,password-vault-unlock')->block(10, 10)->name('setup');
            Route::post('/unlock', [PasswordVaultController::class, 'unlock'])->middleware('throttle:6,10,password-vault-unlock')->block(10, 10)->name('unlock');
            Route::post('/recovery-key', [PasswordVaultController::class, 'enrollRecovery'])->middleware('throttle:6,10,password-vault-unlock')->block(10, 10)->name('enrollRecovery');
            Route::post('/recover', [PasswordVaultController::class, 'recover'])->middleware('throttle:6,10,password-vault-unlock')->block(10, 10)->name('recover');
            Route::post('/lock', [PasswordVaultController::class, 'lock'])->block(10, 10)->name('lock');
            Route::get('/entries/create', [PasswordVaultController::class, 'create'])->name('create');
            Route::post('/entries', [PasswordVaultController::class, 'store'])->name('store');
            Route::get('/entries/{entry}/edit', [PasswordVaultController::class, 'edit'])->whereUuid('entry')->name('edit');
            Route::patch('/entries/{entry}', [PasswordVaultController::class, 'update'])->whereUuid('entry')->name('update');
            Route::post('/entries/{entry}/reveal', [PasswordVaultController::class, 'reveal'])->whereUuid('entry')->block(10, 10)->name('reveal');
            Route::delete('/entries/{entry}', [PasswordVaultController::class, 'destroy'])->whereUuid('entry')->name('destroy');
        });
        Route::middleware(AdminAccess::class.':settings.manage')->prefix('content/{kind}')->where(['kind'=>'policies|departments|jobs'])->name('content.')->group(function(){
            Route::get('/',[\App\Http\Controllers\Admin\ContentController::class,'index'])->name('index');
            Route::put('/page-settings',[\App\Http\Controllers\Admin\ContentController::class,'page'])->name('page');
            Route::get('/create',[\App\Http\Controllers\Admin\ContentController::class,'create'])->name('create');
            Route::post('/',[\App\Http\Controllers\Admin\ContentController::class,'store'])->name('store');
            Route::get('/{id}/edit',[\App\Http\Controllers\Admin\ContentController::class,'edit'])->name('edit');
            Route::put('/{id}',[\App\Http\Controllers\Admin\ContentController::class,'update'])->name('update');
            Route::delete('/{id}',[\App\Http\Controllers\Admin\ContentController::class,'destroy'])->name('destroy');
        });

Route::middleware(AdminAccess::class.':catalogue.manage')->group(function(){
Route::get('/catalogue/{page}/preview',[\App\Http\Controllers\CatalogueBookController::class,'preview'])->name('catalogue.preview');
Route::resource('catalogue',\App\Http\Controllers\CatalogueBookController::class)->except('show')->parameters(['catalogue'=>'page']);
});
        Route::middleware(AdminAccess::class.':gallery.manage')->group(function () {
            Route::resource('gallery', GalleryController::class)->except('show')->parameters(['gallery' => 'event']);
            Route::delete('/gallery/{event}/photos/{photo}', [GalleryController::class, 'removePhoto'])->name('gallery.photos.remove');
        });
        Route::middleware(AdminAccess::class.':enquiries.manage')->group(function () {
            $support = \App\Http\Controllers\SupportTicketController::class;
            Route::get('/support-tickets', [$support, 'index'])->name('support.index');
            Route::get('/support-tickets/{ticket}', [$support, 'show'])->whereNumber('ticket')->name('support.show');
            Route::post('/support-tickets/{ticket}/reply', [$support, 'reply'])->whereNumber('ticket')->middleware('throttle:30,1')->name('support.reply');
            Route::patch('/support-tickets/{ticket}', [$support, 'status'])->whereNumber('ticket')->name('support.status');
            Route::get('/enquiries', [EnquiryController::class, 'index'])->name('enquiries.index');
            Route::get('/enquiries/{enquiry}', [EnquiryController::class, 'show'])->name('enquiries.show');
            Route::patch('/enquiries/{enquiry}', [EnquiryController::class, 'update'])->name('enquiries.update');
        });
        Route::middleware(AdminAccess::class.':payments.manage')->group(function () {
            $invoicePayments = \App\Http\Controllers\InvoicePaymentController::class;
            Route::get('/invoice-payments', [$invoicePayments, 'adminIndex'])->name('invoice-payments.index');
            Route::get('/invoice-payments/{invoicePayment:reference}', [$invoicePayments, 'adminShow'])->name('invoice-payments.show');
            Route::post('/invoice-payments/{invoicePayment:reference}/check', [$invoicePayments, 'adminCheck'])->middleware('throttle:20,1')->name('invoice-payments.check');
        });
        Route::middleware(AdminAccess::class.':customers.manage')->prefix('profile-requests')->name('profile-requests.')->group(function () {
            $profiles = \App\Http\Controllers\Admin\CustomerProfileRequestController::class;
            Route::get('/', [$profiles, 'index'])->name('index');
            Route::get('/{change}', [$profiles, 'show'])->whereNumber('change')->name('show');
            Route::patch('/{change}', [$profiles, 'review'])->whereNumber('change')->name('review');
        });
        Route::middleware(AdminAccess::class.':credit-applications.manage')->prefix('credit-applications')->name('credit-applications.')->group(function () {
            $credits = \App\Http\Controllers\Admin\CreditApplicationController::class;
            Route::get('/', [$credits, 'index'])->name('index');
            Route::post('/invite', [$credits, 'invite'])->middleware('throttle:12,1,credit-application-invite')->name('invite');
            Route::get('/{application}', [$credits, 'show'])->whereNumber('application')->name('show');
            Route::get('/{application}/document', [$credits, 'document'])->whereNumber('application')->name('document');
            Route::patch('/{application}', [$credits, 'review'])->whereNumber('application')->name('review');

            Route::middleware(\App\Http\Middleware\SuperAdminOnly::class)->prefix('templates')->name('templates.')->group(function () {
                $templates = \App\Http\Controllers\Admin\CreditApplicationTemplateController::class;
                Route::get('/', [$templates, 'index'])->name('index');
                Route::get('/create', [$templates, 'create'])->name('create');
                Route::post('/', [$templates, 'save'])->name('store');
                Route::get('/{template}', [$templates, 'show'])->whereNumber('template')->name('show');
                Route::get('/{template}/edit', [$templates, 'edit'])->whereNumber('template')->name('edit');
                Route::put('/{template}', [$templates, 'save'])->whereNumber('template')->name('update');
                Route::post('/{template}/publish', [$templates, 'publish'])->whereNumber('template')->name('publish');
                Route::post('/{template}/retire', [$templates, 'retire'])->whereNumber('template')->name('retire');
            });
        });
        Route::middleware(AdminAccess::class.':pos.manage')->prefix('pos')->name('pos.')->group(function () {
            Route::get('/', [PosController::class, 'index'])->name('index');
            Route::middleware(\App\Http\Middleware\SuperAdminOnly::class)->prefix('drafts')->name('drafts.')->group(function () {
                $drafts=\App\Http\Controllers\Admin\PosDraftController::class;
                Route::get('/',[$drafts,'index'])->name('index');
                Route::post('/',[$drafts,'save'])->name('save');
                Route::get('/{draft}',[$drafts,'show'])->name('show');
                Route::get('/{draft}/receipt',[$drafts,'receipt'])->name('receipt');
                Route::delete('/{draft}',[$drafts,'destroy'])->name('destroy');
            });
            Route::post('/customers', [PosController::class, 'customer'])->middleware('throttle:20,1')->name('customer');
            Route::get('/customer-summary', [PosController::class, 'customerSummary'])->name('customer-summary');
            Route::get('/orders', [PosController::class, 'orders'])->name('orders');
            Route::post('/orders/{order}/handover', [PosController::class, 'handover'])->name('handover');
            Route::get('/orders/{order}/delivery-form', [OrderController::class, 'posDeliveryForm'])->name('delivery-form');
            Route::get('/orders/{order}', [PosController::class, 'order'])->name('order');
            Route::get('/products', [PosController::class, 'products'])->name('products');
            Route::get('/recommendations', [PosController::class, 'recommendations'])->name('recommendations');
            Route::get('/products/{product}', [PosController::class, 'product'])->name('product');
            Route::get('/media/{product}/{media}', [ProductController::class, 'media'])->name('media');
            Route::post('/delivery-options', [\App\Http\Controllers\DeliveryQuoteController::class, 'options'])->name('delivery-options');
            Route::post('/quote', [PosController::class, 'quote'])->name('quote');
            Route::post('/sales', [PosController::class, 'store'])->block(10, 10)->name('store');
            Route::get('/receipts/{order}', [PosController::class, 'receipt'])->name('receipt');
        });
        Route::get('/product-labels', [PosController::class, 'labels'])->middleware(AdminAccess::class.':products.view')->name('products.labels');
        Route::resource('allergies', AllergyController::class)->except('show')->middleware(AdminAccess::class.':allergies.manage');
        Route::middleware(AdminAccess::class.':accounting.view')->prefix('reports/accounting')->name('accounting.')->group(function () {
            $accounting = \App\Http\Controllers\Admin\AccountingController::class;
            Route::get('/', [$accounting, 'index'])->name('index');
            Route::get('/journal-template', [$accounting, 'template'])->name('template');
            Route::post('/journal-import', [$accounting, 'import'])->name('import');
            Route::get('/document/{customer}/{kind}/{document}', [\App\Http\Controllers\CustomerDocumentController::class, 'accountingFile'])->whereNumber(['customer', 'document'])->name('document');
            $statements = \App\Http\Controllers\Admin\CustomerStatementController::class;
            Route::get('/statements', [$statements, 'index'])->name('statements.index');
            Route::post('/statements/print', [$statements, 'print'])->name('statements.print');
            Route::post('/statements/export/{format}', [$statements, 'export'])->whereIn('format', ['pdf', 'xlsx'])->name('statements.export');
            Route::middleware(AdminAccess::class.':customers.invoice-email')->group(function () use ($statements) {
                Route::post('/statements/review-email', [$statements, 'reviewEmail'])->block(15, 10)->name('statements.review-email');
                Route::post('/statements/email', [$statements, 'email'])->block(30, 10)->name('statements.email');
            });
            Route::get('/statements/{customer}', [\App\Http\Controllers\CustomerDocumentController::class, 'adminStatement'])->whereNumber('customer')->name('statements.show');
            Route::get('/{kind}', [$accounting, 'report'])->name('report');
        });
        Route::middleware(AdminAccess::class.':accounting.reconcile')->prefix('reports/payment-reconciliation')->name('payment-reconciliation.')->group(function () {
            $reconciliation = \App\Http\Controllers\Admin\PaymentReconciliationController::class;
            Route::get('/', [$reconciliation, 'index'])->name('index');
            Route::post('/review', [$reconciliation, 'record'])->name('record');
            Route::post('/complete', [$reconciliation, 'complete'])->name('complete');
        });
        Route::middleware(AdminAccess::class.':orders.view')->group(function () {
            Route::get('/reports', [\App\Http\Controllers\Admin\BusinessReportController::class,'index'])->name('reports.index');
            Route::get('/reports/receivable-aging', [\App\Http\Controllers\Admin\ReceivableAgingController::class, 'index'])->name('reports.receivable-aging');
            Route::get('/reports/view/{kind}', [\App\Http\Controllers\Admin\BusinessReportController::class,'show'])->name('reports.business');
            Route::get('/reports/print/sales', [\App\Http\Controllers\Admin\BusinessReportController::class,'printSales'])->name('reports.business.print');
            Route::get('/reports/export/{kind}', [\App\Http\Controllers\Admin\BusinessReportController::class,'export'])->name('reports.business.export');
            Route::get('/reports/order/{order}', [\App\Http\Controllers\Admin\BusinessReportController::class,'detail'])->name('reports.order');
            Route::post('/reports/order/{order}/schedule', [\App\Http\Controllers\Admin\BusinessReportController::class,'schedule'])->name('reports.schedule');
        });
        Route::get('/reports/payments', [PaymentReportController::class, 'index'])->middleware(AdminAccess::class.':orders.view')->name('reports.payments');
        Route::get('/reports/payments/export', [PaymentReportController::class, 'export'])->middleware(AdminAccess::class.':orders.view')->name('reports.payments.export');
        foreach (['reconcile', 'cancel', 'refund', 'resolve'] as $action) {
            $route = Route::post('/payments/{payment}/'.$action, [PaymentReportController::class, $action])->middleware(AdminAccess::class.':payments.manage')->name('payments.'.$action);
            if ($action === 'refund') {
                $route->middleware(AdminAccess::class.':payments.refund');
            }
        }
        Route::get('/invoices/{invoice}', [\App\Http\Controllers\Admin\CustomerInvoiceController::class,'show'])->middleware(AdminAccess::class.':orders.view')->name('invoices.show');
        Route::post('/invoices/{invoice}/email', [\App\Http\Controllers\Admin\CustomerInvoiceController::class,'email'])->middleware([AdminAccess::class.':customers.invoice-email','throttle:10,1'])->name('invoices.email');
        Route::get('/reports/overdue-cheques', [\App\Http\Controllers\Admin\CustomerTermsController::class,'overdue'])->middleware(AdminAccess::class.':orders.view')->name('reports.overdue-cheques');
        Route::post('/customers/{customer}/terms', [\App\Http\Controllers\Admin\CustomerTermsController::class,'save'])->middleware(AdminAccess::class.':customers.manage')->name('customers.terms');
        Route::get('/customers/{customer}/discounts', [\App\Http\Controllers\Admin\CustomerTermsController::class,'discounts'])->middleware(AdminAccess::class.':customers.manage')->name('customers.discounts');
        Route::post('/customers/{customer}/discounts', [\App\Http\Controllers\Admin\CustomerTermsController::class,'saveDiscounts'])->middleware(AdminAccess::class.':customers.manage')->name('customers.discounts.save');
        Route::post('/customers/{customer}/notes', [\App\Http\Controllers\Admin\CustomerController::class,'storeNote'])->middleware([AdminAccess::class.':orders.view',AdminAccess::class.':customers.manage'])->name('customers.notes.store');
        Route::middleware(\App\Http\Middleware\SuperAdminOnly::class)->group(function () {
            $refunds = \App\Http\Controllers\Admin\CustomerRefundController::class;
            Route::get('/customers/{customer}/refunds/create', [$refunds, 'create'])->name('customers.refunds.create');
            Route::get('/customers/{customer}/refunds/orders', [$refunds, 'orders'])->name('customers.refunds.orders');
            Route::post('/customers/{customer}/refunds/preview', [$refunds, 'preview'])->name('customers.refunds.preview');
            Route::post('/customers/{customer}/refunds', [$refunds, 'store'])->name('customers.refunds.store');
            Route::get('/customers/{customer}/refunds/{refund}', [$refunds, 'show'])->name('customers.refunds.show');
            Route::get('/customers/{customer}/refunds/{refund}/document', [$refunds, 'document'])->name('customers.refunds.document');
            Route::get('/customers/{customer}/refunds/{refund}/credits/{credit}', [$refunds, 'credit'])->name('customers.refunds.credit');
            Route::get('/customers/{customer}/refunds/{refund}/lines/{line}/proof', [$refunds, 'proof'])->name('customers.refunds.proof');
            Route::post('/customers/{customer}/refunds/{refund}/lines/{line}/preview', [$refunds, 'actionPreview'])->name('customers.refunds.action-preview');
            Route::post('/customers/{customer}/refunds/{refund}/lines/{line}', [$refunds, 'action'])->name('customers.refunds.action');
            $receipts = \App\Http\Controllers\Admin\CustomerReceiptController::class;
            Route::get('/customers/{customer}/receipts/create', [$receipts, 'create'])->name('customers.receipts.create');
            Route::post('/customers/{customer}/receipts/preview', [$receipts, 'preview'])->name('customers.receipts.preview');
            Route::post('/customers/{customer}/receipts', [$receipts, 'store'])->name('customers.receipts.store');
            Route::get('/customers/{customer}/receipts/{receipt}', [$receipts, 'show'])->name('customers.receipts.show');
            Route::get('/customers/{customer}/receipts/{receipt}/document', [$receipts, 'document'])->name('customers.receipts.document');
            Route::get('/customers/{customer}/receipts/{receipt}/lines/{line}/proof', [$receipts, 'proof'])->name('customers.receipts.proof');
            Route::post('/customers/{customer}/receipts/{receipt}/lines/{line}/preview', [$receipts, 'actionPreview'])->name('customers.receipts.action-preview');
            Route::post('/customers/{customer}/receipts/{receipt}/lines/{line}', [$receipts, 'action'])->name('customers.receipts.action');
        });
        Route::post('/customers/{customer}/verify-email', [\App\Http\Controllers\Admin\CustomerController::class,'verifyEmail'])->middleware(AdminAccess::class.':customers.manage')->name('customers.verify-email');
        Route::get('/customers/create', [\App\Http\Controllers\Admin\CustomerController::class,'create'])->middleware(AdminAccess::class.':customers.manage')->name('customers.create');
        Route::post('/customers', [\App\Http\Controllers\Admin\CustomerController::class,'store'])->middleware(AdminAccess::class.':customers.manage')->name('customers.store');
        Route::prefix('notifications')->name('notifications.')->middleware(AdminAccess::class.':notifications.view|notifications.manage|notifications.send|notifications.configure|notifications.consent')->group(function () {
            $c=\App\Http\Controllers\Admin\NotificationController::class;
            $consent=\App\Http\Controllers\Admin\NotificationConsentController::class;
            Route::get('/',[$c,'index'])->name('index');
            Route::get('/recipients',[$consent,'index'])->name('recipients');
            Route::get('/recipients/export',[$consent,'export'])->name('recipients.export');
            Route::get('/recipients/{subscription}',[$consent,'show'])->whereNumber('subscription')->name('recipient');
            Route::middleware(AdminAccess::class.':notifications.consent')->group(function() use($consent) {
                Route::post('/recipients',[$consent,'create'])->name('recipients.create');
                Route::post('/recipients/{subscription}/consent',[$consent,'record'])->name('recipient.consent');
                Route::post('/recipients/{subscription}/unsubscribe',[$consent,'unsubscribe'])->name('recipient.unsubscribe');
                Route::get('/recipients/{subscription}/evidence/{event}/{attachment}',[$consent,'evidence'])->whereUuid('attachment')->name('recipient.evidence');
            });
            Route::get('/suppressions',[$c,'suppressions'])->name('suppressions');
            Route::middleware(AdminAccess::class.':notifications.configure')->group(function() use($c) {
                Route::get('/settings',[$c,'settings'])->name('settings');
                Route::put('/settings',[$c,'saveSettings'])->name('settings.update');
            });
            Route::middleware(AdminAccess::class.':notifications.manage')->group(function() use($c) {
                Route::get('/create',[$c,'create'])->name('create');
                Route::get('/customers',[$c,'customers'])->name('customers');
                Route::post('/preview',[$c,'preview'])->name('preview');
                Route::post('/',[$c,'store'])->name('store');
                Route::get('/{campaign}/edit',[$c,'edit'])->name('edit');
                Route::put('/{campaign}',[$c,'update'])->name('update');
                Route::post('/{campaign}/duplicate',[$c,'duplicate'])->name('duplicate');
                Route::delete('/{campaign}',[$c,'destroy'])->name('destroy');
            });
            Route::middleware(AdminAccess::class.':notifications.send')->group(function() use($c) {
                Route::post('/{campaign}/test',[$c,'test'])->middleware('throttle:3,1')->name('test');
                Route::post('/{campaign}/review',[$c,'review'])->name('review');
                Route::get('/{campaign}/review-recipients',[$c,'reviewExport'])->name('review-export');
                Route::post('/{campaign}/queue',[$c,'queue'])->name('queue');
                Route::post('/{campaign}/action',[$c,'action'])->name('action');
            });
            Route::get('/{campaign}/export',[$c,'export'])->name('export');
            Route::get('/{campaign}/attachments/{attachment}',[$c,'attachment'])->whereUuid('attachment')->name('attachment');
            Route::get('/{campaign}/deliveries/{delivery}/attachments/{attachment}',[$c,'deliveryAttachment'])->whereUuid('attachment')->name('delivery-attachment');
            Route::get('/{campaign}/deliveries/{delivery}',[$c,'delivery'])->name('delivery');
            Route::get('/{campaign}',[$c,'show'])->name('show');
        });
        Route::prefix('pricing-lists')->name('pricing-lists.')->group(function () {
            $controller=\App\Http\Controllers\Admin\PricingListController::class;
            Route::middleware(AdminAccess::class.':pricing-lists.manage')->group(function () use ($controller) {
                Route::get('/create',[$controller,'create'])->name('create');
                Route::post('/preview',[$controller,'previewNew'])->name('preview-new');
                Route::post('/',[$controller,'store'])->name('store');
                Route::get('/{pricingList}/edit',[$controller,'edit'])->name('edit');
                Route::post('/{pricingList}/preview',[$controller,'preview'])->name('preview');
                Route::put('/{pricingList}',[$controller,'update'])->name('update');
                Route::post('/{pricingList}/duplicate',[$controller,'duplicate'])->name('duplicate');
                Route::delete('/{pricingList}',[$controller,'destroy'])->name('destroy');
            });
            Route::middleware(AdminAccess::class.':pricing-lists.view|pricing-lists.manage')->group(function () use ($controller) {
                Route::get('/',[$controller,'index'])->name('index');
                Route::get('/{pricingList}/pdf',[$controller,'pdf'])->name('pdf');
                Route::get('/{pricingList}/document',[$controller,'document'])->name('document');
                Route::get('/{pricingList}',[$controller,'show'])->name('show');
            });
        });
        Route::resource('quotations', \App\Http\Controllers\Admin\QuotationController::class)->except(['index','show'])->middleware(AdminAccess::class.':quotations.manage');
        Route::get('/quotations/{quotation}/duplicate', [\App\Http\Controllers\Admin\QuotationController::class,'duplicate'])->middleware(AdminAccess::class.':quotations.manage')->name('quotations.duplicate');
        Route::post('/quotations/{quotation}/duplicate', [\App\Http\Controllers\Admin\QuotationController::class,'storeDuplicate'])->middleware(AdminAccess::class.':quotations.manage')->name('quotations.duplicate.store');
        Route::get('/quotations', [\App\Http\Controllers\Admin\QuotationController::class,'index'])->middleware(AdminAccess::class.':quotations.view|quotations.manage')->name('quotations.index');
        Route::get('/quotations/{quotation}/print', [\App\Http\Controllers\Admin\QuotationController::class,'print'])->middleware(AdminAccess::class.':quotations.view|quotations.manage')->name('quotations.print');
        Route::get('/quotations/{quotation}', [\App\Http\Controllers\Admin\QuotationController::class,'show'])->middleware(AdminAccess::class.':quotations.view|quotations.manage')->name('quotations.show');
        Route::get('/customers/{customer}/edit', [\App\Http\Controllers\Admin\CustomerController::class,'edit'])->middleware(AdminAccess::class.':customers.manage')->name('customers.edit');
        Route::get('/customers/{customer}/documents/{kind}/{document}', [\App\Http\Controllers\CustomerDocumentController::class,'adminFile'])->whereNumber('document')->middleware(AdminAccess::class.':orders.view|customers.manage')->name('customers.documents.file');
        Route::put('/customers/{customer}', [\App\Http\Controllers\Admin\CustomerController::class,'update'])->middleware(AdminAccess::class.':customers.manage')->name('customers.update');
        Route::post('/customers/{customer}/password', [\App\Http\Controllers\Admin\CustomerController::class,'password'])->middleware(AdminAccess::class.':customers.manage')->name('customers.password');
        Route::post('/customers/{customer}/approve-business', [\App\Http\Controllers\Admin\CustomerController::class,'approveBusiness'])->middleware(AdminAccess::class.':customers.approve')->name('customers.approve-business');
        Route::post('/customers/{customer}/active', [\App\Http\Controllers\Admin\CustomerController::class,'active'])->middleware(AdminAccess::class.':customers.manage')->name('customers.active');
        Route::post('/customers/{customer}/verification', [\App\Http\Controllers\Admin\CustomerController::class,'resend'])->middleware([AdminAccess::class.':customers.manage','throttle:5,1'])->name('customers.resend');
        Route::get('/customers/suggestions', [\App\Http\Controllers\Admin\CustomerController::class, 'suggestions'])->middleware(AdminAccess::class.':orders.view')->name('customers.suggestions');
        Route::get('/customers', [\App\Http\Controllers\Admin\CustomerController::class, 'index'])->middleware(AdminAccess::class.':orders.view')->name('customers.index');
        Route::get('/customers/business-requests', [\App\Http\Controllers\Admin\CustomerController::class, 'businessRequests'])->middleware(AdminAccess::class.':orders.view')->name('customers.business-requests');
        Route::get('/customers/{customer}', [\App\Http\Controllers\Admin\CustomerController::class, 'show'])->middleware(AdminAccess::class.':orders.view')->name('customers.show');
        Route::get('/customers/{customer}/statement', [\App\Http\Controllers\CustomerDocumentController::class, 'adminStatement'])->middleware(AdminAccess::class.':orders.view')->name('customers.statement');
        Route::get('/customers/{customer}/file-cover', \App\Http\Controllers\Admin\CustomerFileCoverController::class)->middleware(AdminAccess::class.':orders.view')->name('customers.file-cover');
        Route::get('/suppliers', [\App\Http\Controllers\Admin\SupplierController::class, 'index'])->middleware(AdminAccess::class.':suppliers.view')->name('suppliers.index');
        Route::get('/suppliers/create', [\App\Http\Controllers\Admin\SupplierController::class, 'create'])->middleware(AdminAccess::class.':suppliers.manage')->name('suppliers.create');
        Route::post('/suppliers', [\App\Http\Controllers\Admin\SupplierController::class, 'store'])->middleware(AdminAccess::class.':suppliers.manage')->name('suppliers.store');
        Route::get('/suppliers/{supplier}/edit', [\App\Http\Controllers\Admin\SupplierController::class, 'edit'])->middleware(AdminAccess::class.':suppliers.manage')->name('suppliers.edit');
        Route::put('/suppliers/{supplier}', [\App\Http\Controllers\Admin\SupplierController::class, 'update'])->middleware(AdminAccess::class.':suppliers.manage')->name('suppliers.update');
        Route::delete('/suppliers/{supplier}', [\App\Http\Controllers\Admin\SupplierController::class, 'destroy'])->middleware(AdminAccess::class.':suppliers.manage')->name('suppliers.destroy');
        Route::get('/suppliers/{supplier}', [\App\Http\Controllers\Admin\SupplierController::class, 'show'])->middleware(AdminAccess::class.':suppliers.view')->name('suppliers.show');
        Route::get('/supplier-orders', [\App\Http\Controllers\Admin\SupplierOrderController::class, 'index'])->middleware(AdminAccess::class.':purchases.view')->name('supplier-orders.index');
        Route::get('/supplier-orders/create', [\App\Http\Controllers\Admin\SupplierOrderController::class, 'create'])->middleware(AdminAccess::class.':purchases.manage')->name('supplier-orders.create');
        Route::post('/supplier-orders/preview', [\App\Http\Controllers\Admin\SupplierOrderController::class, 'preview'])->middleware(AdminAccess::class.':purchases.manage')->name('supplier-orders.preview');
        Route::post('/supplier-orders', [\App\Http\Controllers\Admin\SupplierOrderController::class, 'store'])->middleware(AdminAccess::class.':purchases.manage')->name('supplier-orders.store');
        Route::post('/supplier-orders/{supplierOrder}/status', [\App\Http\Controllers\Admin\SupplierOrderController::class, 'status'])->middleware(AdminAccess::class.':purchases.manage')->name('supplier-orders.status');
        Route::post('/supplier-orders/{supplierOrder}/receive', [\App\Http\Controllers\Admin\SupplierOrderController::class, 'receive'])->middleware(AdminAccess::class.':purchases.manage')->name('supplier-orders.receive');
        Route::get('/supplier-orders/{supplierOrder}', [\App\Http\Controllers\Admin\SupplierOrderController::class, 'show'])->middleware(AdminAccess::class.':purchases.view')->name('supplier-orders.show');
        Route::get('/supplier-orders/{supplierOrder}/pdf-preview', [\App\Http\Controllers\Admin\SupplierOrderController::class, 'pdfPreview'])->middleware(AdminAccess::class.':purchases.view')->name('supplier-orders.pdf-preview');
        Route::get('/supplier-orders/{supplierOrder}/pdf', [\App\Http\Controllers\Admin\SupplierOrderController::class, 'pdf'])->middleware(AdminAccess::class.':purchases.view')->name('supplier-orders.pdf');
        Route::get('/orders/completed', [OrderController::class, 'index'])->middleware(AdminAccess::class.':orders.view|warehouse.pack')->name('orders.completed');
        Route::middleware(\App\Http\Middleware\SuperAdminOnly::class)->group(function () {
            Route::get('/orders/deleted', [\App\Http\Controllers\Admin\DeletedOrderController::class, 'index'])->name('orders.deleted.index');
            Route::get('/orders/deleted/{deletedOrder}', [\App\Http\Controllers\Admin\DeletedOrderController::class, 'show'])->withTrashed()->whereNumber('deletedOrder')->name('orders.deleted.show');
            Route::delete('/orders/{order}', [\App\Http\Controllers\Admin\DeletedOrderController::class, 'destroy'])->name('orders.destroy');
        });
        Route::get('/orders/export', [OrderController::class, 'export'])->middleware(AdminAccess::class.':orders.view|warehouse.pack')->name('orders.export');
        Route::get('/orders/{order}/items/{item}/image', [OrderController::class, 'itemImage'])->middleware(AdminAccess::class.':orders.view|warehouse.pack')->name('orders.item-image');
        Route::get('/orders/{order}/print', [OrderController::class, 'printOrder'])->middleware(AdminAccess::class.':orders.view|warehouse.pack')->name('orders.print');
        Route::get('/orders/{order}/delivery-print', [OrderController::class, 'deliveryPrint'])->middleware(AdminAccess::class.':orders.view|warehouse.pack')->name('orders.delivery-print');
        Route::get('/orders/{order}/delivery-form', [OrderController::class, 'deliveryForm'])->middleware(AdminAccess::class.':orders.view|warehouse.pack')->name('orders.delivery-form');
        Route::middleware(AdminAccess::class.':gateways.manage')->group(function () {
            Route::get('/settings/gateways', [GatewaySettingController::class, 'edit'])->name('gateways.edit');
            Route::put('/settings/gateways', [GatewaySettingController::class, 'update'])->name('gateways.update');
            Route::post('/settings/gateways/{provider}/{mode}/test', [GatewaySettingController::class, 'test'])->middleware('throttle:10,1')->name('gateways.test');
        });
        Route::get('/settings/contact', [\App\Http\Controllers\ContactPageController::class,'edit'])->middleware(AdminAccess::class.':contact.manage')->name('contact.edit');
        Route::put('/settings/contact', [\App\Http\Controllers\ContactPageController::class,'update'])->middleware(AdminAccess::class.':contact.manage')->name('contact.update');
        Route::get('/settings/about', [AboutPageController::class, 'edit'])->middleware(AdminAccess::class.':about.manage')->name('about.edit');
        Route::put('/settings/about', [AboutPageController::class, 'update'])->middleware(AdminAccess::class.':about.manage')->name('about.update');
        Route::middleware(AdminAccess::class.':settings.manage')->group(function () {
            Route::get('/delivery-rates', [\App\Http\Controllers\Admin\DeliveryRateController::class, 'index'])->name('delivery.index');
            Route::put('/delivery-services/{service}/description', [\App\Http\Controllers\Admin\DeliveryRateController::class, 'updateDescription'])->name('delivery.description');
            Route::put('/delivery-rates/{rate}', [\App\Http\Controllers\Admin\DeliveryRateController::class, 'update'])->whereNumber('rate')->name('delivery.update');
        });
        Route::post('/orders/delivery-options', [\App\Http\Controllers\DeliveryQuoteController::class, 'options'])->middleware(AdminAccess::class.':orders.manage')->name('orders.delivery-options');
        Route::middleware(AdminAccess::class.':settings.manage')->group(function () {
            Route::get('/settings/home-sections', [\App\Http\Controllers\Admin\HomeSectionController::class,'edit'])->name('home-sections.edit');
            Route::put('/settings/home-sections/{section}', [\App\Http\Controllers\Admin\HomeSectionController::class,'update'])->name('home-sections.update');
            Route::get('/settings/email/templates', [\App\Http\Controllers\Admin\EmailTemplateController::class,'index'])->name('email.templates.index');
            Route::get('/settings/email/templates/{key}', [\App\Http\Controllers\Admin\EmailTemplateController::class,'edit'])->name('email.templates.edit');
            Route::put('/settings/email/templates/{key}', [\App\Http\Controllers\Admin\EmailTemplateController::class,'update'])->name('email.templates.update');
            Route::get('/settings/email/history', [\App\Http\Controllers\Admin\EmailHistoryController::class, 'index'])->name('email.history');
            Route::get('/settings/email/history/{email}', [\App\Http\Controllers\Admin\EmailHistoryController::class, 'show'])->whereNumber('email')->name('email.history.show');
            Route::get('/settings/email/history/{email}/attachment', [\App\Http\Controllers\Admin\EmailHistoryController::class, 'attachment'])->whereNumber('email')->name('email.history.attachment');
            Route::get('/settings/email', [\App\Http\Controllers\Admin\SmtpSettingController::class, 'edit'])->name('email.edit');
            Route::put('/settings/email', [\App\Http\Controllers\Admin\SmtpSettingController::class, 'update'])->name('email.update');
            Route::post('/settings/email/test', [\App\Http\Controllers\Admin\SmtpSettingController::class, 'test'])->middleware('throttle:5,1')->name('email.test');
        });
        Route::get('/settings/theme', [\App\Http\Controllers\Admin\ThemeSettingController::class,'edit'])->middleware(AdminAccess::class.':settings.manage')->name('theme.edit');
        Route::put('/settings/theme', [\App\Http\Controllers\Admin\ThemeSettingController::class,'update'])->middleware(AdminAccess::class.':settings.manage')->name('theme.update');
        Route::get('/settings/general', [GeneralSettingController::class, 'edit'])->middleware(AdminAccess::class.':settings.manage')->name('settings.general');
        Route::put('/settings/general', [GeneralSettingController::class, 'update'])->middleware(AdminAccess::class.':settings.manage')->name('settings.update');
        Route::post('/orders/{order}/packing', [OrderController::class,'packing'])->middleware(AdminAccess::class.':warehouse.pack')->name('orders.packing');
        Route::post('/orders/{order}/amend', [OrderController::class,'amend'])->middleware(AdminAccess::class.':orders.manage')->name('orders.amend');
        Route::patch('/orders/{order}/order-date', [OrderController::class,'updateOrderDate'])->middleware(AdminAccess::class.':orders.manage')->name('orders.order-date');
        Route::get('/orders/{order}/payments', [OrderController::class,'payments'])->middleware(AdminAccess::class.':orders.view|orders.manage')->name('orders.payments');
        Route::get('/orders/{order}/payment-document', [OrderController::class,'initialPaymentDocument'])->middleware(AdminAccess::class.':orders.view|orders.manage')->name('orders.initial-payment-document');
        Route::get('/orders/{order}/payments/{settlement}/document', [OrderController::class,'settlementDocument'])->middleware(AdminAccess::class.':orders.view|orders.manage')->name('orders.payment-document');
        Route::get('/orders/{order}/payments/{settlement}/receipt', [OrderController::class,'paymentReceipt'])->middleware(AdminAccess::class.':orders.view|orders.manage')->name('orders.payment-receipt');
        Route::post('/orders/{order}/settlement', [OrderController::class,'settlement'])->middleware(AdminAccess::class.':orders.manage')->name('orders.settlement');
        Route::middleware(\App\Http\Middleware\SuperAdminOnly::class)->group(function () {
            Route::patch('/orders/{order}/payment-method', [\App\Http\Controllers\Admin\ManualPaymentController::class, 'method'])->name('orders.payment-method');
            Route::post('/orders/{order}/payment-adjustment', [\App\Http\Controllers\Admin\ManualPaymentController::class, 'adjust'])->name('orders.payment-adjustment');
        });
        Route::patch('/orders/{order}/status', [OrderController::class, 'updateStatus'])->middleware(AdminAccess::class.':orders.manage')->name('orders.status');
        Route::patch('/orders/{order}', [OrderController::class, 'update'])->middleware(AdminAccess::class.':orders.manage')->name('orders.update');
        Route::get('/orders', [OrderController::class, 'index'])->middleware(AdminAccess::class.':orders.view|warehouse.pack')->name('orders.index');
        Route::get('/orders/{order}', [OrderController::class, 'show'])->middleware(AdminAccess::class.':orders.view|warehouse.pack')->name('orders.show');
        Route::get('/banners', [BannerController::class, 'index'])->middleware(AdminAccess::class.':banners.view')->name('banners.index');
        Route::resource('banners', BannerController::class)->only(['create', 'store', 'edit', 'update'])->middleware(AdminAccess::class.':banners.manage');
        Route::get('/products/export', [ProductController::class, 'export'])->middleware(AdminAccess::class.':products.view')->name('products.export');
        Route::middleware(AdminAccess::class.':products.manage')->group(function () {
            foreach (['quote','save'] as $action) {
                Route::post('/products/{product}/pricing/'.$action, [\App\Http\Controllers\Admin\ProductPricingController::class,$action])->name('products.pricing.'.$action);
            }
        });

        foreach (['categories' => CategoryController::class, 'products' => ProductController::class] as $module => $controller) {
            Route::get('/'.$module, [$controller, 'index'])->middleware(AdminAccess::class.':'.$module.'.view')->name($module.'.index');
            Route::resource($module, $controller)->only(['create', 'store', 'edit', 'update'])->middleware(AdminAccess::class.':'.$module.'.manage');
        }
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->middleware(AdminAccess::class.':categories.manage')->name('categories.destroy');
        Route::post('/products/bulk-category', [ProductController::class, 'bulkCategory'])->middleware(AdminAccess::class.':products.manage')->name('products.bulk-category');
        Route::patch('/products/{product}/active', [ProductController::class, 'active'])->middleware(AdminAccess::class.':products.manage')->name('products.active');
        Route::get('/products/{product}/documents/{document}', [ProductController::class,'document'])->middleware(AdminAccess::class.':products.view')->name('products.document');
        Route::get('/products/{product}/media/{media}', [ProductController::class, 'media'])->middleware(AdminAccess::class.':products.view')->name('products.media');
        Route::get('/products/{product}', [ProductController::class, 'show'])->middleware(AdminAccess::class.':products.view')->name('products.show');
        Route::get('/imports/template', [ProductImportController::class, 'template'])->middleware(AdminAccess::class.':imports.manage')->name('imports.template');
        Route::get('/imports', [ProductImportController::class, 'index'])->middleware(AdminAccess::class.':imports.view')->name('imports.index');
        Route::post('/imports', [ProductImportController::class, 'store'])->middleware(AdminAccess::class.':imports.manage')->name('imports.store');
        Route::get('/imports/{import}', [ProductImportController::class, 'show'])->middleware(AdminAccess::class.':imports.view')->name('imports.show');
        Route::get('/imports/{import}/download', [ProductImportController::class, 'download'])->middleware(AdminAccess::class.':imports.view')->name('imports.download');
        Route::post('/imports/{import}/commit', [ProductImportController::class, 'commit'])->middleware(AdminAccess::class.':imports.manage')->name('imports.commit');
        Route::post('/imports/{import}/cancel', [ProductImportController::class, 'cancel'])->middleware(AdminAccess::class.':imports.manage')->name('imports.cancel');
        Route::get('/inventory', [InventoryController::class, 'index'])->middleware(AdminAccess::class.':inventory.view')->name('inventory.index');
        Route::get('/inventory/summary', [InventoryController::class, 'summary'])->middleware(AdminAccess::class.':inventory.view')->name('inventory.summary');
        Route::get('/inventory/export', \App\Http\Controllers\Admin\InventoryExportController::class)->middleware(AdminAccess::class.':inventory.view')->name('inventory.export');
        Route::get('/inventory/{product}/media/{media}', [ProductController::class, 'media'])->middleware(AdminAccess::class.':inventory.view')->name('inventory.media');
        Route::get('/inventory/{product}/orders', [InventoryController::class, 'orders'])->middleware(AdminAccess::class.':inventory.view')->name('inventory.orders');
        Route::get('/inventory/{product}', [InventoryController::class, 'show'])->middleware(AdminAccess::class.':inventory.view')->name('inventory.show');
        Route::post('/inventory/{product}', [InventoryController::class, 'adjust'])->middleware(AdminAccess::class.':inventory.manage')->name('inventory.adjust');
        Route::get('/reports/inventory', InventoryDashboardController::class)->middleware(AdminAccess::class.':inventory.view')->name('reports.inventory');
        Route::get('/reports/inventory-valuation', [\App\Http\Controllers\Admin\InventoryValuationController::class, 'index'])->middleware(AdminAccess::class.':inventory.view')->name('reports.inventory-valuation');
        Route::get('/reports/inventory-valuation/export', [\App\Http\Controllers\Admin\InventoryValuationController::class, 'export'])->middleware(AdminAccess::class.':inventory.view')->name('reports.inventory-valuation.export');
        Route::get('/reports/inventory/export/{report}', [InventoryDashboardController::class, 'export'])->middleware(AdminAccess::class.':inventory.view')->name('reports.inventory.export');
        Route::get('/warehouses', [WarehouseController::class,'index'])->middleware(AdminAccess::class.':warehouses.view')->name('warehouses.index');
        Route::get('/warehouses/create', [WarehouseController::class,'create'])->middleware(AdminAccess::class.':warehouses.manage')->name('warehouses.create');
        Route::post('/warehouses', [WarehouseController::class,'store'])->middleware(AdminAccess::class.':warehouses.manage')->name('warehouses.store');
        Route::get('/warehouses/{warehouse}/edit', [WarehouseController::class,'edit'])->middleware(AdminAccess::class.':warehouses.manage')->name('warehouses.edit');
        Route::put('/warehouses/{warehouse}', [WarehouseController::class,'update'])->middleware(AdminAccess::class.':warehouses.manage')->name('warehouses.update');
        Route::get('/stock-counts', [StockCountController::class,'index'])->middleware(AdminAccess::class.':stock-counts.view|stock-counts.perform')->name('stock-counts.index');
        Route::get('/my-stock-counts', [StockCountController::class,'index'])->middleware(AdminAccess::class.':stock-counts.perform')->name('stock-counts.mine');
        Route::get('/stock-counts/create', [StockCountController::class,'create'])->middleware(AdminAccess::class.':stock-counts.manage')->name('stock-counts.create');
        Route::post('/stock-counts', [StockCountController::class,'store'])->middleware(AdminAccess::class.':stock-counts.manage')->name('stock-counts.store');
        Route::get('/stock-counts/{stockCount}', [StockCountController::class,'show'])->middleware(AdminAccess::class.':stock-counts.view|stock-counts.perform')->name('stock-counts.show');
        Route::get('/stock-counts/{stockCount}/items/{item}/logs', [StockCountController::class,'logs'])->middleware(AdminAccess::class.':stock-counts.view|stock-counts.perform')->name('stock-counts.items.logs');
        Route::post('/stock-counts/{stockCount}/items/{item}', [StockCountController::class,'save'])->middleware(AdminAccess::class.':stock-counts.perform')->name('stock-counts.items.save');
        Route::post('/stock-counts/{stockCount}/submit', [StockCountController::class,'submit'])->middleware(AdminAccess::class.':stock-counts.perform')->name('stock-counts.submit');
        Route::post('/stock-counts/{stockCount}/cancel', [StockCountController::class,'cancel'])->middleware(AdminAccess::class.':stock-counts.manage')->name('stock-counts.cancel');
        Route::delete('/stock-counts/{stockCount}', [StockCountController::class,'destroy'])->middleware(AdminAccess::class.':stock-counts.manage')->name('stock-counts.destroy');
        Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');
        Route::get('/', fn () => redirect()->route(auth()->user()->accountRoute()))->name('home');
        Route::view('/start', 'admin.start')->middleware(\App\Http\Middleware\SuperAdminOnly::class)->name('start');
        Route::view('/no-access', 'admin.no-access')->name('no-access');
        Route::get('/module-home', function () {
            foreach (\App\Services\AdminNavigation::nodes() as $node) {
                if (\App\Services\AdminNavigation::allowed(auth()->user(), $node)) return redirect()->route($node['route'], $node['params']);
            }
            return redirect()->route('admin.no-access');
        })->name('module-home');
        Route::get('/dashboard/balances', [\App\Http\Controllers\Admin\DashboardController::class,'balances'])->middleware(AdminAccess::class.':dashboard.view')->name('dashboard.balances');
        Route::get('/dashboard', \App\Http\Controllers\Admin\DashboardController::class)->middleware(AdminAccess::class.':dashboard.view')->name('dashboard');
        Route::get('/notes',[\App\Http\Controllers\Admin\NoteController::class,'index'])->name('notes.index');
        Route::post('/notes',[\App\Http\Controllers\Admin\NoteController::class,'store'])->name('notes.store');
        Route::put('/notes/{note}',[\App\Http\Controllers\Admin\NoteController::class,'update'])->name('notes.update');
        Route::patch('/notes/{note}/complete',[\App\Http\Controllers\Admin\NoteController::class,'complete'])->name('notes.complete');
        Route::delete('/notes/{note}',[\App\Http\Controllers\Admin\NoteController::class,'destroy'])->name('notes.destroy');
        Route::middleware(AdminAccess::class.':users.view')->group(function () {
            Route::get('/users', [UserController::class, 'index'])->name('users.index');
        });
        Route::middleware(AdminAccess::class.':users.manage')->group(function () {
            Route::resource('users', UserController::class)->except(['index', 'show', 'destroy']);
        });
        Route::get('/user-types', [RoleController::class, 'index'])->middleware(AdminAccess::class.':roles.view')->name('roles.index');
        Route::middleware(AdminAccess::class.':roles.manage')->group(function () {
            Route::get('/user-types/create', [RoleController::class, 'create'])->name('roles.create');
            Route::post('/user-types', [RoleController::class, 'store'])->name('roles.store');
            Route::get('/user-types/{role}/edit', [RoleController::class, 'edit'])->name('roles.edit');
            Route::put('/user-types/{role}', [RoleController::class, 'update'])->name('roles.update');
            Route::delete('/user-types/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');
        });
    });
});
