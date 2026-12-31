import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { DashboardLayout } from '../../../Components/DashboardLayout';
import { StatusBadge } from '../../../Components/StatusBadge';
import type { AppointmentSummary, Paginated } from '../../../types';

interface IndexPageProps {
    appointments: Paginated<AppointmentSummary>;
    filters: { from: string | null; to: string | null; staff_id: string | null; status: string | null };
}

const statuses = ['booked', 'done', 'cancelled', 'no_show'];

export default function Index({ appointments, filters }: IndexPageProps) {
    const [busyId, setBusyId] = useState<number | null>(null);
    const [form, setForm] = useState({
        from: filters.from ?? '',
        to: filters.to ?? '',
        status: filters.status ?? '',
    });

    const transition = (appointment: AppointmentSummary, action: string) => {
        setBusyId(appointment.id);

        router.post(`/appointments/${appointment.id}/${action}`, {}, {
            onFinish: () => setBusyId(null),
        });
    };

    const applyFilters = () => {
        router.get('/appointments', {
            from: form.from || null,
            to: form.to || null,
            status: form.status || null,
        }, { preserveState: true });
    };

    return (
        <DashboardLayout heading="Appointments">
            <div className="mb-4 flex flex-wrap items-end gap-2 rounded-lg border border-slate-200 bg-white p-3">
                <label className="text-xs text-slate-500">
                    From
                    <input
                        type="date"
                        value={form.from}
                        onChange={(event) => setForm({ ...form, from: event.target.value })}
                        className="block rounded border border-slate-300 px-2 py-1 text-sm"
                    />
                </label>
                <label className="text-xs text-slate-500">
                    To
                    <input
                        type="date"
                        value={form.to}
                        onChange={(event) => setForm({ ...form, to: event.target.value })}
                        className="block rounded border border-slate-300 px-2 py-1 text-sm"
                    />
                </label>
                <label className="text-xs text-slate-500">
                    Status
                    <select
                        value={form.status}
                        onChange={(event) => setForm({ ...form, status: event.target.value })}
                        className="block rounded border border-slate-300 px-2 py-1 text-sm"
                    >
                        <option value="">Any</option>
                        {statuses.map((status) => (
                            <option key={status} value={status}>{status.replace('_', ' ')}</option>
                        ))}
                    </select>
                </label>
                <button
                    type="button"
                    onClick={applyFilters}
                    className="rounded bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white"
                >
                    Apply
                </button>
            </div>

            <section className="rounded-lg border border-slate-200 bg-white">
                {appointments.data.length === 0 && (
                    <p className="px-4 py-8 text-center text-sm text-slate-500">No appointments match these filters.</p>
                )}
                {appointments.data.length > 0 && (
                    <ul className="divide-y divide-slate-100">
                        {appointments.data.map((appointment) => (
                            <li key={appointment.id} className="flex flex-wrap items-center gap-2 px-4 py-3 text-sm">
                                <span className="font-mono text-xs text-slate-500">{appointment.starts_at.slice(0, 16).replace('T', ' ')}</span>
                                <span className="flex-1 text-slate-900">{appointment.service_name}</span>
                                <span className="w-28 text-slate-500">{appointment.staff_title}</span>
                                <span className="w-32 text-slate-500">{appointment.client_name}</span>
                                <StatusBadge status={appointment.status} />
                                {appointment.status === 'booked' && (
                                    <span className="flex gap-1">
                                        <button
                                            type="button"
                                            disabled={busyId === appointment.id}
                                            onClick={() => transition(appointment, 'complete')}
                                            className="rounded border border-emerald-300 px-2 py-0.5 text-xs text-emerald-700 hover:bg-emerald-50 disabled:opacity-50"
                                        >
                                            Complete
                                        </button>
                                        <button
                                            type="button"
                                            disabled={busyId === appointment.id}
                                            onClick={() => transition(appointment, 'cancel')}
                                            className="rounded border border-rose-300 px-2 py-0.5 text-xs text-rose-700 hover:bg-rose-50 disabled:opacity-50"
                                        >
                                            Cancel
                                        </button>
                                        <button
                                            type="button"
                                            disabled={busyId === appointment.id}
                                            onClick={() => transition(appointment, 'no-show')}
                                            className="rounded border border-amber-300 px-2 py-0.5 text-xs text-amber-700 hover:bg-amber-50 disabled:opacity-50"
                                        >
                                            No-show
                                        </button>
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <div className="mt-4 flex justify-between text-sm">
                {appointments.links.prev !== null && (
                    <Link href={appointments.links.prev} preserveState className="text-indigo-600 hover:underline">← Newer</Link>
                ) || <span />}
                {appointments.links.next !== null && (
                    <Link href={appointments.links.next} preserveState className="text-indigo-600 hover:underline">Older →</Link>
                ) || <span />}
            </div>
        </DashboardLayout>
    );
}
