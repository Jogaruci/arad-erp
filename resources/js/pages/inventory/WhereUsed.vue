<script setup lang="ts">
import InventoryTabs from '@/layouts/inventory/InventoryTabs.vue';
import CopyText from '@/components/erp/CopyText.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { sendJson } from '@/lib/api';
import { Head, Link, router } from '@inertiajs/vue3';
import { Check, ImageOff, LoaderCircle, RotateCcw, Save, Search } from 'lucide-vue-next';
import { reactive, ref, watch } from 'vue';

interface Usage {
    product_uuid: string;
    product: string;
    product_pn: string | null;
    is_eol: boolean;
    revision: string;
    quantity: string;
    designators: string | null;
    is_optional: boolean;
    substitutes: number;
    as_substitute_for: string | null;
}
interface Row {
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    unit: string;
    category: string;
    manufacturer: string | null;
    min_stock: string;
    stock: string;
    thumb: string | null;
    used_in: Usage[];
}

const props = defineProps<{
    rows: Row[];
    filters: { q: string; show: string; category: number | null };
    page: number;
    hasMore: boolean;
    categories: { id: number; name: string; depth: number; section: string }[];
    canEdit: boolean;
}>();

const breadcrumbs = [
    { title: 'Inventory', href: '/inventory' },
    { title: 'Min. stock & Where used', href: '/inventory/where-used' },
];

const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
const load = (page = 1) => router.get(route('inventory.where-used.index'), { ...filters, page }, { preserveState: true, preserveScroll: page !== 1, replace: true });
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => load(1), 300);
});
const reset = () => Object.assign(filters, { q: '', show: 'min_or_used', category: null });

// --- minimum stock edited in the row ---
const edits = reactive<Record<string, string>>({});
const saving = ref<string | null>(null);
const saved = ref<string | null>(null);
const errors = reactive<Record<string, string>>({});
watch(
    () => props.rows,
    (rows) => rows.forEach((r) => (edits[r.uuid] = r.min_stock ?? '0')),
    { immediate: true },
);
const changed = (r: Row) => edits[r.uuid] !== '' && Number(edits[r.uuid]) !== Number(r.min_stock);
async function save(r: Row) {
    if (!changed(r)) return;
    saving.value = r.uuid;
    delete errors[r.uuid];
    try {
        const res = await sendJson<{ min_stock: string }>('PUT', route('inventory.items.min-stock', r.uuid), { min_stock: edits[r.uuid] });
        r.min_stock = res.min_stock;
        edits[r.uuid] = res.min_stock;
        saved.value = r.uuid;
        setTimeout(() => (saved.value === r.uuid ? (saved.value = null) : null), 1500);
    } catch (e) {
        errors[r.uuid] = (e as Error).message;
    } finally {
        saving.value = null;
    }
}
const below = (r: Row) => Number(r.min_stock) > 0 && Number(r.stock) < Number(r.min_stock);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Min. stock & Where used" />
        <div class="space-y-3 px-4 py-4">
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><InventoryTabs /></div>
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input v-model="filters.q" type="search" placeholder="Search code, name, part no., value…" class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm" />
                </div>
                <select v-model="filters.show" :class="[toolbarSelectClass, 'w-56']">
                    <option value="min_or_used">With minimum stock or used in BOMs</option>
                    <option value="min">With minimum stock</option>
                    <option value="used">Used in BOMs</option>
                    <option value="used_no_min">Used in BOMs, no minimum set</option>
                    <option value="all">All items</option>
                </select>
                <select v-model="filters.category" :class="[toolbarSelectClass, 'w-48']">
                    <option :value="null">Category</option>
                    <template v-for="(c, i) in categories" :key="c.id">
                        <option v-if="i === 0 || categories[i - 1].section !== c.section" disabled>— {{ c.section }} —</option>
                        <option :value="c.id">{{ '  '.repeat(c.depth - 1) }}{{ c.name }}</option>
                    </template>
                </select>
                <Button variant="outline" size="sm" @click="reset"><RotateCcw /> Reset</Button>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-12 px-2 py-2">Photo</th>
                            <th class="px-3 py-2">Item</th>
                            <th class="px-3 py-2">Part No.</th>
                            <th class="px-3 py-2">Category</th>
                            <th class="px-3 py-2">Where used (current BOM revisions)</th>
                            <th class="px-3 py-2 text-right">Stock</th>
                            <th class="w-44 px-3 py-2 text-right">Minimum stock</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.uuid" class="border-b align-top">
                            <td class="px-2 py-1.5">
                                <img v-if="r.thumb" :src="r.thumb" alt="" loading="lazy" class="size-10 rounded border object-cover" />
                                <div v-else class="flex size-10 items-center justify-center rounded border bg-muted"><ImageOff class="size-4 text-muted-foreground" /></div>
                            </td>
                            <td class="px-3 py-1.5">
                                <div class="font-medium">{{ r.name }}</div>
                                <div class="text-xs text-muted-foreground"><span class="font-mono">{{ r.code }}</span> · {{ r.manufacturer }}</div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5">{{ r.part_number || '—' }}<CopyText :text="r.part_number" /></td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-muted-foreground">{{ r.category }}</td>
                            <td class="px-3 py-1.5">
                                <ul v-if="r.used_in.length" class="space-y-0.5">
                                    <li v-for="(u, k) in r.used_in" :key="k" :class="['text-xs', u.is_eol ? 'text-muted-foreground line-through' : '']">
                                        <Link :href="route('production.boms.show', u.product_uuid)" class="font-medium text-primary hover:underline">{{ u.product }}</Link>
                                        <span class="text-muted-foreground"> rev {{ u.revision }}</span>
                                        · <b>{{ u.quantity }}</b> {{ r.unit }}/unit
                                        <span v-if="u.as_substitute_for" class="rounded bg-violet-100 px-1 text-violet-800">substitute for {{ u.as_substitute_for }}</span>
                                        <span v-else-if="u.substitutes" class="rounded bg-muted px-1">{{ u.substitutes }} substitute(s)</span>
                                        <span v-if="u.is_optional" class="rounded bg-amber-100 px-1 text-amber-800">optional</span>
                                        <span v-if="u.designators" class="text-muted-foreground"> · {{ u.designators }}</span>
                                    </li>
                                </ul>
                                <span v-else class="text-xs text-muted-foreground">not used in a BOM</span>
                            </td>
                            <td :class="['whitespace-nowrap px-3 py-1.5 text-right', below(r) ? 'font-semibold text-red-600' : '']">{{ r.stock }} <span class="text-xs font-normal text-muted-foreground">{{ r.unit }}</span></td>
                            <td class="px-3 py-1.5">
                                <div class="flex items-center justify-end gap-1">
                                    <input
                                        v-model="edits[r.uuid]"
                                        type="number"
                                        min="0"
                                        step="any"
                                        :disabled="!canEdit"
                                        class="h-8 w-24 rounded border border-input bg-background px-2 text-right"
                                        @keydown.enter.prevent="save(r)"
                                    />
                                    <button
                                        v-if="canEdit"
                                        type="button"
                                        :disabled="!changed(r) || saving === r.uuid"
                                        :class="['rounded p-1', changed(r) ? 'bg-primary text-primary-foreground' : 'text-muted-foreground/40']"
                                        title="Save (Enter)"
                                        @click="save(r)"
                                    >
                                        <LoaderCircle v-if="saving === r.uuid" class="size-4 animate-spin" />
                                        <Check v-else-if="saved === r.uuid" class="size-4" />
                                        <Save v-else class="size-4" />
                                    </button>
                                </div>
                                <p v-if="errors[r.uuid]" class="mt-1 text-right text-xs text-red-600">{{ errors[r.uuid] }}</p>
                            </td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td colspan="7" class="px-3 py-8 text-center text-muted-foreground">No items.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="flex items-center justify-center gap-2">
                <Button variant="outline" size="sm" :disabled="page <= 1" @click="load(page - 1)">Previous</Button>
                <span class="text-sm text-muted-foreground">Page {{ page }}</span>
                <Button variant="outline" size="sm" :disabled="!hasMore" @click="load(page + 1)">Next</Button>
            </div>
        </div>
    </AppLayout>
</template>
