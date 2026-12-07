<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Plus, Search } from 'lucide-vue-next';
import { reactive, watch } from 'vue';

interface Row {
    uuid: string;
    number: string;
    status: string;
    reason: string | null;
    created_at: string;
    received_at: string | null;
    customer: string;
    delivery_number: string | null;
    pieces: string;
    in_repair: number;
}

const props = defineProps<{
    rows: Row[];
    filters: { status: string; q: string };
    statuses: Record<string, string>;
    customers: { id: number; name: string }[];
    canManage: boolean;
}>();

const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: 'Returns (RMA)', href: '/sales/returns' },
];
const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('sales.returns.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const form = useForm({ serial: '', customer_id: null as number | null });
const create = () => form.post(route('sales.returns.store'));
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const statusClass: Record<string, string> = {
    draft: 'bg-muted text-foreground',
    open: 'bg-amber-100 text-amber-800',
    closed: 'bg-green-100 text-green-800',
    cancelled: 'bg-muted text-muted-foreground line-through',
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Returns (RMA)" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>

            <div v-if="canManage" class="flex flex-wrap items-end gap-2 rounded-xl border p-3">
                <label class="grid gap-1 text-sm">
                    Scan a returned serial number
                    <input
                        v-model="form.serial"
                        type="text"
                        autocomplete="off"
                        placeholder="serial number"
                        class="h-9 w-72 rounded-md border-2 border-primary/50 bg-background px-2 font-mono text-sm"
                        @keydown.enter.prevent="create"
                    />
                </label>
                <span class="pb-2 text-sm text-muted-foreground">or</span>
                <label class="grid gap-1 text-sm">
                    Customer
                    <select v-model="form.customer_id" :class="[toolbarSelectClass, 'w-56']">
                        <option :value="null">Choose…</option>
                        <option v-for="c in customers" :key="c.id" :value="c.id">{{ c.name }}</option>
                    </select>
                </label>
                <Button :disabled="form.processing || (!form.serial && !form.customer_id)" @click="create"><Plus /> New return</Button>
                <InputError class="w-full" :message="form.errors.serial || form.errors.customer_id" />
            </div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input
                        v-model="filters.q"
                        type="search"
                        placeholder="Search RMA, customer, serial number…"
                        class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                    />
                </div>
                <select v-model="filters.status" :class="[toolbarSelectClass, 'w-36']">
                    <option value="all">All</option>
                    <option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
                </select>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="px-3 py-2">RMA</th>
                            <th class="px-3 py-2">Customer</th>
                            <th class="px-3 py-2">Status</th>
                            <th class="px-3 py-2 text-right">Pieces</th>
                            <th class="px-3 py-2">Reason</th>
                            <th class="px-3 py-2">Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.uuid" class="cursor-pointer border-b hover:bg-muted/40" @click="router.visit(route('sales.returns.show', r.uuid))">
                            <td class="whitespace-nowrap px-3 py-2 font-mono text-xs">{{ r.number }}</td>
                            <td class="px-3 py-2">
                                {{ r.customer }} <span v-if="r.delivery_number" class="font-mono text-xs text-muted-foreground">{{ r.delivery_number }}</span>
                            </td>
                            <td class="px-3 py-2">
                                <span :class="['rounded-full px-2 py-0.5 text-xs', statusClass[r.status]]">{{ statuses[r.status] }}</span>
                                <span v-if="r.in_repair" class="ml-1 text-xs text-amber-700">{{ r.in_repair }} in repair</span>
                            </td>
                            <td class="px-3 py-2 text-right">{{ r.pieces }}</td>
                            <td class="px-3 py-2 text-muted-foreground">{{ r.reason }}</td>
                            <td class="px-3 py-2 text-xs text-muted-foreground">{{ date(r.received_at ?? r.created_at) }}</td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td colspan="6" class="px-3 py-8 text-center text-muted-foreground">No returns.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
