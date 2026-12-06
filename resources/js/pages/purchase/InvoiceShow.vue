<script setup lang="ts">
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import Attachments from '@/components/production/Attachments.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import PurchaseTabs from '@/layouts/purchase/PurchaseTabs.vue';
import { getJson } from '@/lib/api';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { AlertTriangle, ArrowLeft, Ban, CheckCheck, Plus, Search, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface Line {
    id: number | null;
    po_line_id: number | null;
    quantity: string;
    unit_price: string;
    tax_rate: string;
    description: string | null;
    item_uuid: string | null;
    code: string | null;
    name: string | null;
    part_number: string | null;
    unit: string | null;
    ordered: string | null;
    received: string | null;
    po_price: string | null;
    invoiced_before: string | null;
    flags: string[];
}

const props = defineProps<{
    invoice: {
        uuid: string;
        number: string;
        status: string;
        version: number;
        vendor_invoice_no: string;
        invoice_date: string;
        due_date: string | null;
        currency_code: string;
        tax_mode: string;
        shipping_cost: string;
        other_charges: string;
        other_label: string | null;
        notes: string | null;
        subtotal: string;
        tax_amount: string;
        total: string;
        paid_amount: string;
        verified_at: string | null;
        verified_by: string | null;
        created_by: string | null;
        created_at: string;
        vendor: { id: number; name: string; country: string; tax_id: string | null; payment_terms: string | null };
        po: { uuid: string; number: string; currency_code: string; status: string } | null;
        receipts: { uuid: string; number: string; vendor_ref: string | null }[];
    };
    lines: Line[];
    payments: { paid_on: string; amount: string; reference: string | null; note: string | null; user: string | null }[];
    files: { uuid: string; name: string; mime: string; size: number }[];
    warnings: string[];
    statuses: Record<string, string>;
    taxModes: Record<string, string>;
    currencies: string[];
    can: { edit: boolean; verify: boolean; draft: boolean; pay: boolean; cancel: boolean; files: boolean };
}>();

const page = usePage();
const breadcrumbs = [
    { title: 'Purchase', href: '/purchase' },
    { title: 'Invoices', href: '/purchase/invoices' },
    { title: props.invoice.vendor_invoice_no, href: `/purchase/invoices/${props.invoice.uuid}` },
];

const fromProps = () => ({
    version: props.invoice.version,
    vendor_invoice_no: props.invoice.vendor_invoice_no,
    invoice_date: props.invoice.invoice_date?.slice(0, 10) ?? '',
    due_date: props.invoice.due_date?.slice(0, 10) ?? '',
    currency_code: props.invoice.currency_code,
    tax_mode: props.invoice.tax_mode,
    shipping_cost: props.invoice.shipping_cost ?? '0',
    other_charges: props.invoice.other_charges ?? '0',
    other_label: props.invoice.other_label ?? '',
    notes: props.invoice.notes ?? '',
    lines: props.lines.map((l) => ({ ...l, description: l.description ?? '' })),
});
const form = useForm(fromProps());
watch(
    () => props.invoice.version,
    () => {
        form.defaults(fromProps());
        form.reset();
    },
);

// --- totals (same rules as the server) ---
const n = (v: string | number | null | undefined) => (v === null || v === undefined || v === '' ? 0 : Number(v));
const amount = (l: { quantity: string; unit_price: string }) => n(l.quantity) * n(l.unit_price);
const subtotal = computed(() => form.lines.reduce((s, l) => s + amount(l), 0));
const tax = computed(() => (form.tax_mode === 'none' ? 0 : form.lines.reduce((s, l) => s + (amount(l) * n(l.tax_rate)) / 100, 0)));
const total = computed(() => Math.round((subtotal.value + tax.value + n(form.shipping_cost) + n(form.other_charges)) * 100) / 100);
const balance = computed(() => n(props.invoice.total) - n(props.invoice.paid_amount));
const money = (v: number) => v.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const save = () =>
    form
        .transform((d) => ({
            ...d,
            lines: d.lines.map((l) => ({
                id: l.id,
                item_uuid: l.item_uuid,
                description: l.description,
                quantity: l.quantity,
                unit_price: l.unit_price,
                tax_rate: l.tax_rate,
            })),
        }))
        .put(route('purchase.invoices.update', props.invoice.uuid), { preserveScroll: true });

// --- extra lines (item or text) ---
const q = ref('');
const found = ref<{ uuid: string; code: string; name: string; part_number: string | null; unit_code: string }[]>([]);
let timer: ReturnType<typeof setTimeout> | undefined;
watch(q, (v) => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        found.value = v.trim().length >= 2 ? (await getJson<{ rows: typeof found.value }>(route('purchase.invoices.lookup'), { q: v })).rows : [];
    }, 250);
});
const defaultRate = () => (form.tax_mode === 'none' ? '0' : (form.lines[0]?.tax_rate ?? '18'));
const blank = (): Line => ({
    id: null,
    po_line_id: null,
    quantity: '1',
    unit_price: '',
    tax_rate: defaultRate(),
    description: '',
    item_uuid: null,
    code: null,
    name: null,
    part_number: null,
    unit: null,
    ordered: null,
    received: null,
    po_price: null,
    invoiced_before: null,
    flags: [],
});
function addItem(i: (typeof found.value)[number]) {
    q.value = '';
    found.value = [];
    form.lines.push({ ...blank(), item_uuid: i.uuid, code: i.code, name: i.name, part_number: i.part_number, unit: i.unit_code });
}
const addText = () => form.lines.push(blank());

// --- actions ---
function action(name: string, question: string) {
    if (form.isDirty && !confirm('There are unsaved changes. Continue without saving them?')) return;
    if (confirm(question)) router.post(route(`purchase.invoices.${name}`, props.invoice.uuid), { version: props.invoice.version }, { preserveScroll: true });
}
function verify() {
    const w = props.warnings.length ? `\n\nDifferences:\n- ${props.warnings.join('\n- ')}` : '';
    action('verify', `Mark ${props.invoice.vendor_invoice_no} as checked and ready to pay?${w}`);
}
const pay = useForm({ paid_on: new Date().toISOString().slice(0, 10), amount: '', reference: '', note: '' });
watch(
    () => props.invoice.paid_amount,
    () => pay.reset('amount', 'reference', 'note'),
);
const payAll = () => (pay.amount = String(Math.round(balance.value * 100) / 100));
const addPayment = () => pay.post(route('purchase.invoices.pay', props.invoice.uuid), { preserveScroll: true });

const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const dt = (v: string | null) => (v ? new Date(v).toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '');
const statusClass: Record<string, string> = {
    draft: 'bg-muted text-foreground',
    verified: 'bg-amber-100 text-amber-800',
    paid: 'bg-green-100 text-green-800',
    cancelled: 'bg-muted text-muted-foreground',
};
const generalError = computed(() => (page.props.errors as Record<string, string>)?.general ?? (form.errors as Record<string, string>).general);
const taxLabel = computed(() => (form.tax_mode === 'cgst_sgst' ? 'CGST + SGST' : form.tax_mode === 'igst' ? 'IGST' : 'No GST'));
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="`Invoice ${invoice.vendor_invoice_no}`" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><PurchaseTabs /></div>

            <div class="flex flex-wrap items-start justify-between gap-3 rounded-xl border p-4">
                <div>
                    <Link :href="route('purchase.invoices.index')" class="mb-1 inline-flex items-center gap-1 text-xs text-muted-foreground hover:underline">
                        <ArrowLeft class="size-3" /> Invoices
                    </Link>
                    <h2 class="flex items-center gap-2 text-xl font-semibold">
                        {{ invoice.vendor_invoice_no }}
                        <span class="font-mono text-sm font-normal text-muted-foreground">{{ invoice.number }}</span>
                        <span :class="['rounded-full px-2 py-0.5 text-xs font-medium', statusClass[invoice.status]]">{{ statuses[invoice.status] }}</span>
                    </h2>
                    <div class="text-lg">
                        {{ invoice.vendor.name }} <span class="text-sm text-muted-foreground">{{ invoice.vendor.country }} · {{ invoice.vendor.tax_id }}</span>
                    </div>
                    <div class="text-sm">
                        <template v-if="invoice.po">
                            PO <Link :href="route('purchase.pos.show', invoice.po.uuid)" class="font-mono text-primary hover:underline">{{ invoice.po.number }}</Link>
                        </template>
                        <template v-if="invoice.receipts.length">
                            · received on
                            <Link
                                v-for="r in invoice.receipts"
                                :key="r.uuid"
                                :href="route('purchase.receipts.show', r.uuid)"
                                class="mr-2 font-mono text-primary hover:underline"
                                >{{ r.number }}</Link
                            >
                        </template>
                    </div>
                    <div class="text-xs text-muted-foreground">
                        Entered {{ dt(invoice.created_at) }} by {{ invoice.created_by }}
                        <template v-if="invoice.verified_at"> · verified {{ dt(invoice.verified_at) }} by {{ invoice.verified_by }}</template>
                        <template v-if="invoice.vendor.payment_terms"> · vendor terms: {{ invoice.vendor.payment_terms }}</template>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Button v-if="can.verify" @click="verify"><CheckCheck /> Verified – ready to pay</Button>
                    <Button v-if="can.draft" variant="ghost" @click="action('draft', 'Back to draft to correct it?')">Back to draft</Button>
                    <Button v-if="can.cancel" variant="ghost" @click="action('cancel', 'Cancel this invoice (e.g. entered twice, credit note instead)?')">
                        <Ban /> Cancel
                    </Button>
                </div>
            </div>

            <div
                v-if="warnings.length && invoice.status !== 'cancelled'"
                class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100"
            >
                <div class="mb-1 flex items-center gap-1.5 font-medium"><AlertTriangle class="size-4" /> Differences against PO / receipts</div>
                <ul class="list-disc pl-5">
                    <li v-for="(w, i) in warnings" :key="i">{{ w }}</li>
                </ul>
                <div class="mt-1 text-xs">“received only” is normal when the invoice is paid before the goods come.</div>
            </div>

            <InputError :message="generalError" />

            <!-- header -->
            <div class="grid gap-3 rounded-xl border p-4 md:grid-cols-6">
                <label class="grid gap-1 text-sm md:col-span-2">
                    Vendor's invoice number
                    <input v-model="form.vendor_invoice_no" type="text" :disabled="!can.edit" :class="[toolbarSelectClass, 'w-full']" />
                    <InputError :message="form.errors.vendor_invoice_no" />
                </label>
                <label class="grid gap-1 text-sm">
                    Invoice date
                    <input v-model="form.invoice_date" type="date" :disabled="!can.edit" :class="[toolbarSelectClass, 'w-full']" />
                </label>
                <label class="grid gap-1 text-sm">
                    Due date
                    <input v-model="form.due_date" type="date" :disabled="!can.edit" :class="[toolbarSelectClass, 'w-full']" />
                </label>
                <label class="grid gap-1 text-sm">
                    Currency
                    <select v-model="form.currency_code" :disabled="!can.edit" :class="[toolbarSelectClass, 'w-full']">
                        <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
                    </select>
                </label>
                <label class="grid gap-1 text-sm">
                    GST
                    <select v-model="form.tax_mode" :disabled="!can.edit" :class="[toolbarSelectClass, 'w-full']">
                        <option v-for="(label, key) in taxModes" :key="key" :value="key">{{ label }}</option>
                    </select>
                </label>
            </div>

            <!-- lines -->
            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-8 px-2 py-2">#</th>
                            <th class="px-3 py-2">Item / description</th>
                            <th class="px-3 py-2 text-right">Ordered / received / invoiced before</th>
                            <th class="w-32 px-3 py-2 text-right">Quantity</th>
                            <th class="w-36 px-3 py-2 text-right">Unit price</th>
                            <th class="w-24 px-3 py-2 text-right">GST %</th>
                            <th class="w-32 px-3 py-2 text-right">Amount</th>
                            <th v-if="can.edit" class="w-10"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(l, i) in form.lines" :key="l.id ?? `new${i}`" class="border-b align-top">
                            <td class="px-2 py-1.5 text-muted-foreground">{{ i + 1 }}</td>
                            <td class="px-3 py-1.5">
                                <template v-if="l.item_uuid">
                                    <div class="font-medium">{{ l.part_number || l.name }}<CopyText :text="l.part_number" /></div>
                                    <div class="text-xs text-muted-foreground">
                                        {{ l.part_number ? l.name : '' }} · <span class="font-mono">{{ l.code }}</span>
                                    </div>
                                </template>
                                <input
                                    v-if="can.edit"
                                    v-model="l.description"
                                    type="text"
                                    :placeholder="l.item_uuid ? 'note (optional)' : 'description (service, tooling, …)'"
                                    class="mt-1 h-7 w-full max-w-sm rounded border border-input bg-background px-2 text-xs"
                                />
                                <div v-else-if="l.description" class="text-xs">{{ l.description }}</div>
                                <div v-for="(f, k) in l.flags" :key="k" class="text-xs text-amber-700">⚠ {{ f }}</div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right text-xs text-muted-foreground">
                                <template v-if="l.po_line_id">{{ l.ordered }} / {{ l.received }} / {{ l.invoiced_before }} {{ l.unit }}</template>
                                <template v-else>not on PO</template>
                                <div v-if="l.po_price">PO price {{ l.po_price }}</div>
                            </td>
                            <td class="px-3 py-1.5 text-right">
                                <input
                                    v-model="l.quantity"
                                    type="number"
                                    min="0"
                                    step="any"
                                    :disabled="!can.edit"
                                    class="h-8 w-24 rounded border border-input bg-background px-2 text-right"
                                />
                            </td>
                            <td class="px-3 py-1.5 text-right">
                                <input
                                    v-model="l.unit_price"
                                    type="number"
                                    min="0"
                                    step="any"
                                    :disabled="!can.edit"
                                    :class="[
                                        'h-8 w-28 rounded border bg-background px-2 text-right',
                                        l.po_price && Number(l.unit_price) !== Number(l.po_price) ? 'border-amber-400' : 'border-input',
                                    ]"
                                />
                            </td>
                            <td class="px-3 py-1.5 text-right">
                                <input
                                    v-model="l.tax_rate"
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="any"
                                    :disabled="!can.edit || form.tax_mode === 'none'"
                                    class="h-8 w-16 rounded border border-input bg-background px-2 text-right"
                                />
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">{{ money(amount(l)) }}</td>
                            <td v-if="can.edit" class="px-1 py-1.5">
                                <button type="button" class="text-muted-foreground hover:text-red-600" title="Remove line" @click="form.lines.splice(i, 1)">
                                    <X class="size-4" />
                                </button>
                            </td>
                        </tr>
                        <tr v-if="!form.lines.length">
                            <td colspan="8" class="px-3 py-6 text-center text-muted-foreground">No lines.</td>
                        </tr>
                    </tbody>
                    <tfoot class="bg-muted/40">
                        <tr>
                            <td colspan="6" class="px-3 py-1.5 text-right">Subtotal</td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">{{ money(subtotal) }}</td>
                            <td v-if="can.edit"></td>
                        </tr>
                        <tr>
                            <td colspan="6" class="px-3 py-1.5 text-right">
                                {{ taxLabel }}<template v-if="form.tax_mode === 'cgst_sgst'"> ({{ money(tax / 2) }} + {{ money(tax / 2) }})</template>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">{{ money(tax) }}</td>
                            <td v-if="can.edit"></td>
                        </tr>
                        <tr>
                            <td colspan="6" class="px-3 py-1.5 text-right">Shipping / freight</td>
                            <td class="px-3 py-1.5 text-right">
                                <input
                                    v-model="form.shipping_cost"
                                    type="number"
                                    min="0"
                                    step="any"
                                    :disabled="!can.edit"
                                    class="h-8 w-28 rounded border border-input bg-background px-2 text-right"
                                />
                            </td>
                            <td v-if="can.edit"></td>
                        </tr>
                        <tr>
                            <td colspan="6" class="px-3 py-1.5 text-right">
                                <input
                                    v-model="form.other_label"
                                    type="text"
                                    placeholder="Other charges (bank charges, rounding, …)"
                                    :disabled="!can.edit"
                                    class="h-8 w-72 rounded border border-input bg-background px-2 text-right text-xs"
                                />
                            </td>
                            <td class="px-3 py-1.5 text-right">
                                <input
                                    v-model="form.other_charges"
                                    type="number"
                                    step="any"
                                    :disabled="!can.edit"
                                    class="h-8 w-28 rounded border border-input bg-background px-2 text-right"
                                />
                            </td>
                            <td v-if="can.edit"></td>
                        </tr>
                        <tr class="bg-muted/60 font-semibold">
                            <td colspan="6" class="px-3 py-2 text-right">Total</td>
                            <td class="whitespace-nowrap px-3 py-2 text-right">{{ form.currency_code }} {{ money(total) }}</td>
                            <td v-if="can.edit"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <template v-if="can.edit">
                <div class="flex flex-wrap items-center gap-2">
                    <div class="relative w-full max-w-md">
                        <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                        <input
                            v-model="q"
                            type="search"
                            placeholder="Add item line…"
                            class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                        />
                        <div v-if="found.length" class="absolute z-20 mt-1 max-h-80 w-full overflow-auto rounded-md border bg-popover shadow-lg">
                            <button v-for="i in found" :key="i.uuid" type="button" class="block w-full px-3 py-1.5 text-left text-sm hover:bg-accent" @click="addItem(i)">
                                <span class="font-medium">{{ i.part_number || i.code }}</span>
                                <span class="text-muted-foreground"> · {{ i.name }}</span>
                            </button>
                        </div>
                    </div>
                    <Button variant="outline" size="sm" @click="addText"><Plus /> Text line</Button>
                </div>
                <label class="grid max-w-3xl gap-1 text-sm">
                    Notes
                    <textarea v-model="form.notes" rows="2" class="w-full rounded-md border border-input bg-background px-2 py-1 text-sm"></textarea>
                </label>
                <div class="flex items-center gap-3">
                    <Button :disabled="form.processing || !form.isDirty" @click="save">Save</Button>
                    <span v-if="form.isDirty" class="text-sm text-amber-700">Unsaved changes</span>
                </div>
            </template>
            <div v-else-if="invoice.notes" class="rounded-lg border px-3 py-2 text-sm">{{ invoice.notes }}</div>

            <div class="grid gap-3 lg:grid-cols-2">
                <!-- payments -->
                <div class="space-y-2 rounded-xl border p-4">
                    <div class="flex items-baseline justify-between">
                        <h3 class="font-semibold">Payments</h3>
                        <span class="text-sm">
                            Paid {{ invoice.currency_code }} {{ money(Number(invoice.paid_amount)) }} ·
                            <b :class="balance > 0.005 ? 'text-amber-700' : 'text-green-700'">to pay {{ invoice.currency_code }} {{ money(balance) }}</b>
                        </span>
                    </div>
                    <table v-if="payments.length" class="w-full text-sm">
                        <tr v-for="(p, i) in payments" :key="i" class="border-b last:border-0">
                            <td class="py-1 pr-3">{{ date(p.paid_on) }}</td>
                            <td :class="['py-1 pr-3 text-right tabular-nums', Number(p.amount) < 0 ? 'text-destructive' : '']">{{ money(Number(p.amount)) }}</td>
                            <td class="py-1 pr-3 text-muted-foreground">{{ p.reference }} {{ p.note }}</td>
                            <td class="py-1 text-xs text-muted-foreground">{{ p.user }}</td>
                        </tr>
                    </table>
                    <p v-else class="text-sm text-muted-foreground">No payments yet.</p>
                    <div v-if="can.pay" class="flex flex-wrap items-end gap-2 border-t pt-2">
                        <label class="grid gap-1 text-xs">
                            Date
                            <input v-model="pay.paid_on" type="date" :class="toolbarSelectClass" />
                        </label>
                        <label class="grid gap-1 text-xs">
                            Amount <button type="button" class="text-left text-primary hover:underline" @click="payAll">(all)</button>
                            <input v-model="pay.amount" type="number" step="any" class="h-9 w-32 rounded-md border border-input bg-background px-2 text-right text-sm" />
                        </label>
                        <label class="grid flex-1 gap-1 text-xs">
                            Bank reference / UTR
                            <input v-model="pay.reference" type="text" :class="[toolbarSelectClass, 'w-full']" />
                        </label>
                        <Button size="sm" :disabled="pay.processing || !pay.amount" @click="addPayment">Add payment</Button>
                        <InputError class="w-full" :message="pay.errors.amount || (pay.errors as Record<string, string>).general" />
                        <p class="w-full text-xs text-muted-foreground">A wrong payment cannot be deleted: enter the same amount with a minus to reverse it.</p>
                    </div>
                </div>
                <!-- scans -->
                <div class="rounded-xl border p-4">
                    <Attachments
                        title="Invoice scan / PDF"
                        :files="files"
                        :upload-url="can.files ? route('purchase.invoices.files.store', invoice.uuid) : null"
                        :remove-url="can.files ? (f: string) => route('purchase.invoices.files.destroy', [invoice.uuid, f]) : null"
                        :file-url="(f: string) => route('purchase.invoices.file', f)"
                    />
                </div>
            </div>
        </div>
    </AppLayout>
</template>
