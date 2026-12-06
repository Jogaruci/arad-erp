<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { Head, router } from '@inertiajs/vue3';
import { Plus, Search } from 'lucide-vue-next';
import { reactive, ref, watch } from 'vue';

interface Row {
    uuid: string;
    number: string;
    status: string;
    delivery_date: string;
    carrier: string | null;
    tracking_no: string | null;
    shipped_at: string | null;
    customer: string;
    created_by: string | null;
    pieces: string;
    serials: number;
}

const props = defineProps<{
    rows: Row[];
    filters: { status: string; q: string };
    statuses: Record<string, string>;
    customers: { id: number; name: string }[];
    orders: { uuid: string; number: string; customer: string; part_number: string | null; quantity: string }[];
    canManage: boolean;
}>();

const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: 'Delivery notes', href: '/sales/deliveries' },
];
const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('sales.deliveries.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const order = ref<string | null>(null);
const customer = ref<number | null>(null);
const create = () => router.post(route('sales.deliveries.store'), order.value ? { order_uuid: order.value } : { customer_id: customer.value });
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const statusClass: Record<string, string> = {
    draft: 'bg-muted text-foreground',
    shipped: 'bg-green-100 text-green-800',
    cancelled: 'bg-muted text-muted-foreground line-through',
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Delivery notes" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input
                        v-model="filters.q"
                        type="search"
                        placeholder="Search DN, customer, tracking, serial number…"
                        class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                    />
                </div>
                <select v-model="filters.status" :class="[toolbarSelectClass, 'w-36']">
                    <option value="all">All</option>
                    <option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
                </select>
                <template v-if="canManage">
                    <select v-model="order" :class="[toolbarSelectClass, 'w-64']" @change="customer = null">
                        <option :value="null">New from sales order…</option>
                        <option v-for="o in orders" :key="o.uuid" :value="o.uuid">{{ o.number }} · {{ o.customer }} · {{ o.part_number }}</option>
                    </select>
                    <select v-if="!order" v-model="customer" :class="[toolbarSelectClass, 'w-48']">
                        <option :value="null">… or for customer</option>
                        <option v-for="c in customers" :key="c.id" :value="c.id">{{ c.name }}</option>
                    </select>
                    <Button size="sm" :disabled="!order && !customer" @click="create"><Plus /> New delivery note</Button>
                </template>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="px-3 py-2">DN</th>
                            <th class="px-3 py-2">Customer</th>
                            <th class="px-3 py-2">Status</th>
                            <th class="px-3 py-2 text-right">Pieces / serials</th>
                            <th class="px-3 py-2">Date</th>
                            <th class="px-3 py-2">Carrier / tracking</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.uuid" class="cursor-pointer border-b hover:bg-muted/40" @click="router.visit(route('sales.deliveries.show', r.uuid))">
                            <td class="whitespace-nowrap px-3 py-2 font-mono text-xs">{{ r.number }}</td>
                            <td class="px-3 py-2">{{ r.customer }}</td>
                            <td class="px-3 py-2">
                                <span :class="['rounded-full px-2 py-0.5 text-xs', statusClass[r.status]]">{{ statuses[r.status] }}</span>
                            </td>
                            <td class="px-3 py-2 text-right">{{ r.pieces }} <span class="text-xs text-muted-foreground">/ {{ r.serials }}</span></td>
                            <td class="px-3 py-2 text-xs text-muted-foreground">{{ date(r.delivery_date) }}</td>
                            <td class="px-3 py-2 text-xs">{{ r.carrier }} {{ r.tracking_no }}</td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td colspan="6" class="px-3 py-8 text-center text-muted-foreground">No delivery notes.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
