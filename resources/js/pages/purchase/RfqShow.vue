<script setup lang="ts">
import DecimalInput from '@/components/erp/DecimalInput.vue';
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import PurchaseTabs from '@/layouts/purchase/PurchaseTabs.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import DocMails from '@/components/purchase/DocMails.vue';
import SendMailDialog from '@/components/purchase/SendMailDialog.vue';
import { ArrowLeft, FileDown, FileSpreadsheet, FileText, Plus, Send, FileUp, ShoppingCart, Trash2, UserPlus, X } from 'lucide-vue-next';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { sendForm } from '@/lib/api';
import { computed, ref, watch } from 'vue';

interface Line {
    id: number | null;
    quantity: string;
    unit_price: string | null;
    is_selected: boolean;
    note: string | null;
    item_uuid: string | null;
    code: string | null;
    // custom RFQ: a text line
    description: string | null;
    name: string;
    part_number: string | null;
    unit: string;
    pack_quantity: string | null;
    manufacturer: string | null;
    shortage: string | null;
    needed_quantity: string | null;
    outdated: boolean;
    moq: string | null;
    supplier_part_number: string | null;
    thumb: string | null;
}

const props = defineProps<{
    rfq: {
        uuid: string;
        number: string;
        status: string;
        currency_code: string;
        notes: string | null;
        version: number;
        created_at: string;
        sent_at: string | null;
        vendor: { id: number; name: string; country: string; email: string | null; phone: string | null; currency_code: string | null } | null;
        custom_kind: 'goods' | 'service' | null;
        request: { number: string; needed_by: string | null; note: string | null; created_at: string; requested_by: string | null } | null;
    };
    vendors: { id: number; name: string; currency_code: string | null }[];
    lines: Line[];
    statuses: Record<string, string>;
    currencies: string[];
    can: { edit: boolean; toPo: boolean; prices: boolean; createVendor: boolean };
    mails: any[];
    mailState: { checked_at: string | null; error: string | null; ready: boolean };
    po: { uuid: string; number: string }[];
}>();

const breadcrumbs = [
    { title: 'Purchase', href: '/purchase' },
    { title: 'RFQ List', href: '/purchase/rfqs' },
    { title: props.rfq.number, href: `/purchase/rfqs/${props.rfq.uuid}` },
];

const custom = !!props.rfq.custom_kind;
const fromProps = () => ({
    version: props.rfq.version,
    currency_code: props.rfq.currency_code,
    notes: props.rfq.notes ?? '',
    supplier_id: props.rfq.vendor?.id ?? null,
    lines: props.lines.map((l) => ({ ...l, unit_price: l.unit_price ?? '', description: l.description ?? '' })),
});
const form = useForm(fromProps());
// custom RFQ: the vendor is chosen here (also a new one: Vendors → back here with it chosen)
const vendorEditable = computed(() => custom && props.can.edit && (props.rfq.status === 'draft' || !props.rfq.vendor));
watch(
    () => form.supplier_id,
    (id) => {
        const v = props.vendors.find((x) => x.id === id);
        if (v?.currency_code && id !== (props.rfq.vendor?.id ?? null)) form.currency_code = v.currency_code;
    },
);
function addLine() {
    form.lines.push({
        id: null, quantity: '1', unit_price: '', is_selected: true, note: null, item_uuid: null, code: null, description: '', name: '', part_number: null, unit: '',
        pack_quantity: null, manufacturer: null, shortage: null, needed_quantity: null, outdated: false, moq: null, supplier_part_number: null, thumb: null,
    });
}
/** RE-RFQ quantity: the shortage now, at least the vendor's MOQ */
const maxQty = (l: Line) => String(Math.max(Number(l.shortage ?? 0), Number(l.moq ?? 0)));
// after saving / changing the status the page gets the new version: start from it
watch(
    () => props.rfq.version,
    () => {
        form.defaults(fromProps());
        form.reset();
    },
);

const n = (v: string | number | null) => (v === null || v === '' ? 0 : Number(v));
const ext = (l: { quantity: string; unit_price: string | null }) => (l.unit_price === '' || l.unit_price === null ? null : n(l.quantity) * n(l.unit_price));
const money = (v: number) => v.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 4 });
const totalSelected = computed(() => form.lines.filter((l) => l.is_selected).reduce((s, l) => s + (ext(l) ?? 0), 0));
const selectedCount = computed(() => form.lines.filter((l) => l.is_selected).length);
const missingPrice = computed(() => form.lines.filter((l) => l.is_selected && (l.unit_price === '' || l.unit_price === null)).length);

function save() {
    form.transform((d) => ({
        ...d,
        lines: d.lines.map((l) => ({
            id: l.id,
            quantity: l.quantity,
            unit_price: l.unit_price === '' ? null : l.unit_price,
            is_selected: l.is_selected,
            note: l.note,
            ...(custom ? { description: l.description, unit: l.unit } : {}),
        })),
    }))
        .put(route('purchase.rfqs.update', props.rfq.uuid), { preserveScroll: true });
}
function removeLine(i: number) {
    form.lines.splice(i, 1);
}
function setAll(on: boolean) {
    form.lines.forEach((l) => (l.is_selected = on));
}
function status(s: string, question: string) {
    if (form.isDirty && !confirm('There are unsaved changes. Continue without saving them?')) return;
    if (confirm(question)) router.post(route('purchase.rfqs.status', props.rfq.uuid), { status: s, version: props.rfq.version }, { preserveScroll: true });
}
function toPo() {
    if (form.isDirty) {
        alert('Save the RFQ first (prices and selection).');
        return;
    }
    if (missingPrice.value) {
        alert(`${missingPrice.value} selected line(s) have no price. Enter the quoted prices or untick them.`);
        return;
    }
    if (!props.rfq.vendor) {
        alert('Choose the vendor first (and save).');
        return;
    }
    const question = custom
        ? `Create a custom PO for ${props.rfq.vendor.name} with ${selectedCount.value} selected line(s)?`
        : `Add ${selectedCount.value} selected line(s) to a purchase order for ${props.rfq.vendor.name}? An open draft PO of this vendor in ${props.rfq.currency_code} gets them, otherwise a new PO is made.`;
    if (confirm(question))
        router.post(route('purchase.rfqs.to-po', props.rfq.uuid), { version: props.rfq.version });
}
function destroy() {
    if (confirm(`Delete the draft ${props.rfq.number}?`)) router.delete(route('purchase.rfqs.destroy', props.rfq.uuid));
}
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const statusClass: Record<string, string> = {
    draft: 'bg-muted text-foreground',
    sent: 'bg-amber-100 text-amber-800',
    quoted: 'bg-blue-100 text-blue-800',
    converted: 'bg-green-100 text-green-800',
    cancelled: 'bg-muted text-muted-foreground',
};
// --- vendor web-shop cart back into the RFQ ---------------------------------------
interface CartLine {
    id: number;
    code: string;
    name: string;
    part_number: string | null;
    unit: string;
    rfq_quantity: string;
    in_cart: boolean;
    quantity: string | null;
    price: string | null;
    vendor_no: string | null;
}
const cartOpen = ref(false);
const cartFile = ref<File | null>(null);
const cart = ref<{ lines: CartLine[]; extra: { line: number; vendor_no: string; mpn: string; quantity: number | null }[]; currency: string | null; rfq_currency: string } | null>(
    null,
);
const cartCurrency = ref('');
const cartPo = ref(true);
const cartBusy = ref(false);
const cartError = ref<string | null>(null);
async function cartPick(e: Event) {
    cartFile.value = (e.target as HTMLInputElement).files?.[0] ?? null;
    cart.value = null;
    cartError.value = null;
    if (!cartFile.value) return;
    cartBusy.value = true;
    try {
        const f = new FormData();
        f.append('file', cartFile.value);
        cart.value = await sendForm(route('purchase.rfqs.cart.preview', props.rfq.uuid), f);
        cartCurrency.value = cart.value!.currency ?? cart.value!.rfq_currency;
    } catch (err) {
        cartError.value = (err as Error).message;
    } finally {
        cartBusy.value = false;
    }
}
function cartImport() {
    if (!cartFile.value) return;
    cartBusy.value = true;
    router.post(
        route('purchase.rfqs.cart.import', props.rfq.uuid),
        { file: cartFile.value, currency_code: cartCurrency.value, create_po: cartPo.value },
        {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => (cartOpen.value = false),
            onError: (e) => (cartError.value = Object.values(e)[0] ?? 'Not imported.'),
            onFinish: () => (cartBusy.value = false),
        },
    );
}
const cartFound = computed(() => cart.value?.lines.filter((l) => l.in_cart).length ?? 0);

function csvExport(e: Event) {
    const el = e.target as HTMLSelectElement;
    if (el.value) window.location.href = route('purchase.rfqs.export', [props.rfq.uuid, el.value]);
    el.value = '';
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="rfq.number" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><PurchaseTabs /></div>

            <div class="flex flex-wrap items-start justify-between gap-3 rounded-xl border p-4">
                <div>
                    <Link :href="route('purchase.rfqs.index')" class="mb-1 inline-flex items-center gap-1 text-xs text-muted-foreground hover:underline">
                        <ArrowLeft class="size-3" /> RFQ list
                    </Link>
                    <h2 class="flex items-center gap-2 text-xl font-semibold">
                        {{ rfq.number }}
                        <span :class="['rounded-full px-2 py-0.5 text-xs font-medium', statusClass[rfq.status]]">{{ statuses[rfq.status] }}</span>
                        <span v-if="rfq.custom_kind" class="rounded bg-violet-600 px-1.5 py-0.5 text-xs font-semibold uppercase text-white">custom · {{ rfq.custom_kind }}</span>
                    </h2>
                    <div v-if="vendorEditable" class="mt-1 flex flex-wrap items-center gap-2">
                        <select v-model="form.supplier_id" :class="[toolbarSelectClass, 'w-72', !form.supplier_id ? 'border-violet-500 ring-2 ring-violet-300' : '']">
                            <option :value="null">— choose the vendor —</option>
                            <option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option>
                        </select>
                        <Button v-if="can.createVendor" variant="outline" size="sm" as-child title="Add a new vendor and come back here with it chosen">
                            <Link :href="route('purchase.vendors.index', { new: 1, for_rfq: rfq.uuid })"><UserPlus /> Create vendor</Link>
                        </Button>
                        <span v-if="form.supplier_id !== (rfq.vendor?.id ?? null)" class="text-xs text-amber-700">Save to keep the vendor</span>
                        <InputError :message="form.errors.supplier_id" />
                    </div>
                    <div v-else-if="rfq.vendor" class="text-lg">{{ rfq.vendor.name }} <span class="text-sm text-muted-foreground">{{ rfq.vendor.country }}</span></div>
                    <div v-else class="text-lg text-violet-700">No vendor yet</div>
                    <div class="text-sm text-muted-foreground">
                        <template v-if="rfq.vendor">{{ rfq.vendor.email }} {{ rfq.vendor.phone }} · </template>created {{ date(rfq.created_at) }}<span v-if="rfq.sent_at">
                            · sent {{ date(rfq.sent_at) }}</span
                        >
                    </div>
                    <div v-if="rfq.request" class="mt-1 rounded-md bg-violet-50 px-2 py-1 text-sm dark:bg-violet-950/30">
                        Custom request <b>{{ rfq.request.number }}</b> by {{ rfq.request.requested_by }} {{ date(rfq.request.created_at) }}
                        <span v-if="rfq.request.needed_by"> · needed by {{ date(rfq.request.needed_by) }}</span>
                        <span v-if="rfq.request.note" class="text-muted-foreground"> · {{ rfq.request.note }}</span>
                    </div>
                    <div v-if="po.length" class="text-sm">
                        In
                        <template v-for="(p, i) in po" :key="p.uuid"
                            ><span v-if="i">, </span><Link :href="route('purchase.pos.show', p.uuid)" class="text-primary hover:underline">{{ p.number }}</Link></template
                        >
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <template v-if="rfq.vendor">
                        <Button variant="outline" as-child>
                            <a :href="route('purchase.rfqs.print', rfq.uuid)" target="_blank" rel="noopener"><FileDown /> PDF</a>
                        </Button>
                        <Button variant="outline" as-child title="Excel file laid out like the PDF, with cells for the vendor's prices">
                            <a :href="route('purchase.rfqs.export', [rfq.uuid, 'xlsx'])"><FileSpreadsheet /> Excel</a>
                        </Button>
                    </template>
                    <!-- CSV for the BOM upload of online distributors -->
                    <select
                        v-if="!custom"
                        class="h-9 rounded-md border border-input bg-background px-2 text-sm"
                        title="CSV for the parts list (BOM) upload of an online distributor"
                        @change="csvExport"
                    >
                        <option value="">CSV for…</option>
                        <option value="lcsc">LCSC</option>
                        <option value="element14">element14 / Farnell</option>
                    </select>
                    <SendMailDialog v-if="can.edit && rfq.status !== 'cancelled' && rfq.vendor" type="rfq" :uuid="rfq.uuid" :number="rfq.number" />
                    <template v-if="can.edit">
                        <Button
                            v-if="!custom"
                            variant="outline"
                            title="Import the cart exported from the vendor's web shop: prices, quantities, what was ordered"
                            @click="cartOpen = true"
                        >
                            <ShoppingCart /> Import cart
                        </Button>
                        <Button v-if="rfq.status === 'draft'" variant="outline" :disabled="!rfq.vendor" @click="status('sent', 'Mark this RFQ as sent to the vendor?')"><Send /> Mark as sent</Button>
                        <Button v-else variant="ghost" @click="status('draft', 'Back to draft?')">Back to draft</Button>
                        <Button v-if="can.toPo" variant="secondary" :disabled="!selectedCount || !rfq.vendor" @click="toPo"><FileText /> {{ custom ? 'Create custom PO' : 'Add this RFQ to PO' }}</Button>
                        <Button v-if="rfq.status === 'draft'" variant="ghost" size="icon" title="Delete draft" @click="destroy"><Trash2 /></Button>
                        <Button v-else variant="ghost" @click="status('cancelled', 'Cancel this RFQ?')">Cancel RFQ</Button>
                    </template>
                </div>
            </div>

            <InputError :message="(form.errors as Record<string, string>).general" />

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-10 px-3 py-2">
                                <input
                                    type="checkbox"
                                    class="size-4 accent-[hsl(var(--primary))]"
                                    :checked="selectedCount === form.lines.length && form.lines.length > 0"
                                    :disabled="!can.edit"
                                    title="Select all for the PO"
                                    @change="setAll(($event.target as HTMLInputElement).checked)"
                                />
                            </th>
                            <th class="w-8 px-1 py-2">#</th>
                            <th class="w-12 px-1 py-2">Photo</th>
                            <th class="px-3 py-2">Product</th>
                            <th class="px-3 py-2">Manufacturer</th>
                            <th class="px-3 py-2 text-right">Shortage</th>
                            <th class="px-3 py-2 text-right">Package / MOQ</th>
                            <th class="w-32 px-3 py-2 text-right">Quantity</th>
                            <th v-if="can.prices" class="w-36 px-3 py-2 text-right" title="Price from the vendor's answer – not printed on the RFQ">Quoted price {{ form.currency_code }}</th>
                            <th v-if="can.prices" class="w-32 px-3 py-2 text-right">Ext. price</th>
                            <th class="w-10 px-1 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="(l, i) in form.lines"
                            :key="l.id ?? `new-${i}`"
                            :class="['border-b', l.outdated ? 'bg-red-50 dark:bg-red-950/30' : l.is_selected ? '' : 'bg-muted/50 text-muted-foreground']"
                        >
                            <td class="px-3 py-1.5">
                                <input v-model="l.is_selected" type="checkbox" class="size-4 accent-[hsl(var(--primary))]" :disabled="!can.edit" title="Goes to the PO" />
                            </td>
                            <td class="px-1 py-1.5">{{ i + 1 }}</td>
                            <td class="px-1 py-1">
                                <div v-if="custom" class="flex size-9 items-center justify-center rounded border border-violet-300 bg-violet-100 text-[9px] font-bold uppercase text-violet-800">
                                    {{ rfq.custom_kind === 'service' ? 'SERV' : 'GOODS' }}
                                </div>
                                <img v-else-if="l.thumb" :src="l.thumb" alt="" loading="lazy" class="size-9 rounded border object-cover" />
                                <div v-else class="size-9 rounded border bg-muted"></div>
                            </td>
                            <td v-if="custom" class="min-w-72 px-3 py-1.5">
                                <textarea
                                    v-model="l.description"
                                    rows="2"
                                    maxlength="1000"
                                    :disabled="!can.edit"
                                    class="w-full rounded border border-input bg-background px-2 py-1 text-sm"
                                ></textarea>
                                <InputError :message="(form.errors as Record<string, string>)[`lines.${i}.description`]" />
                            </td>
                            <td v-else class="px-3 py-1.5">
                                <div class="font-medium">{{ l.part_number || l.name }}<CopyText :text="l.part_number" /></div>
                                <div class="text-xs text-muted-foreground">
                                    {{ l.part_number ? l.name : '' }} · <span class="font-mono">{{ l.code }}</span>
                                    <span v-if="l.supplier_part_number"> · vendor no. {{ l.supplier_part_number }}</span>
                                </div>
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
                                    <input
                                        v-if="custom"
                                        v-model="l.unit"
                                        type="text"
                                        maxlength="20"
                                        placeholder="unit"
                                        :disabled="!can.edit"
                                        class="h-8 w-16 rounded border border-input bg-background px-1 text-xs"
                                    />
                                    <span v-else class="text-xs">{{ l.unit }}</span>
                                </div>
                                <!-- RE-RFQ: more is needed now than when the RFQ was made -->
                                <div v-if="l.outdated" class="mt-0.5 text-right text-[11px] font-medium text-red-700">
                                    ! needed now {{ l.shortage }} – previous RFQ for {{ l.needed_quantity }}
                                    <button v-if="can.edit" type="button" class="ml-1 underline" @click="l.quantity = maxQty(l)">use {{ maxQty(l) }}</button>
                                </div>
                            </td>
                            <td v-if="can.prices" class="px-3 py-1.5 text-right">
                                <DecimalInput
                                    v-model="l.unit_price"
                                    placeholder="price"
                                    :disabled="!can.edit"
                                    class="h-8 w-28 rounded border border-input bg-background px-2 text-right"
                                />
                            </td>
                            <td v-if="can.prices" class="whitespace-nowrap px-3 py-1.5 text-right">{{ ext(l) === null ? '' : money(ext(l)!) }}</td>
                            <td class="px-1 py-1.5">
                                <button v-if="can.edit" type="button" class="text-muted-foreground hover:text-red-600" title="Remove from RFQ" @click="removeLine(i)">
                                    <X class="size-4" />
                                </button>
                            </td>
                        </tr>
                        <tr v-if="!form.lines.length">
                            <td colspan="11" class="px-3 py-6 text-center text-muted-foreground">No items.</td>
                        </tr>
                        <tr v-if="custom && can.edit">
                            <td colspan="11" class="px-3 py-2">
                                <Button size="sm" variant="outline" @click="addLine"><Plus /> Add line</Button>
                            </td>
                        </tr>
                    </tbody>
                    <tfoot v-if="can.prices">
                        <tr class="bg-muted/60 font-semibold">
                            <td colspan="7" class="px-3 py-2">
                                {{ selectedCount }} of {{ form.lines.length }} selected for the PO
                                <span v-if="missingPrice" class="font-normal text-amber-700"> · {{ missingPrice }} without price</span>
                            </td>
                            <td colspan="2" class="px-3 py-2 text-right">Total selected</td>
                            <td class="whitespace-nowrap px-3 py-2 text-right">{{ form.currency_code }} {{ money(totalSelected) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <div class="grid gap-3 rounded-xl border p-4 md:grid-cols-[200px_1fr]">
                <div class="space-y-1">
                    <label class="text-sm font-medium">Currency</label>
                    <select v-model="form.currency_code" :class="[toolbarSelectClass, 'w-full']" :disabled="!can.edit">
                        <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
                    </select>
                </div>
                <div class="space-y-1">
                    <label class="text-sm font-medium">Notes (printed on the RFQ)</label>
                    <textarea
                        v-model="form.notes"
                        rows="3"
                        :disabled="!can.edit"
                        class="w-full rounded-md border border-input bg-background px-2 py-1 text-sm"
                    ></textarea>
                </div>
            </div>

            <DocMails :mails="mails" :state="mailState" />

            <div v-if="can.edit" class="flex items-center gap-3">
                <Button :disabled="form.processing || !form.isDirty" @click="save">Save</Button>
                <span v-if="form.isDirty" class="text-sm text-amber-700">Unsaved changes</span>
                <span v-if="rfq.status === 'sent'" class="text-sm text-muted-foreground">Entering prices marks the RFQ as quoted.</span>
            </div>
        </div>
        <Dialog :open="cartOpen" @update:open="(v: boolean) => (cartOpen = v)">
            <DialogContent class="sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>Import the vendor's cart</DialogTitle>
                    <DialogDescription>
                        Export the cart from the vendor's web shop (CSV) after ordering. Lines in the cart get the cart quantity and price; lines not in
                        the cart are unticked (not ordered from {{ rfq.vendor?.name }}). Matched by our code (Customer #), the vendor part number or MPN.
                    </DialogDescription>
                </DialogHeader>
                <label class="inline-flex w-fit cursor-pointer items-center gap-2 rounded-md border px-3 py-2 text-sm hover:bg-muted">
                    <FileUp class="size-4" /> {{ cartFile ? cartFile.name : 'Choose the cart CSV…' }}
                    <input type="file" accept=".csv,text/csv" class="hidden" @change="cartPick" />
                </label>
                <p v-if="cartError" class="text-sm text-red-600">{{ cartError }}</p>
                <template v-if="cart">
                    <div class="max-h-[45vh] overflow-auto rounded-lg border">
                        <table class="w-full text-sm">
                            <thead class="bg-muted text-xs uppercase text-muted-foreground">
                                <tr>
                                    <th class="px-2 py-1.5 text-left">RFQ line</th>
                                    <th class="px-2 py-1.5 text-right">RFQ qty</th>
                                    <th class="px-2 py-1.5 text-right">Cart qty</th>
                                    <th class="px-2 py-1.5 text-right">Price ({{ cartCurrency }})</th>
                                    <th class="px-2 py-1.5 text-left">Vendor no.</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="l in cart.lines" :key="l.id" :class="['border-t', l.in_cart ? '' : 'bg-muted/50 text-muted-foreground']">
                                    <td class="px-2 py-1">
                                        {{ l.part_number || l.name }} <span class="font-mono text-[11px] text-muted-foreground">{{ l.code }}</span>
                                        <span v-if="!l.in_cart" class="ml-1 text-xs">– not in the cart, will be unticked</span>
                                    </td>
                                    <td class="px-2 py-1 text-right">{{ l.rfq_quantity }}</td>
                                    <td :class="['px-2 py-1 text-right', l.in_cart && Number(l.quantity) !== Number(l.rfq_quantity) ? 'font-semibold text-amber-700' : '']">
                                        {{ l.quantity ?? '' }}
                                    </td>
                                    <td class="px-2 py-1 text-right">{{ l.price ?? '' }}</td>
                                    <td class="px-2 py-1 font-mono text-xs">{{ l.vendor_no ?? '' }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-if="cart.extra.length" class="text-xs text-amber-700">
                        {{ cart.extra.length }} cart line(s) are not in this RFQ and are skipped:
                        {{ cart.extra.map((x) => x.mpn || x.vendor_no).join(', ') }}
                    </p>
                    <div class="flex flex-wrap items-center gap-4 text-sm">
                        <label class="flex items-center gap-2">
                            Currency of the prices
                            <select v-model="cartCurrency" class="h-8 rounded-md border border-input bg-background px-2 text-sm">
                                <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
                            </select>
                        </label>
                        <label v-if="can.toPo" class="flex items-center gap-2">
                            <input v-model="cartPo" type="checkbox" class="size-4" /> Create the PO now – ordered online (not sent to the vendor)
                        </label>
                    </div>
                </template>
                <DialogFooter>
                    <Button variant="ghost" @click="cartOpen = false">Cancel</Button>
                    <Button :disabled="cartBusy || !cart || !cartFound" @click="cartImport">
                        Import {{ cartFound }} line(s){{ cartPo && can.toPo ? ' + PO' : '' }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
