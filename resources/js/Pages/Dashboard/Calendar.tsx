import { Link } from '@inertiajs/react';
import { DashboardLayout } from '../../Components/DashboardLayout';
import { StatusBadge } from '../../Components/StatusBadge';
import type { AppointmentSummary } from '../../types';

interface DayBucket {
    date: string;
    label: string;
    appointments: AppointmentSummary[];
}

interface CalendarPageProps {
    week: number;
    weekStart: string;
    weekEnd: string;
    days: DayBucket[];
    prevWeekUrl: string | null;
    nextWeekUrl: string;
}

export default function Calendar({ week, weekStart, weekEnd, days, prevWeekUrl, nextWeekUrl }: CalendarPageProps) {
    return (
        <DashboardLayout heading={`Week of ${weekStart}`}>
            <div className="mb-4 flex items-center justify-between">
                <span className="text-sm text-slate-500">
                    {weekStart} → {weekEnd}
                    {week > 0 && ` (${week} week${week === 1 ? '' : 's'} ahead)`}
                </span>
                <div className="flex gap-2 text-sm">
                    {prevWeekUrl !== null && (
                        <Link href={prevWeekUrl} className="rounded border border-slate-300 px-3 py-1.5 hover:bg-slate-100">
                            ← Previous week
                        </Link>
                    )}
                    <Link href={nextWeekUrl} className="rounded border border-slate-300 px-3 py-1.5 hover:bg-slate-100">
                        Next week →
                    </Link>
                </div>
            </div>

            <div className="grid gap-3 md:grid-cols-7">
                {days.map((day) => (
                    <section key={day.date} className="rounded-lg border border-slate-200 bg-white p-2">
                        <p className="mb-2 text-xs font-medium text-slate-700">{day.label}</p>
                        {day.appointments.length === 0 && (
                            <p className="py-2 text-center text-xs text-slate-400">—</p>
                        )}
                        <ul className="space-y-1">
                            {day.appointments.map((appointment) => (
                                <li key={appointment.id} className="rounded bg-slate-50 px-2 py-1.5">
                                    <p className="text-xs font-medium text-slate-900">
                                        {appointment.starts_at.slice(11, 16)} · {appointment.service_name}
                                    </p>
                                    <p className="text-xs text-slate-500">{appointment.client_name}</p>
                                    <div className="mt-1"><StatusBadge status={appointment.status} /></div>
                                </li>
                            ))}
                        </ul>
                    </section>
                ))}
            </div>
        </DashboardLayout>
    );
}
