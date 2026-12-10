<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { fieldClass, selectClass, toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import CloseLeadDialog from '@/components/sales/crm/CloseLeadDialog.vue';
import DocumentPicker from '@/components/sales/crm/DocumentPicker.vue';
import LeadFields from '@/components/sales/crm/LeadFields.vue';
import MailComposer from '@/components/sales/crm/MailComposer.vue';
import TimerBadge from '@/components/sales/crm/TimerBadge.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { fileSize, inputDate, money, PRIORITY_CLASS, stageColor, STATUS_CLASS, type LeadItem, type Option, type Stage, type Timer } from '@/lib/crm';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowDownLeft,
    ArrowLeft,
    ArrowUpRight,
    Building2,
    CalendarClock,
    Check,
    ChevronDown,
    ChevronUp,
    ClipboardList,
    Eye,
    FileText,
    Files,
    Link2,
    Mail,
    MessageCircle,
    MonitorPlay,
    NotebookPen,
    Paperclip,
    Pencil,
    Phone,
    Reply,
    Send,
    Plus,
    RotateCcw,
    Settings2,
    ThumbsDown,
    Trash2,
    Trophy,
    Upload,
    UserCheck,
    Users,
    X,
} from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface Lead {
    uuid: string;
    number: string;
    title: string;
    status: string;
    stage_id: number;
    stage: string;
    stage_color: string;
    priority: string;
    customer_id: number | null;
    customer: string | null;
    company: string | null;
    company_name: string | null;
    contact_name: string | null;
    contact_role: string | null;
    email: string | null;
    phone: string | null;
    whatsapp: string | null;
    website: string | null;
    industry: string | null;
    country: string | null;
    state: string | null;
    city: string | null;
    address: string | null;
    postal_code: string | null;
    description: string | null;
    estimated_value: string | null;
    currency_code: string;
    probability: number | null;
    expected_close: string | null;
    source_id: number | null;
    source: string | null;
    campaign: string | null;
    owner_id: number | null;
    owner: string | null;
    next_action_type: string | null;
    next_action_note: string | null;
    next_action_local: string | null;
    next_action_input: string | null;
    first_response_at: string | null;
    timer: Timer;
    customer_po: string | null;
    lost_reason: string | null;
    lost_note: string | null;
    rejected_note: string | null;
    closed_local: string | null;
    created_local: string;
    created_by: number | null;
    created_by_name: string | null;
    approved_by_name: string | null;
    version: number;
}
interface Activity {
    uuid: string;
    kind: string;
    direction: 'in' | 'out' | null;
    subject: string | null;
    body: string | null;
    meta: Record<string, string> & { attachments?: string[] };
    when: string;
    user: string | null;
    files: { uuid: string; name: string; size: number; mime: string }[];
    can_delete: boolean;
}

const props = defineProps<{
    lead: Lead;
    items: { description: string | null; quantity: string; item_uuid: string | null; code: string | null; name: string | null; part_number: string | null }[];
    watchers: number[];
    activities: Activity[];
    shares: { url: string; expired: boolean; expires_local: string; created_local: string; user: string | null; hits: number; last_hit_local: string | null; documents: string[] }[];
    mail: { mode: 'off' | 'shared' | 'personal'; ready: boolean; from: string | null };
    quotes: { uuid: string; kind: string; label: string; status: string; quote_date: string; total: string; currency_code: string }[];
    orders: { uuid: string; number: string; status: string; quantity: string; unit_price: string | null; currency_code: string; customer_ref: string | null; name: string; part_number: string | null }[];
    duplicates: { uuid: string; number: string; title: string; owner: string | null; why: string }[];
    customers: { id: number; name: string; city: string | null }[];
    can: { edit: boolean; manage: boolean; customer: boolean; order: boolean };
    // customer of the lead (linked) or an existing customer that matches it, and its salesperson
    account: { linked: boolean; id: number; name: string; owner_id: number | null; owner: string | null; why: string | null } | null;
    stages: Stage[];
    sources: Option[];
    lostReasons: Option[];
    users: Option[];
    currencies: string[];
    nextTypes: Record<string, string>;
    priorities: Record<string, string>;
    statuses: Record<string, string>;
    isManager: boolean;
    timezone: string;
    me: number;
}>();

const breadcrumbs = computed(() => [
    { title: 'Sales', href: '/sales' },
    { title: 'CRM', href: '/sales/crm' },
    { title: props.lead.number, href: `/sales/crm/${props.lead.uuid}` },
]);
const isOpen = computed(() => ['open', 'pending'].includes(props.lead.status));
const openStages = computed(() => props.stages.filter((s) => s.kind === 'open'));
const stageIndex = computed(() => openStages.value.findIndex((s) => s.id === props.lead.stage_id));

// --- stage, close, reopen ---
function moveTo(s: Stage) {
    if (!props.can.edit || !isOpen.value || s.id === props.lead.stage_id) return;
    router.post(route('sales.crm.stage', props.lead.uuid), { stage_id: s.id, version: props.lead.version }, { preserveScroll: true });
}
const closing = ref<'won' | 'lost' | null>(null);
const reopening = ref(false);
const reopenForm = useForm({ next_action_type: 'call', next_action_at: '', next_action_note: '' });
function openReopen() {
    reopenForm.next_action_at = inputDate(24, props.timezone);
    reopening.value = true;
}
function submitReopen() {
    reopenForm.post(route('sales.crm.reopen', props.lead.uuid), { preserveScroll: true, onSuccess: () => (reopening.value = false) });
}

// --- next step (timer) ---
const nextForm = useForm({
    next_action_type: props.lead.next_action_type ?? 'call',
    next_action_at: props.lead.next_action_input ?? '',
    next_action_note: props.lead.next_action_note ?? '',
});
watch(
    () => props.lead.version,
    () => {
        nextForm.defaults({
            next_action_type: props.lead.next_action_type ?? 'call',
            next_action_at: props.lead.next_action_input ?? '',
            next_action_note: props.lead.next_action_note ?? '',
        });
        nextForm.reset();
    },
);
function saveNext() {
    nextForm.post(route('sales.crm.next', props.lead.uuid), { preserveScroll: true });
}
function quickNext(hours: number) {
    nextForm.next_action_at = inputDate(hours, props.timezone);
}

// --- sales manager ---
const accountOwner = computed(() => props.account?.owner_id ?? null);
const approveOwner = ref<number | null>(props.lead.owner_id ?? accountOwner.value ?? props.lead.created_by);
function approve() {
    router.post(route('sales.crm.approve', props.lead.uuid), { owner_id: approveOwner.value }, { preserveScroll: true });
}
const rejecting = ref(false);
const rejectForm = useForm({ note: '' });
function submitReject() {
    rejectForm.post(route('sales.crm.reject', props.lead.uuid), { preserveScroll: true, onSuccess: () => (rejecting.value = false) });
}
function assign(e: Event) {
    const sel = e.target as HTMLSelectElement;
    const v = sel.value;
    const to = v === '' ? null : Number(v);
    if (accountOwner.value && to !== null && to !== accountOwner.value) {
        const other = props.users.find((u) => u.id === to)?.name ?? '';
        if (!confirm(`${props.account?.name} is handled by ${props.account?.owner}. Assign this lead to ${other} anyway?`)) {
            sel.value = props.lead.owner_id === null ? '' : String(props.lead.owner_id);
            return;
        }
    }
    router.post(route('sales.crm.assign', props.lead.uuid), { owner_id: v === '' ? null : Number(v) }, { preserveScroll: true });
}

// --- details ---
const editing = ref(false);
const detailsData = () => ({
    version: props.lead.version,
    title: props.lead.title,
    customer_id: props.lead.customer_id,
    company_name: props.lead.company_name ?? '',
    contact_name: props.lead.contact_name ?? '',
    contact_role: props.lead.contact_role ?? '',
    email: props.lead.email ?? '',
    phone: props.lead.phone ?? '',
    whatsapp: props.lead.whatsapp ?? '',
    website: props.lead.website ?? '',
    industry: props.lead.industry ?? '',
    country: props.lead.country ?? '',
    state: props.lead.state ?? '',
    city: props.lead.city ?? '',
    address: props.lead.address ?? '',
    postal_code: props.lead.postal_code ?? '',
    description: props.lead.description ?? '',
    estimated_value: props.lead.estimated_value ?? '',
    currency_code: props.lead.currency_code,
    probability: props.lead.probability ?? '',
    expected_close: props.lead.expected_close ?? '',
    priority: props.lead.priority,
    source_id: props.lead.source_id,
    campaign: props.lead.campaign ?? '',
    owner_id: props.lead.owner_id,
    items: props.items.map((i) => ({ item_uuid: i.item_uuid, code: i.code, name: i.name, part_number: i.part_number, description: i.description ?? '', quantity: i.quantity })) as LeadItem[],
    watchers: [...props.watchers],
    next_action_type: props.lead.next_action_type ?? 'call',
    next_action_at: props.lead.next_action_input ?? '',
    next_action_note: props.lead.next_action_note ?? '',
});
const details = useForm(detailsData());
function startEdit() {
    details.defaults(detailsData());
    details.reset();
    details.clearErrors();
    editing.value = true;
}
function saveDetails() {
    details.put(route('sales.crm.update', props.lead.uuid), { preserveScroll: true, onSuccess: () => (editing.value = false) });
}
const colleagues = computed(() => props.users.filter((u) => u.id !== props.lead.owner_id));

// --- customer and sales orders ---
function createCustomer() {
    if (confirm(`Create the customer "${props.lead.company_name || props.lead.contact_name}" from this lead?`)) {
        router.post(route('sales.crm.customer', props.lead.uuid), {}, { preserveScroll: true });
    }
}
const linkNumber = ref('');
function linkOrder() {
    router.post(route('sales.crm.orders.link', props.lead.uuid), { number: linkNumber.value }, { preserveScroll: true, onSuccess: () => (linkNumber.value = '') });
}
function unlinkOrder(uuid: string, number: string) {
    if (confirm(`Unlink ${number} from this lead?`)) router.delete(route('sales.crm.orders.unlink', [props.lead.uuid, uuid]), { preserveScroll: true });
}
function createOrder() {
    router.post(route('sales.crm.order', props.lead.uuid));
}

// --- timeline: new entry ---
const KINDS = [
    { key: 'note', label: 'Note', icon: NotebookPen },
    { key: 'call', label: 'Call', icon: Phone },
    { key: 'email', label: 'E-mail', icon: Mail },
    { key: 'whatsapp', label: 'WhatsApp', icon: MessageCircle },
    { key: 'meeting', label: 'Meeting', icon: Users },
    { key: 'demo', label: 'Demo', icon: MonitorPlay },
] as const;
const ICON: Record<string, unknown> = {
    note: NotebookPen,
    call: Phone,
    email: Mail,
    whatsapp: MessageCircle,
    meeting: Users,
    demo: MonitorPlay,
    documents: Files,
    stage: ClipboardList,
    assign: UserCheck,
    system: Settings2,
};
const KIND_LABEL: Record<string, string> = {
    note: 'Note',
    call: 'Call',
    email: 'E-mail',
    whatsapp: 'WhatsApp',
    meeting: 'Meeting',
    demo: 'Demo',
    documents: 'Documents',
    stage: 'Stage',
    assign: 'Owner',
    system: '',
};
const entry = useForm({
    kind: 'note' as string,
    direction: 'out' as 'in' | 'out',
    subject: '',
    body: '',
    occurred_at: '',
    email_from: '',
    email_to: '',
    files: [] as File[],
    set_next: false,
    next_action_type: 'follow_up',
    next_action_at: '',
    next_action_note: '',
});
function setKind(k: string) {
    entry.kind = k;
    entry.direction = k === 'email' || k === 'whatsapp' ? 'in' : 'out';
}
function pickFiles(e: Event) {
    entry.files = [...entry.files, ...Array.from((e.target as HTMLInputElement).files ?? [])].slice(0, 10);
    (e.target as HTMLInputElement).value = '';
}
function importChat(e: Event) {
    const f = (e.target as HTMLInputElement).files?.[0];
    if (!f) return;
    const reader = new FileReader();
    reader.onload = () => {
        entry.body = String(reader.result ?? '');
        entry.subject = entry.subject || `WhatsApp chat (${f.name})`;
    };
    reader.readAsText(f);
    (e.target as HTMLInputElement).value = '';
}
watch(
    () => entry.set_next,
    (v) => {
        if (v && !entry.next_action_at) entry.next_action_at = inputDate(48, props.timezone);
    },
);
function saveEntry() {
    entry
        .transform((d) => {
            const out: Record<string, unknown> = { ...d };
            if (!d.set_next) {
                delete out.next_action_type;
                delete out.next_action_at;
                delete out.next_action_note;
            }
            delete out.set_next;
            return out;
        })
        .post(route('sales.crm.activities.store', props.lead.uuid), {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                entry.reset();
                entry.kind = 'note';
            },
        });
}
function deleteEntry(a: Activity) {
    if (confirm('Delete this entry?')) router.delete(route('sales.crm.activities.destroy', [props.lead.uuid, a.uuid]), { preserveScroll: true });
}

// long texts (e-mails, chats) are folded
const unfolded = ref<Record<string, boolean>>({});
const isLong = (a: Activity) => (a.body ?? '').length > 700 || (a.body ?? '').split('\n').length > 14;

/** WhatsApp export lines: "12/10/2026, 14:32 - Name: text" or "[12/10/26, 2:32:10 PM] Name: text" */
const CHAT_LINE = /^\[?(\d{1,2}[/.-]\d{1,2}[/.-]\d{2,4},?\s+\d{1,2}:\d{2}(?::\d{2})?\s*(?:[AaPp]\.?[Mm]\.?)?)\]?\s*(?:-\s*)?([^:]{1,60}):\s?(.*)$/;
function chat(body: string | null) {
    const out: { when: string; who: string; text: string }[] = [];
    for (const line of (body ?? '').split(/\r?\n/)) {
        const m = line.replace(/^‎/, '').match(CHAT_LINE);
        if (m) out.push({ when: m[1], who: m[2].trim(), text: m[3] });
        else if (out.length) out[out.length - 1].text += '\n' + line;
    }
    return out.length >= 2 ? out : null;
}

const docsOpen = ref(false);
const composing = ref(false);
const replyTo = ref<string | null>(null);
function writeMail(reply: string | null = null) {
    replyTo.value = reply;
    composing.value = true;
}
const original = ref<string | null>(null);
const timelineFilter = ref('');
const shownActivities = computed(() =>
    timelineFilter.value === '' ? props.activities : props.activities.filter((a) => (timelineFilter.value === 'contact' ? !['stage', 'assign', 'system'].includes(a.kind) : a.kind === timelineFilter.value)),
);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="`${lead.number} – ${lead.title}`" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>

            <!-- header -->
            <div
                :class="[
                    'space-y-3 rounded-xl border p-4',
                    lead.status === 'won' ? 'border-green-600 bg-green-50 dark:bg-green-950/20' : '',
                    lead.status === 'lost' || lead.status === 'rejected' ? 'bg-muted/40' : '',
                ]"
            >
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <Link :href="route('sales.crm.index')" class="inline-flex items-center gap-1 text-xs text-muted-foreground hover:underline"><ArrowLeft class="size-3" /> Leads</Link>
                        <h2 class="flex flex-wrap items-center gap-2 text-xl font-semibold">
                            {{ lead.title }}
                            <span :class="['rounded-full px-2 py-0.5 text-xs font-medium', PRIORITY_CLASS[lead.priority]]">{{ priorities[lead.priority] }}</span>
                            <span v-if="lead.status !== 'open'" :class="['rounded-full px-2 py-0.5 text-xs font-medium', STATUS_CLASS[lead.status]]">{{ statuses[lead.status] }}</span>
                        </h2>
                        <div class="text-sm text-muted-foreground">
                            <span class="font-mono">{{ lead.number }}</span>
                            <span v-if="lead.company"> · <Building2 class="inline size-3.5" /> {{ lead.company }}</span>
                            <span v-if="lead.contact_name"> · {{ lead.contact_name }}<span v-if="lead.contact_role"> ({{ lead.contact_role }})</span></span>
                            · owner <b class="text-foreground">{{ lead.owner ?? 'nobody (unassigned)' }}</b>
                            <span v-if="lead.estimated_value"> · {{ money(lead.estimated_value, lead.currency_code) }}<span v-if="lead.probability !== null"> ({{ lead.probability }} %)</span></span>
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <Button
                            v-if="can.manage && lead.status !== 'pending' && accountOwner && lead.owner_id !== accountOwner"
                            size="sm"
                            variant="outline"
                            :title="`${account?.name} is handled by ${account?.owner}`"
                            @click="router.post(route('sales.crm.assign', lead.uuid), { owner_id: accountOwner }, { preserveScroll: true })"
                        >
                            <UserCheck /> Assign to {{ account?.owner }}
                        </Button>
                        <select v-if="can.manage && lead.status !== 'pending'" :value="lead.owner_id ?? ''" :class="toolbarSelectClass" title="Owner" @change="assign">
                            <option value="">— Unassigned —</option>
                            <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}{{ u.id === accountOwner ? ' (handles this customer)' : '' }}</option>
                        </select>
                        <template v-if="can.edit && isOpen">
                            <Button class="bg-green-600 text-white hover:bg-green-700" @click="closing = 'won'"><Trophy /> Won</Button>
                            <Button variant="outline" @click="closing = 'lost'"><ThumbsDown /> Lost</Button>
                        </template>
                        <Button v-if="can.edit && !isOpen" variant="outline" @click="openReopen"><RotateCcw /> Reopen</Button>
                        <Button v-if="can.edit && can.order && lead.customer_id && lead.status !== 'lost' && lead.status !== 'rejected'" variant="secondary" @click="createOrder">
                            <ClipboardList /> Create SO
                        </Button>
                    </div>
                </div>

                <!-- waiting for approval -->
                <div v-if="lead.status === 'pending'" class="flex flex-wrap items-center gap-2 rounded-lg border border-violet-300 bg-violet-50 px-3 py-2 text-sm text-violet-900 dark:border-violet-800 dark:bg-violet-950 dark:text-violet-200">
                    <AlertTriangle class="size-4" />
                    Added by {{ lead.created_by_name }} – waits for the approval of the sales manager.
                    <template v-if="can.manage">
                        <span class="ml-auto">Owner</span>
                        <select v-model="approveOwner" :class="toolbarSelectClass">
                            <option :value="null">— Unassigned —</option>
                            <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}{{ u.id === accountOwner ? ' (handles this customer)' : '' }}</option>
                        </select>
                        <Button size="sm" @click="approve"><Check /> Approve</Button>
                        <Button size="sm" variant="outline" @click="rejecting = true"><X /> Do not accept</Button>
                    </template>
                </div>
                <div v-if="lead.status === 'rejected'" class="text-sm">Not accepted by {{ lead.approved_by_name }}: {{ lead.rejected_note }}</div>
                <div v-if="lead.status === 'lost'" class="text-sm">Lost {{ lead.closed_local }} – <b>{{ lead.lost_reason }}</b><span v-if="lead.lost_note">: {{ lead.lost_note }}</span></div>
                <div v-if="lead.status === 'won'" class="text-sm text-green-800 dark:text-green-300">
                    <Trophy class="inline size-4" /> Won {{ lead.closed_local }}<span v-if="lead.customer_po"> – customer PO <b>{{ lead.customer_po }}</b></span>
                    <span v-if="!orders.length"> · make the sales order with "Create SO"<span v-if="!lead.customer_id"> (link the customer first)</span>.</span>
                </div>

                <!-- stages -->
                <div class="flex flex-wrap gap-1">
                    <button
                        v-for="(s, i) in openStages"
                        :key="s.id"
                        type="button"
                        :disabled="!can.edit || !isOpen"
                        :class="[
                            'flex items-center gap-1.5 rounded-md border px-3 py-1 text-xs font-medium transition-colors',
                            s.id === lead.stage_id ? stageColor(s.color).chip + ' border-transparent ring-2 ring-primary/40' : i < stageIndex ? 'bg-muted' : 'bg-background',
                            can.edit && isOpen ? 'hover:border-primary' : 'cursor-default',
                        ]"
                        @click="moveTo(s)"
                    >
                        <span :class="['size-2 rounded-full', stageColor(s.color).dot]"></span>{{ s.name }}
                    </button>
                </div>

                <!-- the customer and who handles it -->
                <div
                    v-if="account"
                    :class="[
                        'flex flex-wrap items-center gap-2 rounded-md border px-3 py-2 text-sm',
                        account.owner_id && lead.owner_id && lead.owner_id !== account.owner_id
                            ? 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200'
                            : 'border-sky-300 bg-sky-50 text-sky-900 dark:border-sky-800 dark:bg-sky-950 dark:text-sky-200',
                    ]"
                >
                    <Building2 class="size-4" />
                    <span v-if="account.linked">
                        Customer <Link :href="route('sales.customers.show', account.id)" class="font-semibold underline">{{ account.name }}</Link>
                    </span>
                    <span v-else>
                        Existing customer: <Link :href="route('sales.customers.show', account.id)" class="font-semibold underline">{{ account.name }}</Link> ({{ account.why }})
                    </span>
                    <span v-if="account.owner">– handled by <b>{{ account.owner }}</b>.</span>
                    <span v-else>– no salesperson assigned to this customer yet.</span>
                    <span v-if="account.owner_id && lead.owner_id && lead.owner_id !== account.owner_id">This lead belongs to {{ lead.owner }}.</span>
                    <Button
                        v-if="!account.linked && can.edit"
                        size="sm"
                        variant="outline"
                        class="ml-auto h-7"
                        @click="router.post(route('sales.crm.customer.link', lead.uuid), { customer_id: account.id }, { preserveScroll: true })"
                    >
                        Link the lead to this customer
                    </Button>
                </div>

                <!-- duplicates -->
                <div v-if="duplicates.length" class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                    <AlertTriangle class="inline size-4" /> Possibly the same customer:
                    <template v-for="(d, i) in duplicates" :key="d.uuid">
                        <span v-if="i">, </span><Link :href="route('sales.crm.show', d.uuid)" class="underline">{{ d.number }}</Link> {{ d.title }} ({{ d.owner ?? 'unassigned' }}, {{ d.why }})
                    </template>
                </div>
            </div>

            <!-- timer -->
            <div v-if="isOpen" :class="['flex flex-wrap items-end gap-2 rounded-xl border p-3', lead.timer.state === 'overdue' ? 'border-red-400 bg-red-50 dark:bg-red-950/30' : '']">
                <div class="mr-2 min-w-48">
                    <div class="flex items-center gap-2 text-sm font-semibold"><CalendarClock class="size-4" /> Next step</div>
                    <TimerBadge :timer="lead.timer" long />
                    <div v-if="!lead.first_response_at" class="text-xs text-muted-foreground">First response not logged yet (log a call, e-mail sent, meeting…).</div>
                </div>
                <template v-if="can.edit">
                    <select v-model="nextForm.next_action_type" :class="selectClass" class="!w-40">
                        <option v-for="(label, key) in nextTypes" :key="key" :value="key">{{ label }}</option>
                    </select>
                    <div class="grid gap-1">
                        <input v-model="nextForm.next_action_at" type="datetime-local" :class="fieldClass" class="!w-52" />
                        <div class="flex gap-1 text-xs">
                            <button type="button" class="rounded border px-1.5 hover:bg-muted" @click="quickNext(2)">+2 h</button>
                            <button type="button" class="rounded border px-1.5 hover:bg-muted" @click="quickNext(24)">tomorrow</button>
                            <button type="button" class="rounded border px-1.5 hover:bg-muted" @click="quickNext(72)">+3 d</button>
                            <button type="button" class="rounded border px-1.5 hover:bg-muted" @click="quickNext(168)">+1 week</button>
                        </div>
                    </div>
                    <input v-model="nextForm.next_action_note" :class="fieldClass" class="min-w-48 flex-1" placeholder="What exactly?" maxlength="500" />
                    <Button :disabled="nextForm.processing || !nextForm.isDirty" @click="saveNext">Set</Button>
                    <InputError class="w-full" :message="nextForm.errors.next_action_at" />
                </template>
                <div v-else class="text-sm">{{ lead.next_action_type ? nextTypes[lead.next_action_type] : '' }} {{ lead.next_action_local }} {{ lead.next_action_note }}</div>
                <span class="ml-auto self-start text-xs text-muted-foreground">times in {{ timezone }}</span>
            </div>

            <div class="grid gap-4 xl:grid-cols-[minmax(0,420px)_1fr]">
                <!-- left: details -->
                <div class="space-y-4">
                    <section class="space-y-2 rounded-xl border p-4">
                        <div class="flex items-center justify-between">
                            <h3 class="font-semibold">Details</h3>
                            <Button v-if="can.edit && !editing" size="sm" variant="ghost" @click="startEdit"><Pencil /> Edit</Button>
                        </div>
                        <form v-if="editing" class="space-y-3" @submit.prevent="saveDetails">
                            <LeadFields
                                :form="details"
                                :sources="sources"
                                :users="users"
                                :customers="customers"
                                :currencies="currencies"
                                :priorities="priorities"
                                :next-types="nextTypes"
                                :is-manager="isManager"
                                :show-next="false"
                                :timezone="timezone"
                            />
                            <div v-if="colleagues.length" class="space-y-1">
                                <div class="text-sm font-medium">Colleagues who follow this lead (they can see it)</div>
                                <div class="flex flex-wrap gap-x-4 gap-y-1">
                                    <label v-for="u in colleagues" :key="u.id" class="flex items-center gap-1.5 text-sm">
                                        <input v-model="details.watchers" type="checkbox" :value="u.id" class="size-4" /> {{ u.name }}
                                    </label>
                                </div>
                            </div>
                            <InputError :message="(details.errors as Record<string, string>).general" />
                            <div class="flex justify-end gap-2">
                                <Button type="button" variant="outline" @click="editing = false">Cancel</Button>
                                <Button type="submit" :disabled="details.processing">Save</Button>
                            </div>
                        </form>
                        <dl v-else class="grid grid-cols-[120px_1fr] gap-x-3 gap-y-1 text-sm">
                            <dt class="text-muted-foreground">Company</dt>
                            <dd>
                                {{ lead.company ?? '—' }}
                                <span v-if="lead.customer_id" class="ml-1 rounded bg-green-100 px-1.5 text-xs text-green-800 dark:bg-green-950 dark:text-green-200">customer</span>
                            </dd>
                            <dt class="text-muted-foreground">Contact</dt>
                            <dd>{{ lead.contact_name ?? '—' }}<span v-if="lead.contact_role" class="text-muted-foreground"> · {{ lead.contact_role }}</span></dd>
                            <template v-if="lead.email">
                                <dt class="text-muted-foreground">E-mail</dt>
                                <dd><a :href="`mailto:${lead.email}`" class="text-primary hover:underline">{{ lead.email }}</a></dd>
                            </template>
                            <template v-if="lead.phone">
                                <dt class="text-muted-foreground">Phone</dt>
                                <dd><a :href="`tel:${lead.phone}`" class="text-primary hover:underline">{{ lead.phone }}</a></dd>
                            </template>
                            <template v-if="lead.whatsapp || lead.phone">
                                <dt class="text-muted-foreground">WhatsApp</dt>
                                <dd>
                                    <a :href="`https://wa.me/${(lead.whatsapp || lead.phone || '').replace(/\D/g, '')}`" target="_blank" class="text-primary hover:underline">{{ lead.whatsapp || lead.phone }}</a>
                                </dd>
                            </template>
                            <template v-if="lead.website">
                                <dt class="text-muted-foreground">Website</dt>
                                <dd class="truncate">{{ lead.website }}</dd>
                            </template>
                            <dt class="text-muted-foreground">Place</dt>
                            <dd>{{ [lead.address, lead.city, lead.state, lead.postal_code, lead.country].filter(Boolean).join(', ') || '—' }}</dd>
                            <template v-if="lead.industry">
                                <dt class="text-muted-foreground">Industry</dt>
                                <dd>{{ lead.industry }}</dd>
                            </template>
                            <dt class="text-muted-foreground">Source</dt>
                            <dd>{{ lead.source ?? '—' }}<span v-if="lead.campaign" class="text-muted-foreground"> · {{ lead.campaign }}</span></dd>
                            <dt class="text-muted-foreground">Value</dt>
                            <dd>{{ money(lead.estimated_value, lead.currency_code) || '—' }}<span v-if="lead.expected_close" class="text-muted-foreground"> · close {{ lead.expected_close }}</span></dd>
                            <dt class="text-muted-foreground">Added</dt>
                            <dd>{{ lead.created_local }}<span v-if="lead.created_by_name"> by {{ lead.created_by_name }}</span></dd>
                        </dl>
                        <div v-if="!editing && lead.description" class="whitespace-pre-wrap rounded-md bg-muted/50 p-2 text-sm">{{ lead.description }}</div>
                        <div v-if="!editing && items.length" class="space-y-1">
                            <div class="text-sm font-medium">Products</div>
                            <div v-for="(it, i) in items" :key="i" class="flex justify-between gap-2 rounded border px-2 py-1 text-sm">
                                <span v-if="it.item_uuid"><span class="font-mono text-xs">{{ it.code }}</span> {{ it.name }} <span class="text-xs text-muted-foreground">{{ it.part_number }}</span></span>
                                <span v-else>{{ it.description }}</span>
                                <span v-if="it.quantity" class="whitespace-nowrap tabular-nums">{{ it.quantity }} pcs</span>
                            </div>
                        </div>
                    </section>

                    <!-- quotations and PI -->
                    <section class="space-y-2 rounded-xl border p-4">
                        <div class="flex items-center justify-between gap-2">
                            <h3 class="font-semibold">Quotations and PI</h3>
                            <Button v-if="can.edit && lead.status !== 'rejected'" size="sm" variant="outline" as-child>
                                <Link :href="route('sales.quotes.create', { lead: lead.uuid })"><Plus /> New quotation</Link>
                            </Button>
                        </div>
                        <p v-if="!quotes.length" class="text-sm text-muted-foreground">The quotation is filled in from the lead: customer, contact, products with prices from the price list.</p>
                        <Link
                            v-for="qt in quotes"
                            :key="qt.uuid"
                            :href="route('sales.quotes.show', qt.uuid)"
                            :class="['flex items-center justify-between gap-2 rounded border px-2 py-1 text-sm hover:bg-muted/50', ['superseded', 'cancelled'].includes(qt.status) ? 'text-muted-foreground' : '']"
                        >
                            <span><b>{{ qt.label }}</b> <span v-if="qt.kind === 'pi'" class="rounded bg-violet-100 px-1 text-[11px] text-violet-800">PI</span> · {{ qt.quote_date.slice(0, 10).split('-').reverse().join('/') }}</span>
                            <span class="flex items-center gap-2">
                                <span class="tabular-nums">{{ qt.total }} {{ qt.currency_code }}</span>
                                <span class="rounded bg-muted px-1.5 text-xs">{{ qt.status }}</span>
                            </span>
                        </Link>
                    </section>

                    <!-- customer + sales orders -->
                    <section class="space-y-2 rounded-xl border p-4">
                        <h3 class="font-semibold">Customer and sales orders</h3>
                        <div v-if="lead.customer_id" class="text-sm">
                            Customer: <Link :href="route('sales.customers.show', lead.customer_id)" class="font-semibold text-primary hover:underline">{{ lead.customer }}</Link>
                            <span class="text-xs text-muted-foreground"> – all leads, quotations, orders and deliveries</span>
                        </div>
                        <div v-else class="space-y-2 text-sm">
                            <p class="text-muted-foreground">Not a customer yet. Choose an existing customer in Details, or create one from this lead (needed for a sales order).</p>
                            <Button v-if="can.edit && can.customer" size="sm" variant="outline" @click="createCustomer"><Plus /> Create customer from the lead</Button>
                        </div>
                        <div v-for="o in orders" :key="o.uuid" class="flex items-center justify-between gap-2 rounded border px-2 py-1 text-sm">
                            <Link :href="route('sales.orders.show', o.uuid)" class="hover:underline">
                                <b>{{ o.number }}</b> · {{ o.name }} · {{ Number(o.quantity) }} pcs<span v-if="o.customer_ref" class="text-muted-foreground"> · PO {{ o.customer_ref }}</span>
                            </Link>
                            <span class="flex items-center gap-1">
                                <span class="rounded bg-muted px-1.5 text-xs">{{ o.status }}</span>
                                <button v-if="can.edit" type="button" class="text-muted-foreground hover:text-destructive" title="Unlink" @click="unlinkOrder(o.uuid, o.number)">
                                    <X class="size-4" />
                                </button>
                            </span>
                        </div>
                        <form v-if="can.edit" class="flex gap-2" @submit.prevent="linkOrder">
                            <input v-model="linkNumber" :class="fieldClass" placeholder="Link an existing SO (number)" class="flex-1" />
                            <Button type="submit" size="sm" variant="outline" :disabled="!linkNumber.trim()"><Link2 /> Link</Button>
                        </form>
                    </section>

                    <!-- documents sent -->
                    <section class="space-y-2 rounded-xl border p-4">
                        <div class="flex items-center justify-between">
                            <h3 class="font-semibold">Documents sent</h3>
                            <Button v-if="can.edit" size="sm" variant="outline" @click="docsOpen = true"><FileText /> Choose documents</Button>
                        </div>
                        <p v-if="!shares.length" class="text-sm text-muted-foreground">Datasheets, brochures… from the catalogue: the customer gets a link with them.</p>
                        <div v-for="(s, i) in shares" :key="i" class="space-y-0.5 rounded border px-2 py-1.5 text-sm">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-xs text-muted-foreground">{{ s.created_local }} · {{ s.user }}</span>
                                <span
                                    :class="['inline-flex items-center gap-1 rounded px-1.5 text-xs', s.hits ? 'bg-green-100 text-green-800 dark:bg-green-950 dark:text-green-200' : 'bg-muted text-muted-foreground']"
                                    :title="s.last_hit_local ? `last ${s.last_hit_local}` : ''"
                                >
                                    <Eye class="size-3" /> {{ s.hits ? `opened ${s.hits}×` : 'not opened yet' }}
                                </span>
                            </div>
                            <div>{{ s.documents.join(', ') }}</div>
                            <div class="flex items-center gap-2 text-xs">
                                <a :href="s.url" target="_blank" class="truncate text-primary hover:underline">{{ s.url }}</a>
                                <span :class="s.expired ? 'text-destructive' : 'text-muted-foreground'">{{ s.expired ? 'expired' : 'until' }} {{ s.expires_local }}</span>
                            </div>
                        </div>
                    </section>
                </div>

                <!-- right: timeline -->
                <div class="space-y-3">
                    <section v-if="can.edit" class="space-y-3 rounded-xl border p-4">
                        <div class="flex flex-wrap gap-1">
                            <button
                                v-for="k in KINDS"
                                :key="k.key"
                                type="button"
                                :class="['flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm', entry.kind === k.key ? 'bg-primary text-primary-foreground' : 'hover:bg-muted']"
                                @click="setKind(k.key)"
                            >
                                <component :is="k.icon" class="size-4" /> {{ k.label }}
                            </button>
                            <button
                                v-if="mail.mode !== 'off'"
                                type="button"
                                class="ml-auto flex items-center gap-1.5 rounded-md bg-primary/10 px-3 py-1.5 text-sm font-medium text-primary hover:bg-primary/20"
                                @click="writeMail()"
                            >
                                <Send class="size-4" /> Write e-mail
                            </button>
                            <button
                                type="button"
                                :class="['flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm hover:bg-muted', mail.mode === 'off' ? 'ml-auto' : '']"
                                @click="docsOpen = true"
                            >
                                <FileText class="size-4" /> Send documents
                            </button>
                        </div>
                        <form class="space-y-2" @submit.prevent="saveEntry">
                            <p v-if="entry.kind === 'email' && mail.mode !== 'off'" class="text-xs text-muted-foreground">
                                Here you paste an e-mail written elsewhere. To send one from the ERP use <b>Write e-mail</b>.
                            </p>
                            <div v-if="['call', 'email', 'whatsapp'].includes(entry.kind)" class="flex gap-4 text-sm">
                                <label class="flex items-center gap-1.5"><input v-model="entry.direction" type="radio" value="in" /> From the customer</label>
                                <label class="flex items-center gap-1.5"><input v-model="entry.direction" type="radio" value="out" /> To the customer</label>
                            </div>
                            <div v-if="entry.kind === 'email'" class="grid gap-2 sm:grid-cols-2">
                                <input v-model="entry.email_from" :class="fieldClass" placeholder="From" maxlength="300" />
                                <input v-model="entry.email_to" :class="fieldClass" placeholder="To / Cc" maxlength="1000" />
                            </div>
                            <input
                                v-if="['email', 'meeting', 'demo', 'whatsapp'].includes(entry.kind)"
                                v-model="entry.subject"
                                :class="fieldClass"
                                :placeholder="entry.kind === 'email' ? 'Subject' : 'Topic'"
                                maxlength="500"
                            />
                            <textarea
                                v-model="entry.body"
                                :rows="entry.kind === 'email' || entry.kind === 'whatsapp' ? 8 : 3"
                                :class="fieldClass"
                                :placeholder="
                                    {
                                        note: 'Note…',
                                        call: 'What was said? Result of the call…',
                                        email: 'Paste the e-mail text here (from Zoho or another mailbox)…',
                                        whatsapp: 'Paste messages here, or import an exported chat (.txt) below…',
                                        meeting: 'Who was there, what was agreed…',
                                        demo: 'What was shown, feedback…',
                                    }[entry.kind]
                                "
                            ></textarea>
                            <InputError :message="entry.errors.body" />
                            <div class="flex flex-wrap items-center gap-3 text-sm">
                                <label class="inline-flex cursor-pointer items-center gap-1 text-primary hover:underline">
                                    <Paperclip class="size-4" /> Attach files
                                    <input type="file" multiple class="hidden" @change="pickFiles" />
                                </label>
                                <label v-if="entry.kind === 'whatsapp'" class="inline-flex cursor-pointer items-center gap-1 text-primary hover:underline" title="WhatsApp: chat → ⋮ → More → Export chat → Without media">
                                    <Upload class="size-4" /> Import chat (.txt)
                                    <input type="file" accept=".txt,text/plain" class="hidden" @change="importChat" />
                                </label>
                                <label class="flex items-center gap-1.5">
                                    When
                                    <input v-model="entry.occurred_at" type="datetime-local" :class="fieldClass" class="!h-8 !w-48 !py-1" />
                                </label>
                                <span v-if="!entry.occurred_at" class="text-xs text-muted-foreground">(empty = now)</span>
                            </div>
                            <div v-if="entry.files.length" class="flex flex-wrap gap-1">
                                <span v-for="(f, i) in entry.files" :key="i" class="inline-flex items-center gap-1 rounded bg-muted px-2 py-0.5 text-xs">
                                    {{ f.name }} <button type="button" @click="entry.files.splice(i, 1)"><X class="size-3" /></button>
                                </span>
                            </div>
                            <label v-if="isOpen" class="flex items-center gap-2 text-sm"><input v-model="entry.set_next" type="checkbox" class="size-4" /> Set the next step too</label>
                            <div v-if="entry.set_next" class="grid gap-2 sm:grid-cols-[150px_200px_1fr]">
                                <select v-model="entry.next_action_type" :class="selectClass">
                                    <option v-for="(label, key) in nextTypes" :key="key" :value="key">{{ label }}</option>
                                </select>
                                <input v-model="entry.next_action_at" type="datetime-local" :class="fieldClass" />
                                <input v-model="entry.next_action_note" :class="fieldClass" placeholder="What exactly?" maxlength="500" />
                            </div>
                            <div class="flex justify-end">
                                <Button type="submit" :disabled="entry.processing">Save {{ KINDS.find((k) => k.key === entry.kind)?.label.toLowerCase() }}</Button>
                            </div>
                        </form>
                    </section>

                    <div class="flex items-center gap-2">
                        <h3 class="font-semibold">Timeline</h3>
                        <select v-model="timelineFilter" :class="toolbarSelectClass" class="ml-auto">
                            <option value="">Everything</option>
                            <option value="contact">Contacts with the customer only</option>
                            <option value="email">E-mails</option>
                            <option value="call">Calls</option>
                            <option value="whatsapp">WhatsApp</option>
                            <option value="note">Notes</option>
                            <option value="documents">Documents</option>
                        </select>
                    </div>
                    <ol class="space-y-2">
                        <li v-if="!shownActivities.length" class="text-sm text-muted-foreground">Nothing yet.</li>
                        <li
                            v-for="a in shownActivities"
                            :key="a.uuid"
                            :class="['flex gap-3 rounded-xl border p-3', ['stage', 'assign', 'system'].includes(a.kind) ? 'border-dashed bg-muted/30 py-2' : '']"
                        >
                            <component :is="ICON[a.kind]" :class="['mt-0.5 size-5 shrink-0', a.kind === 'whatsapp' ? 'text-green-600' : 'text-muted-foreground']" />
                            <div class="min-w-0 flex-1 space-y-1">
                                <div class="flex flex-wrap items-center gap-x-2 text-xs text-muted-foreground">
                                    <span v-if="KIND_LABEL[a.kind]" class="font-semibold text-foreground">{{ KIND_LABEL[a.kind] }}</span>
                                    <span v-if="a.direction === 'in'" class="inline-flex items-center text-blue-700 dark:text-blue-300"><ArrowDownLeft class="size-3" /> from the customer</span>
                                    <span v-if="a.direction === 'out'" class="inline-flex items-center text-green-700 dark:text-green-300"><ArrowUpRight class="size-3" /> to the customer</span>
                                    <span>{{ a.when }}</span>
                                    <span v-if="a.user">· {{ a.user }}</span>
                                    <button v-if="a.can_delete && can.edit" type="button" class="ml-auto hover:text-destructive" title="Delete" @click="deleteEntry(a)"><Trash2 class="size-3.5" /></button>
                                </div>
                                <div v-if="a.subject" :class="['text-sm', ['stage', 'assign', 'system'].includes(a.kind) ? '' : 'font-medium']">{{ a.subject }}</div>
                                <div v-if="a.kind === 'email' && (a.meta.from || a.meta.to)" class="text-xs text-muted-foreground">
                                    <span v-if="a.meta.from">From: {{ a.meta.from }}</span> <span v-if="a.meta.to">· To: {{ a.meta.to }}</span>
                                </div>
                                <template v-if="a.body">
                                    <div v-if="a.kind === 'whatsapp' && chat(a.body)" :class="['space-y-1', isLong(a) && !unfolded[a.uuid] ? 'max-h-64 overflow-hidden' : '']">
                                        <div v-for="(m, i) in chat(a.body)" :key="i" class="rounded-lg bg-green-50 px-2 py-1 text-sm dark:bg-green-950/30">
                                            <span class="text-xs font-semibold">{{ m.who }}</span> <span class="text-[11px] text-muted-foreground">{{ m.when }}</span>
                                            <div class="whitespace-pre-wrap">{{ m.text }}</div>
                                        </div>
                                    </div>
                                    <div v-else :class="['whitespace-pre-wrap break-words text-sm', isLong(a) && !unfolded[a.uuid] ? 'max-h-48 overflow-hidden' : '']">{{ a.body }}</div>
                                    <button v-if="isLong(a)" type="button" class="inline-flex items-center gap-1 text-xs text-primary hover:underline" @click="unfolded[a.uuid] = !unfolded[a.uuid]">
                                        <component :is="unfolded[a.uuid] ? ChevronUp : ChevronDown" class="size-3" /> {{ unfolded[a.uuid] ? 'Show less' : 'Show all' }}
                                    </button>
                                </template>
                                <div v-if="a.meta.attachments?.length" class="flex flex-wrap gap-1 text-xs text-muted-foreground">
                                    <Paperclip class="size-3" /> {{ a.meta.attachments.join(', ') }}
                                </div>
                                <div v-if="a.kind === 'email' && a.meta.email" class="flex gap-3 text-xs">
                                    <button v-if="can.edit && mail.mode !== 'off'" type="button" class="inline-flex items-center gap-1 text-primary hover:underline" @click="writeMail(a.meta.email)">
                                        <Reply class="size-3" /> Reply
                                    </button>
                                    <button v-if="a.meta.html" type="button" class="inline-flex items-center gap-1 text-primary hover:underline" @click="original = a.meta.email">
                                        <Eye class="size-3" /> Original
                                    </button>
                                </div>
                                <div v-if="a.kind === 'documents' && a.meta.url" class="text-xs">
                                    <a :href="a.meta.url" target="_blank" class="text-primary hover:underline">{{ a.meta.url }}</a>
                                </div>
                                <div v-if="a.files.length" class="flex flex-wrap gap-1">
                                    <a
                                        v-for="f in a.files"
                                        :key="f.uuid"
                                        :href="route('sales.crm.files.show', [lead.uuid, f.uuid])"
                                        target="_blank"
                                        class="inline-flex items-center gap-1 rounded border px-2 py-0.5 text-xs hover:bg-muted"
                                    >
                                        <Paperclip class="size-3" /> {{ f.name }} <span class="text-muted-foreground">{{ fileSize(f.size) }}</span>
                                    </a>
                                </div>
                            </div>
                        </li>
                    </ol>
                </div>
            </div>
        </div>

        <CloseLeadDialog :mode="closing" :lead="lead" :lost-reasons="lostReasons" @close="closing = null" />
        <DocumentPicker v-model:open="docsOpen" :share-url="route('sales.crm.share', lead.uuid)" reload-after-share />
        <MailComposer v-model:open="composing" :lead-uuid="lead.uuid" :reply="replyTo" />
        <Dialog :open="!!original" @update:open="(v: boolean) => !v && (original = null)">
            <DialogContent class="h-[85vh] grid-rows-[auto_1fr] sm:max-w-4xl">
                <DialogHeader>
                    <DialogTitle>Original e-mail</DialogTitle>
                    <DialogDescription>Pictures from the internet are not loaded.</DialogDescription>
                </DialogHeader>
                <iframe v-if="original" :src="route('sales.crm.emails.html', original)" sandbox="allow-popups allow-popups-to-escape-sandbox" class="h-full w-full rounded border bg-white"></iframe>
            </DialogContent>
        </Dialog>

        <Dialog :open="reopening" @update:open="(v: boolean) => (reopening = v)">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Reopen {{ lead.number }}</DialogTitle>
                    <DialogDescription>An open lead needs the next step.</DialogDescription>
                </DialogHeader>
                <form class="space-y-2" @submit.prevent="submitReopen">
                    <select v-model="reopenForm.next_action_type" :class="selectClass">
                        <option v-for="(label, key) in nextTypes" :key="key" :value="key">{{ label }}</option>
                    </select>
                    <input v-model="reopenForm.next_action_at" type="datetime-local" :class="fieldClass" required />
                    <input v-model="reopenForm.next_action_note" :class="fieldClass" placeholder="What exactly?" maxlength="500" />
                    <InputError :message="reopenForm.errors.next_action_at" />
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="reopening = false">Cancel</Button>
                        <Button type="submit" :disabled="reopenForm.processing"><RotateCcw /> Reopen</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog :open="rejecting" @update:open="(v: boolean) => (rejecting = v)">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Do not accept {{ lead.number }}</DialogTitle>
                    <DialogDescription>Tell {{ lead.created_by_name }} why (e.g. a duplicate, not our product).</DialogDescription>
                </DialogHeader>
                <form class="space-y-2" @submit.prevent="submitReject">
                    <textarea v-model="rejectForm.note" rows="3" :class="fieldClass" required maxlength="2000"></textarea>
                    <InputError :message="rejectForm.errors.note" />
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="rejecting = false">Cancel</Button>
                        <Button type="submit" variant="destructive" :disabled="rejectForm.processing">Do not accept</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
