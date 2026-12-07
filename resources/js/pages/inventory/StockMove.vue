<script setup lang="ts">
import InventoryTabs from '@/layouts/inventory/InventoryTabs.vue';
import CopyText from '@/components/erp/CopyText.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { getJson } from '@/lib/api';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Search, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

const props = defineProps<{
    kinds: Record<string, string>;
    reasons: Record<string, string[]>;
    warehouses: { id: number; code: string; name: string; is_default: boolean }[];
    locations: { id: number; warehouse_id: number; code: string; name: string | null }[];
}>();

const breadcrumbs = [
    { title: 'Inventory', href: '/inventory' },
    { title: 'Stock movements', href: '/inventory/movements' },
    { title: 'New movement', href: '/inventory/movements/new' },
];

interface Line {
    item_uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    unit: string;
    stock: string;
    serial_tracking: boolean;
    quantity: string;
}
const form = useForm({
    kind: 'issue',
    warehouse_id: props.warehouses[0]?.id ?? null,
    location_id: null as number | null,
    to_warehouse_id: props.warehouses[0]?.id ?? null,
    to_location_id: null as number | null,
    reason: props.reasons.issue[0],
    note: '',
    lines: [] as Line[],
});
watch(
    () => form.kind,
    (k) => (form.reason = props.reasons[k][0]),
);
const locs = (w: number | null) => props.locations.filter((l) => l.warehouse_id === w);

const q = ref('');
const found = ref<{ uuid: string; code: string; name: string; part_number: string | null; unit_code: string; stock: string; serial_tracking: boolean }[]>([]);
let timer: ReturnType<typeof setTimeout> | undefined;
watch(q, (v) => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        found.value =
            v.trim().length >= 2 ? (await getJson<{ rows: typeof found.value }>(route('inventory.movements.lookup'), { q: v, warehouse: form.warehouse_id })).rows : [];
    }, 250);
});
function add(i: (typeof found.value)[number]) {
    q.value = '';
    found.value = [];
    if (form.lines.some((l) => l.item_uuid === i.uuid)) return;
    form.lines.push({
        item_uuid: i.uuid,
        code: i.code,
        name: i.name,
        part_number: i.part_number,
        unit: i.unit_code,
        stock: i.stock,
        serial_tracking: !!i.serial_tracking,
        quantity: '1',
    });
}
const out = computed(() => form.kind !== 'receipt');
const tooMuch = (l: Line) => out.value && Number(l.quantity) > Number(l.stock);
const submit = () =>
    form
        .transform((d) => ({ ...d, lines: d.lines.map((l) => ({ item_uuid: l.item_uuid, quantity: l.quantity })) }))
        .post(route('inventory.movements.store'));
const lineErrors = computed(() => Object.entries(form.errors).filter(([k]) => k.startsWith('lines')).map(([, v]) => v));
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="New stock movement" />
        <div class="space-y-4 px-4 py-4">
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><InventoryTabs /></div>
            <Link :href="route('inventory.movements.index')" class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline">
                <ArrowLeft class="size-4" /> Stock movements
            </Link>
            <h1 class="text-xl font-semibold">New stock movement</h1>

            <div class="flex flex-wrap gap-1">
                <button
                    v-for="(label, k) in kinds"
                    :key="k"
                    type="button"
                    :class="['rounded-md px-4 py-2 text-sm font-medium', form.kind === k ? 'bg-primary text-primary-foreground' : 'bg-muted text-muted-foreground hover:bg-accent']"
                    @click="form.kind = k"
                >
                    {{ label }}
                </button>
            </div>

            <div class="grid gap-3 rounded-xl border p-4 md:grid-cols-2">
                <div class="grid gap-2">
                    <div class="text-sm font-medium">{{ form.kind === 'receipt' ? 'Into' : 'From' }}</div>
                    <select v-model="form.warehouse_id" :class="[toolbarSelectClass, 'w-full']" @change="form.location_id = null">
                        <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.code }} – {{ w.name }}</option>
                    </select>
                    <select v-if="locs(form.warehouse_id).length" v-model="form.location_id" :class="[toolbarSelectClass, 'w-full']">
                        <option :value="null">{{ form.kind === 'receipt' ? 'No location' : 'Any location' }}</option>
                        <option v-for="l in locs(form.warehouse_id)" :key="l.id" :value="l.id">{{ l.code }} {{ l.name }}</option>
                    </select>
                    <InputError :message="form.errors.location_id" />
                </div>
                <div v-if="form.kind === 'transfer'" class="grid gap-2">
                    <div class="text-sm font-medium">To</div>
                    <select v-model="form.to_warehouse_id" :class="[toolbarSelectClass, 'w-full']" @change="form.to_location_id = null">
                        <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.code }} – {{ w.name }}</option>
                    </select>
                    <select v-if="locs(form.to_warehouse_id).length" v-model="form.to_location_id" :class="[toolbarSelectClass, 'w-full']">
                        <option :value="null">No location</option>
                        <option v-for="l in locs(form.to_warehouse_id)" :key="l.id" :value="l.id">{{ l.code }} {{ l.name }}</option>
                    </select>
                    <InputError :message="form.errors.to_warehouse_id" />
                </div>
                <div class="grid gap-2" :class="form.kind === 'transfer' ? 'md:col-span-2' : ''">
                    <div class="text-sm font-medium">Reason</div>
                    <select v-model="form.reason" :class="[toolbarSelectClass, 'w-full']">
                        <option v-for="r in reasons[form.kind]" :key="r" :value="r">{{ r }}</option>
                    </select>
                    <input v-model="form.note" type="text" placeholder="Details (who, which project, document no.…)" :class="[toolbarSelectClass, 'w-full']" />
                </div>
            </div>

            <div class="relative max-w-xl">
                <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                <input
                    v-model="q"
                    type="search"
                    placeholder="Add item: code, name, part number…"
                    class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                />
                <div v-if="found.length" class="absolute z-20 mt-1 max-h-80 w-full overflow-auto rounded-md border bg-popover shadow-lg">
                    <button v-for="i in found" :key="i.uuid" type="button" class="block w-full px-3 py-1.5 text-left text-sm hover:bg-accent" @click="add(i)">
                        <span class="font-medium">{{ i.part_number || i.code }}</span>
                        <span class="text-muted-foreground"> · {{ i.name }} · stock {{ i.stock }}</span>
                    </button>
                </div>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="px-3 py-2">Item</th>
                            <th class="px-3 py-2 text-right">In stock (warehouse)</th>
                            <th class="w-36 px-3 py-2 text-right">Quantity</th>
                            <th class="w-10"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(l, i) in form.lines" :key="l.item_uuid" class="border-b align-top">
                            <td class="px-3 py-1.5">
                                <div class="font-medium">{{ l.part_number || l.name }}<CopyText :text="l.part_number" /></div>
                                <div class="text-xs text-muted-foreground">{{ l.part_number ? l.name : '' }} · <span class="font-mono">{{ l.code }}</span></div>
                                <div v-if="l.serial_tracking && form.kind === 'issue'" class="text-xs text-amber-700">
                                    Has serial numbers – to a customer use a Delivery note (serial numbers are not changed here).
                                </div>
                            </td>
                            <td class="px-3 py-1.5 text-right text-muted-foreground">{{ l.stock }} {{ l.unit }}</td>
                            <td class="px-3 py-1.5 text-right">
                                <input
                                    v-model="l.quantity"
                                    type="number"
                                    min="0"
                                    step="any"
                                    :class="['h-8 w-28 rounded border bg-background px-2 text-right', tooMuch(l) ? 'border-destructive' : 'border-input']"
                                />
                            </td>
                            <td class="px-1 py-1.5">
                                <button type="button" class="text-muted-foreground hover:text-red-600" @click="form.lines.splice(i, 1)"><X class="size-4" /></button>
                            </td>
                        </tr>
                        <tr v-if="!form.lines.length">
                            <td colspan="4" class="px-3 py-6 text-center text-muted-foreground">Add items above.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-for="(e, i) in lineErrors" :key="i" class="text-sm text-destructive">{{ e }}</p>
            <InputError :message="form.errors.reason" />

            <Button :disabled="form.processing || !form.lines.length || form.lines.some(tooMuch)" @click="submit">Book {{ kinds[form.kind].toLowerCase() }}</Button>
        </div>
    </AppLayout>
</template>
