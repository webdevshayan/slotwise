// @inertiajs/react ships its /server entry without bundled types; these are
// the shapes the SSR entry relies on (render takes a ReactNode and returns
// the rendered HTML string).
declare module '@inertiajs/react/server' {
    import type { Page } from '@inertiajs/core';

    export default function createServer(
        callback: (page: Page<Record<string, unknown>>) => Promise<unknown>,
    ): void;
}
