{{--
    Owner notice for invoice.payment_failed (contracts/billing.md). Stripe
    retries the charge natively; this email is the "flag tenant, email
    owner" action.
--}}
Hello,

A payment for {{ $tenantName }} failed on Stripe.

Stripe will retry the charge automatically. Meanwhile the tenant has been
flagged and booking capabilities may be restricted until the subscription is
back in good standing.

If the payment method on file has changed, update it via the billing portal
({{ config('app.url') }}/billing).
