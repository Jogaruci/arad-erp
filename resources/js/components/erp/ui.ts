/** Shared Tailwind classes for native form controls, matching components/ui/input. */
export const fieldClass =
    'flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50';

export const selectClass = `${fieldClass} h-10`;

export const checkboxClass = 'size-4 rounded border-input text-primary accent-[hsl(var(--primary))] focus:ring-ring';

export const tableClass = 'w-full text-left text-sm';
export const thClass = 'border-b bg-muted px-3 py-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground';
export const tdClass = 'border-b px-3 py-2 align-middle';

/** Compact select for toolbars (no w-full, so a fixed width can be set). */
export const toolbarSelectClass =
    'h-9 shrink-0 rounded-md border border-input bg-background px-2 py-1 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring';
