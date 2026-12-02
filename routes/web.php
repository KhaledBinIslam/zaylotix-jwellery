<?php

use App\Http\Controllers\App\ActivityLogController;
use App\Http\Controllers\App\Auth\LoginController;
use App\Http\Controllers\App\BranchController;
use App\Http\Controllers\App\ClientErrorLogController;
use App\Http\Controllers\App\CsrfTokenController;
use App\Http\Controllers\App\GatewayWebhookController;
use App\Http\Controllers\App\HomeController;
use App\Http\Controllers\App\NotificationController;
use App\Http\Controllers\App\RootController;
use App\Http\Controllers\App\SettingController;
use App\Http\Controllers\App\StaffController;
use App\Http\Controllers\App\SubscriptionRenewalController;
use App\Http\Controllers\App\WhatsappCredentialController;
use App\Http\Controllers\App\WhatsappTemplateController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Zaylotix Jewellery ERP — shop-facing web routes
|--------------------------------------------------------------------------
| Every module registers its own routes in routes/modules/*.php (auto-included at the bottom
| of this file) so modules can be developed independently without editing this file.
|
| There is NO public sign-up: a jewellery business is created by the platform admin
| (Admin ▸ Shops ▸ Create), which also creates its owner account.
*/

Route::get('/', RootController::class);

Route::middleware('guest')->group(function () {
    Route::get('login', [LoginController::class, 'create'])->name('login');
    Route::post('login', [LoginController::class, 'store'])->middleware('throttle:20,1')->name('login.store');
});

Route::middleware(['shop', 'subscription'])->prefix('app')->name('app.')->group(function () {
    Route::post('logout', [LoginController::class, 'destroy'])->name('logout');

    // always reachable to a signed-in shop user, whatever permissions they hold
    Route::get('home', [HomeController::class, 'index'])->name('home');
    Route::patch('settings/lang', [SettingController::class, 'updateLang'])->name('settings.lang');
    Route::post('notifications/{id}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.readAll');
    Route::post('branches/{branch}/switch', [BranchController::class, 'switch'])->name('branches.switch');
    Route::post('client-error-log', [ClientErrorLogController::class, 'store'])->name('clientErrorLog.store')->middleware('throttle:30,1');
    // lets fetchWithSessionRetry.js recover a stale CSRF meta tag on a long-open tab instead of failing with 419
    Route::get('csrf-token', [CsrfTokenController::class, 'show'])->name('csrfToken');
    // the deployed build's version, for the "new version available" banner
    Route::get('app-version', [CsrfTokenController::class, 'version'])->name('appVersion');

    // shop settings (pricing/tax/rate-approval/invoice) — a delegable, audited permission
    Route::middleware('perm:settings.manage')->group(function () {
        Route::get('settings', [SettingController::class, 'edit'])->name('settings.edit');
        Route::patch('settings', [SettingController::class, 'updateSettings'])->name('settings.update');
        Route::patch('settings/business-info', [SettingController::class, 'updateBusinessInfo'])->name('settings.businessInfo');
        Route::post('settings/logo', [SettingController::class, 'updateLogo'])->name('settings.logo');
    });

    // OWNER-ONLY, never delegable: staff & permissions, the audit trail, billing, messaging credentials
    Route::middleware('owner')->group(function () {
        Route::get('staff', [StaffController::class, 'index'])->name('staff.index');
        Route::post('staff', [StaffController::class, 'store'])->name('staff.store');
        Route::put('staff/{staff}', [StaffController::class, 'update'])->name('staff.update');
        Route::delete('staff/{staff}', [StaffController::class, 'destroy'])->name('staff.destroy');

        Route::get('activity', [ActivityLogController::class, 'index'])->name('activity');
        Route::post('activity/verify', [ActivityLogController::class, 'verify'])->middleware('throttle:6,1')->name('activity.verify');

        Route::get('subscription-renewal', [SubscriptionRenewalController::class, 'index'])->name('subscriptionRenewal.index');
        Route::post('subscription-renewal/{provider}/initiate', [SubscriptionRenewalController::class, 'initiate'])->name('subscriptionRenewal.initiate');
        Route::get('subscription-renewal/status/{reference}', [SubscriptionRenewalController::class, 'status'])->name('subscriptionRenewal.status');

        // WhatsApp Business (Meta Cloud API): bring-your-own credentials, owner-only
        Route::get('whatsapp-business', [WhatsappCredentialController::class, 'index'])->name('whatsappCredential.index');
        Route::post('whatsapp-business', [WhatsappCredentialController::class, 'store'])->name('whatsappCredential.store');
        Route::post('whatsapp-business/test', [WhatsappCredentialController::class, 'test'])->name('whatsappCredential.test');
        Route::patch('whatsapp-business/toggle', [WhatsappCredentialController::class, 'toggle'])->name('whatsappCredential.toggle');
        Route::delete('whatsapp-business', [WhatsappCredentialController::class, 'destroy'])->name('whatsappCredential.destroy');

        Route::post('whatsapp-templates', [WhatsappTemplateController::class, 'store'])->name('whatsappTemplates.store');
        Route::put('whatsapp-templates/{whatsappMessageTemplate}', [WhatsappTemplateController::class, 'update'])->name('whatsappTemplates.update');
        Route::delete('whatsapp-templates/{whatsappMessageTemplate}', [WhatsappTemplateController::class, 'destroy'])->name('whatsappTemplates.destroy');
    });

    // ---- feature modules (each file declares its own middleware/permissions) ----
    foreach (glob(base_path('routes/modules/*.php')) ?: [] as $moduleRoutes) {
        require $moduleRoutes;
    }
});

/*
 * Payment-gateway webhook/callback — genuinely public: bKash/Nagad/SSLCommerz call these with no
 * session, no CSRF token and no shop context of their own (see GatewayWebhookController for how
 * tenancy is resolved anyway). Both names reach one idempotent handler. Currently used only for
 * SaaS subscription renewal; any other purpose is refused.
 */
Route::withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
    ->match(['get', 'post'], 'payment-gateway/{provider}/webhook', [GatewayWebhookController::class, 'webhook'])->name('gateway.webhook');
Route::withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
    ->match(['get', 'post'], 'payment-gateway/{provider}/callback', [GatewayWebhookController::class, 'callback'])->name('gateway.callback');
