<script setup lang="ts">
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import AppLayout from '@/layouts/AppLayout.vue';
import ProductionTabs from '@/layouts/production/ProductionTabs.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Search } from 'lucide-vue-next';
import { reactive, ref, watch } from 'vue';

interface Row {
    uuid: string;
    serial: string;
    status: string;
    source: string;
    attributes: Record<string, string>;
    produced_at: string;
    shipped_at: string | null;
    item_uuid: string;
    part_number: string | null;
    name: string;
    wo_uuid: string | null;
    wo_number: string | null;
    customer: string | null;
    delivery_uuid: string | null;
    delivery_number: string | null;
}

const props = defineProps<{
    rows: Row[];
    total: number;
    filters: { q: string; status: string };
    statuses: Record<string, string>;
    sources: Record<string, string>;
    attributeLabels: Record<string, string>;
}>();

const breadcrumbs = [
    { title: 'Production', href: '/production' },
    { title: 'Serial numbers', href: '/production/serials' },
];
const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('production.serials.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const open = ref<string | null>(null);
const ordered = (a: Record<string, string>) => {
    const known = Object.keys(props.attributeLabels).filter((k) => k in a);
    return [...known, ...Object.keys(a).filter((k) => !known.includes(k))].map((k) => ({ key: k, label: props.attributeLabels[k] ?? k, value: a[k] }));
};
const dt = (v: string | null) => (v ? new Date(v).toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '');
const statusClass: Record<string, string> = {
    in_stock: 'bg-blue-100 text-blue-800',
    shipped: 'bg-green-100 text-green-800',
    returned: 'bg-amber-100 text-amber-800',
    scrapped: 'bg-muted text-muted-foreground',
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Serial numbers" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><ProductionTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input
                        v-model="filters.q"
                        type="search"
                        autofocus
                        placeholder="Scan or type a serial number (PID), MAC, IMEI, unique no., WO, customer…"
                        class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 font-mono text-sm"
                    />
                </div>
                <select v-model="filters.status" :class="[toolbarSelectClass, 'w-36']">
                    <option value="">Any status</option>
                    <option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
                </select>
                <span class="text-sm text-muted-foreground">{{ total }} found<template v-if="total > rows.length">, showing {{ rows.length }}</template></span>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="px-3 py-2">Serial number</th>
                            <th class="px-3 py-2">Product</th>
                            <th class="px-3 py-2">Produced (WO)</th>
                            <th class="px-3 py-2">Status</th>
                            <th class="px-3 py-2">Customer / delivery</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="r in rows" :key="r.uuid">
                            <tr class="cursor-pointer border-b hover:bg-muted/40" @click="open = open === r.uuid ? null : r.uuid">
                                <td class="px-3 py-2 font-mono" @click.stop>{{ r.serial }}<CopyText :text="r.serial" /></td>
                                <td class="px-3 py-2">
                                    <div class="font-medium">{{ r.part_number || r.name }}</div>
                                    <div class="text-xs text-muted-foreground">{{ r.part_number ? r.name : '' }}</div>
                                </td>
                                <td class="px-3 py-2 text-xs">
                                    {{ dt(r.produced_at) }}
                                    <Link v-if="r.wo_uuid" :href="route('production.wos.show', r.wo_uuid)" class="ml-1 font-mono text-primary hover:underline" @click.stop>{{
                                        r.wo_number
                                    }}</Link>
                                    <div class="text-muted-foreground">{{ sources[r.source] }}</div>
                                </td>
                                <td class="px-3 py-2">
                                    <span :class="['rounded-full px-2 py-0.5 text-xs', statusClass[r.status]]">{{ statuses[r.status] }}</span>
                                </td>
                                <td class="px-3 py-2 text-xs">
                                    <template v-if="r.customer">{{ r.customer }} · {{ dt(r.shipped_at) }}</template>
                                    <Link
                                        v-if="r.delivery_uuid"
                                        :href="route('sales.deliveries.show', r.delivery_uuid)"
                                        class="ml-1 font-mono text-primary hover:underline"
                                        @click.stop
                                        >{{ r.delivery_number }}</Link
                                    >
                                </td>
                            </tr>
                            <tr v-if="open === r.uuid" class="border-b bg-muted/30">
                                <td colspan="5" class="px-3 py-2 text-xs">
                                    <div v-if="Object.keys(r.attributes).length" class="grid gap-x-6 gap-y-1 sm:grid-cols-3">
                                        <div v-for="a in ordered(r.attributes)" :key="a.key">
                                            <span class="text-muted-foreground">{{ a.label }}:</span> <span class="font-mono">{{ a.value }}</span><CopyText :text="a.value" />
                                        </div>
                                    </div>
                                    <span v-else class="text-muted-foreground">No extra data (MAC, IMEI…) for this number.</span>
                                </td>
                            </tr>
                        </template>
                        <tr v-if="!rows.length">
                            <td colspan="5" class="px-3 py-8 text-center text-muted-foreground">No serial numbers found.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
