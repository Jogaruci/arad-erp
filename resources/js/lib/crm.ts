/** CRM helpers: colours of stages, timers, sizes. */

export interface Stage {
    id: number;
    name: string;
    kind: 'open' | 'won' | 'lost';
    probability: number;
    color: string;
}
export interface Option {
    id: number;
    name: string;
}
export interface LeadItem {
    item_uuid: string | null;
    code?: string | null;
    name?: string | null;
    part_number?: string | null;
    description: string;
    quantity: string;
}
export interface MailboxInfo {
    email: string;
    display_name: string | null;
    username: string | null;
    password_set: boolean;
    smtp_host: string | null;
    smtp_port: number;
    smtp_encryption: string;
    imap_host: string | null;
    imap_port: number;
    imap_encryption: string;
    inbox_folder: string;
    sent_folder: string;
    read_sent: boolean;
    copy_to_sent: boolean;
    enabled: boolean;
    checked_local: string | null;
    error: string | null;
}
export interface Timer {
    due_at: string | null;
    kind: 'first_response' | 'next_action' | null;
    state: 'overdue' | 'today' | 'ok' | 'none';
    local: string | null;
}

/** Tailwind classes per stage colour (written out, so the build keeps them). */
export const STAGE_COLORS: Record<string, { dot: string; chip: string; head: string }> = {
    slate: { dot: 'bg-slate-500', chip: 'bg-slate-100 text-slate-800 dark:bg-slate-800 dark:text-slate-100', head: 'border-t-slate-500' },
    gray: { dot: 'bg-gray-400', chip: 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-200', head: 'border-t-gray-400' },
    blue: { dot: 'bg-blue-500', chip: 'bg-blue-100 text-blue-800 dark:bg-blue-950 dark:text-blue-200', head: 'border-t-blue-500' },
    cyan: { dot: 'bg-cyan-500', chip: 'bg-cyan-100 text-cyan-800 dark:bg-cyan-950 dark:text-cyan-200', head: 'border-t-cyan-500' },
    teal: { dot: 'bg-teal-500', chip: 'bg-teal-100 text-teal-800 dark:bg-teal-950 dark:text-teal-200', head: 'border-t-teal-500' },
    green: { dot: 'bg-green-600', chip: 'bg-green-100 text-green-800 dark:bg-green-950 dark:text-green-200', head: 'border-t-green-600' },
    lime: { dot: 'bg-lime-500', chip: 'bg-lime-100 text-lime-800 dark:bg-lime-950 dark:text-lime-200', head: 'border-t-lime-500' },
    amber: { dot: 'bg-amber-500', chip: 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200', head: 'border-t-amber-500' },
    orange: { dot: 'bg-orange-500', chip: 'bg-orange-100 text-orange-900 dark:bg-orange-950 dark:text-orange-200', head: 'border-t-orange-500' },
    red: { dot: 'bg-red-600', chip: 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-200', head: 'border-t-red-600' },
    pink: { dot: 'bg-pink-500', chip: 'bg-pink-100 text-pink-800 dark:bg-pink-950 dark:text-pink-200', head: 'border-t-pink-500' },
    violet: { dot: 'bg-violet-500', chip: 'bg-violet-100 text-violet-800 dark:bg-violet-950 dark:text-violet-200', head: 'border-t-violet-500' },
};
export const stageColor = (c: string | null | undefined) => STAGE_COLORS[c ?? 'slate'] ?? STAGE_COLORS.slate;

export const PRIORITY_CLASS: Record<string, string> = {
    hot: 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-200',
    warm: 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200',
    cold: 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-200',
};

export const STATUS_CLASS: Record<string, string> = {
    pending: 'bg-violet-100 text-violet-800 dark:bg-violet-950 dark:text-violet-200',
    open: 'bg-muted text-foreground',
    won: 'bg-green-600 text-white',
    lost: 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-200',
    rejected: 'bg-gray-200 text-gray-700 dark:bg-gray-800 dark:text-gray-300',
};

/** "in 3 h", "2 d overdue" */
export function relative(iso: string | null, now = Date.now()): string {
    if (!iso) return '';
    const diff = new Date(iso).getTime() - now;
    const abs = Math.abs(diff) / 60000;
    const text = abs < 60 ? `${Math.max(1, Math.round(abs))} min` : abs < 60 * 48 ? `${Math.round(abs / 60)} h` : `${Math.round(abs / 1440)} d`;
    return diff < 0 ? `${text} overdue` : `in ${text}`;
}

export const TIMER_CLASS: Record<string, string> = {
    overdue: 'bg-red-600 text-white',
    today: 'bg-amber-400 text-amber-950',
    ok: 'bg-green-100 text-green-800 dark:bg-green-950 dark:text-green-200',
    none: 'bg-muted text-muted-foreground',
};

export function fileSize(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
    return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

export function money(v: string | number | null | undefined, currency: string | null | undefined): string {
    if (v === null || v === undefined || v === '') return '';
    return `${Number(v).toLocaleString('en-IN', { maximumFractionDigits: 0 })} ${currency ?? ''}`.trim();
}

/** Now + n hours as "YYYY-MM-DDTHH:00" for datetime-local inputs, in the CRM time zone (all CRM times are typed in it). */
export function inputDate(addHours = 24, timeZone = 'Asia/Kolkata'): string {
    const d = new Date(Date.now() + addHours * 3600000);
    let parts: Record<string, string> = {};
    try {
        parts = Object.fromEntries(
            new Intl.DateTimeFormat('en-GB', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', hourCycle: 'h23' })
                .formatToParts(d)
                .map((p) => [p.type, p.value]),
        );
    } catch {
        const p = (n: number) => String(n).padStart(2, '0');
        parts = { year: String(d.getFullYear()), month: p(d.getMonth() + 1), day: p(d.getDate()), hour: p(d.getHours()) };
    }
    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:00`;
}
