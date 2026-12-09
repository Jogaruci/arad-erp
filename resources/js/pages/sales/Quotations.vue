<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { FileText, Plus, Search } from 'lucide-vue-next';
import { reactive, watch } from 'vue';

interface Row {
    uuid: string;
    kind: 'quotation' | 'pi';
    label: string;
    status: string;
    bill_name: string;
    quote_date: string;
    valid_until: string | null;
    currency_code: string;
    total: string;
    customer_ref: string | null;
    lead_uuid: string | null;
    lead_number: string | null;
    user: string | null;
    orders: number;
    expired: boolean;
}

const props = defineProps<{
    filters: { q: string; kind: string; status: string; mine: boolean };
    rows: Row[];
    kinds: Record<string, string>;
    statuses: Record<string, string>;
}>();

const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: 'Quotations', href: '/sales/quotations' },
];
const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('sales.quotes.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const STATUS_CLASS: Record<string, string> = {
    draft: 'bg-muted',
    sent: 'bg-blue-100 text-blue-800 dark:bg-blue-950 dark:text-blue-200',
    accepted: 'bg-green-600 text-white',
    rejected: 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-200',
    superseded: 'bg-gray-200 text-gray-600',
    cancelled: 'bg-gray-200 text-gray-600',
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Quotations and PI" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input v-model="filters.q" type="search" placeholder="Search number, customer, reference, lead…" class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm" />
                </div>
                <select v-model="filters.kind" :class="toolbarSelectClass">
                    <option value="">Quotations and PI</option>
                    <option v-for="(label, key) in kinds" :key="key" :value="key">{{ label }}</option>
                </select>
                <select v-model="filters.status" :class="toolbarSelectClass">
                    <option value="open">Draft, sent, accepted</option>
                    <option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
                    <option value="all">All</option>
                </select>
                <label class="flex items-center gap-2 text-sm"><input v-model="filters.mine" type="checkbox" class="size-4" /> Mine</label>
                <Button size="sm" as-child><Link :href="route('sales.quotes.create')"><Plus /> New quotation</Link></Button>
                <Button size="sm" variant="outline" as-child><Link :href="route('sales.quotes.create', { kind: 'pi' })"><Plus /> New PI</Link></Button>
            </div>
            <p class="text-xs text-muted-foreground">From a lead: "New quotation" in the lead fills in the customer and the products.</p>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="px-3 py-2">Number</th>
                            <th class="px-3 py-2">Customer</th>
                            <th class="px-3 py-2">Lead</th>
                            <th class="px-3 py-2">Date</th>
                            <th class="px-3 py-2">Valid until</th>
                            <th class="px-3 py-2 text-right">Total</th>
                            <th class="px-3 py-2">Status</th>
                            <th class="px-3 py-2">By</th>
                            <th class="w-10 px-3 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!rows.length">
                            <td colspan="9" class="px-3 py-6 text-center text-muted-foreground">No quotations.</td>
                        </tr>
                        <tr v-for="r in rows" :key="r.uuid" class="cursor-pointer border-b hover:bg-muted/40" @click="router.visit(route('sales.quotes.show', r.uuid))">
                            <td class="whitespace-nowrap px-3 py-1.5">
                                <span class="font-medium">{{ r.label }}</span>
                                <span v-if="r.kind === 'pi'" class="ml-1 rounded bg-violet-100 px-1 text-[11px] text-violet-800 dark:bg-violet-950 dark:text-violet-200">PI</span>
                            </td>
                            <td class="px-3 py-1.5">{{ r.bill_name }}<div v-if="r.customer_ref" class="text-xs text-muted-foreground">ref. {{ r.customer_ref }}</div></td>
                            <td class="px-3 py-1.5 text-xs" @click.stop>
                                <Link v-if="r.lead_uuid" :href="route('sales.crm.show', r.lead_uuid)" class="hover:underline">{{ r.lead_number }}</Link>
                            </td>
                            <td class="px-3 py-1.5">{{ date(r.quote_date) }}</td>
                            <td :class="['px-3 py-1.5', r.expired ? 'text-destructive' : '']">{{ date(r.valid_until) }}<span v-if="r.expired"> (expired)</span></td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right tabular-nums">{{ r.total }} {{ r.currency_code }}</td>
                            <td class="px-3 py-1.5">
                                <span :class="['rounded px-1.5 py-0.5 text-xs font-medium', STATUS_CLASS[r.status]]">{{ statuses[r.status] }}</span>
                                <span v-if="r.orders" class="ml-1 text-xs text-muted-foreground">{{ r.orders }} SO</span>
                            </td>
                            <td class="px-3 py-1.5 text-xs">{{ r.user }}</td>
                            <td class="px-3 py-1.5" @click.stop>
                                <a :href="route('sales.quotes.pdf', r.uuid)" target="_blank" class="inline-flex rounded p-1 hover:bg-muted" title="PDF"><FileText class="size-4" /></a>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
