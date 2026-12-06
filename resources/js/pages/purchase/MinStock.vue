<script setup lang="ts">
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import PurchaseTabs from '@/layouts/purchase/PurchaseTabs.vue';
import { Head, router } from '@inertiajs/vue3';
import { CheckCircle2, ImageOff, RotateCcw, Search } from 'lucide-vue-next';
import { reactive, watch } from 'vue';

interface Row {
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    unit_code: string;
    category: string;
    manufacturer: string | null;
    min_stock: string;
    stock: string;
    on_order: string;
    suggested: string;
    request_uuid: string | null;
    request_number: string | null;
    thumb: string | null;
}

const props = defineProps<{
    rows: Row[];
    filters: { q: string; added: string; category: number | null };
    categories: { id: number; name: string; depth: number; section: string }[];
}>();
const { can } = usePermissions();
const breadcrumbs = [
    { title: 'Purchase', href: '/purchase' },
    { title: 'Minimum Stock', href: '/purchase/min-stock' },
];

const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('purchase.min-stock.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const reset = () => Object.assign(filters, { q: '', added: '', category: null });

function add(r: Row) {
    router.post(route('purchase.min-stock.add', r.uuid), {}, { preserveScroll: true });
}
function remove(r: Row) {
    if (confirm(`Take ${r.name} out of the Production Deficit?`)) router.delete(route('purchase.min-stock.remove', r.uuid), { preserveScroll: true });
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Minimum Stock" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><PurchaseTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input v-model="filters.q" type="search" placeholder="Search code, name, part no., value…" class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm" />
                </div>
                <select v-model="filters.category" :class="[toolbarSelectClass, 'w-48']">
                    <option :value="null">Category</option>
                    <template v-for="(c, i) in categories" :key="c.id">
                        <option v-if="i === 0 || categories[i - 1].section !== c.section" disabled>— {{ c.section }} —</option>
                        <option :value="c.id">{{ '  '.repeat(c.depth - 1) }}{{ c.name }}</option>
                    </template>
                </select>
                <select v-model="filters.added" :class="[toolbarSelectClass, 'w-48']">
                    <option value="">All below minimum</option>
                    <option value="no">Not added yet</option>
                    <option value="yes">Added to order</option>
                </select>
                <Button variant="outline" size="sm" @click="reset"><RotateCcw /> Reset</Button>
            </div>
            <p class="px-1 text-xs text-muted-foreground">
                Items below their minimum stock. They are bought only after "Add to Production Deficit"; then the deficit tops the stock up to the minimum.
            </p>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-12 px-2 py-2">Photo</th>
                            <th class="px-3 py-2">Part No.</th>
                            <th class="px-3 py-2">Name</th>
                            <th class="px-3 py-2 text-right">Minimum</th>
                            <th class="px-3 py-2 text-right">Stock</th>
                            <th class="px-3 py-2 text-right">On order</th>
                            <th class="px-3 py-2 text-right">To buy</th>
                            <th class="px-3 py-2">Manufacturer</th>
                            <th class="px-3 py-2">Category</th>
                            <th class="px-3 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.uuid" :class="['border-b', r.request_uuid ? 'bg-primary/5' : '']">
                            <td class="px-2 py-1">
                                <img v-if="r.thumb" :src="r.thumb" alt="" loading="lazy" class="size-9 rounded border object-cover" />
                                <div v-else class="flex size-9 items-center justify-center rounded border bg-muted"><ImageOff class="size-4 text-muted-foreground" /></div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5">{{ r.part_number || '—' }}<CopyText :text="r.part_number" /></td>
                            <td class="px-3 py-1.5 font-medium">
                                {{ r.name }}
                                <div class="font-mono text-[11px] font-normal text-muted-foreground">{{ r.code }}</div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">{{ r.min_stock }} <span class="text-xs text-muted-foreground">{{ r.unit_code }}</span></td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right text-red-600">{{ r.stock }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">{{ r.on_order }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right font-semibold">{{ r.suggested }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-muted-foreground">{{ r.manufacturer }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-muted-foreground">{{ r.category }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">
                                <template v-if="r.request_uuid">
                                    <span class="inline-flex items-center gap-1 text-xs text-primary"><CheckCircle2 class="size-3.5" /> added to order</span>
                                    <Button v-if="can('purchase.rfq.manage')" size="sm" variant="ghost" @click="remove(r)">Take out</Button>
                                </template>
                                <Button v-else-if="can('purchase.rfq.manage')" size="sm" @click="add(r)">Add to Production Deficit</Button>
                            </td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td colspan="10" class="px-3 py-8 text-center text-muted-foreground">No item is below its minimum stock.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
