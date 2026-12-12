<script setup lang="ts">
import DecimalInput from '@/components/erp/DecimalInput.vue';
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import DocPartiesFields from '@/components/purchase/DocPartiesFields.vue';
import { Button } from '@/components/ui/button';
import type { DocPartiesForm } from '@/lib/purchase';
import AppLayout from '@/layouts/AppLayout.vue';
import PurchaseTabs from '@/layouts/purchase/PurchaseTabs.vue';
import { getJson } from '@/lib/api';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import DocMails from '@/components/purchase/DocMails.vue';
import SendMailDialog from '@/components/purchase/SendMailDialog.vue';
import { ArrowLeft, Ban, Check, FileDown, PackageCheck, Plus, ReceiptText, Search, Send, Trash2, Undo2, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface Line {
    id: number | null;
    quantity: string;
    unit_price: string | null;
    received_quantity: string | null;
    note: string | null;
    item_uuid: string | null;
    code: string | null;
    name: string;
    // custom PO: a text line with its own unit
    description: string | null;
    custom_unit: string | null;
    hsn_code: string | null;
    part_number: string | null;
    unit: string;
    pack_quantity: string | null;
    manufacturer: string | null;
    shortage: string | null;
    moq: string | null;
    supplier_part_number: string | null;
    thumb: string | null;
}

const props = defineProps<{
    po: {
        uuid: string;
        number: string;
        status: string;
        version: number;
        currency_code: string;
        order_date: string;
        due_date: string | null;
        shipping_mode: string | null;
        freight_by: string | null;
        tax_note: string | null;
        payment_terms: string | null;
        notes: string | null;
        // terms and conditions; ATTN of the vendor, Ship to and its ATTN (printed)
        conditions: string | null;
        parties: DocPartiesForm;
        shipOptions: { main: string; delivery: string };
        shipping_cost: string | null;
        cancel_reason: string | null;
        sent_at: string | null;
        ordered_online: boolean;
        approved_at: string | null;
        submitted_at: string | null;
        prepared_by: string | null;
        approved_by: string | null;
        submitted_by: string | null;
        rfq: { uuid: string; number: string } | null;
        custom_kind: 'goods' | 'service' | null;
        vendor: { id: number; name: string; country: string; email: string | null; phone: string | null };
    };
    lines: Line[];
    receipts: { uuid: string; number: string; status: string; confirmed_at: string | null }[];
    returns: { uuid: string; number: string; status: string }[];
    invoices: { uuid: string; number: string; vendor_invoice_no: string; status: string }[];
    events: { event: string; note: string | null; created_at: string; user: string | null }[];
    mails: any[];
    mailState: { checked_at: string | null; error: string | null; ready: boolean };
    statuses: Record<string, string>;
    currencies: string[];
    can: {
        edit: boolean;
        approve: boolean;
        reject: boolean;
        submit: boolean;
        send: boolean;
        draft: boolean;
        cancel: boolean;
        delete: boolean;
        approver: boolean;
        resetsApproval: boolean;
        receive: boolean;
        done: boolean;
        close: boolean;
        prices: boolean;
        invoice: boolean;
    };
    termsTemplates: { name: string; text: string }[];
}>();

const page = usePage();
const breadcrumbs = [
    { title: 'Purchase', href: '/purchase' },
    { title: 'PO List', href: '/purchase/pos' },
    { title: props.po.number, href: `/purchase/pos/${props.po.uuid}` },
];

const fromProps = () => ({
    version: props.po.version,
    currency_code: props.po.currency_code,
    order_date: props.po.order_date?.slice(0, 10) ?? '',
    due_date: props.po.due_date?.slice(0, 10) ?? '',
    shipping_mode: props.po.shipping_mode ?? '',
    freight_by: props.po.freight_by ?? '',
    tax_note: props.po.tax_note ?? 'Exclusive',
    payment_terms: props.po.payment_terms ?? '',
    notes: props.po.notes ?? '',
    ...props.po.parties,
    conditions: props.po.conditions ?? '',
    shipping_cost: props.po.shipping_cost ?? '0',
    lines: props.lines.map((l) => ({ ...l, unit_price: l.unit_price ?? '', note: l.note ?? '', description: l.description ?? '', custom_unit: l.custom_unit ?? '', hsn_code: l.hsn_code ?? '' })),
});
const custom = !!props.po.custom_kind;
// a ready-made terms and conditions text: replaces an empty field, otherwise added below (asked first)
function useTemplate(i: string) {
    const t = props.termsTemplates[Number(i)];
    if (!t || i === '') return;
    const cur = form.conditions.trim();
    if (!cur) form.conditions = t.text;
    else if (confirm(`Replace the current terms and conditions with "${t.name}"?\nOK = replace, Cancel = add it below.`)) form.conditions = t.text;
    else form.conditions = `${cur}\n\n${t.text}`;
}
const form = useForm(fromProps());
watch(
    () => props.po.version,
    () => {
        form.defaults(fromProps());
        form.reset();
    },
);

const n = (v: string | number | null) => (v === null || v === '' ? 0 : Number(v));
const ext = (l: { quantity: string; unit_price: string | null }) => n(l.quantity) * n(l.unit_price);
const money = (v: number) => v.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const subtotal = computed(() => form.lines.reduce((s, l) => s + ext(l), 0));
const total = computed(() => subtotal.value + n(form.shipping_cost));
const noPrice = computed(() => form.lines.filter((l) => l.unit_price === '' || l.unit_price === null).length);

function save() {
    if (props.can.resetsApproval && !confirm('This PO is already approved. After your change it has to be approved again. Save?')) return;
    form.transform((d) => ({
        ...d,
        lines: d.lines.map((l) => ({
            id: l.id,
            quantity: l.quantity,
            unit_price: l.unit_price,
            note: l.note,
            ...(custom ? { description: l.description, unit: l.custom_unit, hsn_code: l.hsn_code } : { item_uuid: l.item_uuid }),
        })),
    })).put(route('purchase.pos.update', props.po.uuid), { preserveScroll: true });
}

// --- add an item ---
const q = ref('');
const found = ref<{ uuid: string; code: string; name: string; part_number: string | null; unit_code: string; status: string }[]>([]);
let timer: ReturnType<typeof setTimeout> | undefined;
watch(q, (v) => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        found.value = v.trim().length >= 2 ? (await getJson<{ rows: typeof found.value }>(route('purchase.pos.lookup'), { q: v })).rows : [];
    }, 250);
});
function addItem(i: (typeof found.value)[number]) {
    q.value = '';
    found.value = [];
    if (form.lines.some((l) => l.item_uuid === i.uuid)) return;
    form.lines.push({
        id: null,
        quantity: '1',
        unit_price: '',
        received_quantity: null,
        note: '',
        item_uuid: i.uuid,
        code: i.code,
        name: i.name,
        part_number: i.part_number,
        unit: i.unit_code,
        pack_quantity: null,
        manufacturer: null,
        shortage: null,
        moq: null,
        supplier_part_number: null,
        thumb: null,
    });
}
const removeLine = (i: number) => form.lines.splice(i, 1);
function addCustomLine() {
    form.lines.push({
        id: null, quantity: '1', unit_price: '', received_quantity: null, note: '', item_uuid: null, code: null, name: '', description: '', custom_unit: '', hsn_code: '',
        part_number: null, unit: '', pack_quantity: null, manufacturer: null, shortage: null, moq: null, supplier_part_number: null, thumb: null,
    });
}
function done() {
    const note = prompt('Mark the service as done? Nothing goes into stock. Note (optional):');
    if (note !== null) action('done', null, { note });
}

// --- actions ---
function action(name: string, question: string | null, extra: Record<string, unknown> = {}) {
    if (form.isDirty && !confirm('There are unsaved changes. Continue without saving them?')) return;
    if (question && !confirm(question)) return;
    router.post(route(`purchase.pos.${name}`, props.po.uuid), { version: props.po.version, ...extra }, { preserveScroll: true });
}
function cancel() {
    const reason = prompt('Why is this PO cancelled?');
    if (reason) action('cancel', null, { reason });
}
function reject() {
    const note = prompt('Why is it returned? (optional)');
    if (note !== null) action('reject', null, { note });
}
function receive() {
    if (form.isDirty && !confirm('There are unsaved changes. Continue without saving them?')) return;
    router.post(route('purchase.receipts.store'), { po_uuid: props.po.uuid });
}
function enterInvoice() {
    const no = prompt("Vendor's invoice number (as printed on the invoice):");
    if (!no) return;
    const date = prompt('Invoice date (YYYY-MM-DD):', new Date().toISOString().slice(0, 10));
    if (date) router.post(route('purchase.invoices.store'), { po_uuid: props.po.uuid, vendor_invoice_no: no, invoice_date: date });
}
function closePo() {
    const reason = prompt('Close this PO? Nothing more is expected from the vendor; the rest is no longer “on order”. Reason (optional):');
    if (reason !== null) action('close', null, { reason });
}
function destroy() {
    if (confirm(`Delete the draft ${props.po.number}?`)) router.delete(route('purchase.pos.destroy', props.po.uuid));
}

const dt = (v: string) => new Date(v).toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
const EVENTS: Record<string, string> = {
    mailed: 'E-mailed',
    created: 'Created',
    from_rfq: 'Lines from RFQ',
    edited: 'Changed',
    submitted: 'Sent for approval',
    approved: 'Approved',
    rejected: 'Returned to draft',
    approval_reset: 'Changed after approval',
    sent: 'Sent to vendor',
    draft: 'Back to draft',
    cancelled: 'Cancelled',
    received: 'Goods received',
    done: 'Service done',
    closed: 'Closed',
};
const RN_STATUS: Record<string, string> = { draft: 'draft', checking: 'waiting for check', confirmed: 'received', cancelled: 'cancelled' };
const showReceived = computed(() => ['partial', 'received', 'closed'].includes(props.po.status) || props.lines.some((l) => Number(l.received_quantity) > 0));
const statusClass: Record<string, string> = {
    draft: 'bg-muted text-foreground',
    pending_approval: 'bg-amber-100 text-amber-800',
    approved: 'bg-blue-100 text-blue-800',
    sent: 'bg-indigo-100 text-indigo-800',
    partial: 'bg-teal-100 text-teal-800',
    received: 'bg-green-100 text-green-800',
    closed: 'bg-green-50 text-green-700',
    cancelled: 'bg-muted text-muted-foreground',
};
const generalError = computed(() => (page.props.errors as Record<string, string>)?.general ?? (form.errors as Record<string, string>).general);
const lineErrors = computed(() => Object.entries(form.errors).filter(([k]) => k.startsWith('lines.')).map(([, v]) => v));
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="po.number" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><PurchaseTabs /></div>

            <div class="flex flex-wrap items-start justify-between gap-3 rounded-xl border p-4">
                <div>
                    <Link :href="route('purchase.pos.index')" class="mb-1 inline-flex items-center gap-1 text-xs text-muted-foreground hover:underline">
                        <ArrowLeft class="size-3" /> PO list
                    </Link>
                    <h2 class="flex items-center gap-2 text-xl font-semibold">
                        {{ po.number }}
                        <span :class="['rounded-full px-2 py-0.5 text-xs font-medium', statusClass[po.status]]">{{ statuses[po.status] }}</span>
                        <span v-if="po.custom_kind" class="rounded bg-violet-600 px-1.5 py-0.5 text-xs font-semibold uppercase text-white">custom · {{ po.custom_kind }}</span>
                    </h2>
                    <div class="text-lg">{{ po.vendor.name }} <span class="text-sm text-muted-foreground">{{ po.vendor.country }}</span></div>
                    <div class="text-sm text-muted-foreground">
                        {{ po.vendor.email }} {{ po.vendor.phone }}
                        <template v-if="po.rfq">
                            · from <Link :href="route('purchase.rfqs.show', po.rfq.uuid)" class="text-primary hover:underline">{{ po.rfq.number }}</Link></template
                        >
                    </div>
                    <div class="mt-1 text-xs text-muted-foreground">
                        Prepared by {{ po.prepared_by ?? '–' }}
                        <template v-if="po.status === 'pending_approval' && po.submitted_by">
                            · sent for approval by {{ po.submitted_by }} {{ po.submitted_at ? dt(po.submitted_at) : '' }}</template
                        >
                        <template v-if="po.approved_by"> · approved by {{ po.approved_by }} {{ po.approved_at ? dt(po.approved_at) : '' }}</template>
                        <template v-if="po.sent_at"> · {{ po.ordered_online ? 'ordered online' : 'sent' }} {{ dt(po.sent_at) }}</template>
                        <span v-if="po.ordered_online" class="ml-1 rounded bg-sky-100 px-1.5 text-[11px] font-medium text-sky-800">ORDERED ONLINE</span>
                    </div>
                    <div v-if="po.cancel_reason" class="mt-1 text-sm text-destructive">Cancelled: {{ po.cancel_reason }}</div>
                    <div v-if="receipts.length || returns.length || invoices.length" class="mt-1 flex flex-wrap gap-x-3 text-sm">
                        <Link v-for="r in receipts" :key="r.uuid" :href="route('purchase.receipts.show', r.uuid)" class="text-primary hover:underline">
                            {{ r.number }} <span class="text-xs text-muted-foreground">({{ RN_STATUS[r.status] }})</span>
                        </Link>
                        <Link v-for="r in invoices" :key="r.uuid" :href="route('purchase.invoices.show', r.uuid)" class="text-primary hover:underline">
                            {{ r.number }} <span class="text-xs text-muted-foreground">(invoice {{ r.vendor_invoice_no }}, {{ r.status }})</span>
                        </Link>
                        <Link v-for="r in returns" :key="r.uuid" :href="route('purchase.returns.show', r.uuid)" class="text-destructive hover:underline">
                            {{ r.number }} <span class="text-xs">(return, {{ r.status }})</span>
                        </Link>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Button v-if="can.prices" variant="outline" as-child>
                        <a :href="route('purchase.pos.print', po.uuid)" target="_blank" rel="noopener"><FileDown /> PDF</a>
                    </Button>
                    <SendMailDialog
                        v-if="can.prices && ['approved', 'sent', 'partial', 'received', 'closed'].includes(po.status)"
                        type="po"
                        :uuid="po.uuid"
                        :number="po.number"
                    />
                    <Button v-if="can.submit" @click="action('submit', 'Send this PO for approval?')"><Send /> Send for approval</Button>
                    <Button v-if="can.approve" @click="action('approve', 'Approve this PO? Its prices become the purchase prices of the items.')"><Check /> Approve</Button>
                    <Button v-if="can.reject" variant="outline" @click="reject"><Undo2 /> Return to draft</Button>
                    <Button v-if="can.send && po.ordered_online" @click="action('send', 'Mark this PO as ordered online?')"><Send /> Mark as ordered online</Button>
                    <Button v-else-if="can.send" @click="action('send', 'Mark this PO as sent to the vendor?')"><Send /> Mark as sent</Button>
                    <Button v-if="can.receive" variant="secondary" @click="receive"><PackageCheck /> Receive goods (RN)</Button>
                    <Button v-if="can.done" variant="secondary" @click="done"><Check /> Mark service as done</Button>
                    <Button v-if="can.invoice" variant="secondary" @click="enterInvoice"><ReceiptText /> Enter vendor invoice</Button>
                    <Button v-if="can.close" variant="ghost" @click="closePo">Close PO</Button>
                    <Button v-if="can.draft && !can.reject" variant="ghost" @click="action('draft', 'Back to draft? The approval is removed.')">Back to draft</Button>
                    <Button v-if="can.delete" variant="ghost" size="icon" title="Delete draft" @click="destroy"><Trash2 /></Button>
                    <Button v-else-if="can.cancel" variant="ghost" @click="cancel"><Ban /> Cancel PO</Button>
                </div>
            </div>

            <div
                v-if="po.status === 'pending_approval' && !can.approver"
                class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900"
            >
                Waiting for approval by the head of purchase. The PDF is marked “NOT APPROVED” until then.
            </div>
            <div v-if="can.resetsApproval && po.status !== 'pending_approval'" class="rounded-lg border px-3 py-2 text-sm text-muted-foreground">
                This PO is approved. If you change it, it goes back to “waiting for approval”.
            </div>

            <InputError :message="generalError" />

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-8 px-2 py-2">#</th>
                            <th class="w-12 px-1 py-2">Photo</th>
                            <th class="px-3 py-2">Product</th>
                            <th class="px-3 py-2">Manufacturer</th>
                            <th class="px-3 py-2 text-right">Shortage</th>
                            <th class="px-3 py-2 text-right">Package / MOQ</th>
                            <th class="w-32 px-3 py-2 text-right">Quantity</th>
                            <th v-if="showReceived" class="px-3 py-2 text-right">Received</th>
                            <th v-if="can.prices" class="w-36 px-3 py-2 text-right">Unit price {{ form.currency_code }}</th>
                            <th v-if="can.prices" class="w-32 px-3 py-2 text-right">Ext. price</th>
                            <th class="w-10 px-1 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(l, i) in form.lines" :key="l.id ?? l.item_uuid ?? `new-${i}`" :class="['border-b align-top', custom ? 'bg-violet-50/50 dark:bg-violet-950/10' : '']">
                            <td class="px-2 py-1.5 text-muted-foreground">{{ i + 1 }}</td>
                            <td class="px-1 py-1">
                                <div v-if="custom" class="flex size-9 items-center justify-center rounded border border-violet-300 bg-violet-100 text-[9px] font-bold uppercase text-violet-800">
                                    {{ po.custom_kind === 'service' ? 'SERV' : 'GOODS' }}
                                </div>
                                <img v-else-if="l.thumb" :src="l.thumb" alt="" loading="lazy" class="size-9 rounded border object-cover" />
                                <div v-else class="size-9 rounded border bg-muted"></div>
                            </td>
                            <td v-if="custom" class="min-w-72 px-3 py-1.5">
                                <textarea
                                    v-if="can.edit"
                                    v-model="l.description"
                                    rows="2"
                                    maxlength="1000"
                                    class="w-full rounded border border-input bg-background px-2 py-1 text-sm"
                                ></textarea>
                                <div v-else class="whitespace-pre-line font-medium">{{ l.description }}</div>
                                <label class="mt-1 flex items-center gap-1 text-xs text-muted-foreground">
                                    HSN code
                                    <input
                                        v-if="can.edit"
                                        v-model="l.hsn_code"
                                        type="text"
                                        maxlength="20"
                                        class="h-7 w-28 rounded border border-input bg-background px-2 text-xs text-foreground"
                                    />
                                    <span v-else class="text-foreground">{{ l.hsn_code || '—' }}</span>
                                </label>
                                <input
                                    v-if="can.edit"
                                    v-model="l.note"
                                    type="text"
                                    placeholder="note on the PO"
                                    class="mt-1 h-7 w-full max-w-sm rounded border border-input bg-background px-2 text-xs"
                                />
                                <div v-else-if="l.note" class="text-xs">{{ l.note }}</div>
                            </td>
                            <td v-else class="px-3 py-1.5">
                                <div class="font-medium">{{ l.part_number || l.name }}<CopyText :text="l.part_number" /></div>
                                <div class="text-xs text-muted-foreground">
                                    {{ l.part_number ? l.name : '' }} · <span class="font-mono">{{ l.code }}</span>
                                    <span v-if="l.supplier_part_number"> · vendor no. {{ l.supplier_part_number }}</span>
                                </div>
                                <input
                                    v-if="can.edit"
                                    v-model="l.note"
                                    type="text"
                                    placeholder="note on the PO"
                                    class="mt-1 h-7 w-full max-w-sm rounded border border-input bg-background px-2 text-xs"
                                />
                                <div v-else-if="l.note" class="text-xs">{{ l.note }}</div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5">{{ l.manufacturer ?? '—' }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">{{ l.shortage ?? '—' }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right text-xs text-muted-foreground">{{ l.pack_quantity ?? '—' }} / {{ l.moq ?? '—' }}</td>
                            <td class="px-3 py-1.5 text-right">
                                <div class="flex items-center justify-end gap-1">
                                    <DecimalInput number :decimals="4"
                                        v-model="l.quantity"
                                        :disabled="!can.edit"
                                        class="h-8 w-24 rounded border border-input bg-background px-2 text-right"
                                    />
                                    <span class="text-xs">{{ custom ? l.custom_unit : l.unit }}</span>
                                </div>
                            </td>
                            <td
                                v-if="showReceived"
                                :class="[
                                    'whitespace-nowrap px-3 py-1.5 text-right',
                                    Number(l.received_quantity) >= Number(l.quantity) ? 'text-green-700' : 'text-amber-700',
                                ]"
                            >
                                {{ l.received_quantity ?? 0 }}
                            </td>
                            <td v-if="can.prices" class="px-3 py-1.5 text-right">
                                <DecimalInput
                                    v-model="l.unit_price"
                                    placeholder="price"
                                    :disabled="!can.edit"
                                    :class="[
                                        'h-8 w-28 rounded border bg-background px-2 text-right',
                                        l.unit_price === '' || l.unit_price === null ? 'border-amber-400' : 'border-input',
                                    ]"
                                />
                            </td>
                            <td v-if="can.prices" class="whitespace-nowrap px-3 py-1.5 text-right">{{ money(ext(l)) }}</td>
                            <td class="px-1 py-1.5">
                                <button v-if="can.edit" type="button" class="text-muted-foreground hover:text-red-600" title="Remove line" @click="removeLine(i)">
                                    <X class="size-4" />
                                </button>
                            </td>
                        </tr>
                        <tr v-if="!form.lines.length">
                            <td :colspan="(showReceived ? 11 : 10) - (can.prices ? 0 : 2)" class="px-3 py-6 text-center text-muted-foreground">No lines yet.</td>
                        </tr>
                    </tbody>
                    <tfoot v-if="can.prices">
                        <tr class="bg-muted/40">
                            <td :colspan="showReceived ? 9 : 8" class="px-3 py-1.5 text-right">Subtotal</td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">{{ money(subtotal) }}</td>
                            <td></td>
                        </tr>
                        <tr class="bg-muted/40">
                            <td :colspan="showReceived ? 9 : 8" class="px-3 py-1.5 text-right">Shipping / freight</td>
                            <td class="px-3 py-1.5 text-right">
                                <DecimalInput
                                    v-model="form.shipping_cost"
                                    :disabled="!can.edit"
                                    class="h-8 w-28 rounded border border-input bg-background px-2 text-right"
                                />
                            </td>
                            <td></td>
                        </tr>
                        <tr class="bg-muted/60 font-semibold">
                            <td :colspan="showReceived ? 7 : 6" class="px-3 py-2">
                                {{ form.lines.length }} line(s)<span v-if="noPrice" class="font-normal text-amber-700"> · {{ noPrice }} without price</span>
                            </td>
                            <td colspan="2" class="px-3 py-2 text-right">Total (net, {{ form.tax_note || 'Exclusive' }} of tax)</td>
                            <td class="whitespace-nowrap px-3 py-2 text-right">{{ form.currency_code }} {{ money(total) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p v-for="(e, i) in lineErrors.slice(0, 3)" :key="i" class="text-sm text-destructive">{{ e }}</p>

            <Button v-if="can.edit && custom" size="sm" variant="outline" @click="addCustomLine"><Plus /> Add line</Button>
            <div v-if="can.edit && !custom" class="relative max-w-xl">
                <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                <input
                    v-model="q"
                    type="search"
                    placeholder="Add item: code, name, part number…"
                    class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                />
                <div v-if="found.length" class="absolute z-20 mt-1 max-h-80 w-full overflow-auto rounded-md border bg-popover shadow-lg">
                    <button v-for="i in found" :key="i.uuid" type="button" class="block w-full px-3 py-1.5 text-left text-sm hover:bg-accent" @click="addItem(i)">
                        <span class="font-medium">{{ i.part_number || i.code }}</span>
                        <span class="text-muted-foreground"> · {{ i.name }}</span>
                    </button>
                </div>
            </div>

            <div class="grid gap-3 rounded-xl border p-4 md:grid-cols-4">
                <label class="grid gap-1 text-sm">
                    Currency
                    <select v-model="form.currency_code" :class="[toolbarSelectClass, 'w-full']" :disabled="!can.edit">
                        <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
                    </select>
                </label>
                <label class="grid gap-1 text-sm">
                    Order date
                    <input v-model="form.order_date" type="date" :disabled="!can.edit" :class="[toolbarSelectClass, 'w-full']" />
                </label>
                <label class="grid gap-1 text-sm">
                    Delivery by
                    <input v-model="form.due_date" type="date" :disabled="!can.edit" :class="[toolbarSelectClass, 'w-full']" />
                </label>
                <label class="grid gap-1 text-sm">
                    Tax
                    <input v-model="form.tax_note" type="text" :disabled="!can.edit" placeholder="Exclusive" :class="[toolbarSelectClass, 'w-full']" />
                </label>
                <label class="grid gap-1 text-sm">
                    Shipping mode
                    <input v-model="form.shipping_mode" type="text" :disabled="!can.edit" placeholder="FEDEX, DHL, courier…" :class="[toolbarSelectClass, 'w-full']" />
                </label>
                <label class="grid gap-1 text-sm">
                    Freight paid by
                    <input v-model="form.freight_by" type="text" :disabled="!can.edit" placeholder="Vendor / ARAD" :class="[toolbarSelectClass, 'w-full']" />
                </label>
                <label class="grid gap-1 text-sm md:col-span-2">
                    Payment terms (printed)
                    <input v-model="form.payment_terms" type="text" :disabled="!can.edit" :class="[toolbarSelectClass, 'w-full']" />
                </label>
                <div class="md:col-span-4">
                    <DocPartiesFields :form="form" :disabled="!can.edit" :options="po.shipOptions" />
                </div>
                <label class="grid gap-1 text-sm md:col-span-4">
                    Notes (printed on the PO)
                    <textarea v-model="form.notes" rows="3" :disabled="!can.edit" class="w-full rounded-md border border-input bg-background px-2 py-1 text-sm"></textarea>
                </label>
                <div class="grid gap-1 text-sm md:col-span-4">
                    <div class="flex flex-wrap items-center gap-2">
                        <span>Terms and conditions (printed on the PO)</span>
                        <select
                            v-if="can.edit && termsTemplates.length"
                            :class="[toolbarSelectClass, 'w-64']"
                            value=""
                            @change="(e: Event) => { useTemplate((e.target as HTMLSelectElement).value); (e.target as HTMLSelectElement).value = ''; }"
                        >
                            <option value="">Insert a ready template…</option>
                            <option v-for="(t, i) in termsTemplates" :key="i" :value="String(i)">{{ t.name }}</option>
                        </select>
                        <span v-else-if="can.edit" class="text-xs text-muted-foreground">(templates: Purchase → Settings)</span>
                    </div>
                    <textarea
                        v-model="form.conditions"
                        rows="6"
                        maxlength="20000"
                        :disabled="!can.edit"
                        class="w-full rounded-md border border-input bg-background px-2 py-1 text-sm"
                    ></textarea>
                </div>
            </div>

            <div v-if="can.edit" class="flex items-center gap-3">
                <Button :disabled="form.processing || !form.isDirty" @click="save">Save</Button>
                <span v-if="form.isDirty" class="text-sm text-amber-700">Unsaved changes</span>
            </div>

            <DocMails :mails="mails" :state="mailState" />

            <div class="rounded-xl border p-4">
                <div class="mb-2 text-sm font-medium">History</div>
                <div v-for="(e, i) in events" :key="i" class="flex gap-3 border-b py-1 text-sm last:border-0">
                    <span class="w-36 shrink-0 text-muted-foreground">{{ dt(e.created_at) }}</span>
                    <span class="w-48 shrink-0">{{ EVENTS[e.event] ?? e.event }}</span>
                    <span class="flex-1 text-muted-foreground">{{ e.note }}</span>
                    <span class="text-muted-foreground">{{ e.user }}</span>
                </div>
                <div v-if="!events.length" class="text-sm text-muted-foreground">–</div>
            </div>
        </div>
    </AppLayout>
</template>
