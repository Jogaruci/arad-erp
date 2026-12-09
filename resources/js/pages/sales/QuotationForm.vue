<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { fieldClass, selectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { getJson } from '@/lib/api';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Ban, Check, ClipboardList, Copy, FileText, Plus, Save, Search, Send, Trash2, UserPlus, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface Line {
    id?: number;
    item_uuid: string | null;
    code?: string | null;
    is_assembly?: boolean;
    description: string;
    detail: string;
    hsn: string;
    quantity: string;
    unit: string;
    unit_price: string;
    discount_percent: string;
    tax_percent: string;
    order_uuid?: string | null;
    order_number?: string | null;
}
interface Quote {
    uuid: string;
    kind: 'quotation' | 'pi';
    number: string;
    revision: number;
    label: string;
    status: string;
    version: number;
    customer_id: number | null;
    sent_at: string | null;
    created_by: string | null;
    [k: string]: unknown;
}
interface Customer {
    id: number;
    name: string;
    address: string | null;
    city: string | null;
    state: string | null;
    postal_code: string | null;
    country: string;
    gstin: string | null;
    email: string | null;
    phone: string | null;
    currency_code: string;
    payment_terms: string | null;
}

const props = defineProps<{
    quote: Quote | null;
    lines: Line[];
    prefill: (Record<string, unknown> & { kind: 'quotation' | 'pi'; lines: Line[] }) | null;
    lead: { uuid: string; number: string; title: string } | null;
    revisions: { uuid: string; revision: number; status: string; quote_date: string; total: string; currency_code: string }[];
    related: { uuid: string; kind: string; label: string; status: string }[];
    customers: Customer[];
    currencies: string[];
    kinds: Record<string, string>;
    statuses: Record<string, string>;
    taxModes: Record<string, string>;
    defaults: { tax_percent: number; home_state: string };
    can: { edit: boolean; order: boolean; customer: boolean };
}>();

const kind = computed(() => props.quote?.kind ?? props.prefill?.kind ?? 'quotation');
const isDraft = computed(() => !props.quote || props.quote.status === 'draft');
const editable = computed(() => props.can.edit && isDraft.value);
const title = computed(() => props.quote?.label ?? `New ${kind.value === 'pi' ? 'proforma invoice' : 'quotation'}`);
const breadcrumbs = computed(() => [
    { title: 'Sales', href: '/sales' },
    { title: 'Quotations', href: '/sales/quotations' },
    { title: title.value, href: props.quote ? `/sales/quotations/${props.quote.uuid}` : '/sales/quotations/create' },
]);

const FIELDS = [
    'customer_id', 'bill_name', 'bill_address', 'bill_city', 'bill_state', 'bill_postal_code', 'bill_country', 'bill_gstin', 'contact_name', 'contact_email',
    'contact_phone', 'ship_name', 'ship_address', 'ship_gstin', 'quote_date', 'valid_until', 'currency_code', 'tax_mode', 'customer_ref', 'payment_terms',
    'delivery_terms', 'lead_time', 'notes', 'terms', 'bank_details',
] as const;
const source = () => (props.quote ?? props.prefill ?? {}) as Record<string, unknown>;
const fromProps = () => {
    const src = source();
    const data: Record<string, unknown> = { version: props.quote?.version ?? 0, kind: kind.value, lead_uuid: props.prefill?.lead_uuid ?? null };
    for (const f of FIELDS) data[f] = src[f] ?? (f === 'customer_id' ? null : '');
    data.lines = (props.quote ? props.lines : (props.prefill?.lines ?? [])).map((l) => ({ ...l, detail: l.detail ?? '', hsn: l.hsn ?? '' }));
    return data;
};
const form = useForm(fromProps());
watch(
    () => props.quote?.version,
    () => {
        form.defaults(fromProps());
        form.reset();
    },
);
const lines = computed(() => form.lines as Line[]);
const shipDifferent = ref(!!(source().ship_name || source().ship_address));

// --- customer chosen: fill in the billing data, currency, tax ---
function taxModeFor(country: string, state: string | null) {
    if (country && country !== 'IN') return 'export';
    if (!props.defaults.home_state || !state) return 'intra';
    return state.trim().toLowerCase() === props.defaults.home_state.trim().toLowerCase() ? 'intra' : 'inter';
}
watch(
    () => form.customer_id,
    (id, old) => {
        if (old === undefined || !editable.value) return;
        const c = props.customers.find((x) => x.id === id);
        if (!c) return;
        Object.assign(form, {
            bill_name: c.name,
            bill_address: c.address ?? '',
            bill_city: c.city ?? '',
            bill_state: c.state ?? '',
            bill_postal_code: c.postal_code ?? '',
            bill_country: c.country,
            bill_gstin: c.gstin ?? '',
            contact_email: form.contact_email || c.email || '',
            contact_phone: form.contact_phone || c.phone || '',
            currency_code: c.currency_code,
            tax_mode: taxModeFor(c.country, c.state),
        });
        if (c.payment_terms && kind.value === 'quotation') form.payment_terms = c.payment_terms;
    },
);
watch(
    () => [form.bill_country, form.bill_state],
    () => {
        if (editable.value) form.tax_mode = taxModeFor(String(form.bill_country ?? ''), String(form.bill_state ?? ''));
    },
);

// --- lines ---
const q = ref('');
const results = ref<{ uuid: string; code: string; name: string; part_number: string | null; unit_code: string; hs_code: string | null }[]>([]);
let timer: ReturnType<typeof setTimeout> | undefined;
watch(q, (v) => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        results.value = v.trim().length >= 2 ? (await getJson<{ rows: typeof results.value }>(route('sales.products.lookup'), { q: v })).rows : [];
    }, 250);
});
async function addProduct(p: (typeof results.value)[number]) {
    const line: Line = {
        item_uuid: p.uuid,
        code: p.code,
        is_assembly: true,
        description: p.name,
        detail: p.part_number ? `Part no. ${p.part_number}` : '',
        hsn: p.hs_code ?? '',
        quantity: '1',
        unit: p.unit_code || 'PCS',
        unit_price: '',
        discount_percent: '0',
        tax_percent: String(props.defaults.tax_percent),
    };
    (form.lines as Line[]).push(line);
    q.value = '';
    results.value = [];
    try {
        const r = await getJson<{ price: number | null }>(route('sales.orders.suggest'), { item_uuid: p.uuid, customer_id: form.customer_id, currency: form.currency_code });
        const added = (form.lines as Line[]).find((l) => l === line) ?? (form.lines as Line[])[(form.lines as Line[]).length - 1];
        if (r.price !== null && added && added.unit_price === '') added.unit_price = String(Math.round(r.price * 100) / 100);
    } catch {
        /* no suggestion */
    }
}
function addText() {
    (form.lines as Line[]).push({ item_uuid: null, description: '', detail: '', hsn: '', quantity: '1', unit: 'PCS', unit_price: '', discount_percent: '0', tax_percent: String(props.defaults.tax_percent) });
}
function moveLine(i: number, d: number) {
    const arr = form.lines as Line[];
    const j = i + d;
    if (j < 0 || j >= arr.length) return;
    [arr[i], arr[j]] = [arr[j], arr[i]];
}

// --- totals (same as on the server) ---
const r2 = (v: number) => Math.round(v * 100) / 100;
const totals = computed(() => {
    const mode = String(form.tax_mode);
    const taxed = mode === 'intra' || mode === 'inter';
    let subtotal = 0;
    let discount = 0;
    let taxable = 0;
    const byRate: Record<string, number> = {};
    const nets = lines.value.map((l) => {
        const gross = r2(Number(l.quantity || 0) * Number(l.unit_price || 0));
        const net = r2(gross * (1 - Number(l.discount_percent || 0) / 100));
        subtotal += gross;
        discount += gross - net;
        taxable += net;
        const rate = taxed ? Number(l.tax_percent || 0) : 0;
        if (rate > 0) byRate[rate] = (byRate[rate] ?? 0) + net;
        return net;
    });
    const taxes: { label: string; amount: number }[] = [];
    let taxTotal = 0;
    for (const rate of Object.keys(byRate).map(Number).sort((a, b) => a - b)) {
        if (mode === 'intra') {
            const half = r2((byRate[rate] * rate) / 200);
            taxes.push({ label: `CGST ${rate / 2} %`, amount: half }, { label: `SGST ${rate / 2} %`, amount: half });
            taxTotal += 2 * half;
        } else {
            const a = r2((byRate[rate] * rate) / 100);
            taxes.push({ label: `IGST ${rate} %`, amount: a });
            taxTotal += a;
        }
    }
    return { nets, subtotal: r2(subtotal), discount: r2(discount), taxable: r2(taxable), taxes, total: r2(taxable + taxTotal) };
});
const fmt = (v: number) =>
    v.toLocaleString(form.currency_code === 'INR' ? 'en-IN' : 'en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

// --- actions ---
function save() {
    if (!form.ship_name && !form.ship_address) shipDifferent.value = false;
    if (!shipDifferent.value) Object.assign(form, { ship_name: '', ship_address: '', ship_gstin: '' });
    if (props.quote) form.put(route('sales.quotes.update', props.quote.uuid), { preserveScroll: true });
    else form.post(route('sales.quotes.store'));
}
const statusForm = useForm({ action: '', version: 0, customer_ref: '', note: '' });
const accepting = ref(false);
function act(action: 'send' | 'accept' | 'reject' | 'cancel', question?: string) {
    if (!props.quote) return;
    if (form.isDirty && isDraft.value) {
        alert('Save the changes first.');
        return;
    }
    if (question && !confirm(question)) return;
    statusForm.action = action;
    statusForm.version = props.quote.version;
    statusForm.post(route('sales.quotes.status', props.quote.uuid), { preserveScroll: true, onSuccess: () => (accepting.value = false) });
}
function openAccept() {
    statusForm.customer_ref = String(form.customer_ref ?? '');
    accepting.value = true;
}
const post = (name: string, question?: string) => {
    if (!props.quote || (question && !confirm(question))) return;
    router.post(route(name, props.quote.uuid), {}, { preserveScroll: true });
};
function remove() {
    if (props.quote && confirm('Delete this draft?')) router.delete(route('sales.quotes.destroy', props.quote.uuid));
}
const linkCustomer = ref<number | null>(null);
function setCustomer(create: boolean) {
    if (!props.quote) return;
    router.post(route('sales.quotes.customer', props.quote.uuid), { customer_id: create ? null : linkCustomer.value }, { preserveScroll: true });
}
function makeOrder(l: Line) {
    if (props.quote && l.id) router.post(route('sales.quotes.order', [props.quote.uuid, l.id]));
}
const STATUS_CLASS: Record<string, string> = {
    draft: 'bg-muted',
    sent: 'bg-blue-100 text-blue-800 dark:bg-blue-950 dark:text-blue-200',
    accepted: 'bg-green-600 text-white',
    rejected: 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-200',
    superseded: 'bg-gray-200 text-gray-600',
    cancelled: 'bg-gray-200 text-gray-600',
};
const errors = computed(() => form.errors as Record<string, string>);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="title" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>

            <!-- head -->
            <div :class="['space-y-2 rounded-xl border p-4', quote?.status === 'accepted' ? 'border-green-600 bg-green-50 dark:bg-green-950/20' : '']">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <Link :href="route('sales.quotes.index')" class="inline-flex items-center gap-1 text-xs text-muted-foreground hover:underline"><ArrowLeft class="size-3" /> Quotations</Link>
                        <h2 class="flex flex-wrap items-center gap-2 text-xl font-semibold">
                            {{ kinds[kind] }} {{ quote?.label ?? '(new)' }}
                            <span v-if="quote" :class="['rounded-full px-2 py-0.5 text-xs font-medium', STATUS_CLASS[quote.status]]">{{ statuses[quote.status] }}</span>
                        </h2>
                        <div class="text-sm text-muted-foreground">
                            <template v-if="lead">
                                Lead <Link :href="route('sales.crm.show', lead.uuid)" class="underline">{{ lead.number }}</Link> {{ lead.title }}
                            </template>
                            <span v-if="quote?.created_by"> · prepared by {{ quote.created_by }}</span>
                            <span v-if="quote?.sent_at"> · sent {{ quote.sent_at }}</span>
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button v-if="quote" variant="outline" as-child>
                            <a :href="route('sales.quotes.pdf', quote.uuid)" target="_blank"><FileText /> PDF</a>
                        </Button>
                        <template v-if="can.edit && quote">
                            <template v-if="quote.status === 'draft'">
                                <Button @click="act('send', `Mark ${quote.label} as sent to the customer? It cannot be changed afterwards (make a new revision instead).`)">
                                    <Send /> Mark as sent
                                </Button>
                                <Button variant="ghost" @click="remove"><Trash2 /> Delete draft</Button>
                            </template>
                            <template v-if="['sent', 'rejected'].includes(quote.status)">
                                <Button class="bg-green-600 text-white hover:bg-green-700" @click="openAccept"><Check /> Accepted</Button>
                            </template>
                            <Button v-if="['sent', 'accepted'].includes(quote.status)" variant="outline" @click="act('reject', 'Did the customer reject it?')"><X /> Rejected</Button>
                            <Button v-if="kind === 'quotation' && ['sent', 'accepted'].includes(quote.status)" variant="secondary" @click="post('sales.quotes.pi', 'Make a proforma invoice from this quotation?')">
                                <FileText /> Create PI
                            </Button>
                            <Button v-if="['sent', 'rejected', 'accepted', 'superseded'].includes(quote.status)" variant="outline" @click="post('sales.quotes.revise')">
                                <Copy /> New revision
                            </Button>
                            <Button v-if="['draft', 'sent', 'accepted'].includes(quote.status) && quote.status !== 'draft'" variant="ghost" @click="act('cancel', `Cancel ${quote.label}?`)">
                                <Ban /> Cancel
                            </Button>
                        </template>
                    </div>
                </div>
                <div v-if="revisions.length > 1 || related.length" class="flex flex-wrap items-center gap-1 text-xs">
                    <template v-if="revisions.length > 1">
                        <span class="text-muted-foreground">Revisions:</span>
                        <Link
                            v-for="r in revisions"
                            :key="r.uuid"
                            :href="route('sales.quotes.show', r.uuid)"
                            :class="['rounded border px-1.5 py-0.5', r.uuid === quote?.uuid ? 'border-primary bg-primary/10 font-semibold' : 'hover:bg-muted']"
                        >
                            R{{ r.revision }} · {{ statuses[r.status] }}
                        </Link>
                    </template>
                    <template v-for="r in related" :key="r.uuid">
                        <span class="ml-2 text-muted-foreground">{{ r.kind === 'pi' ? 'Proforma invoice:' : 'From quotation:' }}</span>
                        <Link :href="route('sales.quotes.show', r.uuid)" class="rounded border px-1.5 py-0.5 hover:bg-muted">{{ r.label }} · {{ statuses[r.status] }}</Link>
                    </template>
                </div>
                <!-- customer for sales orders -->
                <div v-if="quote && !quote.customer_id && can.edit && !isDraft" class="flex flex-wrap items-center gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                    Not linked to a customer (needed for sales orders):
                    <select v-model="linkCustomer" :class="selectClass" class="!h-8 !w-56">
                        <option :value="null">choose…</option>
                        <option v-for="c in customers" :key="c.id" :value="c.id">{{ c.name }}</option>
                    </select>
                    <Button size="sm" variant="outline" :disabled="!linkCustomer" @click="setCustomer(false)">Link</Button>
                    <Button v-if="can.customer" size="sm" variant="outline" @click="setCustomer(true)"><UserPlus /> Create customer "{{ form.bill_name }}"</Button>
                </div>
            </div>

            <fieldset :disabled="!editable" class="space-y-4">
                <div class="grid gap-4 lg:grid-cols-2">
                    <!-- bill to -->
                    <section class="space-y-2 rounded-xl border p-4">
                        <h3 class="font-semibold">Customer (bill to)</h3>
                        <select v-model="form.customer_id" :class="selectClass">
                            <option :value="null">— not a customer yet (type the data below) —</option>
                            <option v-for="c in customers" :key="c.id" :value="c.id">{{ c.name }}{{ c.city ? ` · ${c.city}` : '' }}</option>
                        </select>
                        <input v-model="form.bill_name" :class="fieldClass" placeholder="Company name *" maxlength="200" required />
                        <InputError :message="errors.bill_name" />
                        <textarea v-model="form.bill_address" rows="2" :class="fieldClass" placeholder="Address" maxlength="1000"></textarea>
                        <div class="grid grid-cols-[1fr_1fr_90px_60px] gap-2">
                            <input v-model="form.bill_city" :class="fieldClass" placeholder="City" maxlength="100" />
                            <input v-model="form.bill_state" :class="fieldClass" placeholder="State" maxlength="100" />
                            <input v-model="form.bill_postal_code" :class="fieldClass" placeholder="PIN" maxlength="20" />
                            <input v-model="form.bill_country" :class="fieldClass" class="uppercase" maxlength="2" title="Country code" />
                        </div>
                        <input v-model="form.bill_gstin" :class="fieldClass" placeholder="GSTIN" maxlength="20" />
                        <div class="grid gap-2 sm:grid-cols-3">
                            <input v-model="form.contact_name" :class="fieldClass" placeholder="Attention (person)" maxlength="150" />
                            <input v-model="form.contact_email" type="email" :class="fieldClass" placeholder="E-mail" maxlength="200" />
                            <input v-model="form.contact_phone" :class="fieldClass" placeholder="Phone" maxlength="50" />
                        </div>
                        <InputError :message="errors.contact_email" />
                        <label class="flex items-center gap-2 text-sm"><input v-model="shipDifferent" type="checkbox" class="size-4" /> Delivery to another address</label>
                        <template v-if="shipDifferent">
                            <input v-model="form.ship_name" :class="fieldClass" placeholder="Ship to (name)" maxlength="200" />
                            <textarea v-model="form.ship_address" rows="2" :class="fieldClass" placeholder="Delivery address" maxlength="1000"></textarea>
                            <input v-model="form.ship_gstin" :class="fieldClass" placeholder="GSTIN of the delivery place" maxlength="20" />
                        </template>
                    </section>

                    <!-- document -->
                    <section class="space-y-2 rounded-xl border p-4">
                        <h3 class="font-semibold">{{ kinds[kind] }}</h3>
                        <div class="grid gap-2 sm:grid-cols-3">
                            <label class="grid gap-1 text-sm">Date <input v-model="form.quote_date" type="date" :class="fieldClass" required /></label>
                            <label class="grid gap-1 text-sm">Valid until <input v-model="form.valid_until" type="date" :class="fieldClass" /></label>
                            <label class="grid gap-1 text-sm">
                                Currency
                                <select v-model="form.currency_code" :class="selectClass">
                                    <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
                                </select>
                            </label>
                        </div>
                        <label class="grid gap-1 text-sm">
                            Tax
                            <select v-model="form.tax_mode" :class="selectClass">
                                <option v-for="(label, key) in taxModes" :key="key" :value="key">{{ label }}</option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm">
                            {{ kind === 'pi' ? "Customer's PO / reference" : "Customer's enquiry reference" }}
                            <input v-model="form.customer_ref" :class="fieldClass" maxlength="100" />
                        </label>
                        <label class="grid gap-1 text-sm">Payment terms <input v-model="form.payment_terms" :class="fieldClass" maxlength="500" /></label>
                        <div class="grid gap-2 sm:grid-cols-2">
                            <label class="grid gap-1 text-sm">Delivery terms <input v-model="form.delivery_terms" :class="fieldClass" maxlength="500" /></label>
                            <label class="grid gap-1 text-sm">Lead time <input v-model="form.lead_time" :class="fieldClass" maxlength="200" placeholder="e.g. 4–6 weeks" /></label>
                        </div>
                    </section>
                </div>

                <!-- lines -->
                <section class="space-y-2 rounded-xl border p-4">
                    <h3 class="font-semibold">Lines</h3>
                    <InputError :message="errors.lines" />
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead>
                                <tr class="border-b text-xs uppercase text-muted-foreground">
                                    <th class="py-1 pr-2">Product / description</th>
                                    <th class="w-24 py-1 pr-2">HSN</th>
                                    <th class="w-24 py-1 pr-2 text-right">Qty</th>
                                    <th class="w-20 py-1 pr-2">Unit</th>
                                    <th class="w-32 py-1 pr-2 text-right">Unit price</th>
                                    <th class="w-20 py-1 pr-2 text-right">Disc. %</th>
                                    <th class="w-20 py-1 pr-2 text-right">GST %</th>
                                    <th class="w-32 py-1 pr-2 text-right">Amount</th>
                                    <th class="w-20"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(l, i) in lines" :key="i" class="border-b align-top">
                                    <td class="py-1.5 pr-2">
                                        <input v-model="l.description" :class="fieldClass" class="!py-1 font-medium" maxlength="500" placeholder="Description *" />
                                        <input v-model="l.detail" :class="fieldClass" class="mt-1 !py-1 text-xs" maxlength="1000" placeholder="Detail (part no., specification…)" />
                                        <div v-if="l.code" class="mt-0.5 text-[11px] text-muted-foreground">Inventory {{ l.code }}</div>
                                        <InputError :message="errors[`lines.${i}.description`]" />
                                    </td>
                                    <td class="py-1.5 pr-2"><input v-model="l.hsn" :class="fieldClass" class="!py-1" maxlength="20" /></td>
                                    <td class="py-1.5 pr-2"><input v-model="l.quantity" type="number" min="0" step="any" :class="fieldClass" class="!py-1 text-right" /></td>
                                    <td class="py-1.5 pr-2"><input v-model="l.unit" :class="fieldClass" class="!py-1" maxlength="20" /></td>
                                    <td class="py-1.5 pr-2"><input v-model="l.unit_price" type="number" min="0" step="any" :class="fieldClass" class="!py-1 text-right" /></td>
                                    <td class="py-1.5 pr-2"><input v-model="l.discount_percent" type="number" min="0" max="100" step="any" :class="fieldClass" class="!py-1 text-right" /></td>
                                    <td class="py-1.5 pr-2">
                                        <input
                                            v-model="l.tax_percent"
                                            type="number"
                                            min="0"
                                            max="100"
                                            step="any"
                                            :class="fieldClass"
                                            class="!py-1 text-right"
                                            :disabled="!['intra', 'inter'].includes(String(form.tax_mode))"
                                        />
                                    </td>
                                    <td class="whitespace-nowrap py-2.5 pr-2 text-right tabular-nums">{{ fmt(totals.nets[i] ?? 0) }}</td>
                                    <td class="whitespace-nowrap py-1.5 text-right">
                                        <template v-if="editable">
                                            <button type="button" class="rounded p-1 text-muted-foreground hover:bg-muted" title="Up" @click="moveLine(i, -1)">↑</button>
                                            <button type="button" class="rounded p-1 text-muted-foreground hover:bg-muted hover:text-destructive" title="Remove" @click="form.lines.splice(i, 1)">
                                                <X class="size-4" />
                                            </button>
                                        </template>
                                        <template v-else-if="quote && ['sent', 'accepted'].includes(quote.status)">
                                            <Link v-if="l.order_uuid" :href="route('sales.orders.show', l.order_uuid)" class="text-xs text-primary underline">{{ l.order_number }}</Link>
                                            <!-- a link, not a button: the fieldset of a sent document is disabled -->
                                            <a
                                                v-else-if="can.order && l.is_assembly"
                                                href="#"
                                                class="inline-flex items-center gap-1 rounded border px-1.5 py-0.5 text-xs hover:bg-muted"
                                                title="Sales order from this line"
                                                @click.prevent="makeOrder(l)"
                                            >
                                                <ClipboardList class="size-3" /> SO
                                            </a>
                                        </template>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div v-if="editable" class="flex flex-wrap items-center gap-2">
                        <div class="relative min-w-64 flex-1">
                            <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                            <input v-model="q" type="search" :class="fieldClass" class="pl-9" placeholder="Add a product (price list × customer category)…" />
                            <div v-if="results.length" class="absolute z-20 mt-1 max-h-64 w-full overflow-auto rounded-md border bg-background shadow-lg">
                                <button v-for="r in results" :key="r.uuid" type="button" class="block w-full px-3 py-1.5 text-left text-sm hover:bg-accent" @click="addProduct(r)">
                                    <span class="font-mono text-xs">{{ r.code }}</span> {{ r.name }} <span class="text-xs text-muted-foreground">{{ r.part_number }}</span>
                                </button>
                            </div>
                        </div>
                        <Button type="button" variant="outline" size="sm" @click="addText"><Plus /> Free line (service, freight…)</Button>
                    </div>
                    <p v-if="quote && !isDraft && ['sent', 'accepted'].includes(quote.status) && can.order" class="text-xs text-muted-foreground">
                        "SO" makes a sales order from a line (products from Inventory with "Enable Assembly") with the price and quantity of this document.
                    </p>

                    <!-- totals -->
                    <div class="ml-auto grid max-w-sm grid-cols-[1fr_auto] gap-x-6 gap-y-0.5 text-sm">
                        <template v-if="totals.discount > 0 || totals.taxes.length">
                            <span class="text-muted-foreground">Subtotal</span><span class="text-right tabular-nums">{{ fmt(totals.subtotal) }}</span>
                        </template>
                        <template v-if="totals.discount > 0">
                            <span class="text-muted-foreground">Discount</span><span class="text-right tabular-nums">-{{ fmt(totals.discount) }}</span>
                        </template>
                        <template v-for="t in totals.taxes" :key="t.label">
                            <span class="text-muted-foreground">{{ t.label }}</span><span class="text-right tabular-nums">{{ fmt(t.amount) }}</span>
                        </template>
                        <span class="mt-1 border-t pt-1 font-semibold">Total {{ form.currency_code }}</span>
                        <span class="mt-1 border-t pt-1 text-right font-semibold tabular-nums">{{ fmt(totals.total) }}</span>
                    </div>
                </section>

                <section class="grid gap-4 rounded-xl border p-4 lg:grid-cols-2">
                    <label class="grid gap-1 text-sm">Notes (printed) <textarea v-model="form.notes" rows="4" :class="fieldClass"></textarea></label>
                    <label class="grid gap-1 text-sm">Terms and conditions <textarea v-model="form.terms" rows="4" :class="fieldClass"></textarea></label>
                    <label v-if="kind === 'pi'" class="grid gap-1 text-sm lg:col-span-2">Bank details <textarea v-model="form.bank_details" rows="4" :class="fieldClass"></textarea></label>
                </section>
            </fieldset>

            <div v-if="editable" class="sticky bottom-0 flex justify-end gap-2 border-t bg-background/95 py-3">
                <InputError class="mr-auto" :message="errors.general" />
                <Button :disabled="form.processing" @click="save"><Save /> {{ quote ? 'Save' : 'Save draft' }}</Button>
            </div>
        </div>

        <Dialog :open="accepting" @update:open="(v: boolean) => (accepting = v)">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Accepted by the customer</DialogTitle>
                    <DialogDescription>The customer's PO (if it came already) – it goes to the sales orders made from the lines.</DialogDescription>
                </DialogHeader>
                <form class="space-y-2" @submit.prevent="act('accept')">
                    <input v-model="statusForm.customer_ref" :class="fieldClass" placeholder="Customer's PO number" maxlength="100" />
                    <textarea v-model="statusForm.note" rows="2" :class="fieldClass" placeholder="Note (optional)" maxlength="1000"></textarea>
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="accepting = false">Cancel</Button>
                        <Button type="submit" :disabled="statusForm.processing"><Check /> Accepted</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
