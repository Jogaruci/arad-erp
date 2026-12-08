<script setup lang="ts">
import { toolbarSelectClass } from '@/components/erp/ui';
import AppLayout from '@/layouts/AppLayout.vue';
import ProductionTabs from '@/layouts/production/ProductionTabs.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { RefreshCw } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';

interface LogRow {
    id: number;
    created_at: string;
    method: string;
    path: string;
    query: string | null;
    status: number;
    duration_ms: number | null;
    ip: string | null;
    token_name: string | null;
    summary: string | null;
    work_orders: string[];
    error: string | null;
}
interface AsterWo {
    number: string;
    status: string;
    quantity: number;
    completed_quantity: number;
    serials_count: number;
    started_at: string | null;
    product: { part_number: string | null; name: string };
    sub_assemblies?: AsterWo[];
}
interface NotSent {
    uuid: string;
    number: string;
    status: string;
    part_number: string | null;
    name: string;
    item_uuid: string;
    enabled: boolean;
    reason: string;
}

const props = defineProps<{
    rows: LogRow[];
    limit: number;
    filters: { ping: boolean; errors: boolean; wo: string };
    status: { online: boolean; last_seen: string | null };
    lastActive: { created_at: string; status: number; summary: string | null } | null;
    calls24h: number;
    active: AsterWo[];
    notSent: NotSent[];
    keepDays: number;
    woUuids: Record<string, string>;
}>();

const breadcrumbs = [
    { title: 'Production', href: '/production' },
    { title: 'Aster Data', href: '/production/aster-data' },
];
const filters = reactive({ ...props.filters });
const reload = (extra: Record<string, unknown> = {}) =>
    router.get(route('production.aster.index'), { ...filters, limit: props.limit, ...extra }, { preserveState: true, preserveScroll: true, replace: true });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => reload(), 300);
});
// refresh every 30 s while the page is open
const auto = ref(true);
let poll: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
    poll = setInterval(() => {
        if (auto.value && !document.hidden) router.reload({ preserveScroll: true });
    }, 30000);
});
onBeforeUnmount(() => clearInterval(poll));

const dt = (v: string | null) =>
    v ? new Date(v).toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' }) : '–';
const ago = (v: string | null) => {
    if (!v) return 'never';
    const s = Math.max(0, Math.round((Date.now() - new Date(v).getTime()) / 1000));
    return s < 60 ? `${s} s ago` : s < 3600 ? `${Math.round(s / 60)} min ago` : s < 86400 ? `${Math.round(s / 3600)} h ago` : `${Math.round(s / 86400)} days ago`;
};
const endpoint = (r: LogRow) => r.path.replace(/^\/?api\/v1/, '') + (r.query ? `?${decodeURIComponent(r.query)}` : '');
const statusClass = (s: number) => (s >= 500 ? 'bg-red-600 text-white' : s >= 400 ? 'bg-red-100 text-red-800' : s === 207 ? 'bg-amber-100 text-amber-800' : 'bg-green-100 text-green-800');
const woStatus: Record<string, string> = { draft: 'Draft', parts_ordered: 'Parts ordered', in_production: 'In production', done: 'Done', cancelled: 'Cancelled' };
const neverAsked = computed(() => props.status.online && !props.lastActive);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Aster Data" />
        <div class="space-y-3 px-4 py-4">
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><ProductionTabs /></div>

            <!-- connection -->
            <div class="grid gap-3 lg:grid-cols-3">
                <div class="rounded-xl border p-3 text-sm">
                    <div class="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Connection</div>
                    <div class="flex items-center gap-2 text-base font-semibold">
                        <span :class="['size-2.5 rounded-full', status.online ? 'bg-green-500' : 'bg-gray-400']" />
                        {{ status.online ? 'Connected' : 'Not connected' }}
                    </div>
                    <div class="text-muted-foreground">Last contact: {{ dt(status.last_seen) }} ({{ ago(status.last_seen) }})</div>
                    <div class="text-muted-foreground">API calls in the last 24 h: {{ calls24h }}</div>
                </div>
                <div class="rounded-xl border p-3 text-sm">
                    <div class="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Last download of the work order list</div>
                    <template v-if="lastActive">
                        <div class="text-base font-semibold">{{ dt(lastActive.created_at) }}</div>
                        <div class="text-muted-foreground">{{ ago(lastActive.created_at) }} · {{ lastActive.summary ?? `HTTP ${lastActive.status}` }}</div>
                    </template>
                    <div v-else class="text-base font-semibold text-red-700">Never</div>
                    <div v-if="neverAsked" class="mt-1 rounded bg-amber-50 px-2 py-1 text-xs text-amber-900">
                        Aster Data is connected but has never asked for the work order list. It must call <code>GET /api/v1/work-orders/active</code> every 60 s (see the API
                        specification, section 2.1).
                    </div>
                </div>
                <div class="rounded-xl border p-3 text-sm">
                    <div class="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Rules</div>
                    <ul class="list-disc space-y-0.5 pl-4 text-xs text-muted-foreground">
                        <li>Only products with <b>Aster Data send enable</b> ticked on the BOM.</li>
                        <li>Only started work orders (In production) – sent until done or cancelled.</li>
                        <li>Linked WOs: only the main WO; a sub-assembly inside it if its BOM is ticked too.</li>
                    </ul>
                </div>
            </div>

            <!-- what Aster Data gets now -->
            <div class="grid gap-3 xl:grid-cols-2">
                <div class="rounded-xl border">
                    <div class="border-b bg-green-50 px-3 py-2 text-sm font-semibold text-green-900 dark:bg-green-950/30 dark:text-green-200">
                        Sent to Aster Data now ({{ active.length }})
                    </div>
                    <div v-if="!active.length" class="px-3 py-4 text-sm text-muted-foreground">No work order is sent now.</div>
                    <table v-else class="w-full text-sm">
                        <tbody>
                            <template v-for="w in active" :key="w.number">
                                <tr class="border-b">
                                    <td class="px-3 py-1.5 font-mono">
                                        <Link v-if="woUuids[w.number]" :href="route('production.wos.show', woUuids[w.number])" class="hover:underline">{{ w.number }}</Link>
                                    </td>
                                    <td class="px-2 py-1.5">{{ w.product.part_number || w.product.name }}</td>
                                    <td class="px-2 py-1.5 text-xs">{{ woStatus[w.status] ?? w.status }}</td>
                                    <td class="px-3 py-1.5 text-right text-xs text-muted-foreground">{{ w.serials_count }} / {{ w.quantity }} serials</td>
                                </tr>
                                <tr v-for="s in w.sub_assemblies ?? []" :key="s.number" class="border-b bg-muted/30">
                                    <td class="py-1 pl-7 pr-3 font-mono text-xs">
                                        └ <Link v-if="woUuids[s.number]" :href="route('production.wos.show', woUuids[s.number])" class="hover:underline">{{ s.number }}</Link>
                                    </td>
                                    <td class="px-2 py-1 text-xs">{{ s.product.part_number || s.product.name }}</td>
                                    <td class="px-2 py-1 text-xs">{{ woStatus[s.status] ?? s.status }}</td>
                                    <td class="px-3 py-1 text-right text-xs text-muted-foreground">{{ s.serials_count }} / {{ s.quantity }} serials</td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
                <div class="rounded-xl border">
                    <div class="border-b bg-muted/60 px-3 py-2 text-sm font-semibold">Open work orders not sent – why ({{ notSent.length }})</div>
                    <div v-if="!notSent.length" class="px-3 py-4 text-sm text-muted-foreground">Nothing to explain.</div>
                    <div v-else class="max-h-80 overflow-auto">
                        <table class="w-full text-sm">
                            <tbody>
                                <tr v-for="n in notSent" :key="n.uuid" class="border-b align-top">
                                    <td class="px-3 py-1.5 font-mono">
                                        <Link :href="route('production.wos.show', n.uuid)" class="hover:underline">{{ n.number }}</Link>
                                    </td>
                                    <td class="px-2 py-1.5">
                                        <Link :href="route('production.boms.show', n.item_uuid)" class="hover:underline">{{ n.part_number || n.name }}</Link>
                                        <div class="text-xs text-muted-foreground">{{ woStatus[n.status] ?? n.status }}</div>
                                    </td>
                                    <td :class="['px-3 py-1.5 text-xs', n.enabled ? 'text-muted-foreground' : 'text-amber-800']">{{ n.reason }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- log -->
            <div class="rounded-xl border">
                <div class="flex flex-wrap items-center gap-3 border-b bg-muted/60 px-3 py-2 text-sm">
                    <span class="font-semibold">Log of API calls</span>
                    <input v-model="filters.wo" type="search" placeholder="WO number" :class="[toolbarSelectClass, 'w-40']" />
                    <label class="inline-flex items-center gap-1.5"><input v-model="filters.errors" type="checkbox" class="size-4" /> Only errors</label>
                    <label class="inline-flex items-center gap-1.5"><input v-model="filters.ping" type="checkbox" class="size-4" /> Show ping (every minute)</label>
                    <label class="inline-flex items-center gap-1.5"><input v-model="auto" type="checkbox" class="size-4" /> Refresh every 30 s</label>
                    <button type="button" class="inline-flex items-center gap-1 rounded border px-2 py-0.5 hover:bg-background" @click="reload()"><RefreshCw class="size-3.5" /> Refresh</button>
                    <span class="ml-auto text-xs text-muted-foreground">Kept {{ keepDays }} days</span>
                </div>
                <div class="[contain:inline-size] overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-muted/30 text-left text-xs uppercase text-muted-foreground">
                            <tr>
                                <th class="px-3 py-1.5">Time</th>
                                <th class="px-2 py-1.5">Request</th>
                                <th class="px-2 py-1.5">HTTP</th>
                                <th class="px-2 py-1.5">Result</th>
                                <th class="px-2 py-1.5">Work orders</th>
                                <th class="px-3 py-1.5">Token / IP</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!rows.length">
                                <td colspan="6" class="px-3 py-6 text-center text-muted-foreground">No calls yet.</td>
                            </tr>
                            <tr v-for="r in rows" :key="r.id" class="border-t align-top">
                                <td class="whitespace-nowrap px-3 py-1.5 tabular-nums">{{ dt(r.created_at) }}</td>
                                <td class="px-2 py-1.5 font-mono text-xs">
                                    <span class="font-semibold">{{ r.method }}</span> {{ endpoint(r) }}
                                </td>
                                <td class="px-2 py-1.5">
                                    <span :class="['rounded px-1.5 py-0.5 text-xs font-semibold', statusClass(r.status)]">{{ r.status }}</span>
                                </td>
                                <td class="px-2 py-1.5">
                                    {{ r.summary }}
                                    <div v-if="r.error" class="max-w-xl break-words text-xs text-red-700">{{ r.error }}</div>
                                </td>
                                <td class="px-2 py-1.5 font-mono text-xs">
                                    <div class="flex max-w-sm flex-wrap gap-x-2">
                                        <span v-for="n in r.work_orders" :key="n">{{ n }}</span>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap px-3 py-1.5 text-xs text-muted-foreground">
                                    {{ r.token_name ?? '–' }}<br />{{ r.ip }}<span v-if="r.duration_ms !== null"> · {{ r.duration_ms }} ms</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="rows.length >= limit" class="border-t px-3 py-2 text-center text-sm">
                    <button type="button" class="underline" @click="reload({ limit: Math.min(limit + 300, 2000) })">Show more</button>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
