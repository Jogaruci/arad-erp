<script setup lang="ts">
/** Products Catalog: products selected for sale, with the stock in every warehouse (a tab of Sales and of Inventory). */
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { selectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import InventoryTabs from '@/layouts/inventory/InventoryTabs.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ChevronDown, ChevronRight, FileText, Package, Search, Settings } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface Row {
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    description: string | null;
    status: string;
    unit: string;
    is_assembly: boolean;
    lifecycle: string | null;
    category: string | null;
    section: string | null;
    manufacturer: string | null;
    thumb: string | null;
    image: string | null;
    stock: Record<number, string>;
    total: string;
    reserved: string;
    free: string;
    price: string | null;
    currency: string | null;
    documents: { uuid: string; title: string }[];
}

const props = defineProps<{
    area: 'sales' | 'inventory';
    filters: { q: string; category: number | null };
    warehouses: { id: number; code: string; name: string }[];
    rows: Row[];
    total: number;
    limit: number;
    categories: { id: number; name: string; section: string; depth: number; n: number }[];
    can: { manage: boolean; inventory: boolean; documents: boolean };
}>();

const base = computed(() => (props.area === 'inventory' ? '/inventory/catalog' : '/sales/catalog'));
const breadcrumbs = computed(() => [
    props.area === 'inventory' ? { title: 'Inventory', href: '/inventory' } : { title: 'Sales', href: '/sales' },
    { title: 'Products Catalog', href: base.value },
]);

const q = ref(props.filters.q);
const category = ref<number | null>(props.filters.category);
function apply() {
    router.get(base.value, { q: q.value || undefined, category: category.value ?? undefined }, { preserveState: true, preserveScroll: true });
}
let timer: ReturnType<typeof setTimeout> | undefined;
function typed() {
    clearTimeout(timer);
    timer = setTimeout(apply, 350);
}

const sections = computed(() => [...new Set(props.categories.map((c) => c.section))]);
const showPrice = computed(() => props.rows.some((r) => r.currency !== null));
const open = ref<string | null>(null);
const toggle = (u: string) => (open.value = open.value === u ? null : u);
const neg = (v: string) => Number(v) < 0;
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Products Catalog" />
        <div class="space-y-4 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <InventoryTabs v-if="area === 'inventory'" />
                <SalesTabs v-else />
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <h2 class="mr-2 flex items-center gap-2 text-lg font-semibold"><Package class="size-5" /> Products Catalog</h2>
                <div class="relative min-w-56 flex-1 sm:max-w-md">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input
                        v-model="q"
                        type="search"
                        placeholder="Search: part no., name, code, manufacturer…"
                        class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                        @input="typed"
                    />
                </div>
                <select v-model="category" :class="[selectClass, 'max-w-xs']" @change="apply">
                    <option :value="null">All categories</option>
                    <optgroup v-for="s in sections" :key="s" :label="s">
                        <option v-for="c in categories.filter((x) => x.section === s)" :key="c.id" :value="c.id">
                            {{ '  '.repeat(Math.max(0, c.depth - 1)) }}{{ c.name }} ({{ c.n }})
                        </option>
                    </optgroup>
                </select>
                <Button v-if="can.manage" variant="outline" size="sm" class="ml-auto" as-child>
                    <Link href="/sales/settings/catalog"><Settings /> Catalog Settings</Link>
                </Button>
            </div>
            <p class="text-xs text-muted-foreground">
                Products selected for sale – Sales can offer only these. {{ total }} product(s)<template v-if="total > limit">, the first {{ limit }} shown – search to narrow</template>.
                Free = stock − reserved for production (work orders with parts ordered).
            </p>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted text-xs uppercase text-muted-foreground">
                        <tr>
                            <th class="w-6"></th>
                            <th class="w-12 px-2 py-2"></th>
                            <th class="px-3 py-2">Product</th>
                            <th class="px-3 py-2">Category</th>
                            <th v-for="w in warehouses" :key="w.id" class="whitespace-nowrap px-3 py-2 text-right" :title="w.name">{{ w.code || w.name }}</th>
                            <th class="px-3 py-2 text-right">Total</th>
                            <th class="px-3 py-2 text-right" title="Reserved for production">Reserved</th>
                            <th class="px-3 py-2 text-right">Free</th>
                            <th v-if="showPrice" class="px-3 py-2 text-right">List price</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="r in rows" :key="r.uuid">
                            <tr :class="['cursor-pointer border-t hover:bg-muted/40', r.status === 'inactive' ? 'text-muted-foreground' : '']" @click="toggle(r.uuid)">
                                <td class="pl-2 text-muted-foreground">
                                    <component :is="open === r.uuid ? ChevronDown : ChevronRight" class="size-4" />
                                </td>
                                <td class="px-2 py-1">
                                    <img v-if="r.thumb" :src="r.thumb" alt="" loading="lazy" class="size-10 rounded border object-cover" />
                                    <div v-else class="size-10 rounded border bg-muted"></div>
                                </td>
                                <td class="px-3 py-1">
                                    <div class="font-medium">{{ r.part_number || r.code }}</div>
                                    <div class="text-xs">{{ r.name }}</div>
                                    <div class="text-[11px] text-muted-foreground">
                                        {{ r.code }}<template v-if="r.manufacturer"> · {{ r.manufacturer }}</template>
                                        <template v-if="r.status === 'inactive'"> · inactive</template>
                                        <template v-if="r.documents.length"> · <FileText class="inline size-3" /> {{ r.documents.length }}</template>
                                    </div>
                                </td>
                                <td class="px-3 py-1 text-xs text-muted-foreground">{{ r.section }}<br />{{ r.category }}</td>
                                <td v-for="w in warehouses" :key="w.id" class="whitespace-nowrap px-3 py-1 text-right tabular-nums">
                                    <span v-if="r.stock[w.id] && Number(r.stock[w.id]) !== 0">{{ r.stock[w.id] }}</span>
                                    <span v-else class="text-muted-foreground/50">0</span>
                                </td>
                                <td class="whitespace-nowrap px-3 py-1 text-right font-medium tabular-nums">{{ r.total }} <span class="text-xs font-normal text-muted-foreground">{{ r.unit }}</span></td>
                                <td class="whitespace-nowrap px-3 py-1 text-right tabular-nums text-amber-700 dark:text-amber-400">{{ Number(r.reserved) ? r.reserved : '' }}</td>
                                <td :class="['whitespace-nowrap px-3 py-1 text-right font-semibold tabular-nums', neg(r.free) ? 'text-red-600' : Number(r.free) > 0 ? 'text-green-700 dark:text-green-400' : 'text-muted-foreground']">
                                    {{ r.free }}
                                </td>
                                <td v-if="showPrice" class="whitespace-nowrap px-3 py-1 text-right tabular-nums">
                                    <template v-if="r.price">{{ r.price }} <span class="text-xs text-muted-foreground">{{ r.currency }}</span></template>
                                    <span v-else class="text-xs text-muted-foreground">—</span>
                                </td>
                            </tr>
                            <tr v-if="open === r.uuid" class="bg-muted/20">
                                <td></td>
                                <td :colspan="5 + warehouses.length + (showPrice ? 1 : 0)" class="px-3 py-3">
                                    <div class="flex flex-wrap gap-4">
                                        <img v-if="r.image" :src="r.image" alt="" class="max-h-48 rounded border bg-white object-contain" />
                                        <div class="min-w-64 flex-1 space-y-2 text-sm">
                                            <p v-if="r.description" class="whitespace-pre-line">{{ r.description }}</p>
                                            <p class="text-xs text-muted-foreground">
                                                {{ r.is_assembly ? 'Own product (BOM) – can be ordered with a sales order.' : 'Bought product – quotations and PI only.' }}
                                                <template v-if="r.lifecycle && r.lifecycle !== 'unknown'"> Lifecycle: {{ r.lifecycle }}.</template>
                                            </p>
                                            <div v-if="r.documents.length">
                                                <div class="text-xs font-medium uppercase text-muted-foreground">Documents</div>
                                                <template v-for="d in r.documents" :key="d.uuid">
                                                    <a v-if="can.documents" :href="route('sales.crm.documents.file', d.uuid)" target="_blank" class="mr-3 inline-flex items-center gap-1 text-primary hover:underline">
                                                        <FileText class="size-3.5" /> {{ d.title }}
                                                    </a>
                                                    <span v-else class="mr-3 inline-flex items-center gap-1"><FileText class="size-3.5" /> {{ d.title }}</span>
                                                </template>
                                            </div>
                                            <Link v-if="can.inventory" :href="`/inventory?item=${r.uuid}`" class="text-xs text-primary hover:underline">Open in Inventory</Link>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        </template>
                        <tr v-if="!rows.length">
                            <td :colspan="7 + warehouses.length + (showPrice ? 1 : 0)" class="px-3 py-8 text-center text-muted-foreground">
                                <template v-if="filters.q || filters.category">No product matches.</template>
                                <template v-else>
                                    The catalog is empty.<template v-if="can.manage">
                                        Allow categories in Inventory → Settings → Categories, then add products in
                                        <Link href="/sales/settings/catalog" class="text-primary underline">Catalog Settings</Link>.</template
                                    >
                                </template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
