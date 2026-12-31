import { Link } from '@inertiajs/react';
import { DashboardLayout } from '../../Components/DashboardLayout';
import type { AuditEntry, Paginated } from '../../types';

interface AuditLogPageProps {
    entries: Paginated<AuditEntry>;
}

function diffSummary(entry: AuditEntry): string {
    const diff = entry.diff_json;
    const before = JSON.stringify(diff.before ?? {});
    const after = JSON.stringify(diff.after ?? {});

    return `${before} → ${after}`;
}

export default function AuditLog({ entries }: AuditLogPageProps) {
    return (
        <DashboardLayout heading="Audit log">
            <section className="rounded-lg border border-slate-200 bg-white">
                {entries.data.length === 0 && (
                    <p className="px-4 py-8 text-center text-sm text-slate-500">No audit entries yet.</p>
                )}
                {entries.data.length > 0 && (
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b border-slate-200 text-left text-xs text-slate-500">
                                <th className="px-4 py-2">When</th>
                                <th className="px-4 py-2">Action</th>
                                <th className="px-4 py-2">Subject</th>
                                <th className="px-4 py-2">Actor</th>
                                <th className="px-4 py-2">Diff</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {entries.data.map((entry) => (
                                <tr key={entry.id}>
                                    <td className="whitespace-nowrap px-4 py-2 font-mono text-xs text-slate-500">
                                        {entry.created_at.slice(0, 19).replace('T', ' ')}
                                    </td>
                                    <td className="px-4 py-2 font-medium text-slate-900">{entry.action}</td>
                                    <td className="px-4 py-2 text-slate-500">
                                        {entry.subject_type}#{entry.subject_id}
                                    </td>
                                    <td className="px-4 py-2 text-slate-500">{entry.actor}</td>
                                    <td className="px-4 py-2 font-mono text-xs text-slate-500">{diffSummary(entry)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </section>

            <div className="mt-4 flex justify-between text-sm">
                {entries.links.prev !== null && (
                    <Link href={entries.links.prev} preserveState className="text-indigo-600 hover:underline">← Newer</Link>
                ) || <span />}
                {entries.links.next !== null && (
                    <Link href={entries.links.next} preserveState className="text-indigo-600 hover:underline">Older →</Link>
                ) || <span />}
            </div>
        </DashboardLayout>
    );
}
