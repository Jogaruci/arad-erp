<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import HrTabs from '@/layouts/hr/HrTabs.vue';
import { WEEKDAYS } from '@/lib/hr';
import { Head, useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, Plus, Save, X } from 'lucide-vue-next';
import { computed, ref } from 'vue';

type Dict = Record<string, any>;
const props = defineProps<{ lists: Record<string, Dict[]>; settings: Dict; timezones: string[] }>();

const breadcrumbs = [
    { title: 'HR', href: '/hr' },
    { title: 'Settings', href: '/hr/settings' },
];

/** Field definitions of the lists: [key, label, type, help?]. Types: text, long, bool, int, num, time, color, enum:a|b, codes, weekly, ref:list */
const LISTS: Record<string, { title: string; help: string; fields: [string, string, string, string?][] }> = {
    departments: { title: 'Departments', help: 'Departments of the company.', fields: [['name', 'Name', 'text'], ['is_active', 'Active', 'bool']] },
    positions: {
        title: 'Positions',
        help: 'Job titles (stanowiska). The policy of a position is written in HR → Policies (scope "Position").',
        fields: [['name', 'Name', 'text'], ['department_id', 'Department', 'ref:departments'], ['description', 'Description / duties', 'long'], ['is_active', 'Active', 'bool']],
    },
    groups: { title: 'Employee groups', help: 'Groups for work shifts and group policies (e.g. Production floor, Office, Field staff).', fields: [['name', 'Name', 'text'], ['description', 'Description', 'long'], ['is_active', 'Active', 'bool']] },
    experience_levels: { title: 'Experience levels', help: 'Trainee, Junior, Senior …', fields: [['name', 'Name', 'text'], ['is_active', 'Active', 'bool']] },
    employment_types: { title: 'Employment types', help: 'Permanent, Probation, Contract, Intern …', fields: [['name', 'Name', 'text'], ['is_active', 'Active', 'bool']] },
    document_types: { title: 'Document types', help: 'Kinds of scanned documents kept for an employee.', fields: [['name', 'Name', 'text'], ['is_active', 'Active', 'bool']] },
    work_locations: {
        title: 'Work locations',
        help: 'Places where attendance may be marked. Latitude / longitude from Google Maps (right click → the numbers). Radius in metres.',
        fields: [['name', 'Name', 'text'], ['latitude', 'Latitude', 'num'], ['longitude', 'Longitude', 'num'], ['radius_m', 'Radius (m)', 'int'], ['is_active', 'Active', 'bool']],
    },
    shifts: {
        title: 'Work shifts',
        help: 'Times of a shift and the rules for being present / late / half day / absent. Weekly off: tick the days; for some Saturdays only, choose the weeks (e.g. 2nd and 4th).',
        fields: [
            ['name', 'Name', 'text'],
            ['start_time', 'Start', 'time'],
            ['end_time', 'End', 'time'],
            ['break_minutes', 'Break (min)', 'int'],
            ['early_in_minutes', 'Check-in accepted from (min before start)', 'int'],
            ['grace_minutes', 'Grace – still "present" (min after start)', 'int'],
            ['half_day_after_min', 'Later than this = half day (min after start)', 'int'],
            ['absent_after_min', 'Later than this = absent (min after start)', 'int'],
            ['min_hours_full', 'Fewer worked hours = half day (optional)', 'num'],
            ['color', 'Colour', 'color'],
            ['weekly_off', 'Weekly off', 'weekly'],
            ['is_default', 'Default shift', 'bool'],
            ['is_active', 'Active', 'bool'],
        ],
    },
    leave_types: {
        title: 'Leave types',
        help: 'CL, SL, PL, LWP, SPL … Paid or unpaid, yearly quota, credited at once (yearly) or 1/12 every month, carry forward, encashment, sandwich rule (holidays and weekly offs inside the leave count as leave).',
        fields: [
            ['code', 'Code', 'text'],
            ['name', 'Name', 'text'],
            ['color', 'Colour', 'color'],
            ['is_paid', 'Paid', 'bool'],
            ['annual_quota', 'Days per year', 'num'],
            ['accrual', 'Credited', 'enum:yearly|monthly|none'],
            ['carry_forward', 'Carry forward', 'bool'],
            ['carry_forward_max', 'Carry forward max days', 'num'],
            ['encashable', 'Encashable', 'bool'],
            ['encash_max', 'Encash max days / year', 'num'],
            ['encash_basis', 'Encash on', 'enum:basic|gross'],
            ['sandwich', 'Sandwich leave rule', 'bool'],
            ['half_day', 'Half day allowed', 'bool'],
            ['allow_negative', 'Without balance (e.g. LWP)', 'bool'],
            ['max_days', 'Max days at once', 'num'],
            ['min_notice_days', 'Request days in advance', 'int'],
            ['document_after_days', 'Document needed above (days)', 'num'],
            ['gender', 'Only for', 'enum:|male|female'],
            ['is_active', 'Active', 'bool'],
        ],
    },
    pay_heads: {
        title: 'Pay heads',
        help: 'Earnings, deductions and employer contributions on the payslip. Fixed = amount per employee (Salary tab). Percent = % of other heads. Manual = entered each month in payroll. PF / ESI / PT use the rates below.',
        fields: [
            ['code', 'Code', 'text'],
            ['name', 'Name on payslip', 'text'],
            ['kind', 'Kind', 'enum:earning|deduction|employer'],
            ['calc', 'Calculation', 'enum:fixed|percent|manual|pf_employee|pf_employer|esi_employee|esi_employer|pt|reimbursement|encashment'],
            ['percent', 'Default %', 'num'],
            ['percent_of', '% of heads (codes)', 'codes'],
            ['prorate', 'Reduce for unpaid days', 'bool'],
            ['pf_base', 'Part of PF wage', 'bool'],
            ['esi_base', 'Part of ESI gross', 'bool'],
            ['taxable', 'Taxable', 'bool'],
            ['on_payslip', 'Show on payslip', 'bool'],
            ['is_active', 'Active', 'bool'],
        ],
    },
    expense_categories: {
        title: 'Expense categories',
        help: 'Kinds of expenses employees claim, with limits.',
        fields: [['name', 'Name', 'text'], ['description', 'Description', 'long'], ['max_per_claim', 'Max per claim (₹)', 'num'], ['monthly_limit', 'Monthly limit (₹)', 'num'], ['requires_receipt', 'Receipt required', 'bool'], ['is_active', 'Active', 'bool']],
    },
};
const sections = [...Object.entries(LISTS).map(([k, v]) => [k, v.title]), ['general', 'General, payroll, attendance'], ['idcard', 'ID card']] as [string, string][];
const current = ref(new URLSearchParams(window.location.search).get('section') || 'general');
const pick = (k: string) => {
    current.value = k;
    const u = new URL(window.location.href);
    u.searchParams.set('section', k);
    window.history.replaceState(window.history.state, '', u.toString());
};

// ---------------------------------------------------------------- list editors
const listForms: Record<string, any> = {};
for (const k of Object.keys(LISTS)) {
    listForms[k] = useForm({ rows: JSON.parse(JSON.stringify(props.lists[k] ?? [])) as Dict[] });
}
const lf = computed(() => listForms[current.value]);
const def = computed(() => LISTS[current.value]);
const blank = (k: string): Dict => {
    const r: Dict = { id: null };
    for (const [f, , t] of LISTS[k].fields) r[f] = t === 'bool' ? !['is_default', 'allow_negative', 'carry_forward', 'encashable', 'sandwich', 'pf_base'].includes(f) : t === 'codes' || t === 'weekly' ? [] : t === 'time' ? '09:00' : null;
    if (k === 'shifts') Object.assign(r, { end_time: '18:00', break_minutes: 60, early_in_minutes: 120, grace_minutes: 15, half_day_after_min: 120, absent_after_min: 240, weekly_off: [{ day: 7 }], color: '#57ace9' });
    if (k === 'leave_types') Object.assign(r, { color: '#57ace9', accrual: 'yearly', encash_basis: 'basic', annual_quota: 0 });
    if (k === 'pay_heads') Object.assign(r, { kind: 'earning', calc: 'fixed' });
    if (k === 'work_locations') r.radius_m = 150;
    return r;
};
const move = (rows: Dict[], i: number, d: number) => {
    const j = i + d;
    if (j >= 0 && j < rows.length) [rows[i], rows[j]] = [rows[j], rows[i]];
};
const saveList = () => lf.value.put(route('hr.settings.list', current.value), { preserveScroll: true });
const refOptions = (list: string) => (listForms[list]?.rows ?? []).filter((r) => r.id);
const weeklyHas = (r: Dict, day: number) => (r.weekly_off ?? []).find((w: Dict) => w.day === day);
const toggleDay = (r: Dict, day: number) => {
    const w = weeklyHas(r, day);
    r.weekly_off = w ? r.weekly_off.filter((x: Dict) => x !== w) : [...(r.weekly_off ?? []), { day }];
};
const toggleWeek = (r: Dict, day: number, n: number) => {
    const w = weeklyHas(r, day);
    if (!w) return;
    const weeks: number[] = w.weeks ?? [];
    w.weeks = weeks.includes(n) ? weeks.filter((x) => x !== n) : [...weeks, n].sort();
};
const wide = (t: string) => t === 'long' || t === 'weekly' || t === 'codes';

// ---------------------------------------------------------------- general settings
const s = props.settings;
const general = useForm({
    timezone: s.timezone,
    employee_code_prefix: s['employee.code_prefix'],
    custom_fields: (s['employee.custom_fields'] ?? []).map((f: Dict) => ({ ...f, options: (f.options ?? []).join(', ') })),
    pf: { ...s['payroll.pf'] },
    esi: { ...s['payroll.esi'] },
    pt: { state: s['payroll.pt']?.state ?? '', slabs: JSON.parse(JSON.stringify(s['payroll.pt']?.slabs ?? [])) },
    rounding: s['payroll.rounding'],
    absent_is_lop: !!s['payroll.absent_is_lop'],
    email_subject: s['payslip.email_subject'],
    email_body: s['payslip.email_body'],
    payslip_footer: s['payslip.footer'],
    attendance_web: !!s['attendance.web'],
    attendance_web_location: s['attendance.web_location'],
    attendance_mobile: !!s['attendance.mobile'],
    attendance_nfc: !!s['attendance.nfc'],
    expense_self_approval: !!s['expense.self_approval'],
    idcard: { ...s.idcard },
});
const saveGeneral = () => general.put(route('hr.settings.general'), { preserveScroll: true });
const cls = 'mt-1 h-9 w-full rounded-md border border-input bg-background px-2 text-sm';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="HR settings" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><HrTabs /></div>

            <div class="grid gap-4 lg:grid-cols-[220px_1fr]">
                <nav class="flex flex-row flex-wrap gap-1 lg:flex-col">
                    <button
                        v-for="[k, label] in sections"
                        :key="k"
                        type="button"
                        :class="['rounded-md px-3 py-1.5 text-left text-sm', current === k ? 'bg-primary text-primary-foreground' : 'hover:bg-muted']"
                        @click="pick(k)"
                    >
                        {{ label }}
                    </button>
                </nav>

                <!-- a list -->
                <section v-if="def" class="space-y-3">
                    <div class="flex items-start gap-3">
                        <div class="flex-1">
                            <h2 class="text-lg font-semibold">{{ def.title }}</h2>
                            <p class="text-sm text-muted-foreground">{{ def.help }}</p>
                        </div>
                        <Button variant="outline" @click="lf.rows.push(blank(current))"><Plus /> Add</Button>
                        <Button :disabled="lf.processing" @click="saveList"><Save /> Save</Button>
                    </div>
                    <InputError :message="Object.values(lf.errors)[0]" />
                    <div v-for="(r, i) in lf.rows" :key="i" :class="['rounded-xl border p-3', r.is_active === false ? 'opacity-60' : '']">
                        <div :class="['grid items-end gap-x-3 gap-y-2', def.fields.length <= 3 ? 'grid-cols-[1fr_auto]' : 'sm:grid-cols-2 xl:grid-cols-4']">
                            <template v-for="[f, label, t] in def.fields" :key="f">
                                <label v-if="t === 'bool'" class="flex items-center gap-2 pb-2 text-sm"><input v-model="r[f]" type="checkbox" class="size-4" /> {{ label }}</label>
                                <div v-else-if="t === 'weekly'" class="text-sm sm:col-span-2">
                                    <span class="text-muted-foreground">{{ label }}</span>
                                    <div class="mt-1 flex flex-wrap gap-1">
                                        <button
                                            v-for="(w, di) in WEEKDAYS"
                                            :key="w"
                                            type="button"
                                            :class="['rounded border px-2 py-1 text-xs', weeklyHas(r, di + 1) ? 'border-primary bg-primary text-primary-foreground' : '']"
                                            @click="toggleDay(r, di + 1)"
                                        >
                                            {{ w }}
                                        </button>
                                    </div>
                                    <div v-for="w in r.weekly_off" :key="w.day" class="mt-1 flex flex-wrap items-center gap-1 text-xs">
                                        {{ WEEKDAYS[w.day - 1] }}:
                                        <span class="text-muted-foreground">{{ w.weeks?.length ? 'only' : 'every week (or only:' }}</span>
                                        <label v-for="n in 5" :key="n" class="flex items-center gap-0.5"><input type="checkbox" :checked="(w.weeks ?? []).includes(n)" @change="toggleWeek(r, w.day, n)" />{{ n }}.</label>
                                        <span v-if="!w.weeks?.length" class="text-muted-foreground">)</span>
                                    </div>
                                </div>
                                <label v-else :class="['text-sm', wide(t) ? 'sm:col-span-2' : '']">
                                    <span class="text-muted-foreground">{{ label }}</span>
                                    <textarea v-if="t === 'long'" v-model="r[f]" rows="2" :class="[cls, 'h-auto py-1']" />
                                    <select v-else-if="t.startsWith('enum:')" v-model="r[f]" :class="cls">
                                        <option v-for="o in t.slice(5).split('|')" :key="o" :value="o || null">{{ o === '' ? 'everybody' : o.replace(/_/g, ' ') }}</option>
                                    </select>
                                    <select v-else-if="t.startsWith('ref:')" v-model="r[f]" :class="cls">
                                        <option :value="null">–</option>
                                        <option v-for="o in refOptions(t.slice(4))" :key="o.id" :value="o.id">{{ o.name }}</option>
                                    </select>
                                    <input
                                        v-else-if="t === 'codes'"
                                        :value="(r[f] ?? []).join(', ')"
                                        placeholder="BASIC, DA"
                                        :class="cls"
                                        @change="r[f] = ($event.target as HTMLInputElement).value.split(/[\s,]+/).filter(Boolean).map((x: string) => x.toUpperCase())"
                                    />
                                    <span v-else-if="t === 'color'" class="flex items-center gap-2"><input v-model="r[f]" type="color" class="mt-1 h-9 w-14 rounded border" /><span class="text-xs">{{ r[f] }}</span></span>
                                    <input v-else v-model="r[f]" :type="t === 'time' ? 'time' : ['int', 'num'].includes(t) ? 'number' : 'text'" :step="t === 'num' ? 'any' : undefined" :class="cls" />
                                </label>
                            </template>
                            <div class="flex items-center gap-1 pb-1.5 xl:col-start-4 xl:justify-self-end" :class="def.fields.length <= 3 ? '' : 'sm:col-span-2 xl:col-span-1'">
                                <button type="button" class="text-muted-foreground hover:text-foreground" @click="move(lf.rows, i, -1)"><ArrowUp class="size-4" /></button>
                                <button type="button" class="text-muted-foreground hover:text-foreground" @click="move(lf.rows, i, 1)"><ArrowDown class="size-4" /></button>
                                <button type="button" class="text-muted-foreground hover:text-red-600" title="Remove (used rows are only deactivated)" @click="lf.rows.splice(i, 1)"><X class="size-4" /></button>
                            </div>
                        </div>
                    </div>
                    <p v-if="!lf.rows.length" class="rounded-xl border p-6 text-center text-muted-foreground">Nothing yet – click Add.</p>
                    <Button v-if="lf.rows.length > 3" :disabled="lf.processing" @click="saveList"><Save /> Save</Button>
                </section>

                <!-- general -->
                <form v-else-if="current === 'general'" class="space-y-4" @submit.prevent="saveGeneral">
                    <section class="space-y-3 rounded-xl border p-4">
                        <h3 class="font-semibold">Employees</h3>
                        <div class="grid gap-3 sm:grid-cols-3">
                            <label class="text-sm">Employee code prefix<input v-model="general.employee_code_prefix" :class="cls" /></label>
                            <label class="text-sm"
                                >Time zone (attendance)
                                <select v-model="general.timezone" :class="cls"><option v-for="z in timezones" :key="z" :value="z">{{ z }}</option></select>
                            </label>
                        </div>
                        <div>
                            <div class="mb-1 flex items-center gap-2 text-sm">
                                <span class="font-medium">Extra employee fields</span>
                                <Button type="button" size="sm" variant="outline" @click="general.custom_fields.push({ key: '', label: '', type: 'text', options: '' })"><Plus /> Field</Button>
                            </div>
                            <div v-for="(c, i) in general.custom_fields" :key="i" class="mb-1 flex flex-wrap items-center gap-2 text-sm">
                                <input v-model="c.label" placeholder="Label (e.g. T-shirt size)" class="h-8 w-56 rounded border px-2" @input="!c.key && (c.key = '')" />
                                <input v-model="c.key" placeholder="key (e.g. tshirt_size)" class="h-8 w-40 rounded border px-2 font-mono text-xs" />
                                <select v-model="c.type" class="h-8 rounded border px-2">
                                    <option value="text">text</option><option value="number">number</option><option value="date">date</option><option value="select">choice</option>
                                </select>
                                <input v-if="c.type === 'select'" v-model="c.options" placeholder="S, M, L, XL" class="h-8 w-48 rounded border px-2" />
                                <button type="button" class="text-muted-foreground hover:text-red-600" @click="general.custom_fields.splice(i, 1)"><X class="size-4" /></button>
                            </div>
                        </div>
                    </section>

                    <section class="space-y-3 rounded-xl border p-4">
                        <h3 class="font-semibold">Payroll</h3>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <label class="text-sm"
                                >Rounding of statutory amounts and net pay
                                <select v-model="general.rounding" :class="cls"><option value="rupee">To the rupee</option><option value="paise">To the paise</option></select>
                            </label>
                            <label class="flex items-center gap-2 pt-6 text-sm">
                                <input v-model="general.absent_is_lop" type="checkbox" class="size-4" /> Attendance reduces pay (absent / no attendance = unpaid day, half day = half unpaid)
                            </label>
                        </div>
                        <p class="text-xs text-muted-foreground">One day = monthly salary ÷ calendar days of the month. Leave without pay is always unpaid.</p>
                        <div class="grid gap-3 sm:grid-cols-4">
                            <label class="text-sm">PF employee %<input v-model.number="general.pf.rate_employee" type="number" step="0.01" :class="cls" /></label>
                            <label class="text-sm">PF employer %<input v-model.number="general.pf.rate_employer" type="number" step="0.01" :class="cls" /></label>
                            <label class="text-sm">PF wage ceiling ₹<input v-model.number="general.pf.wage_ceiling" type="number" :class="cls" /></label>
                            <label class="flex items-center gap-2 pt-6 text-sm"><input v-model="general.pf.apply_ceiling" type="checkbox" class="size-4" /> Apply the ceiling</label>
                            <label class="text-sm">ESI employee %<input v-model.number="general.esi.rate_employee" type="number" step="0.01" :class="cls" /></label>
                            <label class="text-sm">ESI employer %<input v-model.number="general.esi.rate_employer" type="number" step="0.01" :class="cls" /></label>
                            <label class="text-sm">ESI only up to gross ₹<input v-model.number="general.esi.gross_limit" type="number" :class="cls" /></label>
                        </div>
                        <div>
                            <div class="mb-1 flex flex-wrap items-center gap-2 text-sm">
                                <span class="font-medium">Professional Tax slabs (monthly gross)</span>
                                <input v-model="general.pt.state" placeholder="State" class="h-8 w-40 rounded border px-2" />
                                <Button type="button" size="sm" variant="outline" @click="general.pt.slabs.push({ from: 0, to: null, amount: 0, february: null })"><Plus /> Slab</Button>
                            </div>
                            <table v-if="general.pt.slabs.length" class="text-sm">
                                <thead class="text-xs text-muted-foreground"><tr><th class="pr-2 text-left">Gross from ₹</th><th class="pr-2 text-left">to ₹ (empty = no limit)</th><th class="pr-2 text-left">PT ₹</th><th class="text-left">in February ₹</th></tr></thead>
                                <tbody>
                                    <tr v-for="(sl, i) in general.pt.slabs" :key="i">
                                        <td class="pr-2"><input v-model.number="sl.from" type="number" class="h-8 w-28 rounded border px-2" /></td>
                                        <td class="pr-2"><input v-model.number="sl.to" type="number" class="h-8 w-28 rounded border px-2" /></td>
                                        <td class="pr-2"><input v-model.number="sl.amount" type="number" class="h-8 w-24 rounded border px-2" /></td>
                                        <td class="pr-2"><input v-model.number="sl.february" type="number" placeholder="same" class="h-8 w-24 rounded border px-2" /></td>
                                        <td><button type="button" class="text-muted-foreground hover:text-red-600" @click="general.pt.slabs.splice(i, 1)"><X class="size-4" /></button></td>
                                    </tr>
                                </tbody>
                            </table>
                            <p v-else class="text-xs text-muted-foreground">No slabs = no Professional Tax. Example (Karnataka): 0–24 999 → 0; 25 000 and more → 200.</p>
                        </div>
                    </section>

                    <section class="space-y-3 rounded-xl border p-4">
                        <h3 class="font-semibold">Payslip and e-mail</h3>
                        <label class="block text-sm">E-mail subject<input v-model="general.email_subject" :class="cls" /></label>
                        <label class="block text-sm">E-mail text<textarea v-model="general.email_body" rows="5" :class="[cls, 'h-auto py-1']" /></label>
                        <p class="text-xs text-muted-foreground">You can use {name}, {month}, {company}. The payslip PDF is attached.</p>
                        <label class="block text-sm">Footer of the payslip<input v-model="general.payslip_footer" :class="cls" /></label>
                    </section>

                    <section class="space-y-2 rounded-xl border p-4">
                        <h3 class="font-semibold">Attendance methods</h3>
                        <label class="flex items-center gap-2 text-sm"><input v-model="general.attendance_web" type="checkbox" class="size-4" /> "Check in / Check out" button in My HR (browser, phone browser)</label>
                        <label class="ml-6 block text-sm"
                            >Location
                            <select v-model="general.attendance_web_location" class="ml-2 h-8 rounded border px-2">
                                <option value="off">not used</option>
                                <option value="record">recorded (distance to the work location is saved)</option>
                                <option value="required">required – only inside a work location</option>
                            </select>
                        </label>
                        <label class="flex items-center gap-2 text-sm"><input v-model="general.attendance_mobile" type="checkbox" class="size-4" /> Phone app for Check in / Check out (employees connect it in My HR; installable app at /attend; location as set above)</label>
                        <label class="flex items-center gap-2 text-sm"><input v-model="general.attendance_nfc" type="checkbox" class="size-4" /> NFC card reader at the entrance (API; card ID on the employee)</label>
                        <p class="text-xs text-muted-foreground">Phone app and NFC reader use an API token with the right "attendance.punch" (Administration → API tokens), address POST /api/v1/hr/punch.</p>
                    </section>

                    <section class="space-y-2 rounded-xl border p-4">
                        <h3 class="font-semibold">Expenses</h3>
                        <label class="flex items-center gap-2 text-sm"><input v-model="general.expense_self_approval" type="checkbox" class="size-4" /> An approver may approve own claims</label>
                    </section>

                    <InputError :message="Object.values(general.errors)[0]" />
                    <Button type="submit" :disabled="general.processing"><Save /> Save settings</Button>
                </form>

                <!-- ID card -->
                <form v-else-if="current === 'idcard'" class="max-w-xl space-y-3 rounded-xl border p-4" @submit.prevent="saveGeneral">
                    <h3 class="font-semibold">ID card</h3>
                    <p class="text-sm text-muted-foreground">Card 54 × 85.6 mm (bank card size), company logo from Administration → Company, photo, name, position, code and barcode on the front.</p>
                    <label class="flex items-center gap-2 text-sm">Colour <input v-model="general.idcard.color" type="color" class="h-8 w-14 rounded border" /></label>
                    <label class="block text-sm">Valid for (years, 0 = no date)<input v-model.number="general.idcard.valid_years" type="number" min="0" max="10" :class="cls" /></label>
                    <label class="flex items-center gap-2 text-sm"><input v-model="general.idcard.show_blood_group" type="checkbox" class="size-4" /> Blood group on the back</label>
                    <label class="flex items-center gap-2 text-sm"><input v-model="general.idcard.show_emergency" type="checkbox" class="size-4" /> Emergency contact on the back</label>
                    <label class="flex items-center gap-2 text-sm"><input v-model="general.idcard.show_phone" type="checkbox" class="size-4" /> Mobile number on the back</label>
                    <label class="block text-sm">Text on the back<textarea v-model="general.idcard.back_text" rows="3" :class="[cls, 'h-auto py-1']" /></label>
                    <InputError :message="Object.values(general.errors)[0]" />
                    <Button type="submit" :disabled="general.processing"><Save /> Save</Button>
                </form>
            </div>
        </div>
    </AppLayout>
</template>
