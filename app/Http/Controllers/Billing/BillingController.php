<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\CheckoutRequest;
use App\Models\Subscription as CashierSubscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\PlanGate;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Cashier\Invoice;

/**
 * Billing routes (M9, contracts/api.md billing section + contracts/billing.md
 * checkout flow): owner-only Inertia page, Stripe Checkout session creation
 * (subscription mode, remaining onboarding trial honored via trial_end), and
 * the Customer Portal redirect. The app never trusts the redirect back —
 * plan flips happen only on webhooks.
 */
final class BillingController extends Controller
{
    public function index(): Response
    {
        $tenant = Tenant::query()->findOrFail(TenantContext::requiredId());

        return Inertia::render('Billing/Index', [
            'plan' => PlanGate::effectivePlan($tenant)->value,
            'trial' => [
                'onTrial' => $tenant->trial_ends_at !== null && $tenant->trial_ends_at->isFuture(),
                'endsAt' => $tenant->trial_ends_at?->toIso8601String(),
            ],
            'subscription' => $this->subscriptionSummary($tenant),
            'paymentFailedAt' => $tenant->payment_failed_at?->toIso8601String(),
            'invoices' => $this->invoiceSummary($tenant),
        ]);
    }

    public function checkout(CheckoutRequest $request): RedirectResponse
    {
        $tenant = Tenant::query()->findOrFail(TenantContext::requiredId());
        $priceId = $request->priceId();

        $builder = $tenant->newSubscription($request->plan(), $priceId);

        // Remaining onboarding trial is passed to Stripe so it honors it
        // (contracts/billing.md checkout flow step 2).
        if ($tenant->trial_ends_at !== null && $tenant->trial_ends_at->isFuture()) {
            $builder->trialUntil($tenant->trial_ends_at);
        }

        $checkout = $builder->checkout(
            [
                'success_url' => route('billing').'?checkout=completed',
                'cancel_url' => route('billing').'?checkout=cancelled',
                'metadata' => ['tenant_id' => (string) $tenant->id],
            ],
            $this->customerOptions($tenant),
        );

        $url = $checkout->asStripeCheckoutSession()->url;

        return redirect()->away(is_string($url) ? $url : route('billing'));
    }

    public function portal(Request $request): RedirectResponse
    {
        $tenant = Tenant::query()->findOrFail(TenantContext::requiredId());

        if (! $tenant->hasStripeId()) {
            return redirect()->route('billing')
                ->with('notice', 'There is no Stripe customer for this tenant yet — start a checkout first.');
        }

        return redirect()->away($tenant->billingPortalUrl(route('billing')));
    }

    /**
     * @return array{type: string, status: string, priceId: string|null, trialEndsAt: string|null, endsAt: string|null}|null
     */
    private function subscriptionSummary(Tenant $tenant): ?array
    {
        $active = $tenant->subscriptions()->whereIn('stripe_status', ['active', 'trialing'])->first();

        if (! $active instanceof CashierSubscription) {
            return null;
        }

        return [
            'type' => $active->type,
            'status' => $active->stripe_status,
            'priceId' => $active->stripe_price,
            'trialEndsAt' => $active->trial_ends_at?->toIso8601String(),
            'endsAt' => $active->ends_at?->toIso8601String(),
        ];
    }

    /**
     * Invoices summary for the billing page; an unreachable Stripe API must
     * never take the billing page down (failures degrade to an empty list).
     *
     * @return list<array{id: string, total: string, status: string, date: string}>
     */
    private function invoiceSummary(Tenant $tenant): array
    {
        if (! $tenant->hasStripeId()) {
            return [];
        }

        try {
            $invoices = collect($tenant->invoicesIncludingPending())->take(5);

            $summary = [];

            foreach ($invoices as $invoice) {
                $summary[] = $this->invoiceEntry($invoice);
            }

            return $summary;
        } catch (\Throwable $error) {
            Log::warning('Stripe invoice fetch failed — rendering billing page without invoices.', [
                'code' => 'INVOICE_FETCH_FAILED',
                'tenant_id' => $tenant->id,
                'error' => $error->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * @return array{id: string, total: string, status: string, date: string}
     */
    private function invoiceEntry(Invoice $invoice): array
    {
        $stripeInvoice = $invoice->asStripeInvoice();
        $created = $stripeInvoice->created;
        $status = $stripeInvoice->status;

        return [
            'id' => $stripeInvoice->id ?? '',
            'total' => is_int($stripeInvoice->total) ? (string) $stripeInvoice->total : '0',
            'status' => is_string($status) ? $status : 'unknown',
            'date' => is_int($created)
                ? Carbon::createFromTimestamp($created, 'UTC')->toIso8601String()
                : '',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function customerOptions(Tenant $tenant): array
    {
        $owner = $tenant->owners()->first();

        return $owner instanceof User ? ['email' => $owner->email] : [];
    }
}
