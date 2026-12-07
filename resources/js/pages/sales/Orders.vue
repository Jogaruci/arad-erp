<script setup lang="ts">
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { CheckCircle2, ImageOff, Plus, RotateCcw, Search } from 'lucide-vue-next';
import { reactive, watch } from 'vue';

interface Row {
    uuid: string;
    number: string;
    status: string;
    quantity: string;
    production_quantity: string | null;
    shipped?: string;
    unit_price: string | null;
    currency_code: string;
    total: string | null;
    due_date: string | null;
    priority: number;
    customer_ref: string | null;
    created_at: string;
    customer: string;
    code: string;
    name: string;
    part_number: string | null;
    unit_code: string;
    wo_uuid: string | null;
    wo_number: string | null;
    wo_status: string | null;
    wo_completed: string | null;
    created_by: string | null;
    done: boolean;
    thumb: string | null;
}

const props = defineProps<{
    rows: Row[];
    filters: { status: string; q: string; customer: number | null; from: string; to: string };
    statuses: Record<string, string>;
    customers: { id: number; name: string }[];
}>();
const { can } = usePermissions();
const breadcrumbs = [{ title: 'Sales', href: '/sales' }];

const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('sales.orders.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const reset = () => Object.assign(filters, { status: 'open', q: '', customer: null, from: '', to: '' });
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const statusClass: Record<string, string> = {
    draft: 'bg-muted text-foreground',
    sent: 'bg-amber-100 text-amber-800',
    approved: 'bg-blue-100 text-blue-800',
    converted: 'bg-violet-100 text-violet-800',
    cancelled: 'bg-muted text-muted-foreground line-through',
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Sales Orders" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input v-model="filters.q" type="search" placeholder="Search SO number, customer, product, customer PO…" class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm" />
                </div>
                <select v-model="filters.status" :class="[toolbarSelectClass, 'w-44']">
                    <option value="open">Open</option>
                    <option value="done">Done (produced)</option>
                    <option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
                    <option value="all">All</option>
                </select>
                <select v-model="filters.customer" :class="[toolbarSelectClass, 'w-48']">
                    <option :value="null">Customer</option>
                    <option v-for="c in customers" :key="c.id" :value="c.id">{{ c.name }}</option>
                </select>
                <label class="flex items-center gap-1 text-sm">From <input v-model="filters.from" type="date" :class="toolbarSelectClass" /></label>
                <label class="flex items-center gap-1 text-sm">To <input v-model="filters.to" type="date" :class="toolbarSelectClass" /></label>
                <Button variant="outline" size="sm" @click="reset"><RotateCcw /> Reset</Button>
                <Button v-if="can('sales.order.manage')" size="sm" variant="secondary" as-child>
                    <Link :href="route('sales.orders.create')"><Plus /> New sales order</Link>
                </Button>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-12 px-2 py-2">Photo</th>
                            <th class="px-3 py-2">SO</th>
                            <th class="px-3 py-2">Customer</th>
                            <th class="px-3 py-2">Product</th>
                            <th class="px-3 py-2 text-right">Quantity</th>
                            <th class="px-3 py-2 text-right">Value</th>
                            <th class="px-3 py-2">Due</th>
                            <th class="px-3 py-2">Status</th>
                            <th class="px-3 py-2">Work order</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="r in rows"
                            :key="r.uuid"
                            :class="['cursor-pointer border-b hover:bg-muted/40', r.done ? 'bg-green-50 dark:bg-green-950/20' : '']"
                            @click="router.visit(route('sales.orders.show', r.uuid))"
                        >
                            <td class="px-2 py-1">
                                <img v-if="r.thumb" :src="r.thumb" alt="" loading="lazy" class="size-9 rounded border object-cover" />
                                <div v-else class="flex size-9 items-center justify-center rounded border bg-muted"><ImageOff class="size-4 text-muted-foreground" /></div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5">
                                <span class="font-mono text-xs">{{ r.number }}</span>
                                <span v-if="r.priority === 2" class="ml-1 rounded bg-red-600 px-1 text-[10px] font-semibold text-white">SUPER URGENT</span>
                                <span v-else-if="r.priority === 1" class="ml-1 rounded bg-amber-500 px-1 text-[10px] font-semibold text-white">URGENT</span>
                                <div v-if="r.customer_ref" class="text-[11px] text-muted-foreground">PO {{ r.customer_ref }}</div>
                            </td>
                            <td class="px-3 py-1.5">{{ r.customer }}</td>
                            <td class="px-3 py-1.5">
                                <div class="font-medium">{{ r.name }}</div>
                                <div class="text-xs text-muted-foreground">{{ r.part_number }}<CopyText :text="r.part_number" /></div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">
                                {{ r.quantity }} <span class="text-xs text-muted-foreground">{{ r.unit_code }}</span>
                                <div v-if="r.production_quantity && r.production_quantity !== r.quantity" class="text-[11px] text-muted-foreground">
                                    production {{ r.production_quantity }}
                                </div>
                                <div
                                    v-if="r.shipped && Number(r.shipped) > 0"
                                    :class="['text-[11px]', Number(r.shipped) >= Number(r.quantity) ? 'text-green-700' : 'text-amber-700']"
                                >
                                    shipped {{ r.shipped }} / {{ r.quantity }}
                                </div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">{{ r.total ? `${r.currency_code} ${r.total}` : '' }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5">{{ date(r.due_date) }}</td>
                            <td class="px-3 py-1.5">
                                <span v-if="r.done" class="inline-flex items-center gap-1 rounded-full bg-green-600 px-2 py-0.5 text-xs font-medium text-white">
                                    <CheckCircle2 class="size-3" /> Done
                                </span>
                                <span v-else :class="['rounded-full px-2 py-0.5 text-xs', statusClass[r.status]]">{{ statuses[r.status] }}</span>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-xs">
                                <template v-if="r.wo_number">{{ r.wo_number }} · {{ r.wo_status }}</template>
                            </td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td colspan="9" class="px-3 py-8 text-center text-muted-foreground">No sales orders.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
