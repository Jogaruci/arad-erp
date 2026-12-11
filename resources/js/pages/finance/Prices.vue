<script setup lang="ts">
import DecimalInput from '@/components/erp/DecimalInput.vue';
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import FinanceTabs from '@/layouts/finance/FinanceTabs.vue';
import { getJson, sendForm, sendJson } from '@/lib/api';
import { Head, router } from '@inertiajs/vue3';
import { Check, History, ImageOff, LoaderCircle, RotateCcw, Search, Upload, X } from 'lucide-vue-next';
import { computed, nextTick, reactive, ref, watch } from 'vue';

interface Row {
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    is_assembly: boolean;
    category: string | null;
    manufacturer: string | null;
    cost_price: string | null;
    cost_currency: string | null;
    cost_status: string | null;
    cost_updated_at: string | null;
    cost_approved_at: string | null;
    cost_note: string | null;
    approved_by: string | null;
    last_supplier_price: string | null;
    thumb: string | null;
}

const props = defineProps<{
    rows: Row[];
    total: number;
    counts: Record<string, number>;
    filters: { q: string; status: string; assemblies: boolean };
    currencies: string[];
    rates: Record<string, number>;
    canEdit: boolean;
}>();

const breadcrumbs = [
    { title: 'Finance', href: '/finance' },
    { title: 'Component prices', href: '/finance/prices' },
];
const STATUS: Record<string, string> = {
    unverified: 'Not approved',
    approved: 'Approved',
    manual: 'Entered by hand',
    purchase: 'From purchase',
    costing: 'BOM costing (production cost)',
    missing: 'Without price',
    all: 'All',
};
const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('finance.prices.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const countOf = (s: string) => (s === 'all' ? Object.values(props.counts).reduce((a, b) => a + Number(b), 0) : Number(props.counts[s] ?? 0));

// --- approval one by one ---
const edit = reactive<Record<string, { price: string; currency: string }>>({});
watch(
    () => props.rows,
    (rows) => rows.forEach((r) => (edit[r.uuid] = { price: r.cost_price ?? '', currency: r.cost_currency ?? 'INR' })),
    { immediate: true },
);
const busy = ref<string | null>(null);
const errors = reactive<Record<string, string>>({});
const grey = (r: Row) => r.cost_status === 'unverified';

async function approve(r: Row, index: number) {
    busy.value = r.uuid;
    delete errors[r.uuid];
    try {
        const e = edit[r.uuid];
        const res = await sendJson<{ status: string | null; approved_by: string }>('POST', route('finance.prices.approve', r.uuid), {
            price: e.price === '' ? null : e.price,
            currency: e.currency,
        });
        r.cost_price = e.price === '' ? null : String(Number(e.price));
        r.cost_currency = e.price === '' ? null : e.currency;
        r.cost_status = res.status;
        r.approved_by = res.approved_by;
        r.cost_approved_at = new Date().toISOString();
        // next not approved row
        await nextTick();
        const next = props.rows.findIndex((x, i) => i > index && x.cost_status === 'unverified');
        if (next >= 0) (document.getElementById(`price-${props.rows[next].uuid}`) as HTMLInputElement | null)?.focus();
    } catch (err) {
        errors[r.uuid] = (err as Error).message;
    } finally {
        busy.value = null;
    }
}
async function unapprove(r: Row) {
    busy.value = r.uuid;
    try {
        await sendJson('POST', route('finance.prices.unapprove', r.uuid));
        r.cost_status = 'unverified';
        r.approved_by = null;
    } catch (err) {
        errors[r.uuid] = (err as Error).message;
    } finally {
        busy.value = null;
    }
}

// what the same number would mean in another currency (USD saved as INR or the other way round)
function alternatives(r: Row) {
    const v = Number(edit[r.uuid].price);
    const cur = edit[r.uuid].currency;
    if (!v || !props.rates[cur]) return [];
    return props.currencies
        .filter((c) => c !== cur && props.rates[c])
        .map((c) => ({ currency: c, inr: v * props.rates[c] }))
        .slice(0, 2);
}
const fmt = (v: number) => (v >= 100 ? v.toFixed(0) : v >= 1 ? v.toFixed(2) : v.toPrecision(3));
const inrOf = (r: Row) => {
    const v = Number(edit[r.uuid].price);
    const rate = props.rates[edit[r.uuid].currency];
    return v && rate ? v * rate : null;
};

// --- history ---
const historyOpen = ref<string | null>(null);
const history = ref<{ price: string | null; currency_code: string | null; status: string | null; note: string | null; created_at: string; user: string | null }[]>([]);
async function toggleHistory(r: Row) {
    if (historyOpen.value === r.uuid) {
        historyOpen.value = null;
        return;
    }
    historyOpen.value = r.uuid;
    history.value = [];
    history.value = (await getJson<{ history: typeof history.value }>(route('finance.prices.history', r.uuid))).history;
}
const dt = (v: string | null) => (v ? new Date(v).toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '');

// --- import ---
interface ImportRow {
    line: number;
    part_number: string;
    name: string;
    manufacturer: string;
    price: number | null;
    currency: string;
    // several items with this part number and the manufacturer does not decide: the user chooses
    candidates: { uuid: string; code: string; name: string; manufacturer: string | null; category: string | null; status: string }[];
    item: { uuid: string; code: string; part_number: string | null; name: string } | null;
    old_price: number | null;
    old_currency: string | null;
    old_status: string | null;
    action: string;
    message: string;
}
const ACTIONS: Record<string, string> = {
    update: 'Will be imported',
    choose: 'Choose the item',
    same: 'Same price',
    keep: 'Approved price kept',
    not_found: 'Item not found',
    no_price: 'No / zero price',
    ambiguous: 'Several items',
    duplicate: 'Duplicate line',
    skipped: 'Skipped',
};
const showImport = ref(false);
const imp = reactive({ file: null as File | null, currency: 'INR', overwrite: false, busy: false, error: '', done: '' });
const preview = ref<{ rows: ImportRow[]; summary: Record<string, number>; fileName: string } | null>(null);
const previewFilter = ref('update');
const previewRows = computed(() => (preview.value ? preview.value.rows.filter((r) => r.action === previewFilter.value) : []));
// line => item uuid | 'skip' (same part number on several items)
const choices = ref<Record<number, string>>({});
async function choose(line: number, value: string) {
    if (value) choices.value = { ...choices.value, [line]: value };
    else {
        const c = { ...choices.value };
        delete c[line];
        choices.value = c;
    }
    const keep = previewFilter.value;
    await runPreview();
    if (preview.value && (preview.value.summary[keep] ?? 0) > 0) previewFilter.value = keep;
}
function onFile(e: Event) {
    imp.file = (e.target as HTMLInputElement).files?.[0] ?? null;
    preview.value = null;
    choices.value = {};
    imp.done = '';
}
function formData() {
    const f = new FormData();
    if (imp.file) f.append('file', imp.file);
    f.append('currency', imp.currency);
    if (imp.overwrite) f.append('overwrite', '1');
    f.append('choices', JSON.stringify(choices.value));
    return f;
}
async function runPreview() {
    if (!imp.file) return;
    imp.busy = true;
    imp.error = '';
    imp.done = '';
    try {
        preview.value = await sendForm(route('finance.prices.import.preview'), formData());
        previewFilter.value = preview.value.summary.choose ? 'choose' : preview.value.summary.update ? 'update' : 'not_found';
    } catch (e) {
        imp.error = (e as Error).message;
    } finally {
        imp.busy = false;
    }
}
async function runImport() {
    if (!imp.file || !preview.value) return;
    imp.busy = true;
    imp.error = '';
    try {
        const res = await sendForm<{ updated: number }>(route('finance.prices.import'), formData());
        imp.done = `${res.updated} price(s) imported as not approved (grey). Approve them below one by one.`;
        preview.value = null;
        choices.value = {};
        router.reload({ only: ['rows', 'counts', 'total'] });
        filters.status = 'unverified';
    } catch (e) {
        imp.error = (e as Error).message;
    } finally {
        imp.busy = false;
    }
}
const statusClass = (s: string | null) =>
    s === 'unverified' ? 'text-muted-foreground/70' : s === 'purchase' ? 'text-emerald-700 dark:text-emerald-400' : s ? 'text-foreground' : 'text-muted-foreground';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Component prices" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <FinanceTabs />
                <div class="flex-1" />
                <Button v-if="canEdit" variant="outline" size="sm" @click="showImport = !showImport"><Upload class="mr-1 size-4" /> Import prices</Button>
            </div>

            <!-- import -->
            <div v-if="showImport && canEdit" class="space-y-3 rounded-xl border p-4">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h2 class="font-semibold">Import prices (CSV)</h2>
                        <p class="text-sm text-muted-foreground">
                            Columns by header: <span class="font-mono">part_num</span> or <span class="font-mono">part_number</span>, <span class="font-mono">cost_price</span> or
                            <span class="font-mono">price</span>, optional <span class="font-mono">currency</span> and <span class="font-mono">manufacturer</span>. Items are
                            matched by part number (rows without one: by exact name). When several items have the part number, the manufacturer decides – otherwise
                            the line is yellow and you choose the item. Imported prices are <b>not approved</b> (grey) until you approve them. Empty, 0 and “nan” prices are skipped.
                        </p>
                    </div>
                    <button type="button" class="rounded p-1 text-muted-foreground hover:bg-accent" @click="showImport = false"><X class="size-4" /></button>
                </div>
                <div class="flex flex-wrap items-end gap-3">
                    <input type="file" accept=".csv,.txt" class="text-sm" @change="onFile" />
                    <label class="text-sm">
                        Currency when the file has none
                        <select v-model="imp.currency" class="ml-1 h-9 rounded-md border border-input bg-background px-2 text-sm">
                            <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
                        </select>
                    </label>
                    <label class="flex items-center gap-2 text-sm"
                        ><input v-model="imp.overwrite" type="checkbox" class="size-4" /> Also replace approved / manual / purchase prices</label
                    >
                    <Button size="sm" variant="outline" :disabled="!imp.file || imp.busy" @click="runPreview">
                        <LoaderCircle v-if="imp.busy" class="mr-1 size-4 animate-spin" /> Check file
                    </Button>
                </div>
                <p v-if="imp.error" class="text-sm text-destructive">{{ imp.error }}</p>
                <p v-if="imp.done" class="text-sm font-medium text-emerald-700">{{ imp.done }}</p>

                <template v-if="preview">
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="(label, a) in ACTIONS"
                            :key="a"
                            type="button"
                            :class="[
                                'rounded-full border px-3 py-1 text-xs',
                                previewFilter === a ? 'border-primary bg-primary text-primary-foreground' : 'hover:bg-accent',
                            ]"
                            @click="previewFilter = a"
                        >
                            {{ label }}: <b>{{ preview.summary[a] ?? 0 }}</b>
                        </button>
                    </div>
                    <div class="max-h-96 overflow-auto rounded-lg border">
                        <table class="w-full text-left text-sm">
                            <thead class="sticky top-0 bg-muted">
                                <tr class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                    <th class="px-2 py-1.5">Line</th>
                                    <th class="px-2 py-1.5">Part number / name in file</th>
                                    <th class="px-2 py-1.5 text-right">Price</th>
                                    <th class="px-2 py-1.5">Item</th>
                                    <th class="px-2 py-1.5 text-right">Current price</th>
                                    <th class="px-2 py-1.5">Note</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="r in previewRows" :key="r.line" :class="['border-t', r.action === 'choose' ? 'bg-amber-50 dark:bg-amber-950/20' : '']">
                                    <td class="px-2 py-1 text-muted-foreground">{{ r.line }}</td>
                                    <td class="px-2 py-1">
                                        <span class="font-mono">{{ r.part_number || '—' }}</span>
                                        <div class="text-xs text-muted-foreground">{{ r.name }}</div>
                                        <div v-if="r.manufacturer" class="text-xs text-muted-foreground">{{ r.manufacturer }}</div>
                                    </td>
                                    <td class="px-2 py-1 text-right tabular-nums">{{ r.price ?? '—' }} {{ r.price !== null ? r.currency : '' }}</td>
                                    <td class="px-2 py-1">
                                        <template v-if="r.item"
                                            ><span class="font-mono text-xs">{{ r.item.code }}</span> {{ r.item.name }}</template
                                        >
                                        <select
                                            v-if="r.candidates?.length && (r.action === 'choose' || choices[r.line])"
                                            class="mt-1 h-8 w-full max-w-md rounded-md border border-input bg-background px-2 text-xs text-foreground"
                                            :value="choices[r.line] ?? ''"
                                            :disabled="imp.busy"
                                            @change="choose(r.line, ($event.target as HTMLSelectElement).value)"
                                        >
                                            <option value="">— choose the item (manufacturer in the file: {{ r.manufacturer || 'none' }}) —</option>
                                            <option v-for="c in r.candidates" :key="c.uuid" :value="c.uuid">
                                                {{ c.code }} · {{ c.name }} · {{ c.manufacturer || 'no manufacturer' }}{{ c.category ? ` · ${c.category}` : '' }}
                                            </option>
                                            <option value="skip">skip this line</option>
                                        </select>
                                    </td>
                                    <td :class="['px-2 py-1 text-right tabular-nums', statusClass(r.old_status)]">
                                        {{ r.old_price ?? '' }} {{ r.old_price !== null ? r.old_currency : '' }}
                                    </td>
                                    <td class="px-2 py-1 text-xs text-muted-foreground">{{ r.message }}</td>
                                </tr>
                                <tr v-if="!previewRows.length">
                                    <td colspan="6" class="px-2 py-3 text-center text-muted-foreground">Nothing here.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="flex items-center gap-3">
                        <Button :disabled="imp.busy || !preview.summary.update" @click="runImport">
                            <LoaderCircle v-if="imp.busy" class="mr-1 size-4 animate-spin" /> Import {{ preview.summary.update ?? 0 }} price(s)
                        </Button>
                        <span v-if="preview.summary.choose" class="rounded bg-amber-100 px-1.5 text-sm font-medium text-amber-900"
                            >{{ preview.summary.choose }} line(s) to choose – not imported until chosen</span
                        >
                        <span class="text-sm text-muted-foreground">{{ preview.fileName }}</span>
                    </div>
                </template>
            </div>

            <!-- filters -->
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="flex flex-wrap gap-1">
                    <button
                        v-for="(label, s) in STATUS"
                        :key="s"
                        type="button"
                        :class="[
                            'rounded-md px-3 py-1.5 text-sm',
                            filters.status === s ? 'bg-primary text-primary-foreground shadow' : 'bg-background text-muted-foreground hover:bg-accent',
                        ]"
                        @click="filters.status = s"
                    >
                        {{ label }} <span class="ml-1 text-xs opacity-75">{{ countOf(s) }}</span>
                    </button>
                </div>
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input
                        v-model="filters.q"
                        type="search"
                        placeholder="Search part number, name…"
                        class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                    />
                </div>
                <label class="flex items-center gap-2 text-sm"><input v-model="filters.assemblies" type="checkbox" class="size-4" /> Include products / boards</label>
            </div>

            <p class="text-sm text-muted-foreground">
                <span class="text-muted-foreground/70">Grey</span> = imported price, not approved yet. <span class="font-medium text-foreground">Black</span> = approved,
                entered by hand or from a purchase. Correct the price or currency if needed and press <b>Enter</b> or ✓ – the next row gets the cursor.
                <template v-if="total > rows.length"> Showing {{ rows.length }} of {{ total }}.</template>
            </p>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-12 px-2 py-2">Photo</th>
                            <th class="px-3 py-2">Component</th>
                            <th class="px-3 py-2">Last supplier price</th>
                            <th class="w-72 px-3 py-2 text-right">Cost price</th>
                            <th class="px-3 py-2">Status</th>
                            <th class="w-24 px-2 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="(r, index) in rows" :key="r.uuid">
                            <tr class="border-b align-top">
                                <td class="px-2 py-1.5">
                                    <img v-if="r.thumb" :src="r.thumb" alt="" loading="lazy" class="size-9 rounded border object-cover" />
                                    <div v-else class="flex size-9 items-center justify-center rounded border bg-muted"><ImageOff class="size-4 text-muted-foreground" /></div>
                                </td>
                                <td class="px-3 py-1.5">
                                    <div class="font-medium">{{ r.part_number || r.name }}<CopyText v-if="r.part_number" :text="r.part_number" /></div>
                                    <div class="text-xs text-muted-foreground">
                                        <span class="font-mono">{{ r.code }}</span> · {{ r.name }}<template v-if="r.manufacturer"> · {{ r.manufacturer }}</template>
                                    </div>
                                </td>
                                <td class="px-3 py-1.5 text-xs text-muted-foreground">{{ r.last_supplier_price ?? '–' }}</td>
                                <td class="px-3 py-1.5">
                                    <div class="flex items-center justify-end gap-1">
                                        <DecimalInput
                                            :id="`price-${r.uuid}`"
                                            v-model="edit[r.uuid].price"
                                            :disabled="!canEdit"
                                            placeholder="—"
                                            :class="[
                                                'h-8 w-28 rounded border border-input bg-background px-2 text-right tabular-nums',
                                                grey(r) ? 'text-muted-foreground/70' : 'font-medium text-foreground',
                                            ]"
                                            @keydown.enter.prevent="approve(r, index)"
                                        />
                                        <select
                                            v-model="edit[r.uuid].currency"
                                            :disabled="!canEdit"
                                            :class="['h-8 rounded border border-input bg-background px-1 text-sm', grey(r) ? 'text-muted-foreground/70' : '']"
                                        >
                                            <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
                                        </select>
                                    </div>
                                    <div v-if="edit[r.uuid].price" class="mt-0.5 text-right text-[11px] text-muted-foreground">
                                        <template v-if="edit[r.uuid].currency !== 'INR' && inrOf(r) !== null">= ₹{{ fmt(inrOf(r)!) }} · </template>
                                        <template v-for="a in alternatives(r)" :key="a.currency">
                                            <button
                                                v-if="canEdit"
                                                type="button"
                                                class="hover:text-primary hover:underline"
                                                :title="`Treat ${edit[r.uuid].price} as ${a.currency}`"
                                                @click="edit[r.uuid].currency = a.currency"
                                            >
                                                if {{ a.currency }}: ₹{{ fmt(a.inr) }}</button
                                            >&nbsp;
                                        </template>
                                    </div>
                                    <p v-if="errors[r.uuid]" class="text-right text-xs text-destructive">{{ errors[r.uuid] }}</p>
                                </td>
                                <td :class="['px-3 py-1.5 text-xs', statusClass(r.cost_status)]">
                                    <div>{{ r.cost_status ? STATUS[r.cost_status] : 'No price' }}</div>
                                    <div class="text-muted-foreground">
                                        <template v-if="r.approved_by">
                                            {{ r.approved_by }} · {{ dt(r.cost_approved_at) }}
                                            <div v-if="r.cost_note?.startsWith('import from')">{{ r.cost_note }}</div>
                                        </template>
                                        <template v-else-if="r.cost_note">{{ r.cost_note }}</template>
                                    </div>
                                </td>
                                <td class="px-2 py-1.5">
                                    <div class="flex items-center justify-end gap-1">
                                        <button
                                            v-if="canEdit"
                                            type="button"
                                            :disabled="busy === r.uuid"
                                            :class="[
                                                'rounded p-1.5',
                                                grey(r) || !r.cost_status ? 'bg-primary text-primary-foreground hover:opacity-90' : 'border text-muted-foreground hover:bg-accent',
                                            ]"
                                            :title="grey(r) ? 'Approve (Enter)' : 'Save (Enter)'"
                                            @click="approve(r, index)"
                                        >
                                            <LoaderCircle v-if="busy === r.uuid" class="size-4 animate-spin" />
                                            <Check v-else class="size-4" />
                                        </button>
                                        <button
                                            v-if="canEdit && r.cost_status === 'approved'"
                                            type="button"
                                            class="rounded p-1.5 text-muted-foreground hover:bg-accent"
                                            title="Withdraw approval (back to grey)"
                                            @click="unapprove(r)"
                                        >
                                            <RotateCcw class="size-4" />
                                        </button>
                                        <button type="button" class="rounded p-1.5 text-muted-foreground hover:bg-accent" title="Price history" @click="toggleHistory(r)">
                                            <History class="size-4" />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="historyOpen === r.uuid" class="border-b bg-muted/30">
                                <td></td>
                                <td colspan="5" class="px-3 py-2">
                                    <div v-if="!history.length" class="text-xs text-muted-foreground">No history.</div>
                                    <table v-else class="text-xs">
                                        <tr v-for="(h, i) in history" :key="i">
                                            <td class="pr-4 text-muted-foreground">{{ dt(h.created_at) }}</td>
                                            <td :class="['pr-4 text-right tabular-nums', statusClass(h.status)]">{{ h.price ?? '—' }} {{ h.currency_code }}</td>
                                            <td class="pr-4">{{ h.status ? STATUS[h.status] : 'removed' }}</td>
                                            <td class="pr-4 text-muted-foreground">{{ h.note }}</td>
                                            <td class="text-muted-foreground">{{ h.user }}</td>
                                        </tr>
                                    </table>
                                </td>
                            </tr>
                        </template>
                        <tr v-if="!rows.length">
                            <td colspan="6" class="px-3 py-6 text-center text-muted-foreground">No components here.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
