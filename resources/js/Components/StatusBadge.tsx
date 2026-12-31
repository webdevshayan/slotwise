import type { AppointmentStatusValue } from '../types';

const styles: Record<AppointmentStatusValue, string> = {
    booked: 'bg-indigo-100 text-indigo-700',
    done: 'bg-emerald-100 text-emerald-700',
    cancelled: 'bg-rose-100 text-rose-700',
    no_show: 'bg-amber-100 text-amber-700',
};

const labels: Record<AppointmentStatusValue, string> = {
    booked: 'Booked',
    done: 'Done',
    cancelled: 'Cancelled',
    no_show: 'No-show',
};

export function StatusBadge({ status }: { status: AppointmentStatusValue }) {
    return (
        <span className={`inline-block rounded-full px-2.5 py-0.5 text-xs font-medium ${styles[status]}`}>
            {labels[status]}
        </span>
    );
}
