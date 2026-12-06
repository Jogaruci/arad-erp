<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import AppLayout from '@/layouts/AppLayout.vue';
import PurchaseTabs from '@/layouts/purchase/PurchaseTabs.vue';
import { Head, router } from '@inertiajs/vue3';
import { Search } from 'lucide-vue-next';
import { reactive, watch } from 'vue';

interface Row {
    uuid: string;
    number: string;
    status: string;
    resolution: string | null;
    created_at: string;
    sent_at: string | null;
    closed_at: string | null;
    vendor: string;
    receipt_number: string | null;
    po_number: string | null;
    lines: number;
    pieces: string;
}

const props = defineProps<{
    rows: Row[];
    filters: { status: string; q: string };
    statuses: Record<string, string>;
    resolutions: Record<string, string>;
}>();

const breadcrumbs = [
    { title: 'Purchase', href: '/purchase' },
    { title: 'Returns', href: '/purchase/returns' },
];
const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('purchase.returns.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const statusClass: Record<string, string> = {
    draft: 'bg-muted text-foreground',
    sent: 'bg-amber-100 text-amber-800',
    closed: 'bg-green-100 text-green-800',
    cancelled: 'bg-muted text-muted-foreground line-through',
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Returns" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><PurchaseTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input
                        v-model="filters.q"
                        type="search"
                        placeholder="Search return, PO, vendor…"
                        class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                    />
                </div>
                <select v-model="filters.status" :class="[toolbarSelectClass, 'w-44']">
                    <option value="open">Open</option>
                    <option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
                    <option value="all">All</option>
                </select>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="px-3 py-2">Return</th>
                            <th class="px-3 py-2">Vendor</th>
                            <th class="px-3 py-2">From</th>
                            <th class="px-3 py-2">Status</th>
                            <th class="px-3 py-2 text-right">Pieces</th>
                            <th class="px-3 py-2">Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.uuid" class="cursor-pointer border-b hover:bg-muted/40" @click="router.visit(route('purchase.returns.show', r.uuid))">
                            <td class="whitespace-nowrap px-3 py-2 font-mono text-xs">{{ r.number }}</td>
                            <td class="px-3 py-2">{{ r.vendor }}</td>
                            <td class="px-3 py-2 font-mono text-xs text-muted-foreground">{{ r.receipt_number }} · {{ r.po_number }}</td>
                            <td class="px-3 py-2">
                                <span :class="['whitespace-nowrap rounded-full px-2 py-0.5 text-xs', statusClass[r.status]]">{{ statuses[r.status] }}</span>
                                <span v-if="r.resolution" class="ml-1 text-xs text-muted-foreground">{{ resolutions[r.resolution] }}</span>
                            </td>
                            <td class="px-3 py-2 text-right">{{ r.pieces }} <span class="text-xs text-muted-foreground">({{ r.lines }} line(s))</span></td>
                            <td class="px-3 py-2 text-xs text-muted-foreground">
                                {{ date(r.created_at) }}<span v-if="r.sent_at"> · sent {{ date(r.sent_at) }}</span
                                ><span v-if="r.closed_at"> · closed {{ date(r.closed_at) }}</span>
                            </td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td colspan="6" class="px-3 py-8 text-center text-muted-foreground">
                                No returns. They are made automatically when production rejects pieces on a receipt note.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
