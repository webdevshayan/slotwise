// Global declared for pages that call Ziggy's route() helper (e.g. the
// billing surfaces). Declaring the shape here keeps the shared build gate
// type-clean; wiring Ziggy (or an equivalent helper) at runtime belongs to
// the billing scope.
declare function route(name: string, params?: Record<string, unknown>): string;
