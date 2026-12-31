import { router } from '@inertiajs/react';
import { useState } from 'react';
import { PublicLayout } from '../../Components/PublicLayout';
import { SlotGrid } from '../../Components/SlotGrid';
import { StatusBadge } from '../../Components/StatusBadge';
import type { ConfirmationAppointment, TenantSummary } from '../../types';

interface ConfirmationPageProps {
    tenant: TenantSummary;
    appointment: ConfirmationAppointment & { service_id: number; staff_id: number };
    cancelUrl: string;
    rescheduleUrl: string;
    slotsUrl: string;
}

function localTime(iso: string, timezone: string): string {
    return new Intl.DateTimeFormat('en-GB', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        hour: '2-digit',
        minute: '2-digit',
        timeZone: timezone,
    }).format(new Date(iso));
}

export default function Confirmation({ tenant, appointment, cancelUrl, rescheduleUrl, slotsUrl }: ConfirmationPageProps) {
    const [slot, setSlot] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState<string | null>(null);

    const cancel = () => {
        setBusy(true);
        setMessage(null);

        router.post(cancelUrl, {}, {
            onError: (errors) => setMessage(errors.status ?? 'The appointment could not be cancelled.'),
            onFinish: () => setBusy(false),
        });
    };

    const reschedule = () => {
        if (slot === null) {
            return;
        }

        setBusy(true);
        setMessage(null);

        router.post(rescheduleUrl, { starts_at: slot }, {
            onError: (errors) => setMessage(errors.starts_at ?? errors.status ?? 'That time is no longer available.'),
            onFinish: () => setBusy(false),
        });
    };

    const canManage = appointment.status === 'booked';

    return (
        <PublicLayout tenant={tenant}>
            <div className="space-y-6">
                <section className="rounded-lg border border-slate-200 bg-white p-6">
                    <div className="mb-3 flex items-center justify-between">
                        <h1 className="text-xl font-semibold text-slate-900">Your appointment</h1>
                        <StatusBadge status={appointment.status} />
                    </div>
                    <dl className="space-y-1 text-sm text-slate-600">
                        <div><dt className="inline font-medium text-slate-900">When: </dt><dd className="inline">{localTime(appointment.starts_at, tenant.timezone)}</dd></div>
                        <div><dt className="inline font-medium text-slate-900">Service: </dt><dd className="inline">{appointment.service_name}</dd></div>
                        <div><dt className="inline font-medium text-slate-900">With: </dt><dd className="inline">{appointment.staff_title}</dd></div>
                        <div><dt className="inline font-medium text-slate-900">Name: </dt><dd className="inline">{appointment.client_name}</dd></div>
                    </dl>

                    {message !== null && (
                        <p className="mt-3 rounded bg-rose-50 px-3 py-2 text-sm text-rose-700">{message}</p>
                    )}

                    {canManage && (
                        <button
                            type="button"
                            onClick={cancel}
                            disabled={busy}
                            className="mt-4 rounded bg-rose-600 px-3 py-1.5 text-sm font-medium text-white disabled:opacity-50"
                        >
                            Cancel appointment
                        </button>
                    )}
                    {appointment.status === 'cancelled' && (
                        <p className="mt-3 text-sm text-slate-500">
                            This appointment is cancelled. Book a new one any time on our public page.
                        </p>
                    )}
                </section>

                {canManage && (
                    <section className="space-y-3">
                        <h2 className="text-sm font-medium text-slate-700">Move to another time</h2>
                        <SlotGrid
                            slotsUrl={slotsUrl}
                            serviceId={appointment.service_id}
                            staffId={appointment.staff_id}
                            selected={slot}
                            onSelect={setSlot}
                        />
                        {slot !== null && (
                            <button
                                type="button"
                                onClick={reschedule}
                                disabled={busy}
                                className="rounded bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white disabled:opacity-50"
                            >
                                Move to {slot}
                            </button>
                        )}
                    </section>
                )}
            </div>
        </PublicLayout>
    );
}
