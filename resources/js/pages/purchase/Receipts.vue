<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import PurchaseTabs from '@/layouts/purchase/PurchaseTabs.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { PackageCheck, Search } from 'lucide-vue-next';
import { reactive, ref, watch } from 'vue';

interface Row {
    uuid: string;
    number: string;
    status: string;
    vendor_ref: string | null;
    created_at: string;
    sent_at: string | null;
    confirmed_at: string | null;
    po_number: string;
    po_uuid: string;
    vendor: string;
    created_by: string | null;
    confirmed_by: string | null;
    lines: number;
    rejected: string;
}

const props = defineProps<{
    rows: Row[];
    filters: { status: string; q: string };
    statuses: Record<string, string>;
    toCheck: number;
    receivable: { uuid: string; number: string; vendor: string; status: string }[];
}>();

const breadcrumbs = [
    { title: 'Purchase', href: '/purchase' },
    { title: 'Receipt Notes', href: '/purchase/receipts' },
];
const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('purchase.receipts.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const po = ref<string | null>(null);
const create = () => po.value && router.post(route('purchase.receipts.store'), { po_uuid: po.value });
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const statusClass: Record<string, string> = {
    draft: 'bg-muted text-foreground',
    checking: 'bg-amber-100 text-amber-800',
    confirmed: 'bg-green-100 text-green-800',
    cancelled: 'bg-muted text-muted-foreground line-through',
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Receipt Notes" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><PurchaseTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input
                        v-model="filters.q"
                        type="search"
                        placeholder="Search RN, PO, vendor, vendor ref.…"
                        class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                    />
                </div>
                <select v-model="filters.status" :class="[toolbarSelectClass, 'w-44']">
                    <option value="open">Open</option>
                    <option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
                    <option value="all">All</option>
                </select>
                <div v-if="receivable.length" class="flex items-center gap-1">
                    <select v-model="po" :class="[toolbarSelectClass, 'w-64']">
                        <option :value="null">Receive goods of PO…</option>
                        <option v-for="p in receivable" :key="p.uuid" :value="p.uuid">{{ p.number }} · {{ p.vendor }}</option>
                    </select>
                    <Button size="sm" :disabled="!po" @click="create"><PackageCheck /> New RN</Button>
                </div>
            </div>

            <button
                v-if="toCheck && filters.status !== 'checking'"
                type="button"
                class="w-full rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-left text-sm text-amber-900 hover:bg-amber-100"
                @click="filters.status = 'checking'"
            >
                {{ toCheck }} receipt note(s) waiting for production to count the goods – show them
            </button>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="px-3 py-2">RN</th>
                            <th class="px-3 py-2">PO / vendor</th>
                            <th class="px-3 py-2">Status</th>
                            <th class="px-3 py-2 text-right">Lines</th>
                            <th class="px-3 py-2">Vendor ref.</th>
                            <th class="px-3 py-2">Created / checked</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.uuid" class="cursor-pointer border-b hover:bg-muted/40" @click="router.visit(route('purchase.receipts.show', r.uuid))">
                            <td class="whitespace-nowrap px-3 py-2 font-mono text-xs">{{ r.number }}</td>
                            <td class="px-3 py-2">
                                <Link :href="route('purchase.pos.show', r.po_uuid)" class="font-mono text-xs text-primary hover:underline" @click.stop>{{ r.po_number }}</Link>
                                · {{ r.vendor }}
                            </td>
                            <td class="px-3 py-2">
                                <span :class="['whitespace-nowrap rounded-full px-2 py-0.5 text-xs', statusClass[r.status]]">{{ statuses[r.status] }}</span>
                                <span v-if="Number(r.rejected) > 0" class="ml-1 text-xs text-destructive">{{ r.rejected }} rejected</span>
                            </td>
                            <td class="px-3 py-2 text-right">{{ r.lines }}</td>
                            <td class="px-3 py-2 text-muted-foreground">{{ r.vendor_ref }}</td>
                            <td class="px-3 py-2 text-xs text-muted-foreground">
                                {{ date(r.created_at) }} · {{ r.created_by }}
                                <template v-if="r.confirmed_at"><br />checked {{ date(r.confirmed_at) }} · {{ r.confirmed_by }}</template>
                            </td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td colspan="6" class="px-3 py-8 text-center text-muted-foreground">No receipt notes. Make one from an approved or sent PO.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
