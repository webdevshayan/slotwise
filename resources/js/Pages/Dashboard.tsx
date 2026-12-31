import { DashboardLayout } from '../Components/DashboardLayout';
import { StatusBadge } from '../Components/StatusBadge';
import type { AppointmentSummary, TenantSummary } from '../types';

interface DashboardPageProps {
    tenant: TenantSummary & { plan: string; trial_ends_at: string | null };
    counts: { services: number; staff: number; clients: number; appointments: number };
    today: AppointmentSummary[];
}

function hhmm(iso: string, timezone: string): string {
    return new Intl.DateTimeFormat('en-GB', {
        hour: '2-digit',
        minute: '2-digit',
        timeZone: timezone,
    }).format(new Date(iso));
}

export default function Dashboard({ tenant, counts, today }: DashboardPageProps) {
    return (
        <DashboardLayout heading={`Today at ${tenant.name}`}>
            <div className="mb-6 grid grid-cols-2 gap-3 sm:grid-cols-4">
                {[
                    ['Services', counts.services],
                    ['Staff', counts.staff],
                    ['Clients', counts.clients],
                    ['Appointments', counts.appointments],
                ].map(([label, value]) => (
                    <div key={String(label)} className="rounded-lg border border-slate-200 bg-white p-4">
                        <p className="text-2xl font-semibold text-slate-900">{value}</p>
                        <p className="text-xs text-slate-500">{label}</p>
                    </div>
                ))}
            </div>

            <section className="rounded-lg border border-slate-200 bg-white">
                <div className="border-b border-slate-200 px-4 py-3">
                    <h2 className="text-sm font-medium text-slate-700">Today's appointments ({tenant.timezone})</h2>
                </div>
                {today.length === 0 && (
                    <p className="px-4 py-8 text-center text-sm text-slate-500">
                        Nothing booked today yet — share your public page to fill the day.
                    </p>
                )}
                {today.length > 0 && (
                    <ul className="divide-y divide-slate-100">
                        {today.map((appointment) => (
                            <li key={appointment.id} className="flex items-center gap-3 px-4 py-3 text-sm">
                                <span className="w-12 font-mono text-slate-500">{hhmm(appointment.starts_at, tenant.timezone)}</span>
                                <span className="flex-1 text-slate-900">{appointment.service_name}</span>
                                <span className="w-32 text-slate-500">{appointment.staff_title}</span>
                                <span className="w-36 text-slate-500">{appointment.client_name}</span>
                                <StatusBadge status={appointment.status} />
                            </li>
                        ))}
                    </ul>
                )}
            </section>
        </DashboardLayout>
    );
}
