import { Head, useForm } from '@inertiajs/react';

/**
 * M9 billing page (contracts/api.md: GET /billing — plan, trial, invoices
 * summary). Self-contained: no shared UI components yet. Money arrives in
 * minor units (contracts/data.md) and is formatted here.
 */

type Plan = 'none' | 'starter' | 'pro';

interface BillingTrial {
    onTrial: boolean;
    endsAt: string | null;
}

interface BillingSubscription {
    type: string;
    status: string;
    priceId: string | null;
    trialEndsAt: string | null;
    endsAt: string | null;
}

interface BillingInvoice {
    id: string;
    total: string;
    status: string;
    date: string;
}

interface BillingProps {
    plan: Plan;
    trial: BillingTrial;
    subscription: BillingSubscription | null;
    paymentFailedAt: string | null;
    invoices: BillingInvoice[];
}

const PLAN_LABELS: Record<Plan, string> = {
    none: 'No subscription',
    starter: 'Starter',
    pro: 'Pro',
};

const PLAN_PRICES: Record<Exclude<Plan, 'none'>, string> = {
    starter: '$19/mo',
    pro: '$49/mo',
};

const PURCHASABLE: Array<Exclude<Plan, 'none'>> = ['starter', 'pro'];

function formatDateTime(iso: string | null): string {
    if (iso === null) {
        return '—';
    }

    return new Date(iso).toUTCString();
}

export default function Billing({
    plan,
    trial,
    subscription,
    paymentFailedAt,
    invoices,
}: BillingProps) {
    const checkout = useForm<{ plan: Exclude<Plan, 'none'> }>({ plan: 'starter' });

    return (
        <>
            <Head title="Billing" />

            <main className="mx-auto max-w-3xl px-6 py-10 text-slate-900">
                <h1 className="text-2xl font-semibold">Billing</h1>

                {paymentFailedAt !== null && (
                    <div role="alert" className="mt-6 rounded border border-red-300 bg-red-50 p-4 text-red-800">
                        A payment failed on {formatDateTime(paymentFailedAt)}. Update your payment
                        method via the billing portal to avoid losing access.
                    </div>
                )}

                <section className="mt-8 rounded border border-slate-200 bg-white p-6">
                    <h2 className="text-lg font-medium">Current plan</h2>
                    <p className="mt-2 text-3xl font-semibold">{PLAN_LABELS[plan]}</p>
                    <dl className="mt-4 grid grid-cols-2 gap-4 text-sm text-slate-600">
                        <div>
                            <dt className="font-medium text-slate-900">Trial</dt>
                            <dd>
                                {trial.onTrial
                                    ? `ends ${formatDateTime(trial.endsAt)}`
                                    : 'not on trial'}
                            </dd>
                        </div>
                        <div>
                            <dt className="font-medium text-slate-900">Subscription</dt>
                            <dd>
                                {subscription === null
                                    ? '—'
                                    : `${subscription.type} (${subscription.status})`}
                            </dd>
                        </div>
                    </dl>
                </section>

                <section className="mt-6 rounded border border-slate-200 bg-white p-6">
                    <h2 className="text-lg font-medium">Plans</h2>
                    <ul className="mt-4 space-y-4">
                        {PURCHASABLE.map((candidate) => (
                            <li key={candidate} className="flex items-center justify-between">
                                <span>
                                    <span className="font-medium">{PLAN_LABELS[candidate]}</span>{' '}
                                    <span className="text-slate-500">{PLAN_PRICES[candidate]}</span>
                                </span>
                                <form
                                    onSubmit={(event) => {
                                        event.preventDefault();
                                        checkout.setData('plan', candidate);
                                        checkout.post(route('billing.checkout'), {
                                            preserveScroll: true,
                                        });
                                    }}
                                >
                                    <button
                                        type="submit"
                                        disabled={checkout.processing || candidate === plan}
                                        className="rounded bg-slate-900 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                                    >
                                        {candidate === plan ? 'Current' : 'Choose'}
                                    </button>
                                </form>
                            </li>
                        ))}
                    </ul>
                    {checkout.errors.plan !== undefined && (
                        <p className="mt-3 text-sm text-red-700">{checkout.errors.plan}</p>
                    )}
                </section>

                <section className="mt-6 rounded border border-slate-200 bg-white p-6">
                    <h2 className="text-lg font-medium">Invoices</h2>
                    {invoices.length === 0 ? (
                        <p className="mt-2 text-sm text-slate-500">No invoices yet.</p>
                    ) : (
                        <table className="mt-3 w-full text-left text-sm">
                            <thead className="text-slate-500">
                                <tr>
                                    <th className="py-1 pr-4">Date</th>
                                    <th className="py-1 pr-4">Total</th>
                                    <th className="py-1 pr-4">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {invoices.map((invoice) => (
                                    <tr key={invoice.id} className="border-t border-slate-100">
                                        <td className="py-1 pr-4">{formatDateTime(invoice.date)}</td>
                                        <td className="py-1 pr-4">{invoice.total}</td>
                                        <td className="py-1 pr-4">{invoice.status}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                    <a
                        href={route('billing.portal')}
                        className="mt-4 inline-block rounded border border-slate-300 px-4 py-2 text-sm font-medium hover:bg-slate-50"
                    >
                        Manage billing in Stripe portal
                    </a>
                </section>
            </main>
        </>
    );
}
