import { router } from '@inertiajs/react';
import { useState } from 'react';
import { PublicLayout } from '../../Components/PublicLayout';
import { SlotGrid } from '../../Components/SlotGrid';
import type { ServiceSummary, StaffSummary, TenantSummary } from '../../types';

interface BookingPageProps {
    tenant: TenantSummary;
    services: ServiceSummary[];
    staff: StaffSummary[];
    slotsUrl: string;
    bookUrl: string;
}

const price = (minor: number): string => `$${(minor / 100).toFixed(2)}`;

export default function Booking({ tenant, services, staff, slotsUrl, bookUrl }: BookingPageProps) {
    const [serviceId, setServiceId] = useState<number | null>(null);
    const [staffId, setStaffId] = useState<number | null>(null);
    const [slot, setSlot] = useState<string | null>(null);
    const [form, setForm] = useState({ name: '', email: '', phone: '', notes: '' });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [submitting, setSubmitting] = useState(false);

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        setSubmitting(true);
        setErrors({});

        router.post(bookUrl, {
            service_id: serviceId,
            staff_id: staffId,
            starts_at: slot,
            client: { name: form.name, email: form.email, phone: form.phone || null },
            notes: form.notes || null,
        }, {
            onError: (bag) => setErrors(bag),
            onFinish: () => setSubmitting(false),
        });
    };

    return (
        <PublicLayout tenant={tenant}>
            <div className="space-y-6">
                <section className="rounded-lg border border-slate-200 bg-white p-4">
                    <h2 className="mb-3 text-sm font-medium text-slate-700">1. Choose a service</h2>
                    <div className="grid gap-2 sm:grid-cols-2">
                        {services.map((service) => (
                            <button
                                key={service.id}
                                type="button"
                                onClick={() => { setServiceId(service.id); setSlot(null); }}
                                className={`rounded border px-3 py-2 text-left ${
                                    serviceId === service.id
                                        ? 'border-indigo-600 bg-indigo-50'
                                        : 'border-slate-300 bg-white hover:border-indigo-400'
                                }`}
                            >
                                <span className="block text-sm font-medium text-slate-900">{service.name}</span>
                                <span className="block text-xs text-slate-500">
                                    {service.duration_min} min · {price(service.price)}
                                </span>
                            </button>
                        ))}
                    </div>
                    {errors.service_id && <p className="mt-2 text-sm text-rose-700">{errors.service_id}</p>}
                </section>

                <section className="rounded-lg border border-slate-200 bg-white p-4">
                    <h2 className="mb-3 text-sm font-medium text-slate-700">2. Choose a team member</h2>
                    <div className="grid gap-2 sm:grid-cols-3">
                        {staff.map((member) => (
                            <button
                                key={member.id}
                                type="button"
                                onClick={() => { setStaffId(member.id); setSlot(null); }}
                                className={`rounded border px-3 py-2 text-left ${
                                    staffId === member.id
                                        ? 'border-indigo-600 bg-indigo-50'
                                        : 'border-slate-300 bg-white hover:border-indigo-400'
                                }`}
                            >
                                <span className="flex items-center gap-2 text-sm font-medium text-slate-900">
                                    <span
                                        className="inline-block h-3 w-3 rounded-full"
                                        style={{ backgroundColor: member.color }}
                                    />
                                    {member.title}
                                </span>
                            </button>
                        ))}
                    </div>
                    {errors.staff_id && <p className="mt-2 text-sm text-rose-700">{errors.staff_id}</p>}
                </section>

                <SlotGrid
                    slotsUrl={slotsUrl}
                    serviceId={serviceId}
                    staffId={staffId}
                    selected={slot}
                    onSelect={setSlot}
                />
                {errors.starts_at && <p className="text-sm text-rose-700">{errors.starts_at}</p>}

                <section className="rounded-lg border border-slate-200 bg-white p-4">
                    <h2 className="mb-3 text-sm font-medium text-slate-700">3. Your details</h2>
                    <form onSubmit={submit} className="space-y-3">
                        <input
                            type="text"
                            placeholder="Full name"
                            required
                            value={form.name}
                            onChange={(event) => setForm({ ...form, name: event.target.value })}
                            className="w-full rounded border border-slate-300 px-3 py-2 text-sm"
                        />
                        {errors['client.name'] && <p className="text-sm text-rose-700">{errors['client.name']}</p>}
                        <input
                            type="email"
                            placeholder="Email"
                            required
                            value={form.email}
                            onChange={(event) => setForm({ ...form, email: event.target.value })}
                            className="w-full rounded border border-slate-300 px-3 py-2 text-sm"
                        />
                        {errors['client.email'] && <p className="text-sm text-rose-700">{errors['client.email']}</p>}
                        <input
                            type="tel"
                            placeholder="Phone (optional)"
                            value={form.phone}
                            onChange={(event) => setForm({ ...form, phone: event.target.value })}
                            className="w-full rounded border border-slate-300 px-3 py-2 text-sm"
                        />
                        <textarea
                            placeholder="Notes (optional)"
                            value={form.notes}
                            onChange={(event) => setForm({ ...form, notes: event.target.value })}
                            className="w-full rounded border border-slate-300 px-3 py-2 text-sm"
                        />
                        {slot === null && (
                            <p className="text-sm text-slate-500">Pick an available time above to enable booking.</p>
                        )}
                        <button
                            type="submit"
                            disabled={slot === null || submitting}
                            className="w-full rounded bg-indigo-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                        >
                            {submitting ? 'Booking…' : 'Book appointment'}
                        </button>
                    </form>
                </section>
            </div>
        </PublicLayout>
    );
}
