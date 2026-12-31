import { Link } from '@inertiajs/react';
import { type ReactNode } from 'react';

const navigation = [
    { label: 'Today', href: '/dashboard' },
    { label: 'Calendar', href: '/calendar' },
    { label: 'Appointments', href: '/appointments' },
];

export function DashboardLayout({ heading, children }: { heading: string; children: ReactNode }) {
    return (
        <div className="min-h-screen bg-slate-50">
            <header className="border-b border-slate-200 bg-white">
                <div className="mx-auto max-w-6xl px-4 py-4">
                    <div className="flex items-center justify-between">
                        <p className="text-lg font-semibold text-slate-900">Slotwise</p>
                        <nav className="flex gap-4 text-sm text-slate-600">
                            {navigation.map((item) => (
                                <Link key={item.href} href={item.href} className="hover:text-slate-900">
                                    {item.label}
                                </Link>
                            ))}
                        </nav>
                    </div>
                </div>
            </header>
            <main className="mx-auto max-w-6xl px-4 py-8">
                <h1 className="mb-6 text-2xl font-semibold text-slate-900">{heading}</h1>
                {children}
            </main>
        </div>
    );
}
