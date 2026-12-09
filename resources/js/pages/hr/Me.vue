<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/AppLayout.vue';
import { getJson, sendJson } from '@/lib/api';
import { pictureFile } from '@/lib/cards';
import { date, dayClass, money, monthName, num, shiftMonth, statusClass, WEEKDAYS } from '@/lib/hr';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Camera, Check, Smartphone, ChevronLeft, ChevronRight, Contact, Download, FileText, LogIn, LogOut, MapPin, Paperclip, Pencil, Plus, Trash2, UserRound, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

type Dict = Record<string, any>;
const props = defineProps<{
    tab: string;
    linked: boolean;
    me: Dict | null;
    can: { payslips: boolean; expenses: boolean; punch: boolean; location: string; team: boolean };
    approvals: number;
    balances?: Dict[];
    year?: number;
    requests?: Dict[];
    holidays?: Dict[];
    types?: Dict[];
    month?: string;
    days?: Record<string, Dict>;
    todayPunches?: string[];
    shift?: { name: string; start: string; end: string } | null;
    today?: string;
    payslips?: Dict[];
    claims?: Dict[];
    categories?: Dict[];
    filters?: Dict;
    policies?: Dict[];
    policiesToAck?: number;
    teamLeave?: Dict[];
    teamClaims?: Dict[];
    teamToday?: Dict[];
    thisMonth?: string;
}>();

const breadcrumbs = [{ title: 'My HR', href: '/hr/me' }];
// ---------------------------------------------------------------- my picture (what colleagues see)
const avatarInput = ref<HTMLInputElement | null>(null);
const avatarBusy = ref(false);
const avatarError = ref('');
const uploadAvatar = async (ev: Event) => {
    const input = ev.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    avatarError.value = '';
    try {
        avatarBusy.value = true;
        const pic = await pictureFile(file, 800);
        router.post(route('hr.me.avatar'), { avatar: pic }, {
            forceFormData: true,
            preserveScroll: true,
            onError: (e) => (avatarError.value = Object.values(e).join(' ')),
            onFinish: () => (avatarBusy.value = false),
        });
    } catch (e) {
        avatarBusy.value = false;
        avatarError.value = (e as Error).message;
    }
};
const removeAvatar = () => {
    if (confirm('Remove your picture? Colleagues will see your official photo again.')) router.delete(route('hr.me.avatar.destroy'), { preserveScroll: true });
};

// ---------------------------------------------------------------- phone app (Check in / out)
const pairOpen = ref(false);
const pairing = ref<{ code: string; url: string; app: string; minutes: number; qr: string[] } | null>(null);
const pairError = ref('');
const pairPath = computed(() =>
    (pairing.value?.qr ?? [])
        .map((row, y) =>
            row
                .split('')
                .map((c, x) => (c === '1' ? `M${x} ${y}h1v1h-1z` : ''))
                .join(''),
        )
        .join(''),
);
const connectPhone = async () => {
    pairError.value = '';
    pairing.value = null;
    pairOpen.value = true;
    try {
        pairing.value = await sendJson('POST', route('hr.me.app.pair'));
    } catch (e) {
        pairError.value = (e as Error).message;
    }
};
const disconnectPhone = (uuid: string) => {
    if (confirm('Disconnect this phone? The app on it will ask to connect again.')) router.delete(route('hr.me.app.destroy', uuid), { preserveScroll: true });
};

const tabs = computed(() =>
    [
        ['overview', 'Overview'],
        ['leave', 'Leave'],
        ['attendance', 'Attendance'],
        props.can.payslips ? ['payslips', 'Payslips'] : null,
        props.can.expenses ? ['expenses', 'Expenses'] : null,
        ['policies', 'Policies'],
        props.can.team ? ['team', `My team${props.approvals ? ` (${props.approvals})` : ''}`] : null,
    ].filter(Boolean) as [string, string][],
);
const go = (tab: string, extra: Dict = {}) => router.get(route('hr.me'), { tab, ...extra }, { preserveScroll: true });

// ---------------------------------------------------------------- punch
const punching = ref(false);
const punch = () => {
    punching.value = true;
    const send = (pos?: GeolocationPosition) =>
        router.post(route('hr.me.punch'), pos ? { latitude: pos.coords.latitude, longitude: pos.coords.longitude, accuracy: pos.coords.accuracy } : {}, {
            preserveScroll: true,
            onFinish: () => (punching.value = false),
        });
    if (props.can.location !== 'off' && navigator.geolocation) {
        navigator.geolocation.getCurrentPosition(send, () => send(), { enableHighAccuracy: true, timeout: 10000, maximumAge: 30000 });
    } else send();
};
const todayDay = computed(() => (props.today && props.days ? props.days[props.today] : null));
const checkedIn = computed(() => (props.todayPunches?.length ?? 0) % 2 === 1);

// ---------------------------------------------------------------- profile
const profileOpen = ref(false);
const profile = useForm({
    phone: props.me?.phone ?? '',
    alt_phone: props.me?.alt_phone ?? '',
    personal_email: props.me?.personal_email ?? '',
    address_current: props.me?.address_current ?? '',
    emergency_name: props.me?.emergency_name ?? '',
    emergency_relation: props.me?.emergency_relation ?? '',
    emergency_phone: props.me?.emergency_phone ?? '',
});
const saveProfile = () => profile.put(route('hr.me.profile'), { preserveScroll: true, onSuccess: () => (profileOpen.value = false) });

// ---------------------------------------------------------------- leave
const leaveForm = useForm({ leave_type_id: null as number | null, date_from: '', date_to: '', half_start: false, half_end: false, reason: '', file: null as File | null });
const leaveDays = ref<{ days: number | null; error: string | null } | null>(null);
watch(
    () => [leaveForm.leave_type_id, leaveForm.date_from, leaveForm.date_to, leaveForm.half_start, leaveForm.half_end],
    async () => {
        leaveDays.value = null;
        if (!leaveForm.leave_type_id || !leaveForm.date_from) return;
        if (!leaveForm.date_to || leaveForm.date_to < leaveForm.date_from) leaveForm.date_to = leaveForm.date_from;
        leaveDays.value = await getJson(route('hr.leave.preview'), {
            leave_type_id: leaveForm.leave_type_id,
            date_from: leaveForm.date_from,
            date_to: leaveForm.date_to,
            half_start: leaveForm.half_start,
            half_end: leaveForm.half_end,
        });
    },
);
const leaveType = computed(() => props.types?.find((t) => t.id === leaveForm.leave_type_id));
const leaveBalance = computed(() => props.balances?.find((b) => b.id === leaveForm.leave_type_id));
const needsDoc = computed(() => leaveType.value?.document_after_days != null && (leaveDays.value?.days ?? 0) > Number(leaveType.value.document_after_days));
const sendLeave = () => leaveForm.post(route('hr.me.leave'), { forceFormData: true, preserveScroll: true, onSuccess: () => leaveForm.reset() });
const cancelLeave = (r: Dict) => confirm(`Cancel ${r.number}?`) && router.post(route('hr.leave.cancel', r.uuid), {}, { preserveScroll: true });
const leaveOpen = ref(false);

// ---------------------------------------------------------------- attendance calendar
const calendarCells = computed(() => {
    const entries = Object.entries(props.days ?? {});
    if (!entries.length) return [];
    const first = new Date(entries[0][0] + 'T00:00:00');
    return [...Array((first.getDay() + 6) % 7).fill(null), ...entries.map(([d, v]) => ({ d, ...v }))];
});

// ---------------------------------------------------------------- expenses
const expenseOpen = ref(false);
const expense = useForm({ category_id: null as number | null, expense_date: new Date().toISOString().slice(0, 10), amount: null as number | null, description: '', files: [] as File[] });
const expenseCat = computed(() => props.categories?.find((c) => c.id === expense.category_id));
const sendExpense = () => expense.post(route('hr.me.expenses'), { forceFormData: true, preserveScroll: true, onSuccess: () => ((expenseOpen.value = false), expense.reset()) });
const q = ref(props.filters?.q ?? '');
const status = ref(props.filters?.status ?? '');
let t: ReturnType<typeof setTimeout> | undefined;
watch([q, status], () => {
    clearTimeout(t);
    t = setTimeout(() => router.get(route('hr.me'), { tab: 'expenses', q: q.value, status: status.value }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const cancelClaim = (c: Dict) => confirm(`Cancel ${c.number}?`) && router.post(route('hr.me.expenses.cancel', c.uuid), {}, { preserveScroll: true });

// ---------------------------------------------------------------- policies
const reading = ref<Dict | null>(null);
const ack = (p: Dict) => router.post(route('hr.me.ack', p.uuid), {}, { preserveScroll: true, onSuccess: () => (reading.value = null) });

// ---------------------------------------------------------------- team
const decideLeave = (r: Dict, ok: boolean) => {
    const note = ok ? prompt(`Approve ${r.number} – ${r.name}, ${num(r.days)} day(s)? Note (optional):`, '') : prompt(`Reason for rejecting ${r.number}:`, '');
    if (note === null || (!ok && !note.trim())) return;
    router.post(route(ok ? 'hr.leave.approve' : 'hr.leave.reject', r.uuid), { note }, { preserveScroll: true });
};
const claimForm = useForm({ approved_amount: 0, pay_via: 'payroll', payroll_month: props.thisMonth ?? '', note: '' });
const approvingClaim = ref<Dict | null>(null);
const approveClaim = (c: Dict) => {
    approvingClaim.value = c;
    claimForm.approved_amount = Number(c.amount);
    claimForm.payroll_month = props.thisMonth ?? '';
};
const saveClaim = () => claimForm.post(route('hr.expenses.approve', approvingClaim.value!.uuid), { preserveScroll: true, onSuccess: () => (approvingClaim.value = null) });
const rejectClaim = (c: Dict) => {
    const note = prompt(`Reason for rejecting ${c.number}:`, '');
    if (note && note.trim()) router.post(route('hr.expenses.reject', c.uuid), { note }, { preserveScroll: true });
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="My HR" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />

            <div v-if="!linked" class="rounded-xl border p-6 text-center">
                <h2 class="text-lg font-semibold">Your account is not linked to an employee</h2>
                <p class="text-sm text-muted-foreground">Ask HR to link your user account on your employee page (tab "ERP account").</p>
            </div>

            <template v-else-if="me">
                <!-- header -->
                <div class="flex flex-wrap items-center gap-4 rounded-xl border p-4">
                    <div class="group relative shrink-0">
                        <img
                            v-if="me.avatar || me.photo"
                            :src="route('hr.employees.photo', me.uuid) + `?t=${me.avatar ?? 'official'}`"
                            class="size-16 rounded-xl object-cover"
                            alt=""
                        />
                        <div v-else class="flex size-16 items-center justify-center rounded-xl bg-muted text-muted-foreground"><UserRound class="size-7" /></div>
                        <button
                            type="button"
                            class="absolute inset-0 flex items-center justify-center rounded-xl bg-black/40 text-white opacity-0 transition group-hover:opacity-100"
                            :title="me.avatar ? 'Change your picture' : 'Add your own picture (photo or drawing) – colleagues will see it'"
                            :disabled="avatarBusy"
                            @click="avatarInput?.click()"
                        >
                            <Camera class="size-5" />
                        </button>
                        <input ref="avatarInput" type="file" accept="image/jpeg,image/png,image/webp,image/gif,image/svg+xml,.svg" class="hidden" @change="uploadAvatar" />
                    </div>
                    <div class="min-w-0 flex-1">
                        <h2 class="text-xl font-semibold">Hello, {{ me.first_name }}</h2>
                        <p class="text-sm text-muted-foreground">
                            <span class="font-mono">{{ me.code }}</span><template v-if="me.position"> · {{ me.position }}</template><template v-if="me.department"> · {{ me.department }}</template>
                            <template v-if="me.approvers?.length"> · reports to {{ me.approvers.join(', ') }}</template>
                        </p>
                        <p class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
                            <button type="button" class="text-primary hover:underline" :disabled="avatarBusy" @click="avatarInput?.click()">
                                {{ avatarBusy ? 'Uploading…' : me.avatar ? 'Change my picture' : 'Add my own picture' }}
                            </button>
                            <button v-if="me.avatar" type="button" class="inline-flex items-center gap-1 text-muted-foreground hover:text-destructive" @click="removeAvatar">
                                <Trash2 class="size-3" /> Remove my picture
                            </button>
                            <span class="text-muted-foreground">{{
                                me.avatar ? 'Colleagues see your picture; HR also keeps your official photo.' : 'Colleagues see your official photo.'
                            }}</span>
                            <a v-if="me.business_card" :href="route('hr.me.card')" class="inline-flex items-center gap-1 text-primary hover:underline">
                                <Contact class="size-3" /> My business card (PDF)
                            </a>
                        </p>
                        <p v-if="avatarError" class="mt-1 text-xs text-destructive">{{ avatarError }}</p>
                    </div>
                    <div v-if="can.punch && tab === 'overview'" class="flex items-center gap-3">
                        <div class="text-right text-sm">
                            <div v-if="shift" class="text-muted-foreground">{{ shift.name }} {{ shift.start }}–{{ shift.end }}</div>
                            <div v-if="todayPunches?.length">Today: {{ todayPunches.join(' · ') }}</div>
                            <div v-else class="text-muted-foreground">Not checked in today</div>
                        </div>
                        <Button size="lg" :disabled="punching" :class="checkedIn ? 'bg-orange-600 hover:bg-orange-700' : 'bg-green-600 hover:bg-green-700'" @click="punch">
                            <LogOut v-if="checkedIn" /><LogIn v-else /> {{ punching ? '…' : checkedIn ? 'Check out' : 'Check in' }}
                        </Button>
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

                <!-- overview -->
                <template v-if="tab === 'overview'">
                    <div v-if="approvals" class="rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm dark:bg-amber-950/30">
                        {{ approvals }} request(s) of your team wait for your approval.
                        <button type="button" class="ml-1 font-semibold text-primary hover:underline" @click="go('team')">Open</button>
                    </div>
                    <div v-if="policiesToAck" class="rounded-xl border border-sky-300 bg-sky-50 p-3 text-sm dark:bg-sky-950/30">
                        {{ policiesToAck }} policy / policies to read and confirm.
                        <button type="button" class="ml-1 font-semibold text-primary hover:underline" @click="go('policies')">Open</button>
                    </div>
                    <div class="grid gap-3 lg:grid-cols-3">
                        <div class="rounded-xl border p-4 lg:col-span-2">
                            <div class="mb-2 flex items-center">
                                <h3 class="flex-1 font-semibold">My leave {{ year }}</h3>
                                <Button size="sm" @click="go('leave')"><Plus /> Request leave</Button>
                            </div>
                            <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                <div v-for="b in (balances ?? []).filter((x) => x.tracked)" :key="b.id" class="rounded-lg border p-2" :style="{ borderLeft: `4px solid ${b.color}` }">
                                    <div class="text-xs text-muted-foreground">{{ b.name }}</div>
                                    <div class="text-xl font-semibold">{{ num(b.available) }}</div>
                                    <div class="text-[10px] text-muted-foreground">used {{ num(b.taken) }}{{ b.pending ? ` · ${num(b.pending)} waiting` : '' }}</div>
                                </div>
                            </div>
                            <div v-if="requests?.length" class="mt-3 text-sm">
                                <div v-for="r in requests" :key="r.uuid" class="flex items-center gap-2 border-t py-1">
                                    <span class="rounded px-1 text-xs text-white" :style="{ background: r.color }">{{ r.code }}</span>
                                    <span class="flex-1">{{ date(r.date_from) }}{{ r.date_to !== r.date_from ? ` – ${date(r.date_to)}` : '' }} · {{ num(r.days) }} d</span>
                                    <span :class="['rounded px-1.5 text-xs', statusClass[r.status]]">{{ r.status === 'pending' ? 'waiting' : r.status }}</span>
                                </div>
                            </div>
                        </div>
                        <div class="space-y-3">
                            <div v-if="me.app" class="rounded-xl border p-4">
                                <div class="mb-1 flex items-center gap-2">
                                    <Smartphone class="size-4 text-primary" />
                                    <h3 class="flex-1 font-semibold">Phone app – Check in / out</h3>
                                    <Button size="sm" variant="outline" @click="connectPhone">Connect a phone</Button>
                                </div>
                                <p class="text-xs text-muted-foreground">
                                    Check in and out with one swipe on your phone. The location is read only at that moment, never in between.
                                </p>
                                <div v-for="d in me.devices" :key="d.uuid" class="mt-2 flex items-center gap-2 border-t pt-2 text-sm">
                                    <span class="flex-1">{{ d.name }}<span class="block text-xs text-muted-foreground">last used {{ date(d.last_used_at) }}</span></span>
                                    <button type="button" class="text-xs text-destructive hover:underline" @click="disconnectPhone(d.uuid)">Disconnect</button>
                                </div>
                            </div>
                            <div class="rounded-xl border p-4">
                                <h3 class="mb-2 font-semibold">Coming holidays</h3>
                                <div v-for="h in holidays" :key="h.date" class="flex justify-between border-t py-1 text-sm">
                                    <span>{{ h.name }}</span><span class="text-muted-foreground">{{ date(h.date) }}</span>
                                </div>
                                <p v-if="!holidays?.length" class="text-sm text-muted-foreground">None entered.</p>
                                <Link :href="route('hr.calendar')" class="mt-1 inline-block text-xs text-primary hover:underline">Calendar of the year →</Link>
                            </div>
                            <div class="rounded-xl border p-4 text-sm">
                                <div class="mb-2 flex items-center">
                                    <h3 class="flex-1 font-semibold">My details</h3>
                                    <button type="button" class="text-muted-foreground hover:text-foreground" title="Change" @click="profileOpen = true"><Pencil class="size-4" /></button>
                                </div>
                                <div class="space-y-0.5">
                                    <div>📱 {{ me.phone ?? '–' }}</div>
                                    <div>✉ {{ me.email ?? me.personal_email ?? '–' }}</div>
                                    <div v-if="me.join_date">Joined {{ date(me.join_date) }}</div>
                                    <div v-if="me.bank_account">Bank: {{ me.bank_name }} {{ me.bank_account }}</div>
                                    <div v-if="me.emergency_phone">Emergency: {{ me.emergency_name }} {{ me.emergency_phone }}</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </template>

                <!-- leave -->
                <template v-if="tab === 'leave'">
                    <div class="grid gap-3 lg:grid-cols-[400px_1fr]">
                        <form class="space-y-2 rounded-xl border p-4" @submit.prevent="sendLeave">
                            <h3 class="font-semibold">Request leave</h3>
                            <label class="block text-sm"
                                >Type
                                <select v-model="leaveForm.leave_type_id" required class="mt-1 h-9 w-full rounded border px-2">
                                    <option v-for="t in types" :key="t.id" :value="t.id">{{ t.name }} ({{ t.code }}){{ t.is_paid ? '' : ' – unpaid' }}</option>
                                </select>
                            </label>
                            <p v-if="leaveBalance?.tracked" class="text-xs text-muted-foreground">Available: <b>{{ num(leaveBalance.available) }}</b> day(s)</p>
                            <div class="grid grid-cols-2 gap-2">
                                <label class="text-sm">From<input v-model="leaveForm.date_from" type="date" required class="mt-1 h-9 w-full rounded border px-2" /></label>
                                <label class="text-sm">To<input v-model="leaveForm.date_to" type="date" required :min="leaveForm.date_from" class="mt-1 h-9 w-full rounded border px-2" /></label>
                            </div>
                            <div v-if="leaveType?.half_day !== false" class="flex gap-4 text-sm">
                                <label class="flex items-center gap-1"><input v-model="leaveForm.half_start" type="checkbox" /> first day half</label>
                                <label class="flex items-center gap-1"><input v-model="leaveForm.half_end" type="checkbox" /> last day half</label>
                            </div>
                            <p v-if="leaveDays" :class="['text-sm font-medium', leaveDays.error ? 'text-red-600' : 'text-primary']">{{ leaveDays.error ?? `${num(leaveDays.days)} day(s) of leave` }}</p>
                            <p v-if="leaveType?.sandwich" class="text-xs text-muted-foreground">Holidays and weekly offs inside this leave count as leave (sandwich rule).</p>
                            <label class="block text-sm">Reason *<textarea v-model="leaveForm.reason" rows="2" required class="mt-1 w-full rounded border p-2" /></label>
                            <label v-if="needsDoc || leaveForm.file" class="block text-sm"
                                >Document {{ needsDoc ? '(required, e.g. medical certificate)' : '' }}
                                <input type="file" class="mt-1 block text-sm" @change="leaveForm.file = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                            </label>
                            <InputError :message="Object.values(leaveForm.errors)[0]" />
                            <Button type="submit" :disabled="leaveForm.processing || !!leaveDays?.error">Send request</Button>
                            <p class="text-xs text-muted-foreground">Goes to {{ me.approvers?.join(', ') || 'HR' }} for approval.</p>
                        </form>
                        <div class="space-y-3">
                            <div class="overflow-x-auto rounded-xl border">
                                <table class="w-full text-sm">
                                    <thead class="bg-muted text-xs uppercase text-muted-foreground">
                                        <tr><th class="px-3 py-2 text-left">Leave {{ year }}</th><th class="px-2 py-2 text-right">Credited</th><th class="px-2 py-2 text-right">Used</th><th class="px-2 py-2 text-right">Waiting</th><th class="px-2 py-2 text-right">Available</th></tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="b in balances" :key="b.id" class="border-t">
                                            <td class="px-3 py-1.5"><span class="mr-1.5 inline-block size-2.5 rounded-full" :style="{ background: b.color }" />{{ b.name }}</td>
                                            <td class="px-2 py-1.5 text-right">{{ b.tracked ? num(b.opening + b.accrued + b.carried + b.adjusted) : '–' }}</td>
                                            <td class="px-2 py-1.5 text-right">{{ num(b.taken) }}</td>
                                            <td class="px-2 py-1.5 text-right">{{ b.pending ? num(b.pending) : '' }}</td>
                                            <td class="px-2 py-1.5 text-right font-semibold">{{ b.tracked ? num(b.available) : '–' }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <div class="overflow-x-auto rounded-xl border">
                                <table class="w-full text-sm">
                                    <thead class="bg-muted text-left text-xs uppercase text-muted-foreground">
                                        <tr><th class="px-3 py-2">Request</th><th class="px-2 py-2">Dates</th><th class="px-2 py-2 text-right">Days</th><th class="px-2 py-2">Status</th><th></th></tr>
                                    </thead>
                                    <tbody>
                                        <tr v-if="!requests?.length"><td colspan="5" class="px-3 py-4 text-center text-muted-foreground">No requests yet.</td></tr>
                                        <tr v-for="r in requests" :key="r.uuid" class="border-t">
                                            <td class="px-3 py-1.5"><span class="rounded px-1 text-xs text-white" :style="{ background: r.color }">{{ r.code }}</span> <span class="font-mono text-xs">{{ r.number }}</span></td>
                                            <td class="px-2 py-1.5 whitespace-nowrap">{{ date(r.date_from) }}{{ r.date_to !== r.date_from ? ` – ${date(r.date_to)}` : '' }}</td>
                                            <td class="px-2 py-1.5 text-right">{{ num(r.days) }}</td>
                                            <td class="px-2 py-1.5">
                                                <span :class="['rounded px-1.5 text-xs', statusClass[r.status]]">{{ r.status === 'pending' ? 'waiting' : r.status }}</span>
                                                <span v-if="r.decision_note" class="block text-xs text-muted-foreground">{{ r.decided_by }}: {{ r.decision_note }}</span>
                                            </td>
                                            <td class="px-2 py-1.5 text-right">
                                                <Button v-if="r.status === 'pending' || (r.status === 'approved' && r.date_from > (today ?? ''))" size="sm" variant="ghost" @click="cancelLeave(r)">Cancel</Button>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </template>

                <!-- attendance -->
                <template v-if="tab === 'attendance'">
                    <div class="flex items-center gap-2">
                        <Button size="sm" variant="outline" @click="go('attendance', { month: shiftMonth(month!, -1) })"><ChevronLeft /></Button>
                        <b class="w-40 text-center">{{ monthName(month) }}</b>
                        <Button size="sm" variant="outline" @click="go('attendance', { month: shiftMonth(month!, 1) })"><ChevronRight /></Button>
                        <Button v-if="can.punch" class="ml-auto" :disabled="punching" @click="punch"><MapPin /> {{ checkedIn ? 'Check out' : 'Check in' }}</Button>
                    </div>
                    <div class="grid max-w-3xl grid-cols-7 gap-1 text-sm">
                        <div v-for="w in WEEKDAYS" :key="w" class="text-center text-xs font-semibold text-muted-foreground">{{ w }}</div>
                        <template v-for="(c, i) in calendarCells" :key="i">
                            <div v-if="!c" />
                            <div v-else :class="['min-h-14 rounded-md border p-1', dayClass(c.code, c.unpaid), c.d === today ? 'ring-2 ring-primary' : '']" :title="c.label">
                                <div class="flex justify-between text-xs"><span>{{ Number(c.d.slice(8)) }}</span><b>{{ c.code === '-' ? '' : c.code }}</b></div>
                                <div v-if="c.in" class="text-[10px]">{{ c.in }}–{{ c.out ?? '…' }}</div>
                            </div>
                        </template>
                    </div>
                </template>

                <!-- payslips -->
                <div v-if="tab === 'payslips'" class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted text-xs uppercase text-muted-foreground">
                            <tr><th class="px-3 py-2 text-left">Month</th><th class="px-2 py-2 text-right">Paid days</th><th class="px-2 py-2 text-right">Gross</th><th class="px-2 py-2 text-right">Deductions</th><th class="px-2 py-2 text-right">Net pay</th><th></th></tr>
                        </thead>
                        <tbody>
                            <tr v-if="!payslips?.length"><td colspan="6" class="px-3 py-6 text-center text-muted-foreground">No payslips yet.</td></tr>
                            <tr v-for="(p, i) in payslips" :key="p.uuid" :class="['border-t', i === 0 ? 'bg-primary/5 font-semibold' : '']">
                                <td class="px-3 py-1.5">{{ monthName(p.period) }} <span v-if="i === 0" class="ml-1 rounded bg-primary px-1 text-[10px] uppercase text-primary-foreground">latest</span></td>
                                <td class="px-2 py-1.5 text-right">{{ num(p.paid_days) }}</td>
                                <td class="px-2 py-1.5 text-right tabular-nums">{{ money(p.gross) }}</td>
                                <td class="px-2 py-1.5 text-right tabular-nums">{{ money(p.total_deductions) }}</td>
                                <td class="px-2 py-1.5 text-right tabular-nums">₹ {{ money(p.net_pay) }}</td>
                                <td class="px-2 py-1.5 text-right"><a :href="route('hr.payslips.pdf', p.uuid)" target="_blank" class="inline-flex items-center gap-1 text-primary hover:underline"><Download class="size-4" />PDF</a></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- expenses -->
                <template v-if="tab === 'expenses'">
                    <div class="flex flex-wrap items-center gap-2">
                        <input v-model="q" type="search" placeholder="Search my claims" class="h-9 w-56 rounded-md border px-2 text-sm" />
                        <select v-model="status" class="h-9 rounded-md border px-2 text-sm">
                            <option value="">All</option>
                            <option value="submitted">Waiting</option>
                            <option value="approved">Approved</option>
                            <option value="paid">Paid</option>
                            <option value="rejected">Rejected</option>
                        </select>
                        <Button class="ml-auto" @click="expenseOpen = true"><Plus /> New claim</Button>
                    </div>
                    <div class="overflow-x-auto rounded-xl border">
                        <table class="w-full text-sm">
                            <thead class="bg-muted text-left text-xs uppercase text-muted-foreground">
                                <tr><th class="px-3 py-2">Claim</th><th class="px-2 py-2">Category</th><th class="px-2 py-2">Description</th><th class="px-2 py-2 text-right">Amount</th><th class="px-2 py-2">Status</th><th></th></tr>
                            </thead>
                            <tbody>
                                <tr v-if="!claims?.length"><td colspan="6" class="px-3 py-6 text-center text-muted-foreground">No claims.</td></tr>
                                <tr v-for="c in claims" :key="c.uuid" class="border-t align-top">
                                    <td class="px-3 py-1.5 whitespace-nowrap"><span class="font-mono text-xs">{{ c.number }}</span><br />{{ date(c.expense_date) }}</td>
                                    <td class="px-2 py-1.5">{{ c.category }}</td>
                                    <td class="max-w-sm px-2 py-1.5">
                                        {{ c.description }}
                                        <div class="flex flex-wrap gap-2">
                                            <a v-for="f in c.files" :key="f.uuid" :href="route('hr.files.show', f.uuid)" target="_blank" class="inline-flex items-center gap-0.5 text-xs text-primary hover:underline"><Paperclip class="size-3" />{{ f.name }}</a>
                                        </div>
                                    </td>
                                    <td class="px-2 py-1.5 text-right whitespace-nowrap">₹ {{ money(c.amount) }}<span v-if="c.approved_amount !== null && Number(c.approved_amount) !== Number(c.amount)" class="block text-xs text-green-700">approved {{ money(c.approved_amount) }}</span></td>
                                    <td class="px-2 py-1.5">
                                        <span :class="['rounded px-1.5 text-xs', statusClass[c.status]]">{{ c.status === 'submitted' ? 'waiting' : c.status }}</span>
                                        <span v-if="c.status === 'approved' && c.pay_via === 'payroll'" class="block text-xs text-muted-foreground">with salary {{ monthName(c.payroll_month) }}</span>
                                        <span v-if="c.decision_note" class="block text-xs text-muted-foreground">{{ c.decision_note }}</span>
                                    </td>
                                    <td class="px-2 py-1.5"><Button v-if="c.status === 'submitted'" size="sm" variant="ghost" @click="cancelClaim(c)">Cancel</Button></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>

                <!-- policies -->
                <div v-if="tab === 'policies'" class="grid gap-3 lg:grid-cols-2">
                    <div v-for="p in policies" :key="p.uuid" class="rounded-xl border p-4">
                        <div class="text-xs uppercase text-muted-foreground">{{ p.scope === 'company' ? 'Company policy' : p.scope }}{{ p.effective_from ? ` · from ${date(p.effective_from)}` : '' }}</div>
                        <h3 class="font-semibold">{{ p.title }}</h3>
                        <p v-if="p.body" class="mt-1 line-clamp-3 whitespace-pre-wrap text-sm text-muted-foreground">{{ p.body }}</p>
                        <div class="mt-2 flex flex-wrap items-center gap-3 text-sm">
                            <button v-if="p.body" type="button" class="text-primary hover:underline" @click="reading = p">Read</button>
                            <a v-if="p.file" :href="route('hr.files.show', p.file)" target="_blank" class="inline-flex items-center gap-1 text-primary hover:underline"><FileText class="size-4" />{{ p.file_name }}</a>
                            <span v-if="p.requires_ack && p.acknowledged" class="inline-flex items-center gap-1 text-green-700"><Check class="size-4" /> confirmed</span>
                            <Button v-else-if="p.requires_ack" size="sm" @click="ack(p)">I have read it</Button>
                        </div>
                    </div>
                    <p v-if="!policies?.length" class="rounded-xl border p-6 text-center text-muted-foreground lg:col-span-2">No policies published yet.</p>
                </div>

                <!-- team -->
                <template v-if="tab === 'team'">
                    <div class="overflow-x-auto rounded-xl border">
                        <div class="border-b bg-muted px-3 py-2 text-sm font-semibold">Leave of my team</div>
                        <table class="w-full text-sm">
                            <tbody>
                                <tr v-if="!teamLeave?.length"><td class="px-3 py-4 text-center text-muted-foreground">Nothing waiting.</td></tr>
                                <tr v-for="r in teamLeave" :key="r.uuid" :class="['border-t', r.status === 'pending' ? 'bg-amber-50/60 dark:bg-amber-950/20' : '']">
                                    <td class="px-3 py-1.5"><b>{{ r.name }}</b> <span class="text-xs text-muted-foreground">{{ r.code }}</span></td>
                                    <td class="px-2 py-1.5"><span class="rounded px-1 text-xs text-white" :style="{ background: r.color }">{{ r.type_code }}</span></td>
                                    <td class="px-2 py-1.5 whitespace-nowrap">{{ date(r.date_from) }}{{ r.date_to !== r.date_from ? ` – ${date(r.date_to)}` : '' }} · {{ num(r.days) }} d</td>
                                    <td class="px-2 py-1.5">{{ r.reason }} <a v-if="r.file" :href="route('hr.files.show', r.file)" target="_blank" class="text-primary"><Paperclip class="inline size-3" /></a></td>
                                    <td class="px-2 py-1.5 whitespace-nowrap text-right">
                                        <template v-if="r.status === 'pending'">
                                            <Button size="sm" class="bg-green-600 hover:bg-green-700" @click="decideLeave(r, true)"><Check /> Approve</Button>
                                            <Button size="sm" variant="ghost" class="text-red-600" @click="decideLeave(r, false)"><X /></Button>
                                        </template>
                                        <span v-else :class="['rounded px-1.5 text-xs', statusClass[r.status]]">{{ r.status }}</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div v-if="teamClaims?.length" class="overflow-x-auto rounded-xl border">
                        <div class="border-b bg-muted px-3 py-2 text-sm font-semibold">Expense claims to approve</div>
                        <table class="w-full text-sm">
                            <tbody>
                                <tr v-for="c in teamClaims" :key="c.uuid" class="border-t">
                                    <td class="px-3 py-1.5"><b>{{ c.name }}</b> <span class="font-mono text-xs text-muted-foreground">{{ c.number }}</span></td>
                                    <td class="px-2 py-1.5">{{ date(c.expense_date) }} · {{ c.category }}</td>
                                    <td class="px-2 py-1.5">
                                        {{ c.description }}
                                        <a v-for="f in c.files" :key="f.uuid" :href="route('hr.files.show', f.uuid)" target="_blank" class="ml-1 text-primary"><Paperclip class="inline size-3" /></a>
                                    </td>
                                    <td class="px-2 py-1.5 text-right whitespace-nowrap">₹ {{ money(c.amount) }}</td>
                                    <td class="px-2 py-1.5 whitespace-nowrap text-right">
                                        <Button size="sm" class="bg-green-600 hover:bg-green-700" @click="approveClaim(c)"><Check /> Approve</Button>
                                        <Button size="sm" variant="ghost" class="text-red-600" @click="rejectClaim(c)"><X /></Button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="rounded-xl border">
                        <div class="border-b bg-muted px-3 py-2 text-sm font-semibold">My team today</div>
                        <div v-for="m in teamToday" :key="m.code" class="flex items-center gap-3 border-t px-3 py-1.5 text-sm">
                            <span class="flex-1">{{ m.name }} <span class="text-xs text-muted-foreground">{{ m.code }}</span></span>
                            <span :class="['rounded px-1.5 text-xs font-semibold', dayClass(m.code_day, 0)]">{{ m.code_day === '-' ? 'not in yet' : m.status }}</span>
                            <span class="w-24 text-right text-xs text-muted-foreground">{{ m.in ? `${m.in}–${m.out ?? '…'}` : '' }}</span>
                        </div>
                    </div>
                </template>
            </template>
        </div>

        <Dialog :open="profileOpen" @update:open="(v: boolean) => (profileOpen = v)">
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>My details</DialogTitle>
                    <DialogDescription>Other details (bank, PAN, address proof …) are changed by HR.</DialogDescription>
                </DialogHeader>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="text-sm">Mobile<input v-model="profile.phone" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <label class="text-sm">Other phone<input v-model="profile.alt_phone" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <label class="text-sm sm:col-span-2">Personal e-mail<input v-model="profile.personal_email" type="email" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <label class="text-sm sm:col-span-2">Current address<textarea v-model="profile.address_current" rows="2" class="mt-1 w-full rounded border p-2" /></label>
                    <label class="text-sm">Emergency contact<input v-model="profile.emergency_name" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <label class="text-sm">Relation<input v-model="profile.emergency_relation" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <label class="text-sm">Emergency phone<input v-model="profile.emergency_phone" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <InputError class="sm:col-span-2" :message="Object.values(profile.errors)[0]" />
                </div>
                <DialogFooter><Button :disabled="profile.processing" @click="saveProfile">Save</Button></DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog :open="expenseOpen" @update:open="(v: boolean) => (expenseOpen = v)">
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>New expense claim</DialogTitle>
                    <DialogDescription>Money you spent for the company. Attach the bill / receipt.</DialogDescription>
                </DialogHeader>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="text-sm sm:col-span-2"
                        >Category
                        <select v-model="expense.category_id" class="mt-1 h-9 w-full rounded border px-2">
                            <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
                        </select>
                        <span v-if="expenseCat" class="text-xs text-muted-foreground">
                            {{ expenseCat.description }}{{ expenseCat.max_per_claim ? ` · max ₹ ${money(expenseCat.max_per_claim)} per claim` : '' }}{{ expenseCat.monthly_limit ? ` · ₹ ${money(expenseCat.monthly_limit)} per month` : '' }}
                        </span>
                    </label>
                    <label class="text-sm">Date<input v-model="expense.expense_date" type="date" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <label class="text-sm">Amount ₹<input v-model.number="expense.amount" type="number" step="0.01" min="0" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <label class="text-sm sm:col-span-2">What for<textarea v-model="expense.description" rows="2" class="mt-1 w-full rounded border p-2" /></label>
                    <label class="text-sm sm:col-span-2"
                        >Bill / receipt (photo or PDF){{ expenseCat?.requires_receipt ? ' *' : '' }}
                        <input type="file" multiple accept="image/*,.pdf" class="mt-1 block text-sm" @change="expense.files = Array.from(($event.target as HTMLInputElement).files ?? [])" />
                    </label>
                    <InputError class="sm:col-span-2" :message="Object.values(expense.errors)[0]" />
                </div>
                <DialogFooter><Button :disabled="expense.processing || !expense.category_id || !expense.amount" @click="sendExpense">Send</Button></DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog :open="!!reading" @update:open="(v: boolean) => !v && (reading = null)">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader><DialogTitle>{{ reading?.title }}</DialogTitle></DialogHeader>
                <div class="whitespace-pre-wrap text-sm">{{ reading?.body }}</div>
                <DialogFooter v-if="reading?.requires_ack && !reading?.acknowledged"><Button @click="ack(reading!)">I have read and understood it</Button></DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog :open="!!approvingClaim" @update:open="(v: boolean) => !v && (approvingClaim = null)">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Approve {{ approvingClaim?.number }}</DialogTitle>
                    <DialogDescription>{{ approvingClaim?.name }} · ₹ {{ money(approvingClaim?.amount) }}</DialogDescription>
                </DialogHeader>
                <label class="text-sm">Approved amount ₹<input v-model.number="claimForm.approved_amount" type="number" step="0.01" class="mt-1 h-9 w-full rounded border px-2" /></label>
                <label class="text-sm">Paid with the salary of<input v-model="claimForm.payroll_month" type="month" class="mt-1 h-9 w-full rounded border px-2" /></label>
                <InputError :message="Object.values(claimForm.errors)[0]" />
                <DialogFooter><Button :disabled="claimForm.processing" @click="saveClaim">Approve</Button></DialogFooter>
            </DialogContent>
        </Dialog>
        <Dialog :open="pairOpen" @update:open="(v: boolean) => (pairOpen = v)">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Connect your phone</DialogTitle>
                    <DialogDescription>Scan the code with the phone camera (or in the app: “Scan QR”). The code works once, for {{ pairing?.minutes ?? 10 }} minutes.</DialogDescription>
                </DialogHeader>
                <p v-if="pairError" class="text-sm text-destructive">{{ pairError }}</p>
                <div v-else-if="!pairing" class="py-6 text-center text-sm text-muted-foreground">Preparing…</div>
                <div v-else class="space-y-3 text-center">
                    <svg :viewBox="`-4 -4 ${pairing.qr.length + 8} ${pairing.qr.length + 8}`" class="mx-auto size-60 rounded bg-white" shape-rendering="crispEdges">
                        <rect x="-4" y="-4" :width="pairing.qr.length + 8" :height="pairing.qr.length + 8" fill="#fff" />
                        <path :d="pairPath" fill="#000" />
                    </svg>
                    <div class="text-sm">or type the code in the app: <b class="font-mono text-lg tracking-widest">{{ pairing.code }}</b></div>
                    <ol class="list-decimal space-y-1 pl-5 text-left text-xs text-muted-foreground">
                        <li>Open the code (or <span class="font-mono">{{ pairing.app }}</span>) in Chrome on the phone.</li>
                        <li>Chrome menu ⋮ → <b>Install app</b> / <b>Add to Home screen</b> (iPhone: Share → Add to Home Screen).</li>
                        <li>The app stays connected. You can disconnect the phone here at any time.</li>
                    </ol>
                </div>
                <DialogFooter>
                    <Button variant="ghost" @click="pairOpen = false">Close</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
