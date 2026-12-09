<script setup lang="ts">
import DecimalInput from '@/components/erp/DecimalInput.vue';
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import FinanceTabs from '@/layouts/finance/FinanceTabs.vue';
import { getJson, sendJson } from '@/lib/api';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { AlertTriangle, ArrowLeft, Download, Eye, ImageOff, LoaderCircle, Plus, Save, Trash2, X } from 'lucide-vue-next';
import { computed, onMounted, reactive, ref, watch } from 'vue';

interface Line {
    uuid: string;
    code: string;
    part_number: string | null;
    name: string;
    manufacturer: string | null;
    unit: string;
    quantity: number;
    designators: string | null;
    is_optional: boolean;
    source: 'own' | 'substitute' | 'costing' | 'components' | 'missing';
    source_label: string | null;
    status: string | null;
    price: number | null;
    price_currency: string | null;
    unit_inr: number | null;
    total_inr: number | null;
}
interface Result {
    revision_id: number | null;
    revision: string | null;
    currency: string;
    rate: number | null;
    lines: Line[];
    missing: { uuid: string; code: string; part_number: string | null; name: string; reason: string }[];
    warnings: string[];
    components_inr: number;
    buffer_inr: number;
    assembly_inr: number;
    extras_inr: number;
    total_inr: number;
    total: number | null;
    rates: Record<string, number>;
}
interface Saved {
    uuid: string;
    revision: string | null;
    currency_code: string;
    assembly_cost: string;
    price_change_percent: string;
    extra_costs: { name: string; amount: number | string }[];
    components_inr: string;
    total_inr: string;
    missing_count: number;
    note: string | null;
    created_at: string;
    user: string | null;
}

const props = defineProps<{
    item: { id: number; uuid: string; code: string; name: string; part_number: string | null; unit_code: string; thumb: string | null };
    revisions: { id: number; revision: string; is_current: boolean }[];
    defaults: { currency: string; assembly_cost: string; price_change_percent: string; extra_costs: { name: string; amount: number | string }[]; note: string };
    costings: Saved[];
    currencies: string[];
    rates: Record<string, number>;
    can: { save: boolean; prices: boolean };
}>();

const page = usePage();
const breadcrumbs = [
    { title: 'Finance', href: '/finance' },
    { title: 'BOM costing', href: '/finance' },
    { title: props.item.part_number || props.item.code, href: `/finance/costings/${props.item.uuid}` },
];

const form = useForm({
    revision_id: props.revisions.find((r) => r.is_current)?.id ?? null,
    currency: props.defaults.currency,
    assembly_cost: String(props.defaults.assembly_cost),
    price_change_percent: String(props.defaults.price_change_percent),
    extra_costs: props.defaults.extra_costs.map((e) => ({ name: e.name, amount: String(e.amount) })),
    note: '',
});

// --- live calculation ---
const live = ref<Result | null>(null);
const loading = ref(false);
const calcError = ref('');
let timer: ReturnType<typeof setTimeout> | undefined;
async function calculate() {
    loading.value = true;
    calcError.value = '';
    try {
        live.value = await sendJson<Result>('POST', route('finance.costings.calculate', props.item.uuid), form.data());
    } catch (e) {
        calcError.value = (e as Error).message;
    } finally {
        loading.value = false;
    }
}
watch(
    () => [form.revision_id, form.currency, form.assembly_cost, form.price_change_percent, JSON.stringify(form.extra_costs)],
    () => {
        clearTimeout(timer);
        timer = setTimeout(calculate, 400);
    },
);
onMounted(calculate);

// --- a saved costing (read only) ---
const viewing = ref<Saved | null>(null);
const snapshot = ref<Result | null>(null);
async function view(c: Saved) {
    viewing.value = c;
    snapshot.value = await getJson<Result>(route('finance.costings.snapshot', c.uuid));
    window.scrollTo({ top: 0, behavior: 'smooth' });
}
function backToLive() {
    viewing.value = null;
    snapshot.value = null;
}
function copyInputs(c: Saved) {
    form.currency = c.currency_code;
    form.assembly_cost = String(Number(c.assembly_cost));
    form.price_change_percent = String(Number(c.price_change_percent));
    form.extra_costs = c.extra_costs.map((e) => ({ name: e.name, amount: String(e.amount) }));
    backToLive();
}
const result = computed(() => snapshot.value ?? live.value);

// money in the result's currency
const cur = computed(() => result.value?.currency ?? form.currency);
const rate = computed(() => result.value?.rate ?? props.rates[cur.value] ?? null);
const conv = (inr: number | string | null | undefined) => (inr === null || inr === undefined || !rate.value ? null : Number(inr) / rate.value);
const money = (v: number | null, digits = 2) =>
    v === null ? '–' : v.toLocaleString('en-IN', { minimumFractionDigits: digits, maximumFractionDigits: Math.max(digits, v !== 0 && Math.abs(v) < 1 ? 4 : 2) });
const others = computed(() => {
    if (!result.value) return [];
    return props.currencies
        .filter((c) => c !== cur.value && props.rates[c])
        .map((c) => `${money(result.value!.total_inr / props.rates[c])} ${c}`);
});
const sourceClass = (l: Line) => (l.status === 'unverified' ? 'text-muted-foreground/70' : '');

// --- extra costs rows ---
const addExtra = () => form.extra_costs.push({ name: '', amount: '' });
const removeExtra = (i: number) => form.extra_costs.splice(i, 1);

const save = () => form.post(route('finance.costings.store', props.item.uuid), { preserveScroll: true, onSuccess: () => (form.note = '') });

// --- enter a missing price here ---
const missingEdit = reactive<Record<string, { price: string; currency: string; busy: boolean; error: string }>>({});
watch(
    () => live.value?.missing,
    (m) => (m ?? []).forEach((x) => (missingEdit[x.uuid] ??= { price: '', currency: 'INR', busy: false, error: '' })),
);
async function saveMissing(uuid: string) {
    const e = missingEdit[uuid];
    if (!e.price) return;
    e.busy = true;
    e.error = '';
    try {
        await sendJson('POST', route('finance.prices.approve', uuid), { price: e.price, currency: e.currency });
        await calculate();
    } catch (err) {
        e.error = (err as Error).message;
    } finally {
        e.busy = false;
    }
}

const showOld = ref(false);
const latest = computed(() => props.costings[0] ?? null);
const older = computed(() => props.costings.slice(1));
const dt = (v: string) => new Date(v).toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
const savedTotal = (c: Saved) => {
    const r = props.rates[c.currency_code];
    return r ? `${money(Number(c.total_inr) / r)} ${c.currency_code}` : `₹ ${money(Number(c.total_inr))}`;
};
const flashError = computed(() => (page.props.errors as Record<string, string>)?.general);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="`Costing ${item.part_number || item.code}`" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><FinanceTabs /></div>

            <div class="flex flex-wrap items-center gap-3">
                <Link :href="route('finance.costings.index')" class="rounded p-1 text-muted-foreground hover:bg-accent"><ArrowLeft class="size-5" /></Link>
                <img v-if="item.thumb" :src="item.thumb" alt="" class="size-12 rounded border object-cover" />
                <div v-else class="flex size-12 items-center justify-center rounded border bg-muted"><ImageOff class="size-5 text-muted-foreground" /></div>
                <div>
                    <h1 class="text-lg font-semibold">{{ item.name }}</h1>
                    <div class="text-sm text-muted-foreground">
                        <span class="font-mono">{{ item.code }}</span> · {{ item.part_number }}<CopyText :text="item.part_number" /> ·
                        <Link :href="route('production.boms.show', item.uuid)" class="text-primary hover:underline">open BOM</Link>
                    </div>
                </div>
            </div>

            <div
                v-if="viewing"
                class="flex flex-wrap items-center gap-3 rounded-lg border border-sky-300 bg-sky-50 px-3 py-2 text-sm text-sky-900 dark:border-sky-800 dark:bg-sky-950 dark:text-sky-200"
            >
                <Eye class="size-4" /> Saved costing from {{ dt(viewing.created_at) }} ({{ viewing.user }}) – prices as they were then.
                <div class="flex-1" />
                <a :href="route('finance.costings.export', viewing.uuid)" class="flex items-center gap-1 hover:underline"><Download class="size-4" /> Export</a>
                <button v-if="can.save" type="button" class="hover:underline" @click="copyInputs(viewing)">Use its extra costs</button>
                <button type="button" class="flex items-center gap-1 hover:underline" @click="backToLive"><X class="size-4" /> Back to current prices</button>
            </div>

            <div class="grid gap-4 xl:grid-cols-[380px_1fr]">
                <!-- inputs + summary -->
                <div class="space-y-3">
                    <div v-if="!viewing" class="space-y-3 rounded-xl border p-4">
                        <div class="grid grid-cols-2 gap-3">
                            <label class="flex min-w-0 flex-col justify-between gap-1 text-sm">
                                BOM revision
                                <select v-model="form.revision_id" class="h-9 w-full min-w-0 rounded-md border border-input bg-background px-2">
                                    <option v-for="r in revisions" :key="r.id" :value="r.id">{{ r.revision }}{{ r.is_current ? ' (current)' : '' }}</option>
                                </select>
                            </label>
                            <label class="flex min-w-0 flex-col justify-between gap-1 text-sm">
                                Currency
                                <select v-model="form.currency" class="h-9 w-full min-w-0 rounded-md border border-input bg-background px-2">
                                    <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
                                </select>
                            </label>
                            <label class="flex min-w-0 flex-col justify-between gap-1 text-sm">
                                Assembly cost / unit ({{ form.currency }})
                                <DecimalInput v-model="form.assembly_cost" placeholder="0" class="h-9 w-full min-w-0 rounded-md border border-input bg-background px-2 text-right" />
                            </label>
                            <label class="flex min-w-0 flex-col justify-between gap-1 text-sm">
                                Price change buffer %
                                <DecimalInput
                                    v-model="form.price_change_percent"
                                    negative
                                    :decimals="2"
                                    placeholder="0"
                                    class="h-9 w-full min-w-0 rounded-md border border-input bg-background px-2 text-right"
                                />
                            </label>
                        </div>
                        <div class="space-y-1.5">
                            <div class="text-sm font-medium">Additional costs / unit ({{ form.currency }})</div>
                            <div v-for="(e, i) in form.extra_costs" :key="i" class="flex items-center gap-1.5">
                                <input
                                    v-model="e.name"
                                    type="text"
                                    placeholder="e.g. Transport, Duty"
                                    class="h-8 min-w-0 flex-1 rounded border border-input bg-background px-2 text-sm"
                                />
                                <DecimalInput v-model="e.amount" class="h-8 w-28 rounded border border-input bg-background px-2 text-right text-sm" />
                                <button type="button" class="rounded p-1 text-muted-foreground hover:bg-accent" @click="removeExtra(i)"><Trash2 class="size-4" /></button>
                            </div>
                            <button type="button" class="flex items-center gap-1 text-sm text-primary hover:underline" @click="addExtra">
                                <Plus class="size-4" /> Add cost
                            </button>
                        </div>
                        <template v-if="can.save">
                            <textarea
                                v-model="form.note"
                                rows="2"
                                placeholder="Note to the saved costing (optional)"
                                class="w-full rounded-md border border-input bg-background px-2 py-1 text-sm"
                            />
                            <InputError :message="flashError" />
                            <Button class="w-full" :disabled="form.processing || !result || !revisions.length" @click="save">
                                <Save class="mr-1 size-4" /> Save costing
                            </Button>
                            <p class="text-xs text-muted-foreground">
                                Saving makes the total the price of this item (production cost, INR) – used like any other price: in the costing of higher
                                assemblies, calculations and stock value. The selling price of a product stays in the Sales price lists.
                            </p>
                        </template>
                    </div>

                    <div v-if="result" class="space-y-1 rounded-xl border p-4 text-sm">
                        <div class="flex justify-between">
                            <span>Components</span><span class="tabular-nums">{{ money(conv(result.components_inr)) }}</span>
                        </div>
                        <div v-if="result.buffer_inr" class="flex justify-between">
                            <span>Buffer {{ viewing ? Number(viewing.price_change_percent) : form.price_change_percent }} %</span
                            ><span class="tabular-nums">{{ money(conv(result.buffer_inr)) }}</span>
                        </div>
                        <div class="flex justify-between">
                            <span>Assembly</span><span class="tabular-nums">{{ money(conv(result.assembly_inr)) }}</span>
                        </div>
                        <div v-if="result.extras_inr" class="flex justify-between">
                            <span>Additional costs</span><span class="tabular-nums">{{ money(conv(result.extras_inr)) }}</span>
                        </div>
                        <div class="mt-1 flex items-baseline justify-between border-t pt-2 text-base font-semibold">
                            <span>Total per unit</span>
                            <span class="tabular-nums">
                                <LoaderCircle v-if="loading && !viewing" class="mr-1 inline size-4 animate-spin text-muted-foreground" />{{ money(conv(result.total_inr)) }}
                                {{ cur }}
                            </span>
                        </div>
                        <div class="text-right text-xs text-muted-foreground">= {{ others.join(' · ') }}</div>
                        <div v-if="Object.keys(result.rates).length" class="text-right text-[11px] text-muted-foreground">
                            Rates: <template v-for="(r, c) in result.rates" :key="c">1 {{ c }} = {{ r }} INR&nbsp; </template>
                        </div>
                    </div>
                    <p v-if="calcError" class="text-sm text-destructive">{{ calcError }}</p>

                    <div
                        v-if="result && (result.missing.length || result.warnings.length)"
                        class="space-y-2 rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100"
                    >
                        <div v-if="result.missing.length" class="flex items-center gap-1.5 font-medium">
                            <AlertTriangle class="size-4" /> {{ result.missing.length }} price(s) missing – the total is without them
                        </div>
                        <div v-for="m in result.missing" :key="m.uuid" class="rounded-md bg-background/70 p-2 text-foreground">
                            <div class="font-mono text-xs">{{ m.part_number || m.code }}<CopyText v-if="m.part_number" :text="m.part_number" /></div>
                            <div class="text-xs text-muted-foreground">{{ m.name }} – {{ m.reason }}</div>
                            <div v-if="can.prices && !viewing && missingEdit[m.uuid]" class="mt-1 flex items-center gap-1">
                                <DecimalInput
                                    v-model="missingEdit[m.uuid].price"
                                    placeholder="price"
                                    class="h-7 w-24 rounded border border-input bg-background px-2 text-right text-xs"
                                    @keydown.enter.prevent="saveMissing(m.uuid)"
                                />
                                <select v-model="missingEdit[m.uuid].currency" class="h-7 rounded border border-input bg-background px-1 text-xs">
                                    <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
                                </select>
                                <button
                                    type="button"
                                    class="rounded bg-primary px-2 py-1 text-xs text-primary-foreground disabled:opacity-50"
                                    :disabled="!missingEdit[m.uuid].price || missingEdit[m.uuid].busy"
                                    @click="saveMissing(m.uuid)"
                                >
                                    Add price
                                </button>
                                <span v-if="missingEdit[m.uuid].error" class="text-xs text-destructive">{{ missingEdit[m.uuid].error }}</span>
                            </div>
                        </div>
                        <ul v-if="result.warnings.length" class="list-disc space-y-0.5 pl-5 text-xs">
                            <li v-for="(w, i) in result.warnings" :key="i">{{ w }}</li>
                        </ul>
                    </div>

                    <!-- saved costings -->
                    <div class="rounded-xl border p-4 text-sm">
                        <div class="mb-2 font-medium">Saved costings</div>
                        <div v-if="!latest" class="text-muted-foreground">None yet.</div>
                        <template v-else>
                            <div class="flex items-center gap-2 rounded-md bg-muted/50 p-2">
                                <div class="flex-1">
                                    <div class="font-semibold tabular-nums">{{ savedTotal(latest) }}</div>
                                    <div class="text-xs text-muted-foreground">
                                        {{ dt(latest.created_at) }} · {{ latest.user }} · rev {{ latest.revision }}
                                        <span v-if="latest.missing_count" class="text-destructive"> · {{ latest.missing_count }} missing</span>
                                    </div>
                                    <div v-if="latest.note" class="text-xs">{{ latest.note }}</div>
                                </div>
                                <button type="button" class="rounded p-1.5 hover:bg-accent" title="View" @click="view(latest)"><Eye class="size-4" /></button>
                                <a :href="route('finance.costings.export', latest.uuid)" class="rounded p-1.5 hover:bg-accent" title="Export XLSX"><Download class="size-4" /></a>
                            </div>
                            <button v-if="older.length" type="button" class="mt-2 text-xs text-primary hover:underline" @click="showOld = !showOld">
                                {{ showOld ? 'Hide' : 'Show' }} old costings ({{ older.length }})
                            </button>
                            <div v-if="showOld" class="mt-2 space-y-1">
                                <div v-for="c in older" :key="c.uuid" class="flex items-center gap-2 rounded-md border p-2 text-muted-foreground">
                                    <div class="flex-1">
                                        <div class="tabular-nums">{{ savedTotal(c) }}</div>
                                        <div class="text-xs">
                                            {{ dt(c.created_at) }} · {{ c.user }} · rev {{ c.revision }}<span v-if="c.missing_count"> · {{ c.missing_count }} missing</span>
                                        </div>
                                    </div>
                                    <button type="button" class="rounded p-1.5 hover:bg-accent" title="View" @click="view(c)"><Eye class="size-4" /></button>
                                    <a :href="route('finance.costings.export', c.uuid)" class="rounded p-1.5 hover:bg-accent" title="Export XLSX"><Download class="size-4" /></a>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>

                <!-- lines -->
                <div class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-muted">
                            <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                <th class="px-2 py-2">#</th>
                                <th class="px-3 py-2">Component</th>
                                <th class="px-3 py-2 text-right">Qty</th>
                                <th class="px-3 py-2 text-right">Price</th>
                                <th class="px-3 py-2 text-right">Unit {{ cur }}</th>
                                <th class="px-3 py-2 text-right">Total {{ cur }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!result">
                                <td colspan="6" class="px-3 py-6 text-center text-muted-foreground"><LoaderCircle class="inline size-5 animate-spin" /></td>
                            </tr>
                            <template v-else>
                                <tr v-for="(l, i) in result.lines" :key="i" :class="['border-b align-top', l.source === 'missing' ? 'bg-destructive/5' : '']">
                                    <td class="px-2 py-1.5 text-muted-foreground">{{ i + 1 }}</td>
                                    <td class="px-3 py-1.5">
                                        <div class="font-medium">
                                            {{ l.part_number || l.code }}<CopyText v-if="l.part_number" :text="l.part_number" />
                                            <span v-if="l.is_optional" class="ml-1 rounded bg-muted px-1 text-[10px] font-normal text-muted-foreground">optional</span>
                                        </div>
                                        <div class="text-xs text-muted-foreground">{{ l.name }}<template v-if="l.manufacturer"> · {{ l.manufacturer }}</template></div>
                                        <div
                                            v-if="l.source_label"
                                            :class="[
                                                'mt-0.5 inline-block rounded px-1.5 text-[11px]',
                                                l.source === 'substitute' || l.source === 'components'
                                                    ? 'bg-amber-100 text-amber-900 dark:bg-amber-900 dark:text-amber-100'
                                                    : 'bg-sky-100 text-sky-900 dark:bg-sky-900 dark:text-sky-100',
                                            ]"
                                        >
                                            {{ l.source_label }}
                                        </div>
                                        <div v-if="l.source === 'missing'" class="mt-0.5 text-[11px] font-medium text-destructive">price missing</div>
                                    </td>
                                    <td class="px-3 py-1.5 text-right tabular-nums">{{ l.quantity }} {{ l.unit }}</td>
                                    <td :class="['px-3 py-1.5 text-right tabular-nums', sourceClass(l)]">
                                        <template v-if="l.price !== null && l.source !== 'costing' && l.source !== 'components'"
                                            >{{ money(l.price, 2) }} {{ l.price_currency }}</template
                                        >
                                    </td>
                                    <td :class="['px-3 py-1.5 text-right tabular-nums', sourceClass(l)]">{{ money(conv(l.unit_inr)) }}</td>
                                    <td :class="['px-3 py-1.5 text-right tabular-nums', sourceClass(l), l.status === 'unverified' ? '' : 'font-medium']">
                                        {{ money(conv(l.total_inr)) }}
                                    </td>
                                </tr>
                                <tr v-if="!result.lines.length">
                                    <td colspan="6" class="px-3 py-6 text-center text-muted-foreground">The BOM has no lines.</td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                    <p class="px-3 py-2 text-xs text-muted-foreground">
                        <span class="text-muted-foreground/70">Grey</span> = price not approved yet. Prices in USD / EUR are converted to INR with the current rates and back to
                        the chosen currency.
                    </p>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
