<script setup lang="ts">
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import FinanceTabs from '@/layouts/finance/FinanceTabs.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { AlertTriangle, ImageOff, Search } from 'lucide-vue-next';
import { reactive, watch } from 'vue';

interface Row {
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    category: string | null;
    current_revision: string;
    costing_uuid: string | null;
    total_inr: string | null;
    costing_at: string | null;
    missing_count: number | null;
    costing_revision: string | null;
    thumb: string | null;
}

const props = defineProps<{
    rows: Row[];
    filters: { q: string; without: boolean; currency: string };
    currencies: string[];
    rates: Record<string, number>;
    counts: { unverified: number };
}>();

const breadcrumbs = [
    { title: 'Finance', href: '/finance' },
    { title: 'BOM costing', href: '/finance' },
];
const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('finance.costings.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const money = (inr: string | null) => {
    if (inr === null) return '–';
    const rate = props.rates[filters.currency];
    if (!rate) return `₹ ${Number(inr).toLocaleString('en-IN', { maximumFractionDigits: 2 })}`;
    return (Number(inr) / rate).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' ' + filters.currency;
};
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="BOM costing" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><FinanceTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input v-model="filters.q" type="search" placeholder="Search product…" class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm" />
                </div>
                <label class="flex items-center gap-2 text-sm"><input v-model="filters.without" type="checkbox" class="size-4" /> Without costing only</label>
                <label class="flex items-center gap-2 text-sm">
                    Show in
                    <select v-model="filters.currency" class="h-9 rounded-md border border-input bg-background px-2 text-sm">
                        <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
                    </select>
                </label>
            </div>

            <Link
                v-if="counts.unverified"
                :href="route('finance.prices.index')"
                class="flex items-center gap-2 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 hover:bg-amber-100 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200"
            >
                <AlertTriangle class="size-4" /> {{ counts.unverified }} component price(s) are not approved yet (grey) – costings use them. Open Component prices to approve.
            </Link>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-12 px-2 py-2">Photo</th>
                            <th class="px-3 py-2">Product</th>
                            <th class="px-3 py-2">Category</th>
                            <th class="px-3 py-2">BOM rev.</th>
                            <th class="px-3 py-2 text-right">Cost per unit</th>
                            <th class="px-3 py-2">Last costing</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="r in rows"
                            :key="r.uuid"
                            class="cursor-pointer border-b hover:bg-accent/50"
                            @click="router.visit(route('finance.costings.show', r.uuid))"
                        >
                            <td class="px-2 py-1">
                                <img v-if="r.thumb" :src="r.thumb" alt="" loading="lazy" class="size-9 rounded border object-cover" />
                                <div v-else class="flex size-9 items-center justify-center rounded border bg-muted"><ImageOff class="size-4 text-muted-foreground" /></div>
                            </td>
                            <td class="px-3 py-1.5">
                                <div class="font-medium">{{ r.name }}</div>
                                <div class="text-xs text-muted-foreground" @click.stop>
                                    <span class="font-mono">{{ r.code }}</span> · {{ r.part_number }}<CopyText :text="r.part_number" />
                                </div>
                            </td>
                            <td class="px-3 py-1.5 text-muted-foreground">{{ r.category }}</td>
                            <td class="px-3 py-1.5">{{ r.current_revision }}</td>
                            <td class="px-3 py-1.5 text-right font-medium tabular-nums">{{ money(r.total_inr) }}</td>
                            <td class="px-3 py-1.5 text-xs">
                                <template v-if="r.costing_uuid">
                                    {{ date(r.costing_at) }} · rev {{ r.costing_revision }}
                                    <span v-if="r.costing_revision !== r.current_revision" class="ml-1 rounded bg-amber-100 px-1.5 text-amber-900">older revision</span>
                                    <span v-if="r.missing_count" class="ml-1 rounded bg-destructive/10 px-1.5 text-destructive">{{ r.missing_count }} missing</span>
                                </template>
                                <span v-else class="text-muted-foreground">no costing yet</span>
                            </td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td colspan="6" class="px-3 py-6 text-center text-muted-foreground">No products with a BOM.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
