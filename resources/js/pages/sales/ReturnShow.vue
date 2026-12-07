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
import { ArrowLeft, Ban, PackageCheck, Search, X } from 'lucide-vue-next';
import { computed, nextTick, ref, watch } from 'vue';

interface Line {
    id: number | null;
    quantity: string;
    disposition: string;
    fault: string | null;
    repaired_at: string | null;
    item_uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    unit: string;
    serial: string | null;
    serial_status: string | null;
    wo_number: string | null;
}

const props = defineProps<{
    ret: {
        uuid: string;
        number: string;
        status: string;
        version: number;
        reason: string | null;
        customer_ref: string | null;
        notes: string | null;
        received_at: string | null;
        closed_at: string | null;
        created_at: string;
        received_by: string | null;
        customer: { id: number; name: string };
        delivery: { uuid: string; number: string } | null;
        warehouse: string | null;
    };
    lines: Line[];
    statuses: Record<string, string>;
    dispositions: Record<string, string>;
    can: { edit: boolean; repair: boolean };
}>();

const page = usePage();
const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: 'Returns (RMA)', href: '/sales/returns' },
    { title: props.ret.number, href: `/sales/returns/${props.ret.uuid}` },
];
const fromProps = () => ({
    version: props.ret.version,
    reason: props.ret.reason ?? '',
    customer_ref: props.ret.customer_ref ?? '',
    notes: props.ret.notes ?? '',
    lines: props.lines.map((l) => ({ ...l, fault: l.fault ?? '' })),
});
const form = useForm(fromProps());
watch(
    () => [props.ret.version, props.lines],
    () => {
        form.defaults(fromProps());
        form.reset();
    },
);
const save = () =>
    form
        .transform((d) => ({
            ...d,
            lines: d.lines.map((l) => ({ id: l.id, item_uuid: l.item_uuid, quantity: l.quantity, disposition: l.disposition, fault: l.fault })),
        }))
        .put(route('sales.returns.update', props.ret.uuid), { preserveScroll: true });

// scanning (saves the current form first so nothing is lost)
const scan = ref('');
const scanInput = ref<HTMLInputElement | null>(null);
const scanMsg = ref('');
const scanErrors = ref<{ serial: string; error: string }[]>([]);
async function onScan() {
    const v = scan.value.trim();
    if (!v) return;
    scan.value = '';
    if (form.isDirty) {
        alert('Save the changes first.');
        return;
    }
    try {
        const r = await sendJson<{ added: number; errors: { serial: string; error: string }[] }>('POST', route('sales.returns.serials', props.ret.uuid), { text: v });
        scanErrors.value = r.errors;
        scanMsg.value = `${r.added} added`;
        router.reload({ only: ['lines', 'ret'], preserveScroll: true } as never);
    } catch (e) {
        scanMsg.value = (e as Error).message;
    }
    await nextTick();
    scanInput.value?.focus();
}

// items without serial numbers (accessories)
const q = ref('');
const found = ref<{ uuid: string; code: string; name: string; part_number: string | null; unit_code: string }[]>([]);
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
        disposition: 'stock',
        fault: '',
        repaired_at: null,
        item_uuid: i.uuid,
        code: i.code,
        name: i.name,
        part_number: i.part_number,
        unit: i.unit_code,
        serial: null,
        serial_status: null,
        wo_number: null,
    });
}

function action(name: string, question: string) {
    if (form.isDirty && !confirm('There are unsaved changes. Continue without saving them?')) return;
    if (confirm(question)) router.post(route(`sales.returns.${name}`, props.ret.uuid), { version: props.ret.version }, { preserveScroll: true });
}
function repaired(l: Line, result: 'stock' | 'scrap') {
    const q = result === 'stock' ? 'Repaired – put it back into stock?' : 'Cannot be repaired – scrap it?';
    if (l.id && confirm(q)) router.post(route('sales.returns.repaired', [props.ret.uuid, l.id]), { result }, { preserveScroll: true });
}
const dt = (v: string | null) => (v ? new Date(v).toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '');
const generalError = computed(() => (page.props.errors as Record<string, string>)?.general ?? (form.errors as Record<string, string>).general);
const statusClass: Record<string, string> = {
    draft: 'bg-muted text-foreground',
    open: 'bg-amber-100 text-amber-800',
    closed: 'bg-green-100 text-green-800',
    cancelled: 'bg-muted text-muted-foreground',
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="ret.number" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>

            <div class="flex flex-wrap items-start justify-between gap-3 rounded-xl border p-4">
                <div>
                    <Link :href="route('sales.returns.index')" class="mb-1 inline-flex items-center gap-1 text-xs text-muted-foreground hover:underline">
                        <ArrowLeft class="size-3" /> Returns
                    </Link>
                    <h2 class="flex items-center gap-2 text-xl font-semibold">
                        {{ ret.number }}
                        <span :class="['rounded-full px-2 py-0.5 text-xs font-medium', statusClass[ret.status]]">{{ statuses[ret.status] }}</span>
                    </h2>
                    <div class="text-lg">
                        {{ ret.customer.name }}
                        <Link v-if="ret.delivery" :href="route('sales.deliveries.show', ret.delivery.uuid)" class="font-mono text-sm text-primary hover:underline">{{
                            ret.delivery.number
                        }}</Link>
                    </div>
                    <div class="text-xs text-muted-foreground">
                        Into {{ ret.warehouse }} · created {{ dt(ret.created_at) }}
                        <template v-if="ret.received_at"> · received {{ dt(ret.received_at) }} by {{ ret.received_by }}</template>
                        <template v-if="ret.closed_at"> · closed {{ dt(ret.closed_at) }}</template>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Button v-if="can.edit" @click="action('receive', 'Receive the goods? “Back to stock” lines go into the warehouse now.')">
                        <PackageCheck /> Receive
                    </Button>
                    <Button v-if="can.edit" variant="ghost" @click="action('cancel', 'Cancel this return?')"><Ban /> Cancel</Button>
                </div>
            </div>

            <InputError :message="generalError" />

            <div v-if="can.edit" class="flex flex-wrap items-center gap-2">
                <input
                    ref="scanInput"
                    v-model="scan"
                    type="text"
                    autocomplete="off"
                    placeholder="Scan the serial numbers of the returned pieces…"
                    class="h-10 w-full max-w-lg rounded-md border-2 border-primary/50 bg-background px-3 font-mono"
                    @keydown.enter.prevent="onScan"
                />
                <span v-if="scanMsg" class="text-sm">{{ scanMsg }}</span>
                <ul v-if="scanErrors.length" class="w-full max-w-lg rounded border border-amber-300 bg-amber-50 px-3 py-1 text-xs">
                    <li v-for="(e, i) in scanErrors" :key="i"><span class="font-mono">{{ e.serial }}</span> – {{ e.error }}</li>
                </ul>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-8 px-2 py-2">#</th>
                            <th class="px-3 py-2">Product / serial number</th>
                            <th class="w-28 px-3 py-2 text-right">Quantity</th>
                            <th class="w-40 px-3 py-2">What happens</th>
                            <th class="px-3 py-2">Fault</th>
                            <th class="px-3 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(l, i) in form.lines" :key="l.id ?? `n${i}`" class="border-b align-top">
                            <td class="px-2 py-1.5 text-muted-foreground">{{ i + 1 }}</td>
                            <td class="px-3 py-1.5">
                                <div class="font-medium">{{ l.part_number || l.name }}</div>
                                <div v-if="l.serial" class="font-mono text-xs">
                                    {{ l.serial }}<CopyText :text="l.serial" />
                                    <span class="text-muted-foreground"> · {{ l.wo_number }}</span>
                                </div>
                                <div v-else class="text-xs text-muted-foreground">{{ l.part_number ? l.name : '' }} · <span class="font-mono">{{ l.code }}</span></div>
                            </td>
                            <td class="px-3 py-1.5 text-right">
                                <input
                                    v-model="l.quantity"
                                    type="number"
                                    min="0"
                                    step="any"
                                    :disabled="!can.edit || !!l.serial"
                                    class="h-8 w-20 rounded border border-input bg-background px-2 text-right"
                                />
                            </td>
                            <td class="px-3 py-1.5">
                                <select v-if="can.edit" v-model="l.disposition" :class="[toolbarSelectClass, 'h-8 w-full']">
                                    <option v-for="(label, k) in dispositions" :key="k" :value="k">{{ label }}</option>
                                </select>
                                <span v-else>
                                    {{ dispositions[l.disposition] }}
                                    <span v-if="l.disposition === 'repair' && l.repaired_at" class="text-xs text-green-700"> · repaired, in stock</span>
                                </span>
                            </td>
                            <td class="px-3 py-1.5">
                                <input v-if="can.edit" v-model="l.fault" type="text" placeholder="what is wrong" :class="[toolbarSelectClass, 'h-8 w-full']" />
                                <span v-else class="text-xs">{{ l.fault }}</span>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">
                                <template v-if="can.repair && l.disposition === 'repair' && !l.repaired_at">
                                    <Button size="sm" variant="secondary" @click="repaired(l, 'stock')">Repaired → stock</Button>
                                    <Button size="sm" variant="ghost" @click="repaired(l, 'scrap')">Scrap</Button>
                                </template>
                                <button v-if="can.edit" type="button" class="text-muted-foreground hover:text-red-600" @click="form.lines.splice(i, 1)">
                                    <X class="size-4" />
                                </button>
                            </td>
                        </tr>
                        <tr v-if="!form.lines.length">
                            <td colspan="6" class="px-3 py-6 text-center text-muted-foreground">Scan the serial numbers or add products without numbers below.</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <template v-if="can.edit">
                <div class="relative max-w-xl">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input
                        v-model="q"
                        type="search"
                        placeholder="Add a product without serial number (accessory)…"
                        class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                    />
                    <div v-if="found.length" class="absolute z-20 mt-1 max-h-80 w-full overflow-auto rounded-md border bg-popover shadow-lg">
                        <button v-for="it in found" :key="it.uuid" type="button" class="block w-full px-3 py-1.5 text-left text-sm hover:bg-accent" @click="addItem(it)">
                            <span class="font-medium">{{ it.part_number || it.code }}</span>
                            <span class="text-muted-foreground"> · {{ it.name }}</span>
                        </button>
                    </div>
                </div>
                <div class="grid max-w-3xl gap-3 md:grid-cols-2">
                    <label class="grid gap-1 text-sm">
                        Reason
                        <input v-model="form.reason" type="text" placeholder="e.g. faulty, wrong item, end of rental" :class="[toolbarSelectClass, 'w-full']" />
                    </label>
                    <label class="grid gap-1 text-sm">
                        Customer's ref.
                        <input v-model="form.customer_ref" type="text" :class="[toolbarSelectClass, 'w-full']" />
                    </label>
                    <label class="grid gap-1 text-sm md:col-span-2">
                        Notes
                        <textarea v-model="form.notes" rows="2" class="w-full rounded-md border border-input bg-background px-2 py-1 text-sm"></textarea>
                    </label>
                </div>
                <div class="flex items-center gap-3">
                    <Button :disabled="form.processing || !form.isDirty" @click="save">Save</Button>
                    <span v-if="form.isDirty" class="text-sm text-amber-700">Unsaved changes</span>
                </div>
            </template>
            <div v-else class="space-y-1 text-sm">
                <div v-if="ret.reason"><span class="text-muted-foreground">Reason:</span> {{ ret.reason }}</div>
                <div v-if="ret.notes">{{ ret.notes }}</div>
            </div>
        </div>
    </AppLayout>
</template>
