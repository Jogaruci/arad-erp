<script setup lang="ts">
import DecimalInput from '@/components/erp/DecimalInput.vue';
import { getJson } from '@/lib/api';
import { CornerDownRight, LoaderCircle } from 'lucide-vue-next';
import { computed, onMounted, reactive, ref, watch } from 'vue';

/**
 * Linked work orders: the product WO quantity and, for every sub-assembly in the BOM
 * (a part with its own BOM, e.g. the board), whether to make a WO for it and how many.
 * Suggested = what is missing in stock for this order; can be changed (e.g. MOQ) or switched off.
 */
interface Node {
    index: number;
    parent: number | null;
    depth: number;
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    unit_code: string;
    quantity_per: string;
    stock: string;
    in_production: string;
}

const props = defineProps<{ itemUuid: string; productName: string; unit: string; quantityEditable: boolean }>();
const quantity = defineModel<string>('quantity', { required: true });
const subs = defineModel<Record<number, string>>('subs', { required: true });

const nodes = ref<Node[]>([]);
const loading = ref(true);
const error = ref<string | null>(null);
const on = reactive<Record<number, boolean>>({});
const qty = reactive<Record<number, string>>({});
const touched = reactive<Record<number, boolean>>({}); // quantity typed by hand: not recalculated

const num = (v: string | number | null | undefined) => Number(v ?? 0) || 0;
const fmt = (v: number) => String(Math.round(v * 10000) / 10000);

/** how many of the node are needed for the WO it goes into */
function required(n: Node): number {
    const parentQty = n.parent === null ? num(quantity.value) : on[n.parent] && enabled(nodes.value[n.parent]) ? num(qty[n.parent]) : 0;
    return num(n.quantity_per) * parentQty;
}
const suggested = (n: Node) => Math.max(Math.ceil(required(n) - num(n.stock)), 0);
/** a sub-assembly WO is possible only when the WO of the part it goes into is made too */
function enabled(n: Node): boolean {
    return n.parent === null || (on[n.parent] && enabled(nodes.value[n.parent]));
}

function recalc(first = false) {
    for (const n of nodes.value) {
        if (!touched[n.index]) qty[n.index] = String(suggested(n));
        if (first) on[n.index] = suggested(n) > 0;
    }
}

onMounted(async () => {
    try {
        nodes.value = (await getJson<{ nodes: Node[] }>(route('production.wos.plan'), { item: props.itemUuid })).nodes;
        recalc(true);
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        loading.value = false;
    }
});
watch(quantity, () => recalc());
watch(
    () => nodes.value.map((n) => [on[n.index], qty[n.index]]),
    () => {
        recalc();
        const out: Record<number, string> = {};
        for (const n of nodes.value) if (on[n.index] && enabled(n) && num(qty[n.index]) > 0) out[n.index] = qty[n.index];
        subs.value = out;
    },
    { deep: true },
);
const count = computed(() => Object.keys(subs.value).length);
</script>

<template>
    <div class="space-y-2">
        <div class="overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted text-xs uppercase tracking-wide text-muted-foreground">
                    <tr>
                        <th class="px-3 py-1.5 text-left">Work order for</th>
                        <th class="px-3 py-1.5 text-right">Per unit</th>
                        <th class="px-3 py-1.5 text-right">Needed</th>
                        <th class="px-3 py-1.5 text-right">Stock</th>
                        <th class="px-3 py-1.5 text-right" title="Open work orders already making this part">In other WOs</th>
                        <th class="px-3 py-1.5 text-center">Make WO</th>
                        <th class="w-32 px-3 py-1.5 text-right">Quantity</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="border-t bg-accent/30 font-medium">
                        <td class="px-3 py-1.5">{{ productName }}</td>
                        <td colspan="4"></td>
                        <td class="px-3 py-1.5 text-center"><input type="checkbox" checked disabled class="size-4" /></td>
                        <td class="px-3 py-1">
                            <DecimalInput
                                v-if="quantityEditable"
                                v-model="quantity"
                                :decimals="4"
                                class="h-8 w-full rounded border border-input bg-background px-2 text-right text-sm"
                            />
                            <div v-else class="text-right">{{ quantity }} {{ unit }}</div>
                        </td>
                    </tr>
                    <tr v-for="n in nodes" :key="n.index" :class="['border-t', !enabled(n) ? 'opacity-40' : '']">
                        <td class="px-3 py-1.5" :style="{ paddingLeft: `${0.75 + (n.depth - 1) * 1.25}rem` }">
                            <div class="flex items-center gap-1">
                                <CornerDownRight class="size-3.5 shrink-0 text-muted-foreground" />
                                <span>{{ n.part_number || n.name }}</span>
                            </div>
                            <div class="pl-5 text-[11px] text-muted-foreground">{{ n.code }} · {{ n.name }}</div>
                        </td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ n.quantity_per }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ fmt(required(n)) }}</td>
                        <td :class="['px-3 py-1.5 text-right tabular-nums', num(n.stock) < required(n) ? 'text-red-600' : '']">{{ n.stock }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums text-muted-foreground">{{ num(n.in_production) ? n.in_production : '' }}</td>
                        <td class="px-3 py-1.5 text-center">
                            <input v-model="on[n.index]" type="checkbox" class="size-4" :disabled="!enabled(n)" />
                        </td>
                        <td class="px-3 py-1">
                            <DecimalInput
                                v-model="qty[n.index]"
                                :decimals="4"
                                :disabled="!on[n.index] || !enabled(n)"
                                class="h-8 w-full rounded border border-input bg-background px-2 text-right text-sm disabled:opacity-50"
                                @update:model-value="touched[n.index] = true"
                            />
                        </td>
                    </tr>
                    <tr v-if="loading">
                        <td colspan="7" class="py-3 text-center"><LoaderCircle class="inline size-4 animate-spin text-muted-foreground" /></td>
                    </tr>
                    <tr v-else-if="!nodes.length">
                        <td colspan="7" class="px-3 py-2 text-xs text-muted-foreground">No sub-assemblies in the BOM – one work order.</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-if="error" class="text-sm text-red-600">{{ error }}</p>
        <p v-if="nodes.length" class="text-xs text-muted-foreground">
            Suggested quantity = needed − stock (can be changed, e.g. MOQ). Untick to use the stock or buy the part instead.
            {{ count ? `${count + 1} linked work orders will be created.` : 'One work order will be created.' }}
        </p>
    </div>
</template>
