import { useEffect, useState } from 'react';

interface SlotGridProps {
    slotsUrl: string;
    serviceId: number | null;
    staffId: number | null;
    selected: string | null;
    onSelect: (slot: string) => void;
    date?: string;
    onDateChange?: (date: string) => void;
}

function todayIso(): string {
    return new Date().toISOString().slice(0, 10);
}

/**
 * The live slot list (GET /{slug}/slots): a date picker plus the computed
 * grid for the chosen service/staff/day. Empty, loading and error states
 * are explicit — a silent grid is a broken grid.
 */
export function SlotGrid({ slotsUrl, serviceId, staffId, selected, onSelect, date, onDateChange }: SlotGridProps) {
    const [internalDate, setInternalDate] = useState(todayIso());
    const [slots, setSlots] = useState<string[]>([]);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const activeDate = date ?? internalDate;
    const setDate = onDateChange ?? setInternalDate;

    useEffect(() => {
        if (serviceId === null || staffId === null) {
            setSlots([]);

            return;
        }

        const controller = new AbortController();
        setLoading(true);
        setError(null);

        fetch(`${slotsUrl}?service_id=${serviceId}&staff_id=${staffId}&date=${activeDate}`, {
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error('slots request failed');
                }

                return response.json() as Promise<{ slots: string[] }>;
            })
            .then((data) => setSlots(data.slots))
            .catch((cause: unknown) => {
                if (cause instanceof DOMException && cause.name === 'AbortError') {
                    return;
                }

                setError('Could not load available slots — please try again.');
            })
            .finally(() => setLoading(false));

        return () => controller.abort();
    }, [slotsUrl, serviceId, staffId, activeDate]);

    return (
        <section className="rounded-lg border border-slate-200 bg-white p-4">
            <div className="mb-3 flex items-center justify-between">
                <h2 className="text-sm font-medium text-slate-700">Available times</h2>
                <input
                    type="date"
                    value={activeDate}
                    min={todayIso()}
                    onChange={(event) => setDate(event.target.value)}
                    className="rounded border border-slate-300 px-2 py-1 text-sm"
                />
            </div>

            {error !== null && <p className="mb-2 rounded bg-rose-50 px-3 py-2 text-sm text-rose-700">{error}</p>}
            {loading && <p className="py-4 text-center text-sm text-slate-500">Loading available times…</p>}
            {!loading && error === null && slots.length === 0 && serviceId !== null && staffId !== null && (
                <p className="py-4 text-center text-sm text-slate-500">
                    No open slots on this day — try another date or team member.
                </p>
            )}
            {serviceId === null || staffId === null ? (
                <p className="py-4 text-center text-sm text-slate-500">Pick a service and a team member first.</p>
            ) : null}

            {!loading && error === null && slots.length > 0 && (
                <div className="grid grid-cols-3 gap-2 sm:grid-cols-5">
                    {slots.map((slot) => (
                        <button
                            key={slot}
                            type="button"
                            onClick={() => onSelect(slot)}
                            className={`rounded border px-2 py-1.5 text-sm ${
                                selected === slot
                                    ? 'border-indigo-600 bg-indigo-600 text-white'
                                    : 'border-slate-300 bg-white text-slate-700 hover:border-indigo-400'
                            }`}
                        >
                            {slot}
                        </button>
                    ))}
                </div>
            )}
        </section>
    );
}
