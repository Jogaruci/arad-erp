/** Small helpers of the HR pages (Indian formats: dd/mm/yyyy, ₹ 1,23,456.00). */
export const date = (v: string | null | undefined): string => {
    if (!v) return '–';
    const m = String(v).match(/^(\d{4})-(\d{2})-(\d{2})/);
    return m ? `${m[3]}/${m[2]}/${m[1]}` : String(v);
};
export const dateTime = (v: string | null | undefined): string =>
    v ? new Date(v).toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '–';
export const money = (v: number | string | null | undefined, decimals = 2): string =>
    v === null || v === undefined || v === '' ? '–' : Number(v).toLocaleString('en-IN', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
export const num = (v: number | string | null | undefined): string => (v === null || v === undefined || v === '' ? '–' : String(Number(Number(v).toFixed(2))));
export const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
export const monthName = (period: string | null | undefined): string => {
    if (!period) return '–';
    const [y, m] = String(period).split('-');
    return `${MONTHS[Number(m) - 1] ?? m} ${y}`;
};
export const shiftMonth = (ym: string, delta: number): string => {
    const [y, m] = ym.split('-').map(Number);
    const d = new Date(Date.UTC(y, m - 1 + delta, 1));
    return `${d.getUTCFullYear()}-${String(d.getUTCMonth() + 1).padStart(2, '0')}`;
};
export const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
export const statusClass: Record<string, string> = {
    pending: 'bg-amber-100 text-amber-800',
    submitted: 'bg-amber-100 text-amber-800',
    approved: 'bg-green-100 text-green-800',
    paid: 'bg-blue-100 text-blue-800',
    rejected: 'bg-red-100 text-red-800',
    cancelled: 'bg-gray-100 text-gray-600',
    draft: 'bg-amber-100 text-amber-800',
    locked: 'bg-green-100 text-green-800',
    active: 'bg-green-100 text-green-800',
    inactive: 'bg-gray-200 text-gray-600',
};
/** Day codes of the attendance register. */
export const dayClass = (code: string, unpaid: number): string => {
    const base = code.replace(/^[A-Za-z0-9_-]+\+/, '');
    if (code === 'H') return 'bg-violet-100 text-violet-800';
    if (code === 'WO') return 'bg-gray-100 text-gray-500';
    if (code === 'NE') return 'bg-gray-50 text-gray-300';
    if (base === 'A') return unpaid > 0 ? 'bg-red-200 text-red-900' : 'bg-red-50 text-red-700';
    if (base === 'HD') return 'bg-orange-100 text-orange-800';
    if (base === 'L') return 'bg-yellow-100 text-yellow-800';
    if (['P', 'OD', 'WFH'].includes(base)) return 'bg-green-100 text-green-800';
    if (code === '-') return 'text-gray-400';
    if (code !== '') return unpaid > 0 ? 'bg-rose-100 text-rose-800' : 'bg-sky-100 text-sky-800';
    return '';
};
