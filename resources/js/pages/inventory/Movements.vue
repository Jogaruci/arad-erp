<script setup lang="ts">
import InventoryTabs from '@/layouts/inventory/InventoryTabs.vue';
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ImageOff, Plus, RotateCcw, Search } from 'lucide-vue-next';
import { reactive, watch } from 'vue';

interface Row {
    id: number;
    quantity: string;
    movement_type: string;
    reference_type: string | null;
    note: string | null;
    occurred_at: string;
    item_uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    unit_code: string;
    warehouse: string;
    user: string | null;
    thumb: string | null;
    link: { label: string; url: string } | null;
}

const props = defineProps<{
    rows: Row[];
    filters: { q: string; type: string; direction: string; reference: string; from: string; to: string; warehouse: number | null };
    page: number;
    hasMore: boolean;
    types: Record<string, string>;
    warehouses: { id: number; code: string; name: string }[];
    canMove?: boolean;
}>();

const breadcrumbs = [
    { title: 'Inventory', href: '/inventory' },
    { title: 'Stock movements', href: '/inventory/movements' },
];
const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
const load = (page = 1) => router.get(route('inventory.movements.index'), { ...filters, page }, { preserveState: true, preserveScroll: page !== 1, replace: true });
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => load(1), 300);
});
const reset = () => Object.assign(filters, { q: '', type: '', direction: '', reference: '', from: '', to: '', warehouse: null });
const time = (v: string) => `${v.slice(0, 10).split('-').reverse().join('/')} ${v.slice(11, 16)}`;
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Stock movements" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><InventoryTabs /></div>
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input v-model="filters.q" type="search" placeholder="Search item, WO number, note…" class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm" />
                </div>
                <select v-model="filters.type" :class="[toolbarSelectClass, 'w-40']">
                    <option value="">All types</option>
                    <option v-for="(label, key) in types" :key="key" :value="key">{{ label }}</option>
                </select>
                <select v-model="filters.direction" :class="[toolbarSelectClass, 'w-28']">
                    <option value="">In + out</option>
                    <option value="in">In</option>
                    <option value="out">Out</option>
                </select>
                <select v-model="filters.reference" :class="[toolbarSelectClass, 'w-40']">
                    <option value="">Any document</option>
                    <option value="work_order">Work orders</option>
                    <option value="receipt_note">Receipt notes</option>
                    <option value="delivery_note">Delivery notes</option>
                    <option value="customer_return">Customer returns</option>
                    <option value="manual">Manual</option>
                    <option value="stock_count">Stock counts</option>
                    <option value="import">Import</option>
                </select>
                <select v-if="warehouses.length > 1" v-model="filters.warehouse" :class="[toolbarSelectClass, 'w-36']">
                    <option :value="null">All warehouses</option>
                    <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.code }}</option>
                </select>
                <label class="flex items-center gap-1 text-sm">From <input v-model="filters.from" type="date" :class="toolbarSelectClass" /></label>
                <label class="flex items-center gap-1 text-sm">To <input v-model="filters.to" type="date" :class="toolbarSelectClass" /></label>
                <Button variant="outline" size="sm" @click="reset"><RotateCcw /> Reset</Button>
                <Button v-if="canMove" size="sm" as-child>
                    <Link :href="route('inventory.movements.create')"><Plus /> New movement</Link>
                </Button>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="px-3 py-2">Date</th>
                            <th class="w-12 px-2 py-2">Photo</th>
                            <th class="px-3 py-2">Item</th>
                            <th class="px-3 py-2 text-right">Quantity</th>
                            <th class="px-3 py-2">Type</th>
                            <th class="px-3 py-2">Document</th>
                            <th class="px-3 py-2">Warehouse</th>
                            <th class="px-3 py-2">User</th>
                            <th class="px-3 py-2">Note</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.id" class="border-b">
                            <td class="whitespace-nowrap px-3 py-1.5 text-muted-foreground">{{ time(r.occurred_at) }}</td>
                            <td class="px-2 py-1">
                                <img v-if="r.thumb" :src="r.thumb" alt="" loading="lazy" class="size-8 rounded border object-cover" />
                                <div v-else class="flex size-8 items-center justify-center rounded border bg-muted"><ImageOff class="size-3.5 text-muted-foreground" /></div>
                            </td>
                            <td class="px-3 py-1.5">
                                <div class="font-medium">{{ r.name }}</div>
                                <div class="text-xs text-muted-foreground"><span class="font-mono">{{ r.code }}</span> · {{ r.part_number }}<CopyText :text="r.part_number" /></div>
                            </td>
                            <td :class="['whitespace-nowrap px-3 py-1.5 text-right font-semibold', Number(r.quantity) > 0 ? 'text-primary' : 'text-red-600']">
                                {{ Number(r.quantity) > 0 ? '+' : '' }}{{ r.quantity }} <span class="text-xs font-normal text-muted-foreground">{{ r.unit_code }}</span>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5">{{ types[r.movement_type] ?? r.movement_type }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5">
                                <Link v-if="r.link" :href="r.link.url" class="text-primary hover:underline">{{ r.link.label }}</Link>
                                <span v-else class="text-xs text-muted-foreground">{{ r.reference_type }}</span>
                            </td>
                            <td class="px-3 py-1.5">{{ r.warehouse }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5">{{ r.user }}</td>
                            <td class="px-3 py-1.5 text-xs text-muted-foreground">{{ r.note }}</td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td colspan="9" class="px-3 py-8 text-center text-muted-foreground">No movements.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="flex items-center justify-center gap-2">
                <Button variant="outline" size="sm" :disabled="page <= 1" @click="load(page - 1)">Newer</Button>
                <span class="text-sm text-muted-foreground">Page {{ page }}</span>
                <Button variant="outline" size="sm" :disabled="!hasMore" @click="load(page + 1)">Older</Button>
            </div>
        </div>
    </AppLayout>
</template>
