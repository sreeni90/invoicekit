<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\Auth\ConfirmPasswordController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Billing\BillingSettingsController;
use App\Http\Controllers\Billing\CreditNoteController;
use App\Http\Controllers\Billing\CustomerController;
use App\Http\Controllers\Billing\DocumentController;
use App\Http\Controllers\Billing\EstimateController;
use App\Http\Controllers\Billing\InvoiceController;
use App\Http\Controllers\Billing\PaymentController;
use App\Http\Controllers\Billing\ProductController;
use App\Http\Controllers\Billing\PublicDocumentController;
use App\Http\Controllers\Billing\RecurringInvoiceController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\InstallController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\MembersController;
use App\Http\Controllers\Operator\OperatorController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TransferOwnershipController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Controllers\WorkspaceSettingsController;
use Illuminate\Support\Facades\Route;

// Public pages
Route::view('/', 'public.home')->name('home');

// Customer links: a valid, unexpired, unrevoked token opens one frozen document read-only.
Route::prefix('d/{token}')->where(['token' => '[A-Za-z0-9]{48}'])->middleware('throttle:document-link')->name('public.documents.')->group(function () {
    Route::get('/', [PublicDocumentController::class, 'show'])->name('show');
    Route::get('/pdf', [PublicDocumentController::class, 'pdf'])->name('pdf');
});

// Installer: closed until a setup secret exists, closed for good after setup.
Route::prefix('install')->name('install.')->group(function () {
    Route::get('/', [InstallController::class, 'show'])->name('show');
    Route::post('/unlock', [InstallController::class, 'unlock'])->middleware('throttle:installer')->name('unlock');
    Route::post('/', [InstallController::class, 'store'])->middleware('throttle:installer')->name('store');
});

// Guests
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
    Route::get('/register', [RegisterController::class, 'create'])->name('register');
    Route::post('/register', [RegisterController::class, 'store'])->middleware('throttle:auth-mail')->name('register.store');
    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])->middleware('throttle:auth-mail')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'exchange'])->name('password.reset');
    Route::get('/reset-password', [PasswordResetController::class, 'edit'])->name('password.reset.form');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])->middleware('throttle:auth-mail')->name('password.update');
});

// Invitations: the emailed token is exchanged for the session, then accepted by POST.
Route::get('/invitations/{token}', [InvitationController::class, 'show'])->middleware('throttle:invitations')->name('invitations.show');
Route::get('/invitation', [InvitationController::class, 'accept'])->name('invitations.accept.show');
Route::post('/invitation', [InvitationController::class, 'store'])->middleware(['auth', 'verified', 'throttle:invitations'])->name('invitations.accept');

Route::middleware('auth')->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/email/verify', [EmailVerificationController::class, 'notice'])->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'show'])->middleware('signed')->name('verification.verify');
    Route::post('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])->middleware(['signed', 'throttle:auth-mail'])->name('verification.confirm');
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])->middleware('throttle:auth-mail')->name('verification.send');

    Route::get('/confirm-password', [ConfirmPasswordController::class, 'show'])->name('password.confirm');
    Route::post('/confirm-password', [ConfirmPasswordController::class, 'store'])->middleware('throttle:auth-mail')->name('password.confirm.store');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'password'])->name('profile.password');

    Route::get('/workspaces/create', [WorkspaceController::class, 'create'])->name('workspaces.create');
    Route::post('/workspaces', [WorkspaceController::class, 'store'])->name('workspaces.store');
    Route::post('/workspaces/switch', [WorkspaceController::class, 'switch'])->name('workspaces.switch');

    Route::middleware('operator')->prefix('operator')->name('operator.')->group(function () {
        Route::get('/', [OperatorController::class, 'show'])->name('show');
        Route::put('/', [OperatorController::class, 'update'])->name('update');
        Route::post('/test-mail', [OperatorController::class, 'testMail'])->middleware('throttle:auth-mail')->name('test-mail');
    });

    // Workspace routes resolve {ws} through the user's active membership.
    Route::prefix('w/{ws}')->middleware('workspace')->group(function () {
        Route::get('/', [WorkspaceController::class, 'show'])->name('workspaces.show');
        Route::get('/members', MembersController::class)->name('workspaces.members');
        Route::get('/settings', WorkspaceSettingsController::class)->name('workspaces.settings');
        Route::post('/transfer', TransferOwnershipController::class)->middleware('recent.password')->name('workspaces.transfer');
        Route::delete('/', [WorkspaceController::class, 'destroy'])->middleware('recent.password')->name('workspaces.destroy');

        Route::get('/files', [AttachmentController::class, 'index'])->name('files.index');
        Route::post('/files', [AttachmentController::class, 'store'])->name('files.store');
        Route::get('/files/{attachment}', [AttachmentController::class, 'download'])->whereNumber('attachment')->name('files.download');
        Route::delete('/files/{attachment}', [AttachmentController::class, 'destroy'])->whereNumber('attachment')->name('files.destroy');

        Route::get('/activity', [ActivityController::class, 'index'])->name('activity.index');
        Route::get('/activity/export', [ActivityController::class, 'export'])->name('activity.export');

        Route::post('/deliveries/{delivery}/retry', [DeliveryController::class, 'retry'])->whereNumber('delivery')->name('deliveries.retry');

        // InvoiceKit: members prepare; managers send, issue, record payments and change settings.
        Route::get('/billing', [BillingSettingsController::class, 'edit'])->name('billing.settings');
        Route::put('/billing', [BillingSettingsController::class, 'update'])->name('billing.settings.update');
        Route::get('/billing/logo', [BillingSettingsController::class, 'logo'])->name('billing.logo');

        Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
        Route::get('/customers/{customer}', [CustomerController::class, 'edit'])->whereNumber('customer')->name('customers.edit');
        Route::put('/customers/{customer}', [CustomerController::class, 'update'])->whereNumber('customer')->name('customers.update');
        Route::post('/customers/{customer}/archive', [CustomerController::class, 'archive'])->whereNumber('customer')->name('customers.archive');

        Route::get('/products', [ProductController::class, 'index'])->name('products.index');
        Route::post('/products', [ProductController::class, 'store'])->name('products.store');
        Route::get('/products/{product}', [ProductController::class, 'edit'])->whereNumber('product')->name('products.edit');
        Route::put('/products/{product}', [ProductController::class, 'update'])->whereNumber('product')->name('products.update');
        Route::post('/products/{product}/archive', [ProductController::class, 'archive'])->whereNumber('product')->name('products.archive');

        Route::get('/estimates', [EstimateController::class, 'index'])->name('estimates.index');
        Route::post('/estimates', [EstimateController::class, 'store'])->name('estimates.store');
        Route::post('/estimates/{document}/send', [EstimateController::class, 'send'])->whereNumber('document')->name('estimates.send');
        Route::post('/estimates/{document}/response', [EstimateController::class, 'respond'])->whereNumber('document')->name('estimates.respond');
        Route::post('/estimates/{document}/convert', [EstimateController::class, 'convert'])->whereNumber('document')->name('estimates.convert');

        Route::get('/invoices', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::post('/invoices', [InvoiceController::class, 'store'])->name('invoices.store');
        Route::post('/invoices/{document}/issue', [InvoiceController::class, 'issue'])->whereNumber('document')->name('invoices.issue');
        Route::post('/invoices/{document}/void', [InvoiceController::class, 'void'])->whereNumber('document')->name('invoices.void');
        Route::post('/invoices/{document}/payments', [PaymentController::class, 'store'])->whereNumber('document')->name('invoices.payments.store');
        Route::post('/invoices/{document}/credit-notes', [CreditNoteController::class, 'store'])->whereNumber('document')->name('invoices.credit-notes.store');
        Route::post('/invoices/{document}/repeat', [RecurringInvoiceController::class, 'fromInvoice'])->whereNumber('document')->name('invoices.repeat');

        Route::get('/recurring', [RecurringInvoiceController::class, 'index'])->name('recurring.index');
        Route::post('/recurring', [RecurringInvoiceController::class, 'store'])->name('recurring.store');
        Route::post('/recurring/run', [RecurringInvoiceController::class, 'run'])->name('recurring.run');
        Route::get('/recurring/{schedule}', [RecurringInvoiceController::class, 'edit'])->whereNumber('schedule')->name('recurring.edit');
        Route::put('/recurring/{schedule}', [RecurringInvoiceController::class, 'update'])->whereNumber('schedule')->name('recurring.update');
        Route::post('/recurring/{schedule}/pause', [RecurringInvoiceController::class, 'pause'])->whereNumber('schedule')->name('recurring.pause');
        Route::post('/recurring/{schedule}/resume', [RecurringInvoiceController::class, 'resume'])->whereNumber('schedule')->name('recurring.resume');
        Route::post('/credit-notes/{document}/issue', [CreditNoteController::class, 'issue'])->whereNumber('document')->name('credit-notes.issue');

        Route::prefix('documents/{document}')->whereNumber('document')->name('documents.')->group(function () {
            Route::get('/', [DocumentController::class, 'show'])->name('show');
            Route::put('/', [DocumentController::class, 'update'])->name('update');
            Route::post('/lines', [DocumentController::class, 'addLine'])->name('lines.store');
            Route::post('/customer', [DocumentController::class, 'refreshCustomer'])->name('customer.refresh');
            Route::get('/pdf', [DocumentController::class, 'pdf'])->name('pdf');
            Route::post('/email', [DocumentController::class, 'email'])->name('email');
            Route::post('/links', [DocumentController::class, 'createLink'])->name('links.store');
            Route::delete('/links/{link}', [DocumentController::class, 'revokeLink'])->whereNumber('link')->name('links.destroy');
        });
    });
});
