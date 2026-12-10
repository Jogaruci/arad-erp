<script setup lang="ts">
/**
 * Substitutes of one BOM part.
 * The links (and their direction) are global – the same in Inventory and in every BOM.
 * The order of preference is only for this BOM line: a new work order takes the first part
 * that has enough stock for the whole quantity, or the first one when none has enough.
 */
import ItemPicker, { type PickedItem } from '@/components/production/ItemPicker.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { getJson, sendJson } from '@/lib/api';
import { ArrowDown, ArrowUp, LoaderCircle, Trash2 } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface Row {
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    manufacturer: string | null;
    unit_code: string;
    inactive: boolean;
    is_original: boolean;
    stock: string;
    reserved: string;
    free: string;
    link_id: number | null;
    direction: 'both' | 'to_part' | 'from_part' | null;
    usable: boolean;
}
interface Data {
    part: { code: string; part_number: string | null; name: string; quantity: string };
    rows: Row[];
    custom: boolean;
    exists?: number;
    added?: boolean;
}

const props = defineProps<{ lineId: number | null; canEdit: boolean }>();
const emit = defineEmits<{ close: []; changed: [] }>();

const data = ref<Data | null>(null);
const busy = ref(false);
const error = ref<string | null>(null);
const notice = ref<string | null>(null);
const highlight = ref<number | null>(null);
const order = ref<Row[]>([]);
const orderChanged = ref(false);
const newDirection = ref<'both' | 'to_part'>('both');
const directions = ref<Record<number, Row['direction']>>({});

function apply(d: Data) {
    data.value = d;
    order.value = d.rows.filter((r) => r.usable);
    orderChanged.value = false;
    directions.value = Object.fromEntries(d.rows.filter((r) => r.link_id).map((r) => [r.link_id, r.direction]));
}
async function call(p: Promise<Data>, changed = true) {
    busy.value = true;
    error.value = null;
    try {
        const d = await p;
        apply(d);
        if (changed) emit('changed');
        return d;
    } catch (e) {
        error.value = (e as Error).message;
        return null;
    } finally {
        busy.value = false;
    }
}
watch(
    () => props.lineId,
    (id) => {
        data.value = null;
        notice.value = null;
        highlight.value = null;
        if (id) call(getJson<Data>(route('production.boms.subs.index', id)), false);
    },
    { immediate: true },
);

const partLabel = computed(() => (data.value ? data.value.part.part_number || data.value.part.code : ''));
const label = (r: Row) => r.part_number || r.code;
const needed = computed(() => Number(data.value?.part.quantity ?? 0));
const dirText = (r: Row, d: Row['direction']) =>
    d === 'both' ? 'Both ways' : d === 'to_part' ? `Only ${label(r)} replaces ${partLabel.value}` : `Only ${partLabel.value} replaces ${label(r)} (not used in this BOM)`;

async function add(it: PickedItem) {
    notice.value = null;
    const d = await call(sendJson<Data>('POST', route('production.boms.subs.store', props.lineId!), { item_uuid: it.uuid, direction: newDirection.value }));
    if (d?.exists) {
        highlight.value = d.exists;
        notice.value = `${it.part_number || it.code} is already a substitute of ${partLabel.value} – change the direction below and save.`;
    } else if (d?.added) {
        notice.value = `${it.part_number || it.code} added as a substitute (in every BOM that uses ${partLabel.value}).`;
    }
}
function saveDirection(r: Row) {
    if (!r.link_id) return;
    notice.value = null;
    call(sendJson<Data>('PUT', route('production.boms.subs.update', [props.lineId!, r.link_id]), { direction: directions.value[r.link_id] }));
}
function remove(r: Row) {
    if (!r.link_id || !confirm(`Remove ${label(r)} as a substitute of ${partLabel.value}? This applies to every BOM and to Inventory.`)) return;
    call(sendJson<Data>('DELETE', route('production.boms.subs.destroy', [props.lineId!, r.link_id])));
}
function move(i: number, d: -1 | 1) {
    const j = i + d;
    if (j < 0 || j >= order.value.length) return;
    [order.value[i], order.value[j]] = [order.value[j], order.value[i]];
    orderChanged.value = true;
}
function saveOrder() {
    call(sendJson<Data>('PUT', route('production.boms.subs.priority', props.lineId!), { order: order.value.map((r) => r.uuid) }));
}
function resetOrder() {
    call(sendJson<Data>('PUT', route('production.boms.subs.priority', props.lineId!), { order: [] }));
}
</script>

<template>
    <Dialog :open="!!lineId" @update:open="(v: boolean) => !v && emit('close')">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
            <DialogHeader>
                <DialogTitle>Substitutes of {{ partLabel }}</DialogTitle>
                <DialogDescription>
                    <template v-if="data">{{ data.part.name }} · {{ data.part.quantity }} per product.</template>
                    Substitutes are global (Inventory, every BOM). The order below is only for this BOM.
                </DialogDescription>
            </DialogHeader>

            <div v-if="!data" class="flex justify-center py-8"><LoaderCircle class="size-6 animate-spin text-muted-foreground" /></div>
            <template v-else>
                <!-- order of preference -->
                <section class="space-y-2">
                    <h4 class="text-sm font-semibold">Order of preference in this BOM</h4>
                    <p class="text-xs text-muted-foreground">
                        A new work order takes the first part that has enough free stock (stock − reserved by work orders) for the whole quantity; when none has enough – the first one.
                        <template v-if="!data.custom"> Not set yet: the BOM part first.</template>
                    </p>
                    <div class="overflow-x-auto rounded-lg border">
                        <table class="w-full text-left text-sm">
                            <thead class="bg-muted text-xs uppercase text-muted-foreground">
                                <tr>
                                    <th class="w-8 px-2 py-1.5">#</th>
                                    <th class="px-2 py-1.5">Part</th>
                                    <th class="px-2 py-1.5 text-right" title="Stock minus the parts reserved by work orders">Free stock</th>
                                    <th class="px-2 py-1.5">Direction (global)</th>
                                    <th v-if="canEdit" class="px-2 py-1.5"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(r, i) in order" :key="r.uuid" :class="['border-t align-top', r.link_id && r.link_id === highlight ? 'bg-amber-50 dark:bg-amber-950/30' : '']">
                                    <td class="px-2 py-1.5 font-semibold">{{ i + 1 }}</td>
                                    <td class="px-2 py-1.5">
                                        <b>{{ label(r) }}</b>
                                        <span v-if="r.is_original" class="ml-1 rounded bg-primary/10 px-1 text-[11px] text-primary">BOM part</span>
                                        <span v-if="r.inactive" class="ml-1 text-xs text-muted-foreground">(inactive)</span>
                                        <div class="text-xs text-muted-foreground">{{ r.name }}<template v-if="r.manufacturer"> · {{ r.manufacturer }}</template> · {{ r.code }}</div>
                                    </td>
                                    <td :class="['whitespace-nowrap px-2 py-1.5 text-right tabular-nums', Number(r.free) > 0 ? 'text-green-700 dark:text-green-400' : 'text-muted-foreground']">
                                        {{ r.free }} {{ r.unit_code }}
                                        <div v-if="Number(r.reserved)" class="text-[11px] text-muted-foreground">stock {{ r.stock }} − reserved {{ r.reserved }}</div>
                                        <div v-if="needed" class="text-[11px] text-muted-foreground">for {{ Math.max(0, Math.floor(Number(r.free) / needed)) }} pcs</div>
                                    </td>
                                    <td class="px-2 py-1.5">
                                        <span v-if="r.is_original" class="text-xs text-muted-foreground">—</span>
                                        <div v-else-if="canEdit && r.link_id" class="flex flex-wrap items-center gap-1">
                                            <select v-model="directions[r.link_id]" class="h-8 rounded border border-input bg-background px-1 text-xs">
                                                <option value="both">{{ dirText(r, 'both') }}</option>
                                                <option value="to_part">{{ dirText(r, 'to_part') }}</option>
                                                <option value="from_part">{{ dirText(r, 'from_part') }}</option>
                                            </select>
                                            <Button v-if="directions[r.link_id] !== r.direction" size="sm" class="h-8" :disabled="busy" @click="saveDirection(r)">Save</Button>
                                        </div>
                                        <span v-else class="text-xs">{{ dirText(r, r.direction) }}</span>
                                    </td>
                                    <td v-if="canEdit" class="whitespace-nowrap px-2 py-1.5">
                                        <button type="button" class="text-muted-foreground hover:text-foreground disabled:opacity-30" :disabled="i === 0" @click="move(i, -1)"><ArrowUp class="size-4" /></button>
                                        <button type="button" class="text-muted-foreground hover:text-foreground disabled:opacity-30" :disabled="i === order.length - 1" @click="move(i, 1)"><ArrowDown class="size-4" /></button>
                                        <button v-if="r.link_id" type="button" class="ml-1 text-muted-foreground hover:text-red-600" title="Remove the substitute (global)" @click="remove(r)"><Trash2 class="size-4" /></button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div v-if="canEdit && order.length > 1" class="flex flex-wrap gap-2">
                        <Button size="sm" :disabled="busy || !orderChanged" @click="saveOrder">Save the order for this BOM</Button>
                        <Button v-if="data.custom" size="sm" variant="ghost" :disabled="busy" @click="resetOrder">Back to the default order</Button>
                    </div>
                </section>

                <!-- links where only the BOM part replaces the other item -->
                <section v-if="data.rows.some((r) => !r.usable)" class="space-y-1">
                    <h4 class="text-sm font-semibold">Not used in this BOM</h4>
                    <p class="text-xs text-muted-foreground">{{ partLabel }} can replace these parts, but they cannot replace {{ partLabel }}.</p>
                    <div v-for="r in data.rows.filter((x) => !x.usable)" :key="r.uuid" :class="['flex flex-wrap items-center gap-2 rounded border px-2 py-1 text-sm', r.link_id === highlight ? 'bg-amber-50 dark:bg-amber-950/30' : '']">
                        <b>{{ label(r) }}</b> <span class="text-xs text-muted-foreground">{{ r.name }} · free {{ r.free }}</span>
                        <template v-if="canEdit && r.link_id">
                            <select v-model="directions[r.link_id]" class="ml-auto h-8 rounded border border-input bg-background px-1 text-xs">
                                <option value="both">{{ dirText(r, 'both') }}</option>
                                <option value="to_part">{{ dirText(r, 'to_part') }}</option>
                                <option value="from_part">{{ dirText(r, 'from_part') }}</option>
                            </select>
                            <Button v-if="directions[r.link_id] !== r.direction" size="sm" class="h-8" :disabled="busy" @click="saveDirection(r)">Save</Button>
                            <button type="button" class="text-muted-foreground hover:text-red-600" title="Remove the substitute (global)" @click="remove(r)"><Trash2 class="size-4" /></button>
                        </template>
                    </div>
                </section>

                <!-- add -->
                <section v-if="canEdit" class="space-y-2 rounded-lg border border-primary/40 p-3">
                    <h4 class="text-sm font-semibold">Add a substitute</h4>
                    <div class="flex flex-wrap gap-4 text-sm">
                        <label class="flex items-center gap-1.5"><input v-model="newDirection" type="radio" value="both" class="size-4" /> Both ways</label>
                        <label class="flex items-center gap-1.5"><input v-model="newDirection" type="radio" value="to_part" class="size-4" /> One way: the new part replaces {{ partLabel }}</label>
                    </div>
                    <ItemPicker placeholder="Type part no., code or name of the substitute…" @pick="add" />
                </section>

                <p v-if="notice" class="rounded bg-amber-50 px-2 py-1 text-sm text-amber-900 dark:bg-amber-950/30 dark:text-amber-200">{{ notice }}</p>
                <p v-if="error" class="text-sm text-destructive">{{ error }}</p>
            </template>
        </DialogContent>
    </Dialog>
</template>
