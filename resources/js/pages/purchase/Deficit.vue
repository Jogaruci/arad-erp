<script setup lang="ts">
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import DeficitPanel from '@/components/purchase/DeficitPanel.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import PurchaseTabs from '@/layouts/purchase/PurchaseTabs.vue';
import { getJson } from '@/lib/api';
import { Head } from '@inertiajs/vue3';
import { CheckCircle2, FileQuestion, ImageOff, LoaderCircle, RotateCcw, Search } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';

interface Row {
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    unit_code: string;
    category: string;
    manufacturer: string | null;
    required: string;
    stock: string;
    on_order: string;
    in_production: string;
    shortage: string;
    requests: number;
    rfq_vendors: number;
    rfq_outdated: boolean;
    thumb: string | null;
    priority: number;
    sources: string | null;
}

defineProps<{
    manufacturers: { id: number; name: string }[];
    categories: { id: number; name: string; depth: number; section: string }[];
}>();

const breadcrumbs = [{ title: 'Purchase', href: '/purchase' }];
const STORAGE = 'purchase.deficit.filters';
const empty = {
    q: '',
    category: null as number | null,
    manufacturer: null as number | null,
    rfq: '' as '' | 'none' | 'yes',
    ordered: '' as '' | 'no' | 'yes',
    source: '' as '' | 'request' | 'min_stock' | 'work_order',
};
const SOURCE: Record<string, [string, string]> = {
    work_order: ['WO', 'bg-blue-100 text-blue-800'],
    request: ['Request', 'bg-violet-100 text-violet-800'],
    min_stock: ['Min. stock', 'bg-slate-200 text-slate-800'],
};

function saved(): typeof empty {
    try {
        return { ...empty, ...JSON.parse(localStorage.getItem(STORAGE) ?? '{}') };
    } catch {
        return { ...empty };
    }
}
const filters = reactive(saved());
const rows = ref<Row[]>([]);
const total = ref(0);
const hasMore = ref(false);
const loading = ref(false);
const error = ref<string | null>(null);
const openUuid = ref<string | null>(null);

const activeFilterCount = computed(
    () =>
        [filters.q.trim(), filters.category, filters.manufacturer, filters.rfq, filters.ordered, filters.source].filter((v) => v !== '' && v !== null && v !== undefined)
            .length,
);

let controller: AbortController | undefined;
async function search(more = false) {
    controller?.abort();
    controller = new AbortController();
    loading.value = true;
    error.value = null;
    try {
        const r = await getJson<{ rows: Row[]; total: number; hasMore: boolean }>(
            route('purchase.deficit.search'),
            { ...filters, offset: more ? rows.value.length : 0 },
            controller.signal,
        );
        rows.value = more ? [...rows.value, ...r.rows] : r.rows;
        total.value = r.total;
        hasMore.value = r.hasMore;
    } catch (e) {
        if ((e as Error).name !== 'AbortError') error.value = (e as Error).message;
    } finally {
        loading.value = false;
    }
}

let timer: ReturnType<typeof setTimeout> | undefined;
watch(
    filters,
    () => {
        try {
            localStorage.setItem(STORAGE, JSON.stringify(filters));
        } catch {
            /* storage not available */
        }
        clearTimeout(timer);
        timer = setTimeout(() => search(false), 250);
    },
    { deep: true },
);

function reset() {
    Object.assign(filters, empty);
}
const onKey = (e: KeyboardEvent) => {
    if (e.key === 'Escape') openUuid.value = null;
};
onMounted(() => {
    search(false);
    window.addEventListener('keydown', onKey);
});
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));

const num = (v: string) => Number(v);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Production Deficit" />

        <div class="flex h-[calc(100vh-4rem)] flex-col gap-3 px-4 py-4">
            <FlashMessage />

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <PurchaseTabs />
            </div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input
                        v-model="filters.q"
                        type="search"
                        placeholder="Search code, name, part no., value…"
                        class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    />
                </div>
                <select v-model="filters.category" :class="[toolbarSelectClass, 'w-48']" title="Category">
                    <option :value="null">Category</option>
                    <template v-for="(c, i) in categories" :key="c.id">
                        <option v-if="i === 0 || categories[i - 1].section !== c.section" disabled>— {{ c.section }} —</option>
                        <option :value="c.id">{{ '  '.repeat(c.depth - 1) }}{{ c.name }}</option>
                    </template>
                </select>
                <select v-model="filters.manufacturer" :class="[toolbarSelectClass, 'w-40']" title="Manufacturer">
                    <option :value="null">Manufacturer</option>
                    <option v-for="m in manufacturers" :key="m.id" :value="m.id">{{ m.name }}</option>
                </select>
                <select v-model="filters.source" :class="[toolbarSelectClass, 'w-40']" title="Where the demand comes from">
                    <option value="">Source: all</option>
                    <option value="work_order">Work orders</option>
                    <option value="request">Requests</option>
                    <option value="min_stock">Minimum stock</option>
                </select>
                <select v-model="filters.rfq" :class="[toolbarSelectClass, 'w-36']" title="RFQ">
                    <option value="">RFQ: any</option>
                    <option value="none">Without RFQ</option>
                    <option value="yes">With RFQ</option>
                </select>
                <select v-model="filters.ordered" :class="[toolbarSelectClass, 'w-36']" title="Ordered">
                    <option value="">Ordered: any</option>
                    <option value="no">Not ordered</option>
                    <option value="yes">Ordered</option>
                </select>
                <Button variant="outline" size="sm" class="shrink-0" :disabled="!activeFilterCount" @click="reset"><RotateCcw /> Reset</Button>
            </div>

            <div class="flex min-h-0 flex-1 gap-4">
                <div class="flex min-w-0 flex-1 flex-col overflow-hidden rounded-xl border [contain:inline-size]">
                    <div class="flex items-center justify-between border-b px-3 py-1.5 text-xs text-muted-foreground">
                        <span>
                            {{ total }} item{{ total === 1 ? '' : 's' }} needed
                            <span v-if="activeFilterCount"> · {{ activeFilterCount }} filter{{ activeFilterCount === 1 ? '' : 's' }} active</span>
                        </span>
                        <LoaderCircle v-if="loading" class="size-4 animate-spin" />
                    </div>
                    <div v-if="error" class="p-3 text-sm text-red-600">{{ error }}</div>
                    <div class="flex-1 overflow-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="sticky top-0 z-10 bg-muted">
                                <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                    <th class="w-12 px-2 py-2">Photo</th>
                                    <th class="px-2 py-2">Part No.</th>
                                    <th class="px-2 py-2">Name</th>
                                    <th class="px-2 py-2 text-right">Required</th>
                                    <th class="px-2 py-2 text-right">Available</th>
                                    <th class="px-2 py-2 text-right" title="Being made by open work orders – not bought">In WO</th>
                                    <th class="px-2 py-2 text-right">Shortage</th>
                                    <th class="px-2 py-2">Manufacturer</th>
                                    <th v-if="!openUuid" class="px-2 py-2">Category</th>
                                    <th class="px-2 py-2 text-center">RFQ</th>
                                    <th class="px-2 py-2 text-center">Ordered</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="r in rows"
                                    :key="r.uuid"
                                    :class="[
                                        'cursor-pointer border-b hover:bg-muted/40',
                                        r.rfq_outdated ? 'bg-red-50 dark:bg-red-950/30' : r.rfq_vendors > 0 ? 'bg-amber-50 dark:bg-amber-950/20' : '',
                                        r.uuid === openUuid ? '!bg-accent' : '',
                                    ]"
                                    @click="openUuid = r.uuid"
                                >
                                    <td class="px-2 py-1">
                                        <img v-if="r.thumb" :src="r.thumb" alt="" loading="lazy" class="size-9 rounded border object-cover" />
                                        <div v-else class="flex size-9 items-center justify-center rounded border bg-muted"><ImageOff class="size-4 text-muted-foreground" /></div>
                                    </td>
                                    <td class="max-w-48 break-all px-2 py-1.5">{{ r.part_number || '—' }}<CopyText :text="r.part_number" /></td>
                                    <td class="min-w-40 px-2 py-1.5 font-medium">
                                        {{ r.name }}
                                        <span v-if="r.priority === 2" class="ml-1 rounded bg-red-600 px-1 text-[10px] font-semibold text-white">SUPER URGENT</span>
                                        <span v-else-if="r.priority === 1" class="ml-1 rounded bg-amber-500 px-1 text-[10px] font-semibold text-white">URGENT</span>
                                        <div class="flex flex-wrap items-center gap-1 font-mono text-[11px] font-normal text-muted-foreground">
                                            {{ r.code }}
                                            <span v-for="s in (r.sources ?? '').split(',').filter(Boolean)" :key="s" :class="['rounded px-1 font-sans text-[10px]', SOURCE[s]?.[1]]">
                                                {{ SOURCE[s]?.[0] ?? s }}
                                            </span>
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap px-2 py-1.5 text-right">{{ r.required }} <span class="text-xs text-muted-foreground">{{ r.unit_code }}</span></td>
                                    <td class="whitespace-nowrap px-2 py-1.5 text-right">{{ r.stock }}</td>
                                    <td class="whitespace-nowrap px-2 py-1.5 text-right text-muted-foreground">{{ num(r.in_production) > 0 ? r.in_production : '' }}</td>
                                    <td :class="['whitespace-nowrap px-2 py-1.5 text-right font-semibold', num(r.shortage) > 0 ? 'text-red-600' : 'text-primary']">
                                        {{ r.shortage }}
                                    </td>
                                    <td class="max-w-40 px-2 py-1.5 text-muted-foreground">{{ r.manufacturer }}</td>
                                    <td v-if="!openUuid" class="max-w-40 px-2 py-1.5 text-muted-foreground">{{ r.category }}</td>
                                    <td class="px-2 py-1.5 text-center">
                                        <!-- the shortage grew after the RFQ: ask again -->
                                        <span
                                            v-if="r.rfq_outdated"
                                            class="inline-flex items-center gap-1 whitespace-nowrap rounded-full bg-red-600 px-2 py-0.5 text-xs font-semibold text-white"
                                            title="The quantity needed grew after the RFQ – update the RFQ and ask again"
                                        >
                                            ! RE-RFQ
                                        </span>
                                        <span
                                            v-else-if="r.rfq_vendors > 0"
                                            class="inline-flex items-center gap-1 rounded-full bg-amber-200 px-2 py-0.5 text-xs font-medium text-amber-900"
                                            :title="`In RFQ of ${r.rfq_vendors} vendor(s)`"
                                        >
                                            <FileQuestion class="size-3" /> {{ r.rfq_vendors }}
                                        </span>
                                    </td>
                                    <td class="px-2 py-1.5 text-center">
                                        <span
                                            v-if="num(r.on_order) > 0"
                                            class="inline-flex items-center gap-1 rounded-full bg-primary/15 px-2 py-0.5 text-xs font-medium text-primary"
                                            :title="`${r.on_order} on order`"
                                        >
                                            <CheckCircle2 class="size-3" /> {{ r.on_order }}
                                        </span>
                                    </td>
                                </tr>
                                <tr v-if="!loading && !rows.length">
                                    <td colspan="11" class="px-3 py-8 text-center text-muted-foreground">
                                        Nothing to buy.
                                        <span v-if="activeFilterCount"><button type="button" class="underline" @click="reset">Reset filters</button></span>
                                        <span v-else>Add a purchase request or set a minimum stock on items.</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <div v-if="hasMore" class="p-3 text-center">
                            <Button variant="outline" size="sm" :disabled="loading" @click="search(true)">Load more ({{ total - rows.length }} left)</Button>
                        </div>
                    </div>
                </div>

                <div v-if="openUuid" class="w-[420px] shrink-0 2xl:w-[460px]">
                    <DeficitPanel :uuid="openUuid" @close="openUuid = null" @changed="search(false)" />
                </div>
            </div>
        </div>
    </AppLayout>
</template>
