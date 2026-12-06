<script setup lang="ts">
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { getJson, sendJson } from '@/lib/api';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { ArrowLeft, Ban, FileDown, ScanBarcode, Search, Truck, X } from 'lucide-vue-next';
import { computed, nextTick, reactive, ref, watch } from 'vue';

interface Line {
    id: number | null;
    quantity: string;
    note: string | null;
    item_uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    unit: string;
    serial_tracking: boolean;
    order_uuid: string | null;
    order_number: string | null;
    serials: number;
    stock: string;
}

const props = defineProps<{
    delivery: {
        uuid: string;
        number: string;
        status: string;
        version: number;
        address_id: number | null;
        delivery_date: string;
        carrier: string | null;
        tracking_no: string | null;
        customer_ref: string | null;
        notes: string | null;
        shipped_at: string | null;
        shipped_by: string | null;
        created_at: string;
        customer: { id: number; uuid: string; name: string; gstin: string | null };
        warehouse: string | null;
    };
    addresses: { id: number; label: string; address: string; city: string | null }[];
    lines: Line[];
    orders: { uuid: string; number: string; part_number: string | null; name: string; quantity: string }[];
    statuses: Record<string, string>;
    serialsRequired: boolean;
    can: { edit: boolean; ship: boolean; cancel: boolean };
}>();

const page = usePage();
const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: 'Delivery notes', href: '/sales/deliveries' },
    { title: props.delivery.number, href: `/sales/deliveries/${props.delivery.uuid}` },
];
const fromProps = () => ({
    version: props.delivery.version,
    address_id: props.delivery.address_id,
    delivery_date: props.delivery.delivery_date?.slice(0, 10) ?? '',
    carrier: props.delivery.carrier ?? '',
    tracking_no: props.delivery.tracking_no ?? '',
    customer_ref: props.delivery.customer_ref ?? '',
    notes: props.delivery.notes ?? '',
    lines: props.lines.map((l) => ({ ...l, note: l.note ?? '' })),
});
const form = useForm(fromProps());
watch(
    () => [props.delivery.version, props.lines],
    () => {
        form.defaults(fromProps());
        form.reset();
    },
);
const save = () =>
    form
        .transform((d) => ({
            ...d,
            lines: d.lines.map((l) => ({ id: l.id, item_uuid: l.item_uuid, order_uuid: l.order_uuid, quantity: l.quantity, note: l.note })),
        }))
        .put(route('sales.deliveries.update', props.delivery.uuid), { preserveScroll: true });

// --- add a line (product of an SO or any item, e.g. accessories) ---
const q = ref('');
const found = ref<{ uuid: string; code: string; name: string; part_number: string | null; unit_code: string; serial_tracking: boolean; stock: string }[]>([]);
let timer: ReturnType<typeof setTimeout> | undefined;
watch(q, (v) => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        found.value = v.trim().length >= 2 ? (await getJson<{ rows: typeof found.value }>(route('sales.deliveries.lookup'), { q: v })).rows : [];
    }, 250);
});
function addItem(i: (typeof found.value)[number]) {
    q.value = '';
    found.value = [];
    form.lines.push({
        id: null,
        quantity: '1',
        note: '',
        item_uuid: i.uuid,
        code: i.code,
        name: i.name,
        part_number: i.part_number,
        unit: i.unit_code,
        serial_tracking: !!i.serial_tracking,
        order_uuid: null,
        order_number: null,
        serials: 0,
        stock: i.stock,
    });
}

// --- serial numbers of a line ---
const openLine = ref<number | null>(null);
const lineSerials = ref<{ uuid: string; serial: string; wo: string | null }[]>([]);
const ser = reactive({ scan: '', list: '', from: '', to: '', wo: '', mode: 'scan' as 'scan' | 'list' | 'range' | 'wo', busy: false, message: '' });
const serErrors = ref<{ serial: string; error: string }[]>([]);
const scanInput = ref<HTMLInputElement | null>(null);
async function openSerials(l: Line) {
    if (form.isDirty) {
        alert('Save the delivery note first.');
        return;
    }
    if (!l.id) return;
    openLine.value = openLine.value === l.id ? null : l.id;
    serErrors.value = [];
    ser.message = '';
    if (openLine.value) {
        await loadSerials();
        await nextTick();
        scanInput.value?.focus();
    }
}
async function loadSerials() {
    if (!openLine.value) return;
    lineSerials.value = (await getJson<{ serials: typeof lineSerials.value }>(route('sales.deliveries.serials', [props.delivery.uuid, openLine.value]))).serials;
}
async function addSerials(body: Record<string, string>) {
    if (!openLine.value) return;
    ser.busy = true;
    try {
        const r = await sendJson<{ added: number; errors: { serial: string; error: string }[] }>(
            'POST',
            route('sales.deliveries.serials.add', [props.delivery.uuid, openLine.value]),
            body,
        );
        serErrors.value = r.errors;
        ser.message = `${r.added} added` + (r.errors.length ? `, ${r.errors.length} rejected` : '');
        await loadSerials();
        router.reload({ only: ['lines'], preserveScroll: true } as never);
    } catch (e) {
        ser.message = (e as Error).message;
    } finally {
        ser.busy = false;
    }
}
async function onScan() {
    const v = ser.scan.trim();
    if (!v) return;
    ser.scan = '';
    await addSerials({ text: v });
    await nextTick();
    scanInput.value?.focus();
}
async function removeSerial(s: { uuid: string; serial: string }) {
    if (!openLine.value) return;
    await sendJson('DELETE', route('sales.deliveries.serials.remove', [props.delivery.uuid, openLine.value, s.uuid]));
    await loadSerials();
    router.reload({ only: ['lines'], preserveScroll: true } as never);
}

function action(name: string, question: string) {
    if (form.isDirty && !confirm('There are unsaved changes. Continue without saving them?')) return;
    if (confirm(question)) router.post(route(`sales.deliveries.${name}`, props.delivery.uuid), { version: props.delivery.version }, { preserveScroll: true });
}
const problems = computed(() =>
    props.lines
        .filter((l) => (l.serials > 0 && l.serials !== Number(l.quantity)) || (props.serialsRequired && l.serial_tracking && l.serials === 0))
        .map((l) => `${l.part_number || l.code}: ${l.serials} of ${l.quantity} serial numbers`),
);
const dt = (v: string | null) => (v ? new Date(v).toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '');
const generalError = computed(() => (page.props.errors as Record<string, string>)?.general ?? (form.errors as Record<string, string>).general);
const statusClass: Record<string, string> = { draft: 'bg-muted text-foreground', shipped: 'bg-green-100 text-green-800', cancelled: 'bg-muted text-muted-foreground' };
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="delivery.number" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>

            <div class="flex flex-wrap items-start justify-between gap-3 rounded-xl border p-4">
                <div>
                    <Link :href="route('sales.deliveries.index')" class="mb-1 inline-flex items-center gap-1 text-xs text-muted-foreground hover:underline">
                        <ArrowLeft class="size-3" /> Delivery notes
                    </Link>
                    <h2 class="flex items-center gap-2 text-xl font-semibold">
                        {{ delivery.number }}
                        <span :class="['rounded-full px-2 py-0.5 text-xs font-medium', statusClass[delivery.status]]">{{ statuses[delivery.status] }}</span>
                    </h2>
                    <div class="text-lg">{{ delivery.customer.name }} <span class="text-sm text-muted-foreground">{{ delivery.customer.gstin }}</span></div>
                    <div class="text-xs text-muted-foreground">
                        From {{ delivery.warehouse }} · created {{ dt(delivery.created_at) }}
                        <template v-if="delivery.shipped_at"> · shipped {{ dt(delivery.shipped_at) }} by {{ delivery.shipped_by }}</template>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Button variant="outline" as-child>
                        <a :href="route('sales.deliveries.print', delivery.uuid)" target="_blank" rel="noopener"><FileDown /> PDF</a>
                    </Button>
                    <Button v-if="can.ship" @click="action('ship', 'Ship now? The goods are taken out of stock and the serial numbers are assigned to the customer.')">
                        <Truck /> Shipped
                    </Button>
                    <Button v-if="can.cancel" variant="ghost" @click="action('cancel', 'Cancel this delivery note?')"><Ban /> Cancel</Button>
                </div>
            </div>

            <div v-if="can.ship && problems.length" class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                <div v-for="(p, i) in problems" :key="i">{{ p }}</div>
            </div>
            <InputError :message="generalError" />

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-8 px-2 py-2">#</th>
                            <th class="px-3 py-2">Product</th>
                            <th class="px-3 py-2">Sales order</th>
                            <th class="px-3 py-2 text-right">In stock</th>
                            <th class="w-32 px-3 py-2 text-right">Quantity</th>
                            <th class="px-3 py-2">Serial numbers</th>
                            <th v-if="can.edit" class="w-10"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="(l, i) in form.lines" :key="l.id ?? `n${i}`">
                            <tr class="border-b align-top">
                                <td class="px-2 py-1.5 text-muted-foreground">{{ i + 1 }}</td>
                                <td class="px-3 py-1.5">
                                    <div class="font-medium">{{ l.part_number || l.name }}<CopyText :text="l.part_number" /></div>
                                    <div class="text-xs text-muted-foreground">{{ l.part_number ? l.name : '' }} · <span class="font-mono">{{ l.code }}</span></div>
                                    <input
                                        v-if="can.edit"
                                        v-model="l.note"
                                        type="text"
                                        placeholder="note"
                                        class="mt-1 h-7 w-full max-w-sm rounded border border-input bg-background px-2 text-xs"
                                    />
                                    <div v-else-if="l.note" class="text-xs">{{ l.note }}</div>
                                </td>
                                <td class="px-3 py-1.5 text-xs">
                                    <select v-if="can.edit" v-model="l.order_uuid" class="h-8 rounded border border-input bg-background px-1 text-xs">
                                        <option :value="null">—</option>
                                        <option v-for="o in orders" :key="o.uuid" :value="o.uuid">{{ o.number }} · {{ o.part_number }}</option>
                                    </select>
                                    <span v-else class="font-mono">{{ l.order_number }}</span>
                                </td>
                                <td :class="['px-3 py-1.5 text-right', Number(l.stock) < Number(l.quantity) && delivery.status === 'draft' ? 'text-destructive' : 'text-muted-foreground']">
                                    {{ l.stock }}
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
                                    <span class="ml-1 text-xs">{{ l.unit }}</span>
                                </td>
                                <td class="px-3 py-1.5">
                                    <button
                                        v-if="l.id && (l.serial_tracking || l.serials)"
                                        type="button"
                                        :class="[
                                            'inline-flex items-center gap-1 rounded-md border px-2 py-1 text-xs hover:bg-accent',
                                            l.serials === Number(l.quantity) ? 'border-green-400 text-green-800' : 'border-amber-400 text-amber-800',
                                        ]"
                                        @click="openSerials(l)"
                                    >
                                        <ScanBarcode class="size-3.5" /> {{ l.serials }} / {{ l.quantity }}
                                    </button>
                                    <span v-else-if="!l.serial_tracking" class="text-xs text-muted-foreground">no serial numbers</span>
                                    <span v-else class="text-xs text-muted-foreground">save first</span>
                                </td>
                                <td v-if="can.edit" class="px-1 py-1.5">
                                    <button type="button" class="text-muted-foreground hover:text-red-600" title="Remove line" @click="form.lines.splice(i, 1)">
                                        <X class="size-4" />
                                    </button>
                                </td>
                            </tr>
                            <tr v-if="openLine === l.id" class="border-b bg-muted/30">
                                <td></td>
                                <td :colspan="can.edit ? 6 : 5" class="space-y-2 px-3 py-3">
                                    <template v-if="can.edit">
                                        <div class="flex flex-wrap gap-1">
                                            <button
                                                v-for="(label, m) in { scan: 'Scan', list: 'Type / paste', range: 'Range', wo: 'Whole WO batch' }"
                                                :key="m"
                                                type="button"
                                                :class="[
                                                    'rounded-md px-3 py-1 text-sm',
                                                    ser.mode === m ? 'bg-primary text-primary-foreground' : 'bg-background text-muted-foreground hover:bg-accent',
                                                ]"
                                                @click="ser.mode = m as 'scan' | 'list' | 'range' | 'wo'"
                                            >
                                                {{ label }}
                                            </button>
                                        </div>
                                        <input
                                            v-if="ser.mode === 'scan'"
                                            :ref="(el) => (scanInput = el as HTMLInputElement | null)"
                                            v-model="ser.scan"
                                            type="text"
                                            autocomplete="off"
                                            placeholder="Scan the QR codes on the boxes one after another…"
                                            class="h-10 w-full max-w-lg rounded-md border-2 border-primary/50 bg-background px-3 font-mono"
                                            @keydown.enter.prevent="onScan"
                                        />
                                        <div v-else-if="ser.mode === 'list'" class="space-y-1">
                                            <textarea
                                                v-model="ser.list"
                                                rows="4"
                                                placeholder="One number per line"
                                                class="w-full max-w-lg rounded-md border border-input bg-background px-2 py-1 font-mono text-sm"
                                            ></textarea>
                                            <Button size="sm" :disabled="ser.busy || !ser.list.trim()" @click="addSerials({ text: ser.list }).then(() => (ser.list = ''))">Add</Button>
                                        </div>
                                        <div v-else-if="ser.mode === 'range'" class="flex flex-wrap items-end gap-2">
                                            <input v-model="ser.from" placeholder="from" class="h-9 w-60 rounded-md border border-input bg-background px-2 font-mono text-sm" />
                                            <input v-model="ser.to" placeholder="to" class="h-9 w-60 rounded-md border border-input bg-background px-2 font-mono text-sm" />
                                            <Button size="sm" :disabled="ser.busy || !ser.from.trim()" @click="addSerials({ from: ser.from, to: ser.to })">Add range</Button>
                                        </div>
                                        <div v-else class="flex flex-wrap items-end gap-2">
                                            <input
                                                v-model="ser.wo"
                                                placeholder="WO/26-27/0001"
                                                class="h-9 w-60 rounded-md border border-input bg-background px-2 font-mono text-sm"
                                            />
                                            <Button size="sm" :disabled="ser.busy || !ser.wo.trim()" @click="addSerials({ wo: ser.wo })">Add all free numbers of this WO</Button>
                                            <span class="text-xs text-muted-foreground">up to the quantity of the line</span>
                                        </div>
                                        <p v-if="ser.message" class="text-sm">{{ ser.message }}</p>
                                        <ul v-if="serErrors.length" class="max-h-32 overflow-auto rounded border border-destructive/40 bg-destructive/5 px-3 py-1 text-xs">
                                            <li v-for="(e, k) in serErrors" :key="k"><span class="font-mono">{{ e.serial }}</span> – {{ e.error }}</li>
                                        </ul>
                                    </template>
                                    <div class="flex max-h-48 flex-wrap gap-1 overflow-auto">
                                        <span v-for="s in lineSerials" :key="s.uuid" class="inline-flex items-center gap-1 rounded border bg-background px-2 py-0.5 font-mono text-xs">
                                            {{ s.serial }}
                                            <button v-if="can.edit" type="button" class="text-muted-foreground hover:text-red-600" @click="removeSerial(s)">
                                                <X class="size-3" />
                                            </button>
                                        </span>
                                        <span v-if="!lineSerials.length" class="text-xs text-muted-foreground">No serial numbers yet.</span>
                                    </div>
                                </td>
                            </tr>
                        </template>
                        <tr v-if="!form.lines.length">
                            <td colspan="7" class="px-3 py-6 text-center text-muted-foreground">No lines.</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="can.edit" class="relative max-w-xl">
                <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                <input
                    v-model="q"
                    type="search"
                    placeholder="Add product or accessory: code, name, part number…"
                    class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                />
                <div v-if="found.length" class="absolute z-20 mt-1 max-h-80 w-full overflow-auto rounded-md border bg-popover shadow-lg">
                    <button v-for="i in found" :key="i.uuid" type="button" class="block w-full px-3 py-1.5 text-left text-sm hover:bg-accent" @click="addItem(i)">
                        <span class="font-medium">{{ i.part_number || i.code }}</span>
                        <span class="text-muted-foreground"> · {{ i.name }} · stock {{ i.stock }}</span>
                    </button>
                </div>
            </div>

            <div class="grid gap-3 rounded-xl border p-4 md:grid-cols-4">
                <label class="grid gap-1 text-sm md:col-span-2">
                    Delivery address
                    <select v-model="form.address_id" :disabled="!can.edit" :class="[toolbarSelectClass, 'w-full']">
                        <option :value="null">Billing address</option>
                        <option v-for="a in addresses" :key="a.id" :value="a.id">{{ a.label }} – {{ a.address }} {{ a.city }}</option>
                    </select>
                </label>
                <label class="grid gap-1 text-sm">
                    Delivery date
                    <input v-model="form.delivery_date" type="date" :disabled="!can.edit" :class="[toolbarSelectClass, 'w-full']" />
                </label>
                <label class="grid gap-1 text-sm">
                    Customer's ref. (PO)
                    <input v-model="form.customer_ref" type="text" :disabled="!can.edit" :class="[toolbarSelectClass, 'w-full']" />
                </label>
                <label class="grid gap-1 text-sm">
                    Carrier
                    <input v-model="form.carrier" type="text" :disabled="!can.edit" :class="[toolbarSelectClass, 'w-full']" />
                </label>
                <label class="grid gap-1 text-sm">
                    Tracking / AWB no.
                    <input v-model="form.tracking_no" type="text" :disabled="!can.edit" :class="[toolbarSelectClass, 'w-full']" />
                </label>
                <label class="grid gap-1 text-sm md:col-span-2">
                    Notes (printed)
                    <input v-model="form.notes" type="text" :disabled="!can.edit" :class="[toolbarSelectClass, 'w-full']" />
                </label>
            </div>

            <div v-if="can.edit" class="flex items-center gap-3">
                <Button :disabled="form.processing || !form.isDirty" @click="save">Save</Button>
                <span v-if="form.isDirty" class="text-sm text-amber-700">Unsaved changes – save before scanning serial numbers</span>
            </div>
        </div>
    </AppLayout>
</template>
