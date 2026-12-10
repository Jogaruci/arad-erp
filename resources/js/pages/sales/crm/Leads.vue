<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import CloseLeadDialog from '@/components/sales/crm/CloseLeadDialog.vue';
import LeadFields from '@/components/sales/crm/LeadFields.vue';
import TimerBadge from '@/components/sales/crm/TimerBadge.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { getJson } from '@/lib/api';
import { inputDate, money, PRIORITY_CLASS, stageColor, STATUS_CLASS, type LeadItem, type Option, type Stage, type Timer } from '@/lib/crm';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { AlarmClock, AlertTriangle, Columns3, FileUp, Inbox, List, Mail, MailWarning, Plus, Search, Settings, TrendingUp, UserCheck, Users } from 'lucide-vue-next';
import { computed, reactive, ref, watch } from 'vue';

interface Row {
    uuid: string;
    number: string;
    title: string;
    status: string;
    stage_id: number;
    stage: string;
    stage_color: string;
    priority: string;
    company: string | null;
    contact_name: string | null;
    email: string | null;
    phone: string | null;
    city: string | null;
    owner_id: number | null;
    owner: string | null;
    account_owner_id: number | null; // salesperson who handles the customer
    account_owner: string | null;
    source: string | null;
    campaign: string | null;
    estimated_value: string | null;
    currency_code: string;
    probability: number | null;
    next_action_type: string | null;
    next_action_note: string | null;
    next_action_local: string | null;
    timer: Timer;
    version: number;
    mail_new: number;
}

const props = defineProps<{
    filters: { q: string; status: string; owner: string; stage: number | null; source: number | null; timer: string; view: 'list' | 'board' };
    rows: Row[];
    counts: { overdue: number; today: number; unassigned: number; pending: number; unmatched: number };
    mailMode: 'off' | 'shared' | 'personal';
    stages: Stage[];
    sources: Option[];
    lostReasons: Option[];
    users: Option[];
    customers: { id: number; name: string; city: string | null }[];
    currencies: string[];
    nextTypes: Record<string, string>;
    priorities: Record<string, string>;
    statuses: Record<string, string>;
    isManager: boolean;
    approvalRequired: boolean;
    timezone: string;
    me: number;
}>();

const { can } = usePermissions();
const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: 'CRM', href: '/sales/crm' },
];

// --- filters ---
const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('sales.crm.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
function quick(kind: 'overdue' | 'today' | 'unassigned' | 'pending' | 'mine') {
    Object.assign(filters, { q: '', stage: null, source: null, timer: '', owner: '', status: 'active' });
    if (kind === 'overdue' || kind === 'today') filters.timer = kind;
    if (kind === 'unassigned') {
        filters.owner = 'none';
        filters.status = 'open';
    }
    if (kind === 'pending') filters.status = 'pending';
    if (kind === 'mine') filters.owner = 'me';
}

// --- new lead ---
const creating = ref(false);
const blank = () => ({
    title: '',
    customer_id: null as number | null,
    company_name: '',
    contact_name: '',
    contact_role: '',
    email: '',
    phone: '',
    whatsapp: '',
    website: '',
    industry: '',
    country: 'IN',
    state: '',
    city: '',
    address: '',
    postal_code: '',
    description: '',
    estimated_value: '',
    currency_code: 'INR',
    probability: '',
    expected_close: '',
    priority: 'warm',
    source_id: null as number | null,
    campaign: '',
    owner_id: (props.isManager ? null : props.me) as number | null,
    stage_id: props.stages.find((s) => s.kind === 'open')?.id ?? null,
    items: [] as LeadItem[],
    next_action_type: 'call',
    next_action_at: inputDate(4, props.timezone),
    next_action_note: '',
    first_response_done: false,
});
const form = useForm(blank());
function openNew() {
    form.defaults(blank());
    form.reset();
    form.clearErrors();
    dups.value = [];
    creating.value = true;
}
function submitNew() {
    form.post(route('sales.crm.store'), { onSuccess: () => (creating.value = false) });
}
const dups = ref<{ uuid: string; number: string; title: string; owner: string | null; why: string }[]>([]);
let dupTimer: ReturnType<typeof setTimeout> | undefined;
watch(
    () => [form.email, form.phone, form.company_name],
    () => {
        clearTimeout(dupTimer);
        dupTimer = setTimeout(async () => {
            dups.value = (await getJson<{ rows: typeof dups.value }>(route('sales.crm.duplicates'), { email: form.email, phone: form.phone, company: form.company_name })).rows;
        }, 500);
    },
);

// --- list: bulk assign (sales manager) ---
const selected = ref<string[]>([]);
const assignTo = ref<string>('');
function assignSelected() {
    router.post(
        route('sales.crm.assign-many'),
        { uuids: selected.value, owner_id: assignTo.value === '' ? null : Number(assignTo.value) },
        { preserveScroll: true, onSuccess: () => (selected.value = []) },
    );
}
const allSelected = computed({
    get: () => props.rows.length > 0 && selected.value.length === props.rows.length,
    set: (v: boolean) => (selected.value = v ? props.rows.map((r) => r.uuid) : []),
});

// --- board ---
const boardStages = computed(() => props.stages);
const byStage = computed(() => {
    const m: Record<number, Row[]> = {};
    for (const s of props.stages) m[s.id] = [];
    for (const r of props.rows) (m[r.stage_id] ??= []).push(r);
    return m;
});
const stageTotal = (id: number) => (byStage.value[id] ?? []).reduce((sum, r) => sum + (r.estimated_value ? Number(r.estimated_value) : 0), 0);
const dragging = ref<Row | null>(null);
const over = ref<number | null>(null);
const closing = ref<{ mode: 'won' | 'lost'; lead: Row } | null>(null);
function drop(stage: Stage) {
    const r = dragging.value;
    over.value = null;
    dragging.value = null;
    if (!r || r.stage_id === stage.id) return;
    if (!['open', 'pending'].includes(r.status)) return;
    if (stage.kind === 'won' || stage.kind === 'lost') {
        closing.value = { mode: stage.kind, lead: r };
        return;
    }
    router.post(route('sales.crm.stage', r.uuid), { stage_id: stage.id, version: r.version }, { preserveScroll: true, preserveState: true });
}
const setView = (v: 'list' | 'board') => (filters.view = v);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="CRM – Leads" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>

            <!-- quick filters -->
            <div class="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    :class="['inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-sm', filters.timer === 'overdue' ? 'border-red-600 bg-red-600 text-white' : 'hover:bg-muted']"
                    @click="quick('overdue')"
                >
                    <AlarmClock class="size-4" /> Overdue <b>{{ counts.overdue }}</b>
                </button>
                <button
                    type="button"
                    :class="['inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-sm', filters.timer === 'today' ? 'border-amber-500 bg-amber-400 text-amber-950' : 'hover:bg-muted']"
                    @click="quick('today')"
                >
                    <AlarmClock class="size-4" /> Due today <b>{{ counts.today }}</b>
                </button>
                <button
                    type="button"
                    :class="['inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-sm', filters.owner === 'me' && !filters.timer ? 'border-primary bg-primary text-primary-foreground' : 'hover:bg-muted']"
                    @click="quick('mine')"
                >
                    <UserCheck class="size-4" /> My leads
                </button>
                <template v-if="isManager">
                    <button
                        type="button"
                        :class="['inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-sm', filters.owner === 'none' ? 'border-primary bg-primary text-primary-foreground' : 'hover:bg-muted']"
                        @click="quick('unassigned')"
                    >
                        <Inbox class="size-4" /> Unassigned <b>{{ counts.unassigned }}</b>
                    </button>
                    <button
                        type="button"
                        :class="['inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-sm', filters.status === 'pending' ? 'border-violet-600 bg-violet-600 text-white' : 'hover:bg-muted']"
                        @click="quick('pending')"
                    >
                        <AlertTriangle class="size-4" /> Waiting for approval <b>{{ counts.pending }}</b>
                    </button>
                </template>
                <Link
                    v-if="mailMode !== 'off' && counts.unmatched"
                    :href="route('sales.crm.inbox')"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-blue-300 px-3 py-1.5 text-sm text-blue-800 hover:bg-blue-50 dark:text-blue-200 dark:hover:bg-blue-950"
                >
                    <MailWarning class="size-4" /> Unmatched e-mails <b>{{ counts.unmatched }}</b>
                </Link>
                <div class="ml-auto flex flex-wrap items-center justify-end gap-2">
                    <Link v-if="mailMode !== 'off'" :href="route('sales.crm.mailbox')" class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline">
                        <Mail class="size-4" /> My e-mail
                    </Link>
                    <Link v-if="can('sales.settings.manage')" :href="route('sales.settings.index')" class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline">
                        <Settings class="size-4" /> Settings
                    </Link>
                    <Link :href="route('sales.crm.reports')" class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline"><TrendingUp class="size-4" /> Reports</Link>
                    <Link :href="route('sales.crm.import')" class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline"><FileUp class="size-4" /> Import</Link>
                    <Button @click="openNew"><Plus /> New lead</Button>
                </div>
            </div>

            <!-- filters -->
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input v-model="filters.q" type="search" placeholder="Search number, title, company, contact, e-mail, phone, city…" class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm" />
                </div>
                <select v-model="filters.status" :class="toolbarSelectClass">
                    <option value="active">Open + waiting</option>
                    <option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
                    <option value="all">All</option>
                </select>
                <select v-model="filters.owner" :class="toolbarSelectClass">
                    <option value="">All owners</option>
                    <option value="me">Mine</option>
                    <template v-if="isManager">
                        <option value="none">Unassigned</option>
                        <option v-for="u in users" :key="u.id" :value="String(u.id)">{{ u.name }}</option>
                    </template>
                </select>
                <select v-model="filters.stage" :class="toolbarSelectClass">
                    <option :value="null">All stages</option>
                    <option v-for="s in stages" :key="s.id" :value="s.id">{{ s.name }}</option>
                </select>
                <select v-model="filters.source" :class="toolbarSelectClass">
                    <option :value="null">All sources</option>
                    <option v-for="s in sources" :key="s.id" :value="s.id">{{ s.name }}</option>
                </select>
                <div class="flex rounded-md border bg-background p-0.5">
                    <button type="button" :class="['flex items-center gap-1 rounded px-2 py-1 text-sm', filters.view === 'list' ? 'bg-primary text-primary-foreground' : '']" @click="setView('list')">
                        <List class="size-4" /> List
                    </button>
                    <button type="button" :class="['flex items-center gap-1 rounded px-2 py-1 text-sm', filters.view === 'board' ? 'bg-primary text-primary-foreground' : '']" @click="setView('board')">
                        <Columns3 class="size-4" /> Board
                    </button>
                </div>
            </div>

            <!-- bulk assign -->
            <div v-if="isManager && selected.length" class="flex flex-wrap items-center gap-2 rounded-lg border border-primary/40 bg-primary/5 px-3 py-2 text-sm">
                <Users class="size-4" /> {{ selected.length }} selected – assign to
                <select v-model="assignTo" :class="toolbarSelectClass">
                    <option value="">— Unassigned —</option>
                    <option v-for="u in users" :key="u.id" :value="String(u.id)">{{ u.name }}</option>
                </select>
                <Button size="sm" @click="assignSelected">Assign</Button>
                <button type="button" class="text-muted-foreground hover:underline" @click="selected = []">clear</button>
            </div>

            <!-- list -->
            <div v-if="filters.view === 'list'" class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th v-if="isManager" class="w-8 px-3 py-2"><input v-model="allSelected" type="checkbox" class="size-4" /></th>
                            <th class="px-3 py-2">Lead</th>
                            <th class="px-3 py-2">Stage</th>
                            <th class="px-3 py-2">Timer / next step</th>
                            <th class="px-3 py-2">Owner</th>
                            <th class="px-3 py-2 text-right">Value</th>
                            <th class="px-3 py-2">Source</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!rows.length">
                            <td colspan="7" class="px-3 py-6 text-center text-muted-foreground">No leads.</td>
                        </tr>
                        <tr
                            v-for="r in rows"
                            :key="r.uuid"
                            :class="['cursor-pointer border-b hover:bg-muted/40', ['won', 'lost', 'rejected'].includes(r.status) ? 'text-muted-foreground' : '']"
                            @click="router.visit(route('sales.crm.show', r.uuid))"
                        >
                            <td v-if="isManager" class="px-3 py-1.5" @click.stop><input v-model="selected" type="checkbox" :value="r.uuid" class="size-4" /></td>
                            <td class="px-3 py-1.5">
                                <div class="flex flex-wrap items-center gap-1.5 font-medium">
                                    {{ r.title }}
                                    <span v-if="r.mail_new" class="inline-flex items-center gap-0.5 rounded bg-blue-600 px-1.5 text-[11px] font-medium text-white" title="New e-mail from the customer">
                                        <Mail class="size-3" /> {{ r.mail_new }}
                                    </span>
                                    <span :class="['rounded px-1.5 text-[11px] font-medium', PRIORITY_CLASS[r.priority]]">{{ priorities[r.priority] }}</span>
                                    <span v-if="r.status !== 'open'" :class="['rounded px-1.5 text-[11px] font-medium', STATUS_CLASS[r.status]]">{{ statuses[r.status] }}</span>
                                </div>
                                <div class="text-xs text-muted-foreground">
                                    <span class="font-mono">{{ r.number }}</span> · {{ r.company || r.contact_name || r.email }}<span v-if="r.city"> · {{ r.city }}</span>
                                </div>
                            </td>
                            <td class="px-3 py-1.5">
                                <span :class="['inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium', stageColor(r.stage_color).chip]">
                                    <span :class="['size-2 rounded-full', stageColor(r.stage_color).dot]"></span>{{ r.stage }}
                                </span>
                            </td>
                            <td class="px-3 py-1.5">
                                <TimerBadge :timer="r.timer" />
                                <div v-if="r.next_action_type" class="max-w-64 truncate text-xs text-muted-foreground">
                                    {{ nextTypes[r.next_action_type] }} {{ r.next_action_local }}<span v-if="r.next_action_note"> – {{ r.next_action_note }}</span>
                                </div>
                            </td>
                            <td class="px-3 py-1.5">
                                <span v-if="r.owner">{{ r.owner }}</span><span v-else class="rounded bg-amber-100 px-1.5 text-xs text-amber-900">Unassigned</span>
                                <div
                                    v-if="r.account_owner && r.account_owner_id !== r.owner_id"
                                    class="text-[11px] text-sky-700 dark:text-sky-300"
                                    title="The salesperson who handles this customer"
                                >
                                    customer: {{ r.account_owner }}
                                </div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right tabular-nums">{{ money(r.estimated_value, r.currency_code) }}</td>
                            <td class="px-3 py-1.5 text-xs">{{ r.source }}<div v-if="r.campaign" class="text-muted-foreground">{{ r.campaign }}</div></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- board (drag a card to another stage) -->
            <div v-else class="flex gap-3 overflow-x-auto pb-2">
                <div
                    v-for="s in boardStages"
                    :key="s.id"
                    :class="[
                        'flex w-72 shrink-0 flex-col rounded-xl border border-t-4 bg-muted/40',
                        stageColor(s.color).head,
                        over === s.id ? 'ring-2 ring-primary' : '',
                        s.kind !== 'open' ? 'w-56 opacity-90' : '',
                    ]"
                    @dragover.prevent="over = s.id"
                    @dragleave="over = over === s.id ? null : over"
                    @drop.prevent="drop(s)"
                >
                    <div class="flex items-baseline justify-between px-3 py-2">
                        <span class="text-sm font-semibold">{{ s.name }} <span class="font-normal text-muted-foreground">{{ (byStage[s.id] ?? []).length }}</span></span>
                        <span class="text-xs tabular-nums text-muted-foreground">{{ stageTotal(s.id) ? money(stageTotal(s.id), '') : '' }}</span>
                    </div>
                    <div class="flex min-h-24 flex-1 flex-col gap-2 px-2 pb-2">
                        <p v-if="s.kind !== 'open' && !(byStage[s.id] ?? []).length" class="rounded-lg border border-dashed px-2 py-6 text-center text-xs text-muted-foreground">
                            Drop here to close as {{ s.kind }}
                        </p>
                        <div
                            v-for="r in byStage[s.id] ?? []"
                            :key="r.uuid"
                            draggable="true"
                            class="cursor-grab rounded-lg border bg-background p-2 text-sm shadow-sm hover:border-primary/50 active:cursor-grabbing"
                            @dragstart="dragging = r"
                            @dragend="dragging = null"
                            @click="router.visit(route('sales.crm.show', r.uuid))"
                        >
                            <div class="flex items-start justify-between gap-1">
                                <span class="font-medium leading-tight">
                                    <Mail v-if="r.mail_new" class="mr-0.5 inline size-3.5 text-blue-600" />{{ r.title }}
                                </span>
                                <span :class="['shrink-0 rounded px-1 text-[10px] font-medium', PRIORITY_CLASS[r.priority]]">{{ priorities[r.priority] }}</span>
                            </div>
                            <div class="truncate text-xs text-muted-foreground">{{ r.company || r.contact_name || r.email }}</div>
                            <div class="mt-1 flex flex-wrap items-center gap-1">
                                <TimerBadge :timer="r.timer" />
                                <span v-if="r.status === 'pending'" :class="['rounded px-1 text-[10px]', STATUS_CLASS.pending]">waiting</span>
                            </div>
                            <div class="mt-1 flex items-center justify-between text-xs text-muted-foreground">
                                <span>{{ r.owner ?? 'Unassigned' }}</span>
                                <span class="tabular-nums">{{ money(r.estimated_value, r.currency_code) }}</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- new lead -->
        <Dialog :open="creating" @update:open="(v: boolean) => (creating = v)">
            <DialogContent class="max-h-[92vh] overflow-y-auto sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>New lead</DialogTitle>
                    <DialogDescription>
                        An enquiry of a customer.
                        <template v-if="!isManager && approvalRequired"> The sales manager approves it – you can work on it in the meantime.</template>
                    </DialogDescription>
                </DialogHeader>
                <form class="space-y-3" @submit.prevent="submitNew">
                    <div v-if="dups.length" class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                        <div class="flex items-center gap-1 font-medium"><AlertTriangle class="size-4" /> This may be a lead that exists already:</div>
                        <div v-for="d in dups" :key="d.uuid">
                            <a :href="route('sales.crm.show', d.uuid)" target="_blank" class="underline">{{ d.number }}</a> {{ d.title }} – {{ d.owner ?? 'unassigned' }} ({{ d.why }})
                        </div>
                    </div>
                    <LeadFields
                        :form="form"
                        :sources="sources"
                        :users="users"
                        :customers="customers"
                        :currencies="currencies"
                        :priorities="priorities"
                        :next-types="nextTypes"
                        :stages="stages"
                        :is-manager="isManager"
                        :is-new="true"
                        :show-next="true"
                        :timezone="timezone"
                    />
                    <label class="flex items-center gap-2 text-sm">
                        <input v-model="form.first_response_done" type="checkbox" class="size-4" /> I have already answered the customer (no first-response timer)
                    </label>
                    <div class="flex justify-end gap-2">
                        <Button type="button" variant="outline" @click="creating = false">Cancel</Button>
                        <Button type="submit" :disabled="form.processing"><Plus /> Add lead</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>

        <CloseLeadDialog :mode="closing?.mode ?? null" :lead="closing?.lead ?? null" :lost-reasons="lostReasons" @close="closing = null" />
    </AppLayout>
</template>
