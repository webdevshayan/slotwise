import { type ReactNode } from 'react';
import type { TenantSummary } from '../types';

export function PublicLayout({ tenant, children }: { tenant: TenantSummary; children: ReactNode }) {
    return (
        <div className="min-h-screen bg-slate-50">
            <header className="border-b border-slate-200 bg-white">
                <div className="mx-auto max-w-3xl px-4 py-5">
                    <p className="text-2xl font-semibold text-slate-900">{tenant.name}</p>
                    <p className="text-sm text-slate-500">Book an appointment at {tenant.name}</p>
                </div>
            </header>
            <main className="mx-auto max-w-3xl px-4 py-8">{children}</main>
            <footer className="py-6 text-center text-xs text-slate-400">
                Powered by Slotwise · {tenant.timezone}
            </footer>
        </div>
    );
}
