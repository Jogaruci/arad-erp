<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import CustomOrderForm from '@/components/purchase/CustomOrderForm.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import PurchaseTabs from '@/layouts/purchase/PurchaseTabs.vue';
import { Head, router } from '@inertiajs/vue3';
import { Mail, Plus, RotateCcw, Search } from 'lucide-vue-next';
import { reactive, ref, watch } from 'vue';

interface Row {
    uuid: string;
    number: string;
    status: string;
    currency_code: string;
    order_date: string;
    due_date: string | null;
    vendor: string;
    country: string;
    prepared_by: string | null;
    approved_by: string | null;
    lines: number;
    custom_kind: 'goods' | 'service' | null;
    custom_text: string | null;
    mail_new: number;
    mail_count: number;
    total: string | null;
}

const props = defineProps<{
    rows: Row[];
    filters: { status: string; vendor: number | null; q: string; from: string; to: string };
    statuses: Record<string, string>;
    vendors: { id: number; name: string }[];
    pendingApproval: number;
    can: { create: boolean; prices: boolean; custom: boolean };
    currencies: string[];
    vendorCurrencies: Record<number, string>;
}>();
const showCustom = ref(false);

const breadcrumbs = [
    { title: 'Purchase', href: '/purchase' },
    { title: 'PO List', href: '/purchase/pos' },
];

const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('purchase.pos.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const reset = () => Object.assign(filters, { status: 'open', vendor: null, q: '', from: '', to: '' });

const newVendor = ref<number | null>(null);
const create = () => newVendor.value && router.post(route('purchase.pos.store'), { supplier_id: newVendor.value });

const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const statusClass: Record<string, string> = {
    draft: 'bg-muted text-foreground',
    pending_approval: 'bg-amber-100 text-amber-800',
    approved: 'bg-blue-100 text-blue-800',
    sent: 'bg-indigo-100 text-indigo-800',
    partial: 'bg-teal-100 text-teal-800',
    received: 'bg-green-100 text-green-800',
    closed: 'bg-green-50 text-green-700',
    cancelled: 'bg-muted text-muted-foreground line-through',
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="PO List" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><PurchaseTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input
                        v-model="filters.q"
                        type="search"
                        placeholder="Search PO number, vendor, item, part no.…"
                        class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                    />
                </div>
                <select v-model="filters.status" :class="[toolbarSelectClass, 'w-44']">
                    <option value="open">Open</option>
                    <option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
                    <option value="all">All</option>
                </select>
                <select v-model="filters.vendor" :class="[toolbarSelectClass, 'w-44']">
                    <option :value="null">Vendor</option>
                    <option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option>
                </select>
                <label class="flex items-center gap-1 text-sm">From <input v-model="filters.from" type="date" :class="toolbarSelectClass" /></label>
                <label class="flex items-center gap-1 text-sm">To <input v-model="filters.to" type="date" :class="toolbarSelectClass" /></label>
                <Button variant="outline" size="sm" @click="reset"><RotateCcw /> Reset</Button>
                <div v-if="can.create" class="flex items-center gap-1">
                    <select v-model="newVendor" :class="[toolbarSelectClass, 'w-44']">
                        <option :value="null">New PO for vendor…</option>
                        <option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option>
                    </select>
                    <Button size="sm" :disabled="!newVendor" @click="create"><Plus /> New PO</Button>
                </div>
                <Button v-if="can.custom" size="sm" variant="secondary" @click="showCustom = !showCustom"><Plus /> New custom PO</Button>
            </div>

            <CustomOrderForm
                v-if="showCustom"
                target="po"
                :vendors="vendors"
                :currencies="currencies"
                :vendor-currencies="vendorCurrencies"
                @close="showCustom = false"
            />

            <button
                v-if="pendingApproval && filters.status !== 'pending_approval'"
                type="button"
                class="w-full rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-left text-sm text-amber-900 hover:bg-amber-100"
                @click="filters.status = 'pending_approval'"
            >
                {{ pendingApproval }} purchase order(s) waiting for approval – show them
            </button>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="px-3 py-2">PO</th>
                            <th class="px-3 py-2">Vendor</th>
                            <th class="px-3 py-2">Status</th>
                            <th class="px-3 py-2 text-right">Items</th>
                            <th v-if="can.prices" class="px-3 py-2 text-right">Total</th>
                            <th class="px-3 py-2">Date / delivery</th>
                            <th class="px-3 py-2">Prepared / approved</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="r in rows"
                            :key="r.uuid"
                            :class="['cursor-pointer border-b', r.custom_kind ? 'bg-violet-50 hover:bg-violet-100 dark:bg-violet-950/20' : 'hover:bg-muted/40']"
                            @click="router.visit(route('purchase.pos.show', r.uuid))"
                        >
                            <td class="whitespace-nowrap px-3 py-2 font-mono text-xs">{{ r.number }}
                                <span
                                    v-if="r.mail_new > 0"
                                    class="ml-1 inline-flex items-center gap-0.5 rounded bg-green-100 px-1 py-0.5 font-sans text-[10px] font-semibold text-green-800"
                                    :title="`${r.mail_new} new e-mail(s) from the vendor`"
                                    ><Mail class="size-3" />{{ r.mail_new }}</span
                                >
                                <Mail v-else-if="r.mail_count > 0" class="ml-1 inline size-3 text-muted-foreground" title="E-mailed" />
                            </td>
                            <td class="px-3 py-2">
                                {{ r.vendor }} <span class="text-xs text-muted-foreground">{{ r.country }}</span>
                                <div v-if="r.custom_kind" class="mt-0.5 text-xs">
                                    <span class="mr-1 rounded bg-violet-600 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-white">custom · {{ r.custom_kind }}</span>
                                    <span class="line-clamp-1 text-muted-foreground">{{ r.custom_text }}</span>
                                </div>
                            </td>
                            <td class="px-3 py-2">
                                <span :class="['whitespace-nowrap rounded-full px-2 py-0.5 text-xs', statusClass[r.status]]">{{ statuses[r.status] }}</span>
                            </td>
                            <td class="px-3 py-2 text-right">{{ r.lines }}</td>
                            <td v-if="can.prices" class="whitespace-nowrap px-3 py-2 text-right font-medium">{{ r.currency_code }} {{ r.total }}</td>
                            <td class="whitespace-nowrap px-3 py-2 text-muted-foreground">
                                {{ date(r.order_date) }}<span v-if="r.due_date"> → {{ date(r.due_date) }}</span>
                            </td>
                            <td class="px-3 py-2 text-xs text-muted-foreground">
                                {{ r.prepared_by }}<span v-if="r.approved_by"> / {{ r.approved_by }}</span>
                            </td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td colspan="7" class="px-3 py-8 text-center text-muted-foreground">No purchase orders. Open a quoted RFQ and use “Add this RFQ to PO”.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
