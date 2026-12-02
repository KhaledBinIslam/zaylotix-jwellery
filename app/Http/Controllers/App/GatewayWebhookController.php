<?php

namespace App\Http\Controllers\App;

use App\Models\GatewayPayment;
use App\Http\Controllers\Controller;
use App\Models\PlatformGatewayCredential;
use App\Models\Shop;
use App\Models\SubscriptionPayment;
use App\Support\Gateways\GatewayManager;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Public, unauthenticated endpoint every gateway calls (SSLCommerz's IPN
 * server-to-server, or a browser redirect for all three). Currently handles
 * ONE purpose: a shop paying Zaylotix for its own subscription renewal
 * (verified against the platform's merchant account). Never trusts the
 * request body on its own; every driver's verifyWebhook() independently
 * confirms the payment against the gateway's own servers first.
 *
 * Customer-pays-the-jeweller-by-gateway at the jewellery POS is NOT supported
 * yet: such a payment is rejected explicitly (never silently accepted).
 *
 * IMPORTANT tenancy note: this route has no session/auth at all, so
 * App\Models\Concerns\BelongsToTenant's global scope has nothing to resolve a
 * shop from yet. process() deliberately bypasses that scope for the very first
 * lookup, then calls Tenancy::set() immediately so every later query resolves
 * against the correct shop.
 *
 * Idempotent by construction: both the browser callback and an async IPN can
 * legitimately hit this for the same payment, and a gateway may retry — the
 * `status !== 'pending'` guard (checked again after acquiring the row lock)
 * means a second confirmation for an already-completed payment is a no-op,
 * never a second renewal.
 */
class GatewayWebhookController extends Controller
{
    /** Server-to-server IPN — must always get a plain HTTP status/JSON body back, never a redirect. */
    public function webhook(Request $request, string $provider)
    {
        $result = $this->process($request, $provider);

        return response()->json($result['body'], $result['status']);
    }

    /** The customer's own browser landing back from the gateway — sends them back to the POS page with a query flag the frontend polls against, since the async IPN and this callback don't always arrive in a guaranteed order. */
    public function callback(Request $request, string $provider)
    {
        $result = $this->process($request, $provider);

        return redirect()->route($result['redirect_route'], [
            'gateway_reference' => $result['reference'],
            'gateway_status' => $result['body']['ok'] ? 'success' : 'failed',
        ]);
    }

    private function process(Request $request, string $provider): array
    {
        if (! in_array($provider, GatewayManager::providers(), true)) {
            abort(404);
        }

        $reference = $request->input('tran_id') // sslcommerz
            ?? $request->input('merchantInvoiceNumber') // bkash (present on some callback variants)
            ?? $request->input('order_id'); // nagad

        // bKash's callback only reliably carries paymentID, not our own
        // reference, until Execute is called — so for bkash we look the
        // pending payment up by gateway_transaction_id instead, set at
        // initiate() time (see BkashDriver::initiate).
        $payment = $reference
            ? GatewayPayment::withoutGlobalScopes()->where('provider', $provider)->where('reference', $reference)->first()
            : GatewayPayment::withoutGlobalScopes()->where('provider', $provider)
                ->where('gateway_transaction_id', $request->input('paymentID'))
                ->first();

        if (! $payment) {
            // audit fix: this used to log the raw query/body wholesale —
            // gateways can include a customer's phone/MSISDN in these
            // payloads, which has no business sitting in plaintext logs.
            // Keep only the handful of fields actually useful for tracing
            // an unmatched webhook.
            Log::warning('Gateway webhook for unknown payment', [
                'provider' => $provider,
                'reference' => $reference,
                'paymentID' => $request->input('paymentID'),
                'order_id' => $request->input('order_id'),
                'status' => $request->input('status') ?? $request->input('status_code'),
            ]);

            return ['body' => ['ok' => false], 'status' => 404, 'reference' => $reference, 'redirect_route' => 'app.subscriptionRenewal.index'];
        }

        // resolved before anything else — every query from here on needs this
        // to land on the right shop, since this request never went through
        // the normal EnsureShopUser/session-bound tenancy path
        Tenancy::set($payment->shop_id);

        // a subscription-renewal payment (see SubscriptionRenewalController)
        // is verified against Zaylotix's OWN merchant account, not the shop's
        $isSubscriptionRenewal = ($payment->checkout_payload['purpose'] ?? null) === 'subscription_renewal';
        $redirectRoute = 'app.subscriptionRenewal.index';

        if (! $isSubscriptionRenewal) {
            Log::warning('Gateway payment with an unsupported purpose was refused', ['payment_id' => $payment->id, 'provider' => $provider]);

            return ['body' => ['ok' => false, 'message' => 'unsupported_purpose'], 'status' => 422, 'reference' => $payment->reference, 'redirect_route' => $redirectRoute];
        }

        if ($payment->status !== 'pending') {
            // already handled (duplicate IPN + callback, or a gateway retry)
            return ['body' => ['ok' => $payment->status === 'completed', 'status' => $payment->status], 'status' => 200, 'reference' => $payment->reference, 'redirect_route' => $redirectRoute];
        }
        $credential = PlatformGatewayCredential::where('provider', $provider)->first();
        if (! $credential) {
            Log::error('Gateway webhook arrived but credential no longer exists', ['payment_id' => $payment->id]);

            return ['body' => ['ok' => false], 'status' => 422, 'reference' => $payment->reference, 'redirect_route' => $redirectRoute];
        }

        $verified = GatewayManager::driver($provider)->verifyWebhook($request, $credential->credentials);

        if (! $verified || $verified['reference'] !== $payment->reference || abs($verified['amount'] - (float) $payment->amount) > 0.01) {
            Log::warning('Gateway webhook failed verification or amount mismatch', ['payment_id' => $payment->id, 'verified' => $verified]);
            $payment->update(['status' => 'failed']);

            return ['body' => ['ok' => false], 'status' => 422, 'reference' => $payment->reference, 'redirect_route' => $redirectRoute];
        }

        // re-lock and re-check status INSIDE the transaction — "check before AND
        // after locking", so two near-simultaneous calls for the same payment
        // can never both pass the earlier pending-check and renew twice
        try {
            DB::transaction(function () use ($payment, $verified) {
                $locked = GatewayPayment::whereKey($payment->id)->lockForUpdate()->first();
                if ($locked->status !== 'pending') {
                    return;
                }

                $this->confirmSubscriptionRenewal($locked, $verified);
            });
        } catch (\Throwable $e) {
            // the money was already confirmed real by the gateway at this point.
            // This can never be silently swallowed: log loudly so an admin
            // reconciles, and leave the payment 'pending' (not 'failed') so it
            // is obviously unresolved.
            Log::critical('Gateway payment confirmed by provider but the subscription renewal failed — needs manual reconciliation', [
                'payment_id' => $payment->id, 'shop_id' => $payment->shop_id, 'amount' => (string) $payment->amount,
                'provider' => $provider, 'error' => $e->getMessage(),
            ]);

            return ['body' => ['ok' => false, 'message' => 'renewal_failed_after_payment'], 'status' => 500, 'reference' => $payment->reference, 'redirect_route' => $redirectRoute];
        }

        return ['body' => ['ok' => true], 'status' => 200, 'reference' => $payment->reference, 'redirect_route' => $redirectRoute];
    }

    /**
     * Mirrors what Admin\SubscriptionController::store() does for a manual
     * cash entry -- extends subscription_expiry and records a
     * SubscriptionPayment row -- except admin_id stays null (no human
     * admin acted) and gateway_payment_id traces back to this payment.
     * Called with $locked already row-locked and re-checked as still
     * 'pending' by the caller, same discipline as the sale-creation branch.
     */
    private function confirmSubscriptionRenewal(GatewayPayment $locked, array $verified): void
    {
        // resolved via subscriptionShop() -- an owner who happened to be
        // switched into a billing_follows_parent branch when they tapped
        // "renew" still extends the one combined row both shops actually
        // bill from, not that branch's own unused column (re-fetched by id
        // rather than reusing the lazy relation, so the row we lock is the
        // same row we then update).
        $billedShopId = Shop::whereKey($locked->shop_id)->firstOrFail()->subscriptionShop()->id;
        $shop = Shop::whereKey($billedShopId)->lockForUpdate()->first();
        $months = (int) ($locked->checkout_payload['months'] ?? 1);

        // extends from whichever is later: today, or a still-active
        // subscription's current expiry -- a renewal paid a few days early
        // never loses those remaining days
        $base = $shop->subscription_expiry && $shop->subscription_expiry->isFuture()
            ? $shop->subscription_expiry
            : now();
        $nextDue = $base->copy()->addMonths($months);

        $shop->update(['subscription_expiry' => $nextDue, 'status' => 'active']);

        $subscriptionPayment = SubscriptionPayment::create([
            'shop_id' => $shop->id,
            'gateway_payment_id' => $locked->id,
            'plan' => $shop->plan,
            'amount' => $locked->amount,
            'month' => now()->format('Y-m'),
            'method' => $locked->provider,
            'paid_on' => now()->toDateString(),
            'next_due' => $nextDue->toDateString(),
            'note' => 'Auto-renewed via '.ucfirst($locked->provider),
        ]);

        $shop->owner?->notify(new \App\Notifications\PaymentReceived($subscriptionPayment));

        $locked->update([
            'status' => 'completed',
            'gateway_transaction_id' => $verified['gateway_transaction_id'] ?? $locked->gateway_transaction_id,
        ]);
    }
}
