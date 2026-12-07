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
import { ArrowLeft, FileDown, FileSpreadsheet, FileText, Send, Trash2, X } from 'lucide-vue-next';
import { computed, watch } from 'vue';

interface Line {
    id: number;
    quantity: string;
    unit_price: string | null;
    is_selected: boolean;
    note: string | null;
    item_uuid: string;
    code: string;
    name: string;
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
    rfq: {
        uuid: string;
        number: string;
        status: string;
        currency_code: string;
        notes: string | null;
        version: number;
        created_at: string;
        sent_at: string | null;
        vendor: { id: number; name: string; country: string; email: string | null; phone: string | null; currency_code: string | null };
    };
    lines: Line[];
    statuses: Record<string, string>;
    currencies: string[];
    can: { edit: boolean; toPo: boolean; prices: boolean };
    po: { uuid: string; number: string }[];
}>();

const breadcrumbs = [
    { title: 'Purchase', href: '/purchase' },
    { title: 'RFQ List', href: '/purchase/rfqs' },
    { title: props.rfq.number, href: `/purchase/rfqs/${props.rfq.uuid}` },
];

const fromProps = () => ({
    version: props.rfq.version,
    currency_code: props.rfq.currency_code,
    notes: props.rfq.notes ?? '',
    lines: props.lines.map((l) => ({ ...l, unit_price: l.unit_price ?? '' })),
});
const form = useForm(fromProps());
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
    form.transform((d) => ({ ...d, lines: d.lines.map((l) => ({ id: l.id, quantity: l.quantity, unit_price: l.unit_price === '' ? null : l.unit_price, is_selected: l.is_selected, note: l.note })) }))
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
    if (confirm(`Add ${selectedCount.value} selected line(s) to a purchase order for ${props.rfq.vendor.name}? An open draft PO of this vendor in ${props.rfq.currency_code} gets them, otherwise a new PO is made.`))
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
                    </h2>
                    <div class="text-lg">{{ rfq.vendor.name }} <span class="text-sm text-muted-foreground">{{ rfq.vendor.country }}</span></div>
                    <div class="text-sm text-muted-foreground">
                        {{ rfq.vendor.email }} {{ rfq.vendor.phone }} · created {{ date(rfq.created_at) }}<span v-if="rfq.sent_at"> · sent {{ date(rfq.sent_at) }}</span>
                    </div>
                    <div v-if="po.length" class="text-sm">
                        In
                        <template v-for="(p, i) in po" :key="p.uuid"
                            ><span v-if="i">, </span><Link :href="route('purchase.pos.show', p.uuid)" class="text-primary hover:underline">{{ p.number }}</Link></template
                        >
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Button variant="outline" as-child>
                        <a :href="route('purchase.rfqs.print', rfq.uuid)" target="_blank" rel="noopener"><FileDown /> PDF</a>
                    </Button>
                    <Button variant="outline" as-child title="Excel file laid out like the PDF, with cells for the vendor's prices">
                        <a :href="route('purchase.rfqs.export', [rfq.uuid, 'xlsx'])"><FileSpreadsheet /> Excel</a>
                    </Button>
                    <!-- CSV for the BOM upload of online distributors -->
                    <select
                        class="h-9 rounded-md border border-input bg-background px-2 text-sm"
                        title="CSV for the parts list (BOM) upload of an online distributor"
                        @change="csvExport"
                    >
                        <option value="">CSV for…</option>
                        <option value="lcsc">LCSC</option>
                        <option value="element14">element14 / Farnell</option>
                    </select>
                    <template v-if="can.edit">
                        <Button v-if="rfq.status === 'draft'" variant="outline" @click="status('sent', 'Mark this RFQ as sent to the vendor?')"><Send /> Mark as sent</Button>
                        <Button v-else variant="ghost" @click="status('draft', 'Back to draft?')">Back to draft</Button>
                        <Button v-if="can.toPo" variant="secondary" :disabled="!selectedCount" @click="toPo"><FileText /> Add this RFQ to PO</Button>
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
                        <tr v-for="(l, i) in form.lines" :key="l.id" :class="['border-b', l.is_selected ? '' : 'bg-muted/50 text-muted-foreground']">
                            <td class="px-3 py-1.5">
                                <input v-model="l.is_selected" type="checkbox" class="size-4 accent-[hsl(var(--primary))]" :disabled="!can.edit" title="Goes to the PO" />
                            </td>
                            <td class="px-1 py-1.5">{{ i + 1 }}</td>
                            <td class="px-1 py-1">
                                <img v-if="l.thumb" :src="l.thumb" alt="" loading="lazy" class="size-9 rounded border object-cover" />
                                <div v-else class="size-9 rounded border bg-muted"></div>
                            </td>
                            <td class="px-3 py-1.5">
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
                                    <span class="text-xs">{{ l.unit }}</span>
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

            <div v-if="can.edit" class="flex items-center gap-3">
                <Button :disabled="form.processing || !form.isDirty" @click="save">Save</Button>
                <span v-if="form.isDirty" class="text-sm text-amber-700">Unsaved changes</span>
                <span v-if="rfq.status === 'sent'" class="text-sm text-muted-foreground">Entering prices marks the RFQ as quoted.</span>
            </div>
        </div>
    </AppLayout>
</template>
