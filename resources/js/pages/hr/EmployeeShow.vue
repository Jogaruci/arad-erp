<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/AppLayout.vue';
import HrTabs from '@/layouts/hr/HrTabs.vue';
import { date, dateTime, dayClass, money, monthName, num, shiftMonth, statusClass, WEEKDAYS } from '@/lib/hr';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Camera, ChevronLeft, ChevronRight, Contact, CreditCard, Download, FileText, KeyRound, Link2, Plus, Save, Trash2, Upload, UserRound } from 'lucide-vue-next';
import { computed, ref } from 'vue';

type Dict = Record<string, any>;
interface Opt {
    id: number;
    name: string;
    is_active: boolean;
}
interface Balance {
    id: number;
    code: string;
    name: string;
    color: string;
    opening: number;
    accrued: number;
    carried: number;
    adjusted: number;
    taken: number;
    encashed: number;
    lapsed: number;
    balance: number;
    pending: number;
    available: number;
    encashable: boolean;
    tracked: boolean;
}
interface Day {
    code: string;
    label: string;
    paid: number;
    unpaid: number;
    in: string | null;
    out: string | null;
    manual: boolean;
}

const props = defineProps<{
    employee: Dict;
    documents: Dict[];
    salary: { revisions: Dict[]; heads: Dict[] } | null;
    leave: { year: number; balances: Balance[]; requests: Dict[]; ledger: Dict[] } | null;
    attendance: { month: string; days: Record<string, Day> };
    account: Dict | null;
    appDevices: { uuid: string; name: string; created_at: string; last_used_at: string | null }[];
    linkableUsers: { id: number; name: string; email: string }[];
    payslips: Dict[];
    customFields: { key: string; label: string; type: string; options: string[] }[];
    options: { departments: Opt[]; positions: (Opt & { department_id: number | null })[]; groups: Opt[]; experienceLevels: Opt[]; employmentTypes: Opt[]; workLocations: Opt[]; documentTypes: Opt[]; employees: { id: number; code: string; name: string; status: string }[] };
    fields: Record<string, string>;
    can: { manage: boolean; sensitive: boolean; salaryManage: boolean; leaveManage: boolean; attendanceManage: boolean; payslipAccess: boolean; resetPassword: boolean };
}>();

const e = computed(() => props.employee);
const breadcrumbs = computed(() => [
    { title: 'HR', href: '/hr' },
    { title: 'Employees', href: '/hr/employees' },
    { title: e.value.name, href: '' },
]);
const tabs = computed(() =>
    [
        ['profile', 'Profile & job'],
        ['documents', `Documents (${props.documents.length})`],
        props.salary ? ['salary', 'Salary'] : null,
        props.leave ? ['leave', 'Leave'] : null,
        ['attendance', 'Attendance'],
        ['account', 'ERP account'],
        props.payslips.length || props.salary ? ['payslips', 'Payslips'] : null,
    ].filter(Boolean) as [string, string][],
);
const tab = ref(new URLSearchParams(window.location.search).get('tab') || 'profile');
const go = (t: string) => {
    tab.value = t;
    const u = new URL(window.location.href);
    u.searchParams.set('tab', t);
    window.history.replaceState(window.history.state, '', u.toString());
};

// ---------------------------------------------------------------- profile form
const SECRET = ['pan', 'aadhaar', 'bank_account'];
const initial: Dict = {};
Object.keys(props.fields).forEach((k) => {
    if (SECRET.includes(k)) initial[k] = '';
    else if (['department', 'position', 'group', 'experience_level', 'employment_type', 'work_location', 'manager'].includes(k)) initial[k] = e.value[`${k}_id`] ?? null;
    else initial[k] = e.value[k] ?? (['pf_enabled', 'esi_enabled', 'pt_enabled', 'attendance_required'].includes(k) ? false : '');
});
const form = useForm({ ...initial, approvers: [...(e.value.approvers ?? [])], custom: { ...(e.value.custom ?? {}) }, clear_secrets: [] as string[], version: e.value.version });
const save = () =>
    form
        .transform((d: Dict) => {
            const out: Dict = { ...d };
            SECRET.forEach((s) => (out[s] = d[s] === '' ? null : d[s]));
            return out;
        })
        .put(route('hr.employees.update', e.value.uuid), { preserveScroll: true, onSuccess: () => SECRET.forEach((s) => (form[s] = '')) });
const others = computed(() => props.options.employees.filter((x) => x.id !== e.value.id && x.status === 'active'));
const addApprover = ref<number | null>(null);
const pushApprover = () => {
    if (addApprover.value && !form.approvers.includes(addApprover.value)) form.approvers.push(addApprover.value);
    addApprover.value = null;
};
const empName = (id: number) => props.options.employees.find((x) => x.id === id)?.name ?? `#${id}`;
const active = (list: Opt[], current: number | null) => list.filter((o) => o.is_active || o.id === current);

const sections: { title: string; fields: string[] }[] = [
    { title: 'Personal', fields: ['first_name', 'middle_name', 'last_name', 'birth_date', 'gender', 'marital_status', 'blood_group', 'father_name', 'nationality', 'passport_no'] },
    { title: 'Contact', fields: ['phone', 'alt_phone', 'email', 'personal_email', 'reset_work_email', 'reset_personal_email', 'address_current', 'address_permanent', 'emergency_name', 'emergency_relation', 'emergency_phone'] },
    { title: 'Job', fields: ['code', 'username', 'status', 'department', 'position', 'group', 'experience_level', 'employment_type', 'work_location', 'manager', 'join_date', 'confirmation_date', 'exit_date', 'exit_reason'] },
    { title: 'Statutory and bank', fields: ['pan', 'aadhaar', 'uan', 'pf_number', 'esi_number', 'bank_name', 'bank_account', 'bank_account_type', 'bank_ifsc', 'bank_branch'] },
    { title: 'Payroll and attendance', fields: ['pf_enabled', 'esi_enabled', 'pt_enabled', 'attendance_required', 'nfc_uid', 'notes'] },
];
const listOf: Record<string, Opt[]> = {
    department: props.options.departments,
    position: props.options.positions,
    group: props.options.groups,
    experience_level: props.options.experienceLevels,
    employment_type: props.options.employmentTypes,
    work_location: props.options.workLocations,
};
const DATE = ['birth_date', 'join_date', 'confirmation_date', 'exit_date'];
const BOOL = ['pf_enabled', 'esi_enabled', 'pt_enabled', 'attendance_required', 'reset_work_email', 'reset_personal_email'];
const LONG = ['address_current', 'address_permanent', 'notes'];
const inputCls = 'mt-1 h-9 w-full rounded-md border border-input bg-background px-2 text-sm disabled:opacity-60';

// ---------------------------------------------------------------- photo
const photoInput = ref<HTMLInputElement | null>(null);
const uploadPhoto = (ev: Event) => {
    const file = (ev.target as HTMLInputElement).files?.[0];
    if (file) router.post(route('hr.employees.photo.store', e.value.uuid), { photo: file }, { forceFormData: true, preserveScroll: true });
};
const photoVersion = ref(Date.now());
const photoUrl = (variant: 'official' | 'avatar' | 'public', key: string | null) => route('hr.employees.photo', e.value.uuid) + `?v=${variant}&t=${key ?? photoVersion.value}`;
const removeAvatar = () => {
    if (confirm('Remove the picture this employee chose? Colleagues will see the official photo again.'))
        router.delete(route('hr.employees.avatar.destroy', e.value.uuid), { preserveScroll: true });
};

// ---------------------------------------------------------------- documents
const docForm = useForm({ files: [] as File[], document_type_id: null as number | null, note: '', valid_until: '' });
const docFiles = ref<HTMLInputElement | null>(null);
const uploadDocs = () =>
    docForm.post(route('hr.employees.files.store', e.value.uuid), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            docForm.reset();
            if (docFiles.value) docFiles.value.value = '';
        },
    });
const removeDoc = (uuid: string) => confirm('Remove this document?') && router.delete(route('hr.employees.files.destroy', [e.value.uuid, uuid]), { preserveScroll: true });
const expired = (d: string | null) => !!d && d < new Date().toISOString().slice(0, 10);
const kb = (b: number) => (b > 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} kB`);

// ---------------------------------------------------------------- salary
const editingSalary = ref<Dict | null>(null);
const salaryForm = useForm({ effective_from: '', note: '', lines: [] as { pay_head_id: number; amount: number | null; percent: number | null }[], version: 0 });
const editableHeads = computed(() => (props.salary?.heads ?? []).filter((h) => ['fixed', 'percent'].includes(h.calc) && h.is_active));
const startSalary = (rev: Dict | null) => {
    editingSalary.value = rev ?? {};
    const src = rev ?? props.salary?.revisions[0] ?? null;
    salaryForm.effective_from = rev ? rev.effective_from : new Date().toISOString().slice(0, 8) + '01';
    salaryForm.note = rev?.note ?? '';
    salaryForm.version = rev?.version ?? 0;
    salaryForm.lines = editableHeads.value.map((h) => {
        const l = src?.lines.find((x: Dict) => x.pay_head_id === h.id);
        return { pay_head_id: h.id, amount: l?.amount != null ? Number(l.amount) : null, percent: l?.percent != null ? Number(l.percent) : null };
    });
};
const headOf = (id: number) => props.salary?.heads.find((h) => h.id === id);
const salaryGross = computed(() =>
    salaryForm.lines.reduce((s, l) => {
        const h = headOf(l.pay_head_id);
        return s + (h?.kind === 'earning' && h.calc === 'fixed' ? Number(l.amount || 0) : 0);
    }, 0),
);
const saveSalary = () => {
    const opts = { preserveScroll: true, onSuccess: () => (editingSalary.value = null) };
    if (editingSalary.value?.id) salaryForm.put(route('hr.salary.update', editingSalary.value.id), opts);
    else salaryForm.post(route('hr.salary.store', e.value.uuid), opts);
};
const removeSalary = (id: number) => confirm('Remove this salary revision?') && router.delete(route('hr.salary.destroy', id), { preserveScroll: true });

// ---------------------------------------------------------------- leave (HR)
const leaveOpen = ref<'' | 'add' | 'adjust' | 'encash'>('');
const leaveForm = useForm({ employee_id: e.value.id, leave_type_id: null as number | null, date_from: '', date_to: '', half_start: false, half_end: false, reason: '', approve: true });
const adjustForm = useForm({ employee_id: e.value.id, leave_type_id: null as number | null, year: props.leave?.year ?? new Date().getFullYear(), days: null as number | null, kind: 'adjustment', note: '' });
const encashForm = useForm({ employee_id: e.value.id, leave_type_id: null as number | null, year: props.leave?.year ?? new Date().getFullYear(), days: null as number | null, month: new Date().toISOString().slice(0, 7), note: '' });
const closeLeave = { preserveScroll: true, onSuccess: () => (leaveOpen.value = '') };
const leaveYear = (y: number) => router.reload({ data: { year: y, tab: 'leave' }, only: ['leave'] });
const cancelLeave = (uuid: string) => confirm('Cancel this leave? The days return to the balance.') && router.post(route('hr.leave.cancel', uuid), {}, { preserveScroll: true });

// ---------------------------------------------------------------- attendance
const attMonth = (delta: number) => router.reload({ data: { month: shiftMonth(props.attendance.month, delta), tab: 'attendance' }, only: ['attendance'] });
const calendarCells = computed(() => {
    const entries = Object.entries(props.attendance.days);
    if (!entries.length) return [];
    const first = new Date(entries[0][0] + 'T00:00:00');
    const pad = (first.getDay() + 6) % 7;
    return [...Array(pad).fill(null), ...entries.map(([d, v]) => ({ d, ...v }))];
});

// ---------------------------------------------------------------- account
const accountForm = useForm({ mode: 'create' as 'create' | 'link', user_id: null as number | null, email: '', password: '' });
const createAccount = () => accountForm.post(route('hr.employees.account', e.value.uuid), { preserveScroll: true });
const resetPassword = () => confirm('Give this account a new password?') && router.post(route('hr.employees.account.password', e.value.uuid), {}, { preserveScroll: true });
const sendResetLink = () =>
    confirm(`Send a password reset link to ${(props.account?.reset_to ?? []).join(', ')}?`) &&
    router.post(route('hr.employees.account.reset-link', e.value.uuid), {}, { preserveScroll: true });
const backupEmail = ref(String(props.account?.backup_email ?? ''));
const saveBackupEmail = () => router.put(route('hr.employees.account.backup-email', e.value.uuid), { backup_email: backupEmail.value }, { preserveScroll: true });
const unlink = () => confirm('Unlink the account from this employee? (the user account itself stays)') && router.delete(route('hr.employees.account.unlink', e.value.uuid), { preserveScroll: true });
const payslipAccess = (on: boolean) => router.put(route('hr.employees.payslip-access', e.value.uuid), { on }, { preserveScroll: true });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="e.name" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><HrTabs /></div>

            <!-- header -->
            <div class="flex flex-wrap items-center gap-4 rounded-xl border p-4">
                <div class="group relative" :title="e.can_official_photo ? 'Official photo (HR, ID card)' : ''">
                    <img v-if="e.can_official_photo && e.photo" :src="photoUrl('official', e.photo)" class="size-20 rounded-xl object-cover" alt="" />
                    <img v-else-if="!e.can_official_photo && (e.avatar || e.has_photo)" :src="photoUrl('public', e.avatar)" class="size-20 rounded-xl object-cover" alt="" />
                    <div v-else class="flex size-20 items-center justify-center rounded-xl bg-muted text-muted-foreground"><UserRound class="size-8" /></div>
                    <button
                        v-if="can.manage"
                        type="button"
                        class="absolute inset-0 flex items-center justify-center rounded-xl bg-black/40 text-white opacity-0 transition group-hover:opacity-100"
                        title="Upload a photo"
                        @click="photoInput?.click()"
                    >
                        <Camera class="size-6" />
                    </button>
                    <input ref="photoInput" type="file" accept="image/jpeg,image/png,image/webp" class="hidden" @change="uploadPhoto" />
                    <span v-if="e.can_official_photo" class="mt-1 block text-center text-[10px] uppercase tracking-wide text-muted-foreground">Official</span>
                </div>
                <div v-if="e.can_official_photo && e.avatar" class="relative" title="Picture the employee chose – this is what colleagues see">
                    <img :src="photoUrl('avatar', e.avatar)" class="size-20 rounded-xl border-2 border-dashed border-primary/50 object-cover" alt="" />
                    <span class="mt-1 block text-center text-[10px] uppercase tracking-wide text-muted-foreground">Shown to others</span>
                    <button
                        v-if="can.manage"
                        type="button"
                        class="absolute -right-2 -top-2 rounded-full border bg-background p-1 text-destructive shadow hover:bg-destructive hover:text-white"
                        title="Remove this picture (not suitable)"
                        @click="removeAvatar"
                    >
                        <Trash2 class="size-3.5" />
                    </button>
                </div>
                <div class="min-w-0 flex-1">
                    <h2 class="text-xl font-semibold">
                        {{ e.name }}
                        <span :class="['ml-2 rounded px-1.5 py-0.5 align-middle text-xs font-medium', statusClass[e.status]]">{{ e.status === 'active' ? 'Active' : 'Former employee' }}</span>
                    </h2>
                    <div class="text-sm text-muted-foreground">
                        <span class="font-mono">{{ e.code }}</span>
                        <template v-if="e.position_id"> · {{ options.positions.find((p) => p.id === e.position_id)?.name }}</template>
                        <template v-if="e.department_id"> · {{ options.departments.find((p) => p.id === e.department_id)?.name }}</template>
                        <template v-if="e.join_date"> · joined {{ date(e.join_date) }}</template>
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <template v-if="e.can_cards">
                        <Button variant="outline" as-child>
                            <a :href="route('hr.cards.print', { kind: 'id_card', 'ids[]': e.uuid })"><CreditCard /> ID card (PDF)</a>
                        </Button>
                        <Button variant="outline" as-child>
                            <a :href="route('hr.cards.print', { kind: 'business_card', 'ids[]': e.uuid })"><Contact /> Business card</a>
                        </Button>
                    </template>
                    <Button v-else variant="outline" as-child>
                        <a :href="route('hr.idcards') + `?ids[]=${e.uuid}`" target="_blank"><CreditCard /> ID card</a>
                    </Button>
                    <Button v-if="can.manage && tab === 'profile'" :disabled="form.processing" @click="save"><Save /> Save</Button>
                </div>
            </div>

            <div class="flex flex-wrap gap-1 border-b">
                <button
                    v-for="[k, label] in tabs"
                    :key="k"
                    type="button"
                    :class="['-mb-px border-b-2 px-3 py-2 text-sm font-medium', tab === k ? 'border-primary text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground']"
                    @click="go(k)"
                >
                    {{ label }}
                </button>
            </div>

            <!-- profile -->
            <form v-if="tab === 'profile'" class="grid gap-4 xl:grid-cols-2" @submit.prevent="save">
                <section v-for="s in sections" :key="s.title" class="rounded-xl border p-4">
                    <h3 class="mb-2 font-semibold">{{ s.title }}</h3>
                    <div class="grid gap-x-4 gap-y-2 sm:grid-cols-2">
                        <template v-for="k in s.fields" :key="k">
                            <label v-if="BOOL.includes(k)" class="flex items-center gap-2 pt-5 text-sm">
                                <input v-model="form[k]" type="checkbox" class="size-4" :disabled="!can.manage" /> {{ fields[k] }}
                            </label>
                            <label v-else :class="['text-sm', LONG.includes(k) ? 'sm:col-span-2' : '']">
                                <span class="text-muted-foreground">{{ fields[k] }}</span>
                                <select v-if="listOf[k]" v-model="form[k]" :class="inputCls" :disabled="!can.manage">
                                    <option :value="null">–</option>
                                    <option v-for="o in active(listOf[k], e[`${k}_id`])" :key="o.id" :value="o.id">{{ o.name }}</option>
                                </select>
                                <select v-else-if="k === 'manager'" v-model="form.manager" :class="inputCls" :disabled="!can.manage">
                                    <option :value="null">–</option>
                                    <option v-for="o in others" :key="o.id" :value="o.id">{{ o.name }} ({{ o.code }})</option>
                                </select>
                                <select v-else-if="k === 'status'" v-model="form.status" :class="inputCls" :disabled="!can.manage">
                                    <option value="active">Active</option>
                                    <option value="inactive">Former employee (left)</option>
                                </select>
                                <select v-else-if="k === 'gender'" v-model="form.gender" :class="inputCls" :disabled="!can.manage">
                                    <option :value="null">–</option>
                                    <option value="male">Male</option>
                                    <option value="female">Female</option>
                                    <option value="other">Other</option>
                                </select>
                                <span v-else-if="SECRET.includes(k)" class="flex items-center gap-1">
                                    <input
                                        v-model="form[k]"
                                        :class="inputCls"
                                        :placeholder="form.clear_secrets.includes(k) ? '(will be removed)' : (e[k] ?? '')"
                                        :disabled="!can.manage"
                                        autocomplete="off"
                                    />
                                    <button
                                        v-if="can.manage && e[k]"
                                        type="button"
                                        class="mt-1 text-muted-foreground hover:text-red-600"
                                        title="Remove"
                                        @click="form.clear_secrets.includes(k) ? form.clear_secrets.splice(form.clear_secrets.indexOf(k), 1) : form.clear_secrets.push(k)"
                                    >
                                        <Trash2 class="size-4" />
                                    </button>
                                </span>
                                <textarea v-else-if="LONG.includes(k)" v-model="form[k]" rows="2" :class="[inputCls, 'h-auto py-1']" :disabled="!can.manage" />
                                <input v-else v-model="form[k]" :type="DATE.includes(k) ? 'date' : 'text'" :class="inputCls" :disabled="!can.manage" />
                                <InputError :message="form.errors[k]" />
                            </label>
                        </template>
                    </div>
                    <p v-if="s.title === 'Statutory and bank' && !can.sensitive" class="mt-2 text-xs text-muted-foreground">Numbers are shown masked. Type a new number to change it.</p>
                    <div v-if="s.title === 'Job'" class="mt-3">
                        <span class="text-sm text-muted-foreground">Also approve leave and expenses (besides "Reports to")</span>
                        <div class="mt-1 flex flex-wrap items-center gap-1.5">
                            <span v-for="(id, i) in form.approvers" :key="id" class="inline-flex items-center gap-1 rounded-full bg-muted px-2 py-0.5 text-xs">
                                {{ empName(id) }}
                                <button v-if="can.manage" type="button" class="hover:text-red-600" @click="form.approvers.splice(i, 1)">×</button>
                            </span>
                            <select v-if="can.manage" v-model="addApprover" class="h-8 rounded-md border px-2 text-xs" @change="pushApprover">
                                <option :value="null">+ add approver</option>
                                <option v-for="o in others" :key="o.id" :value="o.id">{{ o.name }}</option>
                            </select>
                        </div>
                    </div>
                </section>
                <section v-if="customFields.length" class="rounded-xl border p-4">
                    <h3 class="mb-2 font-semibold">Other details</h3>
                    <div class="grid gap-x-4 gap-y-2 sm:grid-cols-2">
                        <label v-for="c in customFields" :key="c.key" class="text-sm">
                            <span class="text-muted-foreground">{{ c.label }}</span>
                            <select v-if="c.type === 'select'" v-model="form.custom[c.key]" :class="inputCls" :disabled="!can.manage">
                                <option :value="null">–</option>
                                <option v-for="o in c.options" :key="o" :value="o">{{ o }}</option>
                            </select>
                            <input v-else v-model="form.custom[c.key]" :type="c.type === 'date' ? 'date' : c.type === 'number' ? 'number' : 'text'" :class="inputCls" :disabled="!can.manage" />
                        </label>
                    </div>
                </section>
                <div v-if="can.manage" class="xl:col-span-2">
                    <InputError :message="form.errors.version || form.errors.general" />
                    <Button :disabled="form.processing" type="submit"><Save /> Save</Button>
                </div>
            </form>

            <!-- documents -->
            <section v-if="tab === 'documents'" class="space-y-3">
                <form v-if="can.manage" class="flex flex-wrap items-end gap-2 rounded-xl border bg-muted/30 p-3" @submit.prevent="uploadDocs">
                    <label class="text-sm"
                        >Document
                        <select v-model="docForm.document_type_id" class="mt-1 block h-9 w-56 rounded-md border px-2">
                            <option :value="null">–</option>
                            <option v-for="o in options.documentTypes.filter((x) => x.is_active)" :key="o.id" :value="o.id">{{ o.name }}</option>
                        </select>
                    </label>
                    <label class="text-sm">Note<input v-model="docForm.note" class="mt-1 block h-9 w-56 rounded-md border px-2" /></label>
                    <label class="text-sm">Valid until<input v-model="docForm.valid_until" type="date" class="mt-1 block h-9 rounded-md border px-2" /></label>
                    <label class="text-sm"
                        >Files (scans, PDF, photos)
                        <input ref="docFiles" type="file" multiple class="mt-1 block text-sm" @change="docForm.files = Array.from(($event.target as HTMLInputElement).files ?? [])" />
                    </label>
                    <Button :disabled="docForm.processing || !docForm.files.length" type="submit"><Upload /> Upload</Button>
                    <InputError class="w-full" :message="Object.values(docForm.errors)[0]" />
                </form>
                <div class="overflow-hidden rounded-xl border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted text-left text-xs uppercase text-muted-foreground">
                            <tr>
                                <th class="px-3 py-2">Document</th>
                                <th class="px-2 py-2">File</th>
                                <th class="px-2 py-2">Note</th>
                                <th class="px-2 py-2">Valid until</th>
                                <th class="px-2 py-2">Uploaded</th>
                                <th class="w-10"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!documents.length">
                                <td colspan="6" class="px-3 py-6 text-center text-muted-foreground">No documents yet.</td>
                            </tr>
                            <tr v-for="d in documents" :key="d.uuid" class="border-t">
                                <td class="px-3 py-1.5 font-medium">{{ d.type ?? '–' }}</td>
                                <td class="px-2 py-1.5">
                                    <a :href="route('hr.files.show', d.uuid)" target="_blank" class="inline-flex items-center gap-1 text-primary hover:underline"><FileText class="size-4" />{{ d.name }}</a>
                                    <span class="ml-1 text-xs text-muted-foreground">{{ kb(d.size) }}</span>
                                </td>
                                <td class="px-2 py-1.5">{{ d.note }}</td>
                                <td :class="['px-2 py-1.5', expired(d.valid_until) ? 'font-semibold text-red-600' : '']">{{ d.valid_until ? date(d.valid_until) : '' }}{{ expired(d.valid_until) ? ' – expired' : '' }}</td>
                                <td class="px-2 py-1.5 text-xs text-muted-foreground">{{ dateTime(d.created_at) }}<br />{{ d.by }}</td>
                                <td class="px-2 py-1.5">
                                    <button v-if="can.manage" type="button" class="text-muted-foreground hover:text-red-600" @click="removeDoc(d.uuid)"><Trash2 class="size-4" /></button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- salary -->
            <section v-if="tab === 'salary' && salary" class="space-y-3">
                <div class="flex items-center gap-2">
                    <p class="flex-1 text-sm text-muted-foreground">
                        Monthly amounts for a full month. Unpaid days reduce the pay heads marked "prorate". PF / ESI / PT are calculated from the settings and the switches in Profile.
                    </p>
                    <Button v-if="can.salaryManage && !editingSalary" @click="startSalary(null)"><Plus /> {{ salary.revisions.length ? 'Salary revision (increment)' : 'Set salary' }}</Button>
                </div>
                <form v-if="editingSalary" class="space-y-3 rounded-xl border border-primary/40 bg-accent/20 p-4" @submit.prevent="saveSalary">
                    <div class="flex flex-wrap gap-3">
                        <label class="text-sm">Valid from<input v-model="salaryForm.effective_from" type="date" required class="mt-1 block h-9 rounded-md border px-2" /></label>
                        <label class="flex-1 text-sm">Note (e.g. annual increment)<input v-model="salaryForm.note" class="mt-1 block h-9 w-full rounded-md border px-2" /></label>
                    </div>
                    <table class="w-full max-w-2xl text-sm">
                        <tbody>
                            <tr v-for="l in salaryForm.lines" :key="l.pay_head_id" class="border-t">
                                <td class="py-1.5 pr-2">
                                    {{ headOf(l.pay_head_id)?.name }}
                                    <span class="ml-1 text-xs text-muted-foreground">{{ headOf(l.pay_head_id)?.kind }}{{ headOf(l.pay_head_id)?.prorate ? '' : ' · not prorated' }}</span>
                                </td>
                                <td class="w-48 py-1.5">
                                    <span v-if="headOf(l.pay_head_id)?.calc === 'percent'" class="flex items-center gap-1">
                                        <input v-model.number="l.percent" type="number" step="0.01" min="0" :placeholder="String(headOf(l.pay_head_id)?.percent ?? '')" class="h-8 w-24 rounded border px-2 text-right" />
                                        % of {{ String(headOf(l.pay_head_id)?.percent_of ?? '').replace(/[{}]/g, '') }}
                                    </span>
                                    <input v-else v-model.number="l.amount" type="number" step="0.01" min="0" class="h-8 w-40 rounded border px-2 text-right" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p class="text-sm">Fixed earnings: <b>₹ {{ money(salaryGross) }}</b> per month · <b>₹ {{ money(salaryGross * 12, 0) }}</b> per year</p>
                    <InputError :message="Object.values(salaryForm.errors)[0]" />
                    <div class="flex gap-2">
                        <Button type="submit" :disabled="salaryForm.processing">Save salary</Button>
                        <Button type="button" variant="ghost" @click="editingSalary = null">Cancel</Button>
                    </div>
                </form>
                <div v-for="(r, i) in salary.revisions" :key="r.id" :class="['rounded-xl border p-4', i === 0 ? 'border-primary/50' : 'opacity-80']">
                    <div class="mb-2 flex flex-wrap items-center gap-2">
                        <h3 class="font-semibold">From {{ date(r.effective_from) }}</h3>
                        <span v-if="i === 0" class="rounded bg-primary px-1.5 text-xs text-primary-foreground">current</span>
                        <span class="text-sm text-muted-foreground">{{ r.note }}</span>
                        <span class="ml-auto text-xs text-muted-foreground">{{ r.by }}</span>
                        <template v-if="can.salaryManage">
                            <Button size="sm" variant="outline" @click="startSalary(r)">Edit</Button>
                            <Button size="sm" variant="ghost" @click="removeSalary(r.id)"><Trash2 /></Button>
                        </template>
                    </div>
                    <div class="grid gap-4 md:grid-cols-3">
                        <table class="text-sm md:col-span-2">
                            <tbody>
                                <tr v-for="l in r.preview.lines" :key="l.code" class="border-t">
                                    <td class="py-1 pr-3">{{ l.name }}</td>
                                    <td class="py-1 pr-3 text-xs text-muted-foreground">{{ l.kind }}</td>
                                    <td :class="['py-1 text-right tabular-nums', l.kind === 'deduction' ? 'text-red-700' : l.kind === 'employer' ? 'text-muted-foreground' : '']">{{ money(l.amount) }}</td>
                                </tr>
                            </tbody>
                        </table>
                        <div class="space-y-1 rounded-lg bg-muted/50 p-3 text-sm">
                            <div class="flex justify-between"><span>Gross / month</span><b>₹ {{ money(r.preview.earnings) }}</b></div>
                            <div class="flex justify-between"><span>Deductions</span><span>₹ {{ money(r.preview.deductions) }}</span></div>
                            <div class="flex justify-between"><span>Net / month</span><b>₹ {{ money(r.preview.net) }}</b></div>
                            <div class="flex justify-between border-t pt-1"><span>Cost to company / month</span><span>₹ {{ money(r.preview.earnings + r.preview.employer) }}</span></div>
                            <div class="flex justify-between"><span>CTC / year</span><b>₹ {{ money((r.preview.earnings + r.preview.employer) * 12, 0) }}</b></div>
                        </div>
                    </div>
                </div>
                <p v-if="!salary.revisions.length && !editingSalary" class="rounded-xl border p-6 text-center text-muted-foreground">No salary set – this employee is skipped in payroll.</p>
            </section>

            <!-- leave -->
            <section v-if="tab === 'leave' && leave" class="space-y-3">
                <div class="flex flex-wrap items-center gap-2">
                    <Button size="sm" variant="outline" @click="leaveYear(leave.year - 1)"><ChevronLeft /></Button>
                    <b>{{ leave.year }}</b>
                    <Button size="sm" variant="outline" @click="leaveYear(leave.year + 1)"><ChevronRight /></Button>
                    <div class="ml-auto flex gap-2" v-if="can.leaveManage">
                        <Button variant="outline" @click="leaveOpen = 'adjust'">Adjust balance</Button>
                        <Button variant="outline" @click="leaveOpen = 'encash'">Encash</Button>
                        <Button @click="leaveOpen = 'add'"><Plus /> Enter leave</Button>
                    </div>
                </div>
                <div class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted text-xs uppercase text-muted-foreground">
                            <tr>
                                <th class="px-3 py-2 text-left">Leave type</th>
                                <th class="px-2 py-2 text-right">Opening</th>
                                <th class="px-2 py-2 text-right">Credited</th>
                                <th class="px-2 py-2 text-right">Carried fwd</th>
                                <th class="px-2 py-2 text-right">Adjusted</th>
                                <th class="px-2 py-2 text-right">Taken</th>
                                <th class="px-2 py-2 text-right">Encashed / lapsed</th>
                                <th class="px-2 py-2 text-right">Balance</th>
                                <th class="px-2 py-2 text-right">Pending</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="b in leave.balances" :key="b.id" class="border-t">
                                <td class="px-3 py-1.5"><span class="mr-1.5 inline-block size-2.5 rounded-full" :style="{ background: b.color }" />{{ b.name }} <span class="text-xs text-muted-foreground">{{ b.code }}</span></td>
                                <td class="px-2 py-1.5 text-right">{{ num(b.opening) }}</td>
                                <td class="px-2 py-1.5 text-right">{{ num(b.accrued) }}</td>
                                <td class="px-2 py-1.5 text-right">{{ num(b.carried) }}</td>
                                <td class="px-2 py-1.5 text-right">{{ num(b.adjusted) }}</td>
                                <td class="px-2 py-1.5 text-right">{{ num(b.taken) }}</td>
                                <td class="px-2 py-1.5 text-right">{{ num(b.encashed) }} / {{ num(b.lapsed) }}</td>
                                <td class="px-2 py-1.5 text-right font-semibold">{{ b.tracked ? num(b.balance) : '–' }}</td>
                                <td class="px-2 py-1.5 text-right">{{ b.pending ? num(b.pending) : '' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted text-left text-xs uppercase text-muted-foreground">
                            <tr>
                                <th class="px-3 py-2">Request</th>
                                <th class="px-2 py-2">Type</th>
                                <th class="px-2 py-2">Dates</th>
                                <th class="px-2 py-2 text-right">Days</th>
                                <th class="px-2 py-2">Reason</th>
                                <th class="px-2 py-2">Status</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!leave.requests.length">
                                <td colspan="7" class="px-3 py-4 text-center text-muted-foreground">No leave requests.</td>
                            </tr>
                            <tr v-for="r in leave.requests" :key="r.uuid" class="border-t">
                                <td class="px-3 py-1.5 font-mono text-xs">{{ r.number }}</td>
                                <td class="px-2 py-1.5"><span class="mr-1 inline-block size-2 rounded-full" :style="{ background: r.color }" />{{ r.code }}</td>
                                <td class="px-2 py-1.5 whitespace-nowrap">{{ date(r.date_from) }}{{ r.date_to !== r.date_from ? ' – ' + date(r.date_to) : '' }}</td>
                                <td class="px-2 py-1.5 text-right">{{ num(r.days) }}</td>
                                <td class="px-2 py-1.5">{{ r.reason }}</td>
                                <td class="px-2 py-1.5">
                                    <span :class="['rounded px-1.5 py-0.5 text-xs', statusClass[r.status]]">{{ r.status }}</span>
                                    <span v-if="r.decided_by" class="block text-xs text-muted-foreground">{{ r.decided_by }}{{ r.decision_note ? ': ' + r.decision_note : '' }}</span>
                                </td>
                                <td class="px-2 py-1.5">
                                    <Button v-if="can.leaveManage && ['pending', 'approved'].includes(r.status)" size="sm" variant="ghost" @click="cancelLeave(r.uuid)">Cancel</Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="leave.ledger.length" class="rounded-xl border p-3 text-sm">
                    <h4 class="mb-1 font-semibold">Changes of the balance {{ leave.year }}</h4>
                    <div v-for="(l, i) in leave.ledger" :key="i" class="flex gap-3 border-t py-1">
                        <span class="w-24 text-muted-foreground">{{ date(l.created_at) }}</span><span class="w-12">{{ l.code }}</span><span class="w-28">{{ l.kind }}</span>
                        <span class="w-16 text-right font-medium">{{ Number(l.days) > 0 ? '+' : '' }}{{ num(l.days) }}</span><span class="flex-1">{{ l.note }}</span><span class="text-muted-foreground">{{ l.by }}</span>
                    </div>
                </div>
            </section>

            <!-- attendance -->
            <section v-if="tab === 'attendance'" class="space-y-3">
                <div class="flex items-center gap-2">
                    <Button size="sm" variant="outline" @click="attMonth(-1)"><ChevronLeft /></Button>
                    <b class="w-40 text-center">{{ monthName(attendance.month) }}</b>
                    <Button size="sm" variant="outline" @click="attMonth(1)"><ChevronRight /></Button>
                    <Link v-if="can.attendanceManage" :href="route('hr.attendance.index', { month: attendance.month, q: e.code })" class="ml-auto text-sm text-primary hover:underline">Correct in the attendance register →</Link>
                </div>
                <div class="grid max-w-3xl grid-cols-7 gap-1 text-sm">
                    <div v-for="w in WEEKDAYS" :key="w" class="text-center text-xs font-semibold text-muted-foreground">{{ w }}</div>
                    <template v-for="(c, i) in calendarCells" :key="i">
                        <div v-if="!c" />
                        <div v-else :class="['min-h-14 rounded-md border p-1', dayClass(c.code, c.unpaid)]" :title="c.label">
                            <div class="flex justify-between text-xs"><span>{{ Number(c.d.slice(8)) }}</span><b>{{ c.code }}</b></div>
                            <div v-if="c.in" class="text-[10px]">{{ c.in }}–{{ c.out ?? '…' }}</div>
                            <div v-if="c.unpaid > 0" class="text-[10px] font-semibold">unpaid {{ c.unpaid }}</div>
                        </div>
                    </template>
                </div>
            </section>

            <!-- account -->
            <section v-if="tab === 'account'" class="max-w-2xl space-y-3">
                <div v-if="appDevices.length" class="rounded-xl border p-4">
                    <h3 class="mb-2 font-semibold">Phones with the attendance app</h3>
                    <div v-for="d in appDevices" :key="d.uuid" class="flex items-center gap-2 border-t py-1.5 text-sm first:border-0">
                        <span class="flex-1">{{ d.name }}</span>
                        <span class="text-xs text-muted-foreground">connected {{ dateTime(d.created_at) }} · last used {{ dateTime(d.last_used_at) }}</span>
                        <Button
                            v-if="can.manage"
                            size="sm"
                            variant="ghost"
                            class="text-destructive"
                            @click="router.delete(route('hr.app.devices.destroy', d.uuid), { preserveScroll: true })"
                            ><Trash2 /> Disconnect</Button
                        >
                    </div>
                </div>
                <div v-if="account" class="space-y-3 rounded-xl border p-4">
                    <div class="flex items-center gap-2">
                        <KeyRound class="size-5 text-green-600" />
                        <h3 class="font-semibold">{{ account.generated_email ? `Login: ${e.username || e.code}` : account.email }}</h3>
                        <span :class="['rounded px-1.5 py-0.5 text-xs', account.is_active ? statusClass.active : statusClass.inactive]">{{ account.is_active ? 'active' : 'blocked' }}</span>
                    </div>
                    <p class="text-sm text-muted-foreground">
                        The employee logs in with <b>{{ e.username || e.code }}</b><template v-if="!account.generated_email"> or <b>{{ account.email }}</b></template> and sees "My HR". Roles:
                        {{ account.roles.join(', ') || 'none' }}. Last login: {{ dateTime(account.last_login_at) }}. Other ERP rights are given in Administration → Users.
                    </p>
                    <label class="flex items-center gap-2 text-sm">
                        <input type="checkbox" class="size-4" :checked="account.payslips" :disabled="!can.payslipAccess" @change="payslipAccess(($event.target as HTMLInputElement).checked)" />
                        Can see own salary and payslips in My HR
                    </label>
                    <div class="space-y-2 rounded-lg border p-3">
                        <h4 class="flex items-center gap-1.5 text-sm font-semibold"><KeyRound class="size-4" /> Password</h4>
                        <p v-if="account.reset_to.length" class="text-sm">
                            Reset link and login codes go to: <b>{{ account.reset_to.join(', ') }}</b>
                        </p>
                        <p v-else class="rounded-md bg-red-50 p-2 text-sm text-red-800 dark:bg-red-950/40 dark:text-red-300">
                            No e-mail for the password reset. Enter the personal or work e-mail of the employee (Profile &amp; job → Contact) or add a backup e-mail
                            below.
                        </p>
                        <div v-if="can.resetPassword" class="flex flex-wrap items-end gap-2">
                            <label class="text-xs text-muted-foreground"
                                >Backup e-mail of the account
                                <input v-model="backupEmail" type="email" class="mt-1 block h-9 w-72 rounded-md border px-2 text-sm text-foreground" placeholder="e.g. private e-mail" />
                            </label>
                            <Button size="sm" variant="outline" :disabled="backupEmail === (account.backup_email ?? '')" @click="saveBackupEmail">Save</Button>
                        </div>
                        <div class="flex flex-wrap gap-2 pt-1">
                            <Button v-if="can.manage" variant="outline" :disabled="!account.reset_to.length" @click="sendResetLink">Send reset link by e-mail</Button>
                            <Button v-if="can.resetPassword" variant="outline" @click="resetPassword">Set a new password now</Button>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            When the account has no own e-mail, the personal (else the work) e-mail of the employee is used automatically. Tick “…gets the password reset
                            link” to use an e-mail always, also next to the company e-mail (e.g. when the company mailbox has a problem).
                        </p>
                        <p class="text-xs text-muted-foreground">
                            “Send reset link”: the employee sets the password alone. “Set a new password now”: empty = the ERP makes one and shows it once – give it to the
                            employee.<template v-if="!can.resetPassword">
                                This account has more rights than an employee account – its password and backup e-mail are changed in Administration → Users.</template
                            >
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button v-if="can.manage" variant="ghost" @click="unlink"><Link2 /> Unlink</Button>
                    </div>
                </div>
                <form v-else-if="can.manage" class="space-y-3 rounded-xl border p-4" @submit.prevent="createAccount">
                    <h3 class="font-semibold">No ERP account yet</h3>
                    <div class="flex gap-4 text-sm">
                        <label class="flex items-center gap-1.5"><input v-model="accountForm.mode" type="radio" value="create" /> Create an account</label>
                        <label class="flex items-center gap-1.5"><input v-model="accountForm.mode" type="radio" value="link" /> Link an existing user</label>
                    </div>
                    <template v-if="accountForm.mode === 'create'">
                        <label class="block text-sm"
                            >E-mail (optional – without it the employee logs in with {{ e.username || e.code }})
                            <input v-model="accountForm.email" type="email" :placeholder="e.email || e.personal_email || ''" class="mt-1 h-9 w-full rounded-md border px-2" />
                        </label>
                        <label class="block text-sm"
                            >Password (optional – empty = a password is generated and shown once)
                            <input v-model="accountForm.password" type="text" autocomplete="new-password" class="mt-1 h-9 w-full rounded-md border px-2" />
                        </label>
                    </template>
                    <label v-else class="block text-sm"
                        >User
                        <select v-model="accountForm.user_id" class="mt-1 h-9 w-full rounded-md border px-2">
                            <option :value="null">–</option>
                            <option v-for="u in linkableUsers" :key="u.id" :value="u.id">{{ u.name }} ({{ u.email }})</option>
                        </select>
                    </label>
                    <InputError :message="Object.values(accountForm.errors)[0]" />
                    <Button type="submit" :disabled="accountForm.processing">{{ accountForm.mode === 'create' ? 'Create account' : 'Link' }}</Button>
                    <p class="text-xs text-muted-foreground">The account gets the role "Employee" (only My HR). Payslips are hidden until you tick "Can see own salary".</p>
                </form>
                <p v-else class="text-muted-foreground">No ERP account.</p>
            </section>

            <!-- payslips -->
            <section v-if="tab === 'payslips'" class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted text-xs uppercase text-muted-foreground">
                        <tr>
                            <th class="px-3 py-2 text-left">Month</th>
                            <th class="px-2 py-2 text-right">Paid days</th>
                            <th class="px-2 py-2 text-right">LOP</th>
                            <th class="px-2 py-2 text-right">Gross</th>
                            <th class="px-2 py-2 text-right">Deductions</th>
                            <th class="px-2 py-2 text-right">Net pay</th>
                            <th class="px-2 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!payslips.length">
                            <td colspan="7" class="px-3 py-6 text-center text-muted-foreground">No payslips yet.</td>
                        </tr>
                        <tr v-for="(p, i) in payslips" :key="p.uuid" :class="['border-t', i === 0 ? 'bg-primary/5 font-medium' : '']">
                            <td class="px-3 py-1.5">
                                <Link :href="route('hr.payroll.show', p.run)" class="hover:underline">{{ monthName(p.period) }}</Link>
                                <span :class="['ml-2 rounded px-1.5 text-xs', statusClass[p.status]]">{{ p.status }}</span>
                            </td>
                            <td class="px-2 py-1.5 text-right">{{ num(p.paid_days) }}</td>
                            <td class="px-2 py-1.5 text-right">{{ Number(p.lop_days) ? num(p.lop_days) : '' }}</td>
                            <td class="px-2 py-1.5 text-right tabular-nums">{{ money(p.gross) }}</td>
                            <td class="px-2 py-1.5 text-right tabular-nums">{{ money(p.total_deductions) }}</td>
                            <td class="px-2 py-1.5 text-right font-semibold tabular-nums">{{ money(p.net_pay) }}</td>
                            <td class="px-2 py-1.5"><a :href="route('hr.payslips.pdf', p.uuid)" target="_blank" class="inline-flex items-center gap-1 text-primary hover:underline"><Download class="size-4" /> PDF</a></td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </div>

        <!-- leave dialogs (HR) -->
        <Dialog :open="leaveOpen !== ''" @update:open="(v: boolean) => !v && (leaveOpen = '')">
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{{ leaveOpen === 'add' ? 'Enter leave' : leaveOpen === 'adjust' ? 'Adjust leave balance' : 'Encash leave' }}</DialogTitle>
                    <DialogDescription>{{ e.name }}</DialogDescription>
                </DialogHeader>
                <form v-if="leaveOpen === 'add'" class="grid gap-3 sm:grid-cols-2" @submit.prevent="leaveForm.post(route('hr.leave.store'), closeLeave)">
                    <label class="text-sm sm:col-span-2"
                        >Type
                        <select v-model="leaveForm.leave_type_id" class="mt-1 h-9 w-full rounded-md border px-2" required>
                            <option v-for="b in leave?.balances ?? []" :key="b.id" :value="b.id">{{ b.name }} ({{ b.code }}){{ b.tracked ? ` – balance ${num(b.balance)}` : '' }}</option>
                        </select>
                    </label>
                    <label class="text-sm">From<input v-model="leaveForm.date_from" type="date" required class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <label class="text-sm">To<input v-model="leaveForm.date_to" type="date" required class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <label class="flex items-center gap-2 text-sm"><input v-model="leaveForm.half_start" type="checkbox" /> First day half</label>
                    <label class="flex items-center gap-2 text-sm"><input v-model="leaveForm.half_end" type="checkbox" /> Last day half</label>
                    <label class="text-sm sm:col-span-2">Reason<input v-model="leaveForm.reason" class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <label class="flex items-center gap-2 text-sm sm:col-span-2"><input v-model="leaveForm.approve" type="checkbox" /> Approved at once</label>
                    <InputError class="sm:col-span-2" :message="Object.values(leaveForm.errors)[0]" />
                    <DialogFooter class="sm:col-span-2"><Button type="submit" :disabled="leaveForm.processing">Save</Button></DialogFooter>
                </form>
                <form v-if="leaveOpen === 'adjust'" class="grid gap-3 sm:grid-cols-2" @submit.prevent="adjustForm.post(route('hr.leave.adjust'), closeLeave)">
                    <label class="text-sm sm:col-span-2"
                        >Type
                        <select v-model="adjustForm.leave_type_id" class="mt-1 h-9 w-full rounded-md border px-2" required>
                            <option v-for="b in leave?.balances ?? []" :key="b.id" :value="b.id">{{ b.name }}</option>
                        </select>
                    </label>
                    <label class="text-sm">Year<input v-model.number="adjustForm.year" type="number" class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <label class="text-sm">Days (+ add, − take)<input v-model.number="adjustForm.days" type="number" step="0.5" required class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <label class="text-sm"
                        >Kind
                        <select v-model="adjustForm.kind" class="mt-1 h-9 w-full rounded-md border px-2">
                            <option value="opening">Opening balance (start with the system)</option>
                            <option value="adjustment">Adjustment</option>
                        </select>
                    </label>
                    <label class="text-sm">Note *<input v-model="adjustForm.note" required class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <InputError class="sm:col-span-2" :message="Object.values(adjustForm.errors)[0]" />
                    <DialogFooter class="sm:col-span-2"><Button type="submit" :disabled="adjustForm.processing">Save</Button></DialogFooter>
                </form>
                <form v-if="leaveOpen === 'encash'" class="grid gap-3 sm:grid-cols-2" @submit.prevent="encashForm.post(route('hr.leave.encash'), closeLeave)">
                    <label class="text-sm sm:col-span-2"
                        >Type
                        <select v-model="encashForm.leave_type_id" class="mt-1 h-9 w-full rounded-md border px-2" required>
                            <option v-for="b in (leave?.balances ?? []).filter((x) => x.encashable)" :key="b.id" :value="b.id">{{ b.name }} – balance {{ num(b.balance) }}</option>
                        </select>
                    </label>
                    <label class="text-sm">From the balance of year<input v-model.number="encashForm.year" type="number" class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <label class="text-sm">Days<input v-model.number="encashForm.days" type="number" step="0.5" min="0.5" required class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <label class="text-sm">Paid with the salary of<input v-model="encashForm.month" type="month" required class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <label class="text-sm">Note<input v-model="encashForm.note" class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <InputError class="sm:col-span-2" :message="Object.values(encashForm.errors)[0]" />
                    <DialogFooter class="sm:col-span-2"><Button type="submit" :disabled="encashForm.processing">Encash</Button></DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
