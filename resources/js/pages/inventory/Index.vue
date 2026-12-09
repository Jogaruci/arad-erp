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
import { ImageOff, LoaderCircle, PencilLine, Plus, RotateCcw, Search, Star } from 'lucide-vue-next';
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';

interface Section {
    id: number;
    code: string;
    name: string;
    icon_svg: string | null;
}
interface CategoryOption {
    id: number;
    section_id: number;
    parent_id: number | null;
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
    stockFrom: string; // '' = no limit; "0" is a valid value
    stockTo: string;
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
interface Column {
    key: string;
    label: string;
    kind: 'field' | 'attr';
    unit?: string | null;
    edit: null | { type: 'text' | 'number' | 'select' | 'date'; field?: string; options?: { value: string; label: string }[]; placeholder?: string | null };
}
interface SearchResult {
    rows: Row[];
    total: number;
    page: number;
    pageSize: number;
    columns: Column[];
    layout: { enabled: boolean; view: 'list' | 'edit'; source: { type: string; name: string }; category: string | null; category_id: number | null };
    sectionCounts: Record<string, number>;
}

const props = defineProps<{
    sections: Section[];
    categories: CategoryOption[];
    manufacturers: { id: number; name: string }[];
    packages: { id: number; name: string }[];
    categoryPackages: Record<string, number[]>;
    preferences: { section: number | null; view?: 'list' | 'edit'; filters: Record<string, Partial<Filters>> } | null;
    editView: boolean;
}>();

const { can } = usePermissions();
const breadcrumbs = [{ title: 'Inventory', href: '/inventory' }];

const emptyFilters = (): Filters => ({ q: '', manufacturer: null, category: null, package: null, inactive: false, sort: 'code', counted: '', stockFrom: '', stockTo: '' });

// --- state: filters are remembered per section until "Reset" -------------------
const stored = props.preferences;
const sectionId = ref<number | null>(
    stored?.section && props.sections.some((s) => s.id === stored.section) ? stored.section : (props.sections[0]?.id ?? null),
);
const filtersBySection = reactive<Record<string, Filters>>({});
/** Stock range: keep only numbers (0 included), '' = no limit. */
function stockValue(v: unknown): string {
    const t = String(v ?? '').trim().replace(',', '.');
    return t !== '' && Number.isFinite(Number(t)) ? t : '';
}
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
        stockFrom: stockValue(saved.stockFrom),
        stockTo: stockValue(saved.stockTo),
    };
}
for (const s of props.sections) {
    filtersBySection[s.id] = restore(stored?.filters?.[s.id]);
}
const filters = computed<Filters>(() => filtersBySection[sectionId.value ?? 0] ?? emptyFilters());

const allSectionCategories = computed(() => props.categories.filter((c) => c.section_id === sectionId.value));

// Category and Package filters narrow each other: only packages used by items of the chosen category (with its subcategories),
// only categories (with their parents, for the tree) that have items in the chosen package.
const childrenOf = computed(() => {
    const m = new Map<number, number[]>();
    for (const c of props.categories) {
        if (c.parent_id) m.set(c.parent_id, [...(m.get(c.parent_id) ?? []), c.id]);
    }
    return m;
});
const subtree = (id: number): number[] => [id, ...(childrenOf.value.get(id) ?? []).flatMap((k) => subtree(k))];
const packagesIn = (ids: number[]) => new Set(ids.flatMap((id) => props.categoryPackages[id] ?? []));
const packageOptions = computed(() => {
    const cat = filters.value.category;
    const used = packagesIn(cat ? subtree(cat) : allSectionCategories.value.map((c) => c.id));
    return props.packages.filter((p) => used.has(p.id) || p.id === filters.value.package);
});
const sectionCategories = computed(() => {
    const pkg = filters.value.package;
    if (!pkg) return allSectionCategories.value;
    const parent = new Map(props.categories.map((c) => [c.id, c.parent_id]));
    const keep = new Set<number>();
    for (const c of allSectionCategories.value) {
        if (!(props.categoryPackages[c.id] ?? []).includes(pkg)) continue;
        for (let id: number | null | undefined = c.id; id && !keep.has(id); id = parent.get(id)) keep.add(id);
    }
    if (filters.value.category) keep.add(filters.value.category);
    return allSectionCategories.value.filter((c) => keep.has(c.id));
});
const activeFilterCount = computed(() => {
    const f = filters.value;
    return [(f.q ?? '').trim(), f.manufacturer, f.category, f.package, f.inactive, f.sort !== 'code', f.counted, f.stockFrom !== '' || f.stockTo !== ''].filter(Boolean).length;
});

// --- search ----------------------------------------------------------------------
const rows = ref<Row[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = ref(50);
const columns = ref<Column[]>([]);
const layout = ref<SearchResult['layout'] | null>(null);
const view = ref<'list' | 'edit'>(props.editView && props.preferences?.view === 'edit' ? 'edit' : 'list');
const sectionCounts = ref<Record<string, number>>({});
const loading = ref(false);
const error = ref<string | null>(null);
let controller: AbortController | null = null;

// --- coming back to the same place ------------------------------------------------
// After "Load more" and opening / editing an item, coming back loads the same number of pages
// and scrolls the table to where it was (and to the item that was open).
const LIST_KEY = 'inventory.list.position';
const tableBox = ref<HTMLElement | null>(null);
const listSignature = () => JSON.stringify({ s: sectionId.value, f: filters.value, v: view.value });
interface ListPosition {
    sig: string;
    pages: number;
    top: number;
    win?: number;
}
function readPosition(): ListPosition | null {
    try {
        return JSON.parse(sessionStorage.getItem(LIST_KEY) ?? 'null');
    } catch {
        return null;
    }
}
function writePosition() {
    try {
        sessionStorage.setItem(LIST_KEY, JSON.stringify({ sig: listSignature(), pages: page.value, top: tableBox.value?.scrollTop ?? 0, win: window.scrollY }));
    } catch {
        /* storage not available: nothing to remember */
    }
}
let scrollTimer: ReturnType<typeof setTimeout> | undefined;
function onTableScroll() {
    clearTimeout(scrollTimer);
    scrollTimer = setTimeout(writePosition, 150);
}
/** the open item in view; loads more pages if it is further down (max. 10 more) */
async function showOpenRow(top: number | null, win = 0) {
    await nextTick();
    if (top !== null && tableBox.value) tableBox.value.scrollTop = top;
    if (top !== null && win) window.scrollTo(0, win);
    const uuid = openUuid.value;
    if (!uuid || !tableBox.value) return;
    for (let i = 0; i < 10 && !rows.value.some((r) => r.uuid === uuid) && hasMore.value; i++) {
        await search(true);
        await nextTick();
    }
    const tr = tableBox.value.querySelector<HTMLElement>(`tr[data-uuid="${uuid}"]`);
    if (!tr) return;
    const box = tableBox.value.getBoundingClientRect();
    const r = tr.getBoundingClientRect();
    const head = tableBox.value.querySelector('thead')?.getBoundingClientRect().height ?? 0;
    if (r.top < box.top + head || r.bottom > box.bottom) tr.scrollIntoView({ block: 'center' });
}
/** the same rows again (after a change in the item window), without collapsing the list */
async function reload() {
    const top = tableBox.value?.scrollTop ?? 0;
    await search(false, page.value);
    await nextTick();
    if (tableBox.value) tableBox.value.scrollTop = top;
}

async function search(append = false, pages: number | null = null) {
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
                stock_from: can('inventory.stock.view') ? stockValue(f.stockFrom) : '',
                stock_to: can('inventory.stock.view') ? stockValue(f.stockTo) : '',
                view: view.value,
                page: append ? page.value + 1 : 1,
                pages: !append && pages && pages > 1 ? Math.min(pages, 40) : undefined,
            },
            controller.signal,
        );
        rows.value = append ? [...rows.value, ...result.rows] : result.rows;
        total.value = result.total;
        page.value = result.page;
        pageSize.value = result.pageSize;
        columns.value = result.columns;
        layout.value = result.layout;
        editing.value = null;
        sectionCounts.value = result.sectionCounts ?? {};
        writePosition();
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
        sendJson('PUT', route('inventory.preferences.update'), { section: sectionId.value, view: view.value, filters: filtersBySection }).catch(() => {
            /* not critical */
        });
    }, 800);
}

// a new category without the chosen package: drop the package filter (it would show nothing)
watch(
    () => filters.value.category,
    (cat) => {
        const pkg = filters.value.package;
        if (cat && pkg && !packagesIn(subtree(cat)).has(pkg)) filters.value.package = null;
    },
);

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

onMounted(async () => {
    const saved = readPosition();
    const back = saved && saved.sig === listSignature() ? saved : null;
    await search(false, back?.pages ?? null);
    if (back || openUuid.value) await showOpenRow(back?.top ?? null, back?.win ?? 0);
    window.addEventListener('scroll', onTableScroll, { passive: true });
    window.addEventListener('keydown', onKey);
});
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKey);
    clearTimeout(searchTimer);
    clearTimeout(scrollTimer);
    window.removeEventListener('scroll', onTableScroll);
    writePosition();
});

// --- columns ---------------------------------------------------------------------
const LIFECYCLE: Record<string, string> = { unknown: '', active: 'Active', nrnd: 'NRND', eol: 'EOL', obsolete: 'Obsolete' };
const cell = (row: Row, key: string): string => {
    const v = row[key];
    if (key === 'rohs') return v === 'yes' ? 'Yes' : v === 'no' ? 'No' : '';
    if (key === 'lifecycle') return LIFECYCLE[v as string] ?? '';
    if (key === 'unit') return row.unit_code as string;
    if (key === 'status') return v === 'inactive' ? 'Inactive' : 'Active';
    if (key === 'min_stock' || key === 'stock' || key === 'pack_quantity') return v === null || v === undefined ? '' : String(Number(v));
    return v === null || v === undefined ? '' : String(v);
};
// short column headers (full name in the tooltip)
const SHORT: Record<string, string> = {
    capacitance: 'Cap.', voltage: 'Volt.', 'voltage rating': 'Volt.', mounting: 'Mount.', tolerance: 'Tol.', resistance: 'Res.', dielectric: 'Diel.',
    inductance: 'Ind.', manufacturer: 'Mfr.', 'qty / package': 'Qty/pkg', 'min. stock': 'Min.', 'country of origin': 'Origin', 'datasheet url': 'Datasheet',
    'power rating': 'Power', power: 'Power', temperature: 'Temp.', 'operating temperature': 'Temp.', current: 'Curr.', frequency: 'Freq.',
};
const shortLabel = (label: string) => SHORT[label.trim().toLowerCase()] ?? label;
const WRAP = ['manufacturer', 'category', 'description', 'datasheet_url', 'package', 'mounting', 'packing'];
const isEdit = computed(() => view.value === 'edit');
/** parameter does not belong to the category of the item (Edit view) */
const notApplicable = (row: Row, col: Column) => col.kind === 'attr' && !!row[`${col.key}__na`];
const isMissing = (row: Row, col: Column) => isEdit.value && !!col.edit && !notApplicable(row, col) && cell(row, col.key) === '';

function setView(v: 'list' | 'edit') {
    if (v === view.value) return;
    view.value = v;
    search(false);
    savePreferences();
}

// --- editing in the cell (Edit view) --------------------------------------------
const editing = ref<{ uuid: string; key: string; value: string; error: string | null; saving: boolean } | null>(null);

/** value put into the editor: ids for dictionaries / choices, the shown text otherwise */
function editValue(row: Row, col: Column): string {
    const e = col.edit!;
    if (col.kind === 'field') {
        if (e.field && e.field !== col.key && row[e.field] !== undefined) return row[e.field] === null ? '' : String(row[e.field]);
        if (col.key === 'rohs' || col.key === 'lifecycle') return row[col.key] === 'unknown' ? '' : String(row[col.key] ?? '');
        return row[col.key] === null || row[col.key] === undefined ? '' : String(row[col.key]);
    }
    // parameter as typed (10k), without the unit shown in the list (10kΩ)
    const raw = row[`${col.key}__edit`];
    if (raw !== undefined && raw !== null) return String(raw);
    const shown = cell(row, col.key);
    if (e.type === 'select') return e.options?.find((o) => o.label === shown)?.value ?? '';
    if (e.type === 'date' && shown) {
        const [d, m, y] = shown.split('/');
        return `${y}-${m}-${d}`;
    }
    return shown;
}

function startEdit(row: Row, col: Column) {
    if (!isEdit.value || !col.edit || notApplicable(row, col)) return;
    editing.value = { uuid: row.uuid, key: col.key, value: editValue(row, col), error: null, saving: false };
}

/** Edit view: a click on an editable cell edits it; other cells open the attribute window */
function onCellClick(e: MouseEvent, row: Row, col: Column) {
    if (!isEdit.value || !col.edit || notApplicable(row, col)) return;
    e.stopPropagation();
    startEdit(row, col);
}

async function saveEdit(row: Row, col: Column, next = false) {
    const ed = editing.value;
    // a late blur of an editor that is already closed / moved on must not save another cell
    if (!ed || ed.saving || ed.uuid !== row.uuid || ed.key !== col.key) return;
    if (ed.value === editValue(row, col)) {
        editing.value = null;
        if (next) editNext(row, col);
        return;
    }
    ed.saving = true;
    ed.error = null;
    try {
        const res = await sendJson<{ value: string | null; raw: string | number | null; edit: string | null; name: string }>('PATCH', route('inventory.items.cell', row.uuid), {
            key: col.key,
            value: ed.value,
        });
        if (col.kind === 'attr') {
            row[col.key] = res.value;
            row[`${col.key}__edit`] = res.edit ?? '';
        } else if (col.edit?.field && col.edit.field !== col.key) {
            row[col.edit.field] = res.raw;
            row[col.key] = res.value;
        } else {
            row[col.key] = res.raw;
        }
        row.name = res.name;
        editing.value = null;
        if (next) editNext(row, col);
    } catch (e) {
        ed.saving = false;
        ed.error = (e as Error).message;
    }
}

/** Tab: the next cell to fill in the same row */
function editNext(row: Row, col: Column) {
    const i = columns.value.findIndex((c) => c.key === col.key);
    const nextCol = columns.value.slice(i + 1).find((c) => c.edit && !notApplicable(row, c));
    if (nextCol) startEdit(row, nextCol);
}

const focusEditor = (el: unknown) => {
    if (el instanceof HTMLElement && document.activeElement !== el) el.focus();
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
                    <option v-for="p in packageOptions" :key="p.id" :value="p.id">{{ p.name }}</option>
                </select>
                <select v-model="filters.counted" :class="[toolbarSelectClass, 'w-36']" title="Stock count (verification)">
                    <option value="">Counted: any</option>
                    <option value="never">Never counted</option>
                    <option value="30">Not counted 30 d</option>
                    <option value="90">Not counted 90 d</option>
                    <option value="180">Not counted 180 d</option>
                    <option value="365">Not counted 1 year</option>
                </select>
                <div
                    v-if="can('inventory.stock.view')"
                    class="flex shrink-0 items-center gap-1 text-sm"
                    title="Stock total from – to (both included). 0 – 0 = items with no stock."
                >
                    <span class="text-muted-foreground">Stock</span>
                    <input v-model.trim="filters.stockFrom" type="text" inputmode="decimal" placeholder="from" :class="[toolbarSelectClass, 'w-16 text-right']" />
                    <span class="text-muted-foreground">–</span>
                    <input v-model.trim="filters.stockTo" type="text" inputmode="decimal" placeholder="to" :class="[toolbarSelectClass, 'w-16 text-right']" />
                    <button
                        type="button"
                        :class="[
                            'h-9 rounded-md border px-2 text-xs',
                            filters.stockFrom === '0' && filters.stockTo === '0' ? 'border-primary bg-primary text-primary-foreground' : 'hover:bg-muted',
                        ]"
                        title="Only items with stock 0"
                        @click="filters.stockFrom === '0' && filters.stockTo === '0' ? ((filters.stockFrom = ''), (filters.stockTo = '')) : ((filters.stockFrom = '0'), (filters.stockTo = '0'))"
                    >
                        0
                    </button>
                </div>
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
                <label
                    v-if="editView"
                    class="flex shrink-0 cursor-pointer select-none items-center gap-2 whitespace-nowrap text-sm"
                    title="Edit view: second set of columns; empty parameters are marked and can be filled in the cell"
                >
                    <button
                        type="button"
                        role="switch"
                        :aria-checked="isEdit"
                        :class="['relative h-5 w-9 rounded-full transition-colors', isEdit ? 'bg-amber-500' : 'bg-input']"
                        @click="setView(isEdit ? 'list' : 'edit')"
                    >
                        <span :class="['absolute top-0.5 size-4 rounded-full bg-background shadow transition-all', isEdit ? 'left-[18px]' : 'left-0.5']"></span>
                    </button>
                    <PencilLine class="size-4" /> Edit view
                </label>
                <Button v-if="can('inventory.item.create')" variant="secondary" size="sm" class="shrink-0" as-child>
                    <Link :href="route('inventory.items.create', filters.category ? { category: filters.category } : {})"><Plus /> New item</Link>
                </Button>
            </div>

            <!-- list + attribute window -->
            <div class="flex min-h-0 flex-1 gap-4">
                <!-- the table does not widen the page: it scrolls inside its own box -->
                <div class="flex min-w-0 flex-1 flex-col overflow-hidden rounded-xl border [contain:inline-size]">
                    <div class="flex items-center justify-between border-b px-3 py-1.5 text-xs text-muted-foreground">
                        <span>
                            {{ total }} item{{ total === 1 ? '' : 's' }} in {{ currentSection?.name }}
                            <span v-if="activeFilterCount"> · {{ activeFilterCount }} filter{{ activeFilterCount === 1 ? '' : 's' }} active</span>
                            <span v-if="layout?.enabled" class="ml-2">
                                · <span :class="isEdit ? 'font-medium text-amber-700' : ''">{{ isEdit ? 'Edit view' : 'Columns' }}</span>:
                                {{ layout.source.type === 'default' ? 'default' : layout.source.name }}
                                <span v-if="isEdit"> · click a cell to fill it in (Enter = save, Tab = next, Esc = cancel)</span>
                                <Link v-if="can('inventory.settings.manage')" href="/inventory/settings/list-layouts" class="ml-1 underline">change</Link>
                            </span>
                        </span>
                        <LoaderCircle v-if="loading" class="size-4 animate-spin" />
                    </div>
                    <div v-if="error" class="p-3 text-sm text-red-600">{{ error }}</div>
                    <div ref="tableBox" class="flex-1 overflow-auto" @scroll.passive="onTableScroll">
                        <table class="w-full text-left text-sm">
                            <thead class="sticky top-0 z-10 bg-muted">
                                <tr class="border-b text-[11px] font-semibold uppercase text-muted-foreground">
                                    <th class="px-2 py-2 font-medium">Code</th>
                                    <th class="w-7 px-0.5 py-2"></th>
                                    <th class="px-2 py-2 font-medium">Name</th>
                                    <th
                                        v-for="col in columns"
                                        :key="col.key"
                                        :title="col.label + (col.unit ? ` (${col.unit})` : '')"
                                        :class="['whitespace-nowrap px-2 py-2 font-medium', col.key === 'image' ? 'w-12' : '', isEdit && col.edit ? 'text-amber-800' : '']"
                                    >
                                        {{ shortLabel(col.label) }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="row in rows"
                                    :key="row.uuid"
                                    :data-uuid="row.uuid"
                                    :class="[
                                        'cursor-pointer border-b',
                                        row.status === 'inactive' ? 'bg-muted/70 text-muted-foreground' : 'hover:bg-muted/40',
                                        row.uuid === openUuid ? '!bg-accent' : '',
                                    ]"
                                    @click="open(row.uuid)"
                                >
                                    <td class="whitespace-nowrap px-2 py-1.5 font-mono text-xs">{{ row.code }}</td>
                                    <td class="px-0.5 py-1.5">
                                        <span :class="['flex size-5 items-center [&>svg]:size-4', row.status === 'inactive' ? 'opacity-40' : '']" v-html="currentSection?.icon_svg"></span>
                                    </td>
                                    <td class="min-w-44 px-2 py-1.5 font-medium">
                                        {{ row.name }}
                                        <Star v-if="row.is_preferred" class="ml-1 inline size-3.5 fill-amber-400 text-amber-500" />
                                    </td>
                                    <template v-for="col in columns" :key="col.key">
                                        <td v-if="col.key === 'image'" class="px-2 py-1">
                                            <div :class="['flex size-9 items-center justify-center overflow-hidden rounded border bg-muted', row.status === 'inactive' ? 'grayscale' : '']">
                                                <img v-if="row.thumb" :src="row.thumb" alt="" class="size-full object-cover" loading="lazy" />
                                                <ImageOff v-else class="size-4 text-muted-foreground" />
                                            </div>
                                        </td>
                                        <!-- cell being edited -->
                                        <td
                                            v-else-if="editing && editing.uuid === row.uuid && editing.key === col.key"
                                            class="relative min-w-32 bg-amber-50 px-1 py-0.5 dark:bg-amber-950/40"
                                            @click.stop
                                        >
                                            <select
                                                v-if="col.edit?.type === 'select'"
                                                :ref="focusEditor"
                                                v-model="editing.value"
                                                class="h-8 w-full rounded border border-amber-400 bg-background px-1 text-sm"
                                                :disabled="editing.saving"
                                                @change="saveEdit(row, col)"
                                                @blur="saveEdit(row, col)"
                                                @keydown.esc.prevent="editing = null"
                                                @keydown.tab.prevent="saveEdit(row, col, true)"
                                            >
                                                <option value="">—</option>
                                                <option v-for="o in col.edit.options" :key="o.value" :value="o.value">{{ o.label }}</option>
                                            </select>
                                            <input
                                                v-else
                                                :ref="focusEditor"
                                                v-model="editing.value"
                                                :type="col.edit?.type === 'date' ? 'date' : 'text'"
                                                :inputmode="col.edit?.type === 'number' ? 'decimal' : undefined"
                                                :placeholder="col.edit?.placeholder ?? ''"
                                                class="h-8 w-full rounded border border-amber-400 bg-background px-2 text-sm"
                                                :disabled="editing.saving"
                                                @keydown.enter.prevent="saveEdit(row, col)"
                                                @keydown.esc.prevent="editing = null"
                                                @keydown.tab.prevent="saveEdit(row, col, true)"
                                                @blur="saveEdit(row, col)"
                                            />
                                            <div
                                                v-if="editing.error"
                                                class="absolute left-1 top-full z-20 mt-0.5 w-64 rounded border border-red-300 bg-red-50 px-2 py-1 text-xs text-red-700 shadow"
                                            >
                                                {{ editing.error }}
                                            </div>
                                        </td>
                                        <td
                                            v-else
                                            :class="[
                                                'px-2 py-1.5',
                                                // long texts wrap, values stay on one line
                                                WRAP.includes(col.key) ? 'max-w-48' : 'whitespace-nowrap',
                                                col.key === 'part_number' ? 'max-w-48 break-all' : '',
                                                col.key === 'category' ? 'text-muted-foreground' : '',
                                                isEdit && col.edit && !notApplicable(row, col) ? 'cursor-text hover:outline hover:outline-1 hover:outline-amber-400' : '',
                                                isMissing(row, col) ? 'bg-red-50 dark:bg-red-950/40' : '',
                                                isEdit && notApplicable(row, col) ? 'bg-muted/50 text-center text-muted-foreground' : '',
                                            ]"
                                            :title="isMissing(row, col) ? `${col.label}: missing` : isEdit && notApplicable(row, col) ? 'Not used in this category' : undefined"
                                            @click="onCellClick($event, row, col)"
                                        >
                                            <template v-if="isEdit && notApplicable(row, col)">–</template>
                                            <template v-else>
                                                {{ cell(row, col.key) }}<CopyText v-if="col.key === 'part_number' && !isEdit" :text="row.part_number" />
                                            </template>
                                        </td>
                                    </template>
                                </tr>
                                <tr v-if="!loading && !rows.length">
                                    <td :colspan="3 + columns.length" class="px-3 py-8 text-center text-muted-foreground">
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

                <div v-if="openUuid" class="w-[380px] shrink-0 2xl:w-[420px]">
                    <AttributeWindow :uuid="openUuid" @close="close" @open="open" @changed="reload" />
                </div>
            </div>
        </div>
    </AppLayout>
</template>
