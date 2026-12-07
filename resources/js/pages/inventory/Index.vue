<script setup lang="ts">
import InventoryTabs from '@/layouts/inventory/InventoryTabs.vue';
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import AttributeWindow from '@/components/inventory/AttributeWindow.vue';
import { Button } from '@/components/ui/button';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import { getJson, sendJson } from '@/lib/api';
import { Head, Link } from '@inertiajs/vue3';
import { ImageOff, LoaderCircle, Plus, RotateCcw, Search, Settings2, Star } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';

interface Section {
    id: number;
    code: string;
    name: string;
    icon_svg: string | null;
}
interface CategoryOption {
    id: number;
    section_id: number;
    name: string;
    level: number;
}
interface Filters {
    q: string;
    manufacturer: number | null;
    category: number | null;
    package: number | null;
    inactive: boolean;
    sort: 'code' | 'name';
    counted: '' | 'never' | '30' | '90' | '180' | '365';
}
interface Row {
    id: number;
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    status: 'active' | 'inactive';
    is_preferred: boolean;
    category: string;
    thumb: string | null;
    [key: string]: unknown;
}
interface SearchResult {
    rows: Row[];
    total: number;
    page: number;
    pageSize: number;
    attributeColumns: { id: number; key: string; label: string }[];
    sectionCounts: Record<string, number>;
}

const props = defineProps<{
    sections: Section[];
    categories: CategoryOption[];
    manufacturers: { id: number; name: string }[];
    packages: { id: number; name: string }[];
    preferences: { section: number | null; filters: Record<string, Partial<Filters>> } | null;
    extraColumns: string[];
    columnLabels: Record<string, string>;
}>();

const { can } = usePermissions();
const breadcrumbs = [{ title: 'Inventory', href: '/inventory' }];

const emptyFilters = (): Filters => ({ q: '', manufacturer: null, category: null, package: null, inactive: false, sort: 'code', counted: '' });

// --- state: filters are remembered per section until "Reset" -------------------
const stored = props.preferences;
const sectionId = ref<number | null>(
    stored?.section && props.sections.some((s) => s.id === stored.section) ? stored.section : (props.sections[0]?.id ?? null),
);
const filtersBySection = reactive<Record<string, Filters>>({});
/** Saved filters may contain null values (empty fields): normalise them. */
function restore(saved: Partial<Filters> | undefined): Filters {
    const f = emptyFilters();
    if (!saved) return f;
    return {
        q: typeof saved.q === 'string' ? saved.q : '',
        manufacturer: saved.manufacturer ? Number(saved.manufacturer) : null,
        category: saved.category ? Number(saved.category) : null,
        package: saved.package ? Number(saved.package) : null,
        inactive: !!saved.inactive,
        sort: saved.sort === 'name' ? 'name' : f.sort,
        counted: ['never', '30', '90', '180', '365'].includes(String(saved.counted ?? '')) ? (saved.counted as Filters['counted']) : '',
    };
}
for (const s of props.sections) {
    filtersBySection[s.id] = restore(stored?.filters?.[s.id]);
}
const filters = computed<Filters>(() => filtersBySection[sectionId.value ?? 0] ?? emptyFilters());

const sectionCategories = computed(() => props.categories.filter((c) => c.section_id === sectionId.value));
const activeFilterCount = computed(() => {
    const f = filters.value;
    return [(f.q ?? '').trim(), f.manufacturer, f.category, f.package, f.inactive, f.sort !== 'code', f.counted].filter(Boolean).length;
});

// --- search ----------------------------------------------------------------------
const rows = ref<Row[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = ref(50);
const attributeColumns = ref<SearchResult['attributeColumns']>([]);
const sectionCounts = ref<Record<string, number>>({});
const loading = ref(false);
const error = ref<string | null>(null);
let controller: AbortController | null = null;

async function search(append = false) {
    if (!sectionId.value) return;
    controller?.abort();
    controller = new AbortController();
    loading.value = true;
    error.value = null;
    const f = filters.value;
    try {
        const result = await getJson<SearchResult>(
            route('inventory.search'),
            {
                section: sectionId.value,
                q: (f.q ?? '').trim(),
                manufacturer: f.manufacturer,
                category: f.category,
                package: f.package,
                inactive: f.inactive,
                sort: f.sort,
                counted: f.counted,
                page: append ? page.value + 1 : 1,
            },
            controller.signal,
        );
        rows.value = append ? [...rows.value, ...result.rows] : result.rows;
        total.value = result.total;
        page.value = result.page;
        pageSize.value = result.pageSize;
        attributeColumns.value = result.attributeColumns;
        sectionCounts.value = result.sectionCounts ?? {};
    } catch (e) {
        if ((e as Error).name !== 'AbortError') error.value = (e as Error).message;
    } finally {
        loading.value = false;
    }
}

let searchTimer: ReturnType<typeof setTimeout> | undefined;
let saveTimer: ReturnType<typeof setTimeout> | undefined;

function savePreferences() {
    clearTimeout(saveTimer);
    saveTimer = setTimeout(() => {
        sendJson('PUT', route('inventory.preferences.update'), { section: sectionId.value, filters: filtersBySection }).catch(() => {
            /* not critical */
        });
    }, 800);
}

watch(
    filtersBySection,
    () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => search(false), 250);
        savePreferences();
    },
    { deep: true },
);

function selectSection(id: number) {
    if (id === sectionId.value) return;
    sectionId.value = id;
    rows.value = [];
    search(false);
    savePreferences();
}

function reset() {
    filtersBySection[sectionId.value ?? 0] = emptyFilters();
}

const hasMore = computed(() => rows.value.length < total.value);

// --- attribute window ------------------------------------------------------------
const openUuid = ref<string | null>(new URLSearchParams(window.location.search).get('item'));

function setUrlItem(uuid: string | null) {
    const url = new URL(window.location.href);
    if (uuid) url.searchParams.set('item', uuid);
    else url.searchParams.delete('item');
    window.history.replaceState(window.history.state, '', url);
}

function open(uuid: string) {
    openUuid.value = uuid;
    setUrlItem(uuid);
}

function close() {
    openUuid.value = null;
    setUrlItem(null);
}

function onKey(e: KeyboardEvent) {
    if (e.key === 'Escape' && openUuid.value) close();
}

onMounted(() => {
    search(false);
    window.addEventListener('keydown', onKey);
});
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKey);
    clearTimeout(searchTimer);
});

// --- columns ---------------------------------------------------------------------
const cell = (row: Row, key: string) => {
    const v = row[key];
    if (key === 'rohs') return v === 'yes' ? 'Yes' : v === 'no' ? 'No' : '';
    if (key === 'unit') return row.unit_code as string;
    if (key === 'min_stock' || key === 'stock' || key === 'pack_quantity') return v === null || v === undefined ? '' : String(Number(v));
    return (v as string) ?? '';
};

const currentSection = computed(() => props.sections.find((s) => s.id === sectionId.value) ?? null);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Inventory" />

        <div class="flex h-[calc(100vh-4rem)] flex-col gap-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><InventoryTabs /></div>

            <!-- one toolbar row: section tabs, search, filters, actions -->
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <nav class="flex shrink-0 gap-1 rounded-lg bg-background p-1 shadow-sm">
                    <button
                        v-for="s in sections"
                        :key="s.id"
                        type="button"
                        :class="[
                            'flex items-center gap-1.5 whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-medium transition-colors [&>span>svg]:size-4',
                            s.id === sectionId ? 'bg-primary text-primary-foreground shadow' : 'text-muted-foreground hover:bg-accent hover:text-accent-foreground',
                        ]"
                        @click="selectSection(s.id)"
                    >
                        <span v-html="s.icon_svg"></span>
                        {{ s.name }}
                        <span
                            v-if="filters.q && sectionCounts[s.id] !== undefined"
                            :class="['rounded-full px-1.5 text-xs', s.id === sectionId ? 'bg-secondary text-secondary-foreground' : 'bg-muted']"
                        >
                            {{ sectionCounts[s.id] }}
                        </span>
                    </button>
                </nav>

                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input
                        v-model="filters.q"
                        type="search"
                        placeholder="Search code, name, part no., value (10k 0402)…"
                        class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        autofocus
                    />
                </div>
                <select v-model="filters.manufacturer" :class="[toolbarSelectClass, 'w-40']" title="Manufacturer">
                    <option :value="null">Manufacturer</option>
                    <option v-for="m in manufacturers" :key="m.id" :value="m.id">{{ m.name }}</option>
                </select>
                <select v-model="filters.category" :class="[toolbarSelectClass, 'w-44']" title="Category">
                    <option :value="null">Category</option>
                    <option v-for="c in sectionCategories" :key="c.id" :value="c.id">{{ '\u00a0\u00a0'.repeat(c.level) }}{{ c.name }}</option>
                </select>
                <select v-model="filters.package" :class="[toolbarSelectClass, 'w-32']" title="Package">
                    <option :value="null">Package</option>
                    <option v-for="p in packages" :key="p.id" :value="p.id">{{ p.name }}</option>
                </select>
                <select v-model="filters.counted" :class="[toolbarSelectClass, 'w-36']" title="Stock count (verification)">
                    <option value="">Counted: any</option>
                    <option value="never">Never counted</option>
                    <option value="30">Not counted 30 d</option>
                    <option value="90">Not counted 90 d</option>
                    <option value="180">Not counted 180 d</option>
                    <option value="365">Not counted 1 year</option>
                </select>
                <select v-model="filters.sort" :class="[toolbarSelectClass, 'w-32']" title="Order">
                    <option value="code">As added</option>
                    <option value="name">A–Z</option>
                </select>
                <label class="flex shrink-0 cursor-pointer select-none items-center gap-2 whitespace-nowrap text-sm" title="Display also not active products">
                    <button
                        type="button"
                        role="switch"
                        :aria-checked="filters.inactive"
                        :class="['relative h-5 w-9 rounded-full transition-colors', filters.inactive ? 'bg-primary' : 'bg-input']"
                        @click="filters.inactive = !filters.inactive"
                    >
                        <span :class="['absolute top-0.5 size-4 rounded-full bg-background shadow transition-all', filters.inactive ? 'left-[18px]' : 'left-0.5']"></span>
                    </button>
                    Inactive
                </label>
                <Button variant="outline" size="sm" class="shrink-0" :disabled="!activeFilterCount" title="Reset search and filters" @click="reset">
                    <RotateCcw /> Reset
                </Button>
                <Button v-if="can('inventory.settings.manage')" variant="ghost" size="icon" class="shrink-0" as-child title="Inventory Settings">
                    <Link href="/inventory/settings"><Settings2 /></Link>
                </Button>
                <Button v-if="can('inventory.item.create')" variant="secondary" size="sm" class="shrink-0" as-child>
                    <Link :href="route('inventory.items.create', filters.category ? { category: filters.category } : {})"><Plus /> New item</Link>
                </Button>
            </div>

            <!-- list + attribute window -->
            <div class="flex min-h-0 flex-1 gap-4">
                <div class="flex min-w-0 flex-1 flex-col overflow-hidden rounded-xl border">
                    <div class="flex items-center justify-between border-b px-3 py-1.5 text-xs text-muted-foreground">
                        <span>
                            {{ total }} item{{ total === 1 ? '' : 's' }} in {{ currentSection?.name }}
                            <span v-if="activeFilterCount"> · {{ activeFilterCount }} filter{{ activeFilterCount === 1 ? '' : 's' }} active</span>
                        </span>
                        <LoaderCircle v-if="loading" class="size-4 animate-spin" />
                    </div>
                    <div v-if="error" class="p-3 text-sm text-red-600">{{ error }}</div>
                    <div class="flex-1 overflow-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="sticky top-0 z-10 bg-muted">
                                <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                    <th class="px-3 py-2 font-medium">Code</th>
                                    <th class="w-8 px-1 py-2"></th>
                                    <th class="px-3 py-2 font-medium">Name</th>
                                    <th class="px-3 py-2 font-medium">Part No.</th>
                                    <th class="px-3 py-2 font-medium">Category</th>
                                    <th v-for="col in attributeColumns" :key="col.key" class="px-3 py-2 font-medium">{{ col.label }}</th>
                                    <th v-for="col in extraColumns" :key="col" class="px-3 py-2 font-medium">{{ columnLabels[col] }}</th>
                                    <th class="w-14 px-3 py-2 font-medium">Image</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="row in rows"
                                    :key="row.uuid"
                                    :class="[
                                        'cursor-pointer border-b',
                                        row.status === 'inactive' ? 'bg-muted/70 text-muted-foreground' : 'hover:bg-muted/40',
                                        row.uuid === openUuid ? '!bg-accent' : '',
                                    ]"
                                    @click="open(row.uuid)"
                                >
                                    <td class="whitespace-nowrap px-3 py-1.5 font-mono text-xs">{{ row.code }}</td>
                                    <td class="px-1 py-1.5">
                                        <span :class="['flex size-5 items-center [&>svg]:size-4', row.status === 'inactive' ? 'opacity-40' : '']" v-html="currentSection?.icon_svg"></span>
                                    </td>
                                    <td class="px-3 py-1.5 font-medium">
                                        {{ row.name }}
                                        <Star v-if="row.is_preferred" class="ml-1 inline size-3.5 fill-amber-400 text-amber-500" />
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-1.5">{{ row.part_number }}<CopyText :text="row.part_number" /></td>
                                    <td class="whitespace-nowrap px-3 py-1.5 text-muted-foreground">{{ row.category }}</td>
                                    <td v-for="col in attributeColumns" :key="col.key" class="whitespace-nowrap px-3 py-1.5">{{ row[col.key] ?? '' }}</td>
                                    <td v-for="col in extraColumns" :key="col" class="whitespace-nowrap px-3 py-1.5">{{ cell(row, col) }}</td>
                                    <td class="px-3 py-1">
                                        <div :class="['flex size-9 items-center justify-center overflow-hidden rounded border bg-muted', row.status === 'inactive' ? 'grayscale' : '']">
                                            <img v-if="row.thumb" :src="row.thumb" alt="" class="size-full object-cover" loading="lazy" />
                                            <ImageOff v-else class="size-4 text-muted-foreground" />
                                        </div>
                                    </td>
                                </tr>
                                <tr v-if="!loading && !rows.length">
                                    <td :colspan="7 + attributeColumns.length + extraColumns.length" class="px-3 py-8 text-center text-muted-foreground">
                                        No items found.
                                        <button v-if="activeFilterCount" type="button" class="underline" @click="reset">Reset filters</button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <div v-if="hasMore" class="p-3 text-center">
                            <Button variant="outline" size="sm" :disabled="loading" @click="search(true)">Load more ({{ total - rows.length }} left)</Button>
                        </div>
                    </div>
                </div>

                <div v-if="openUuid" class="w-[440px] shrink-0">
                    <AttributeWindow :uuid="openUuid" @close="close" @open="open" @changed="search(false)" />
                </div>
            </div>
        </div>
    </AppLayout>
</template>
