import '../css/app.css';
import { createInertiaApp } from '@inertiajs/react';
import createServer from '@inertiajs/react/server';
import { createElement } from 'react';
import { renderToString } from 'react-dom/server';

/**
 * SSR entry (ADR-005). `vite build --ssr` produces this bundle; the Node
 * sidecar that would execute it cannot run per-request on the serverless
 * runtime, so client-side rendering remains the shipped default
 * (config/inertia.php ssr.enabled = false). Deployments with a Node runtime
 * flip the flag — no code changes needed.
 */
const pages = import.meta.glob('./Pages/**/*.tsx', { eager: true });

void createServer((page) =>
    createInertiaApp({
        page,
        // v2.3's SSR runner awaits render(appElement) to produce the HTML
        // string, so react-dom/server's renderToString is the documented
        // renderer for this version.
        render: renderToString,
        title: (title) => `${title} — Slotwise`,
        resolve: (name) => {
            const component = pages[`./Pages/${name}.tsx`];

            if (component === undefined) {
                throw new Error(`Inertia page not found: ${name}`);
            }

            return component;
        },
        setup({ App, props }) {
            return createElement(App, { ...props });
        },
    }),
);
