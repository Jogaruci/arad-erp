<script setup lang="ts">
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import FinanceTabs from '@/layouts/finance/FinanceTabs.vue';
import { getJson, sendJson } from '@/lib/api';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Download, Save, Search, Trash2 } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface Cost {
    unit_inr: number | null;
    source: 'costing' | 'components' | 'none';
    costing_uuid: string | null;
    date: string | null;
    missing: number;
    revision: string | null;
}
interface Line {
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    unit_code: string;
    quantity: number | string;
    cost: Cost | null;
}

const props = defineProps<{
    calculation: { uuid: string; name: string; currency_code: string; note: string | null; version: number } | null;
    lines: Line[];
    currencies: string[];
    rates: Record<string, number>;
    defaultCurrency: string;
    canEdit: boolean;
}>();

const breadcrumbs = [
    { title: 'Finance', href: '/finance' },
    { title: 'Production calculations', href: '/finance/calculations' },
    { title: props.calculation?.name ?? 'New', href: '#' },
];

const form = useForm({
    name: props.calculation?.name ?? '',
    currency_code: props.calculation?.currency_code ?? props.defaultCurrency,
    note: props.calculation?.note ?? '',
    version: props.calculation?.version ?? 0,
    lines: [] as { uuid: string; quantity: string }[],
});
watch(
    () => props.calculation?.version,
    (v) => (form.version = v ?? 0),
);
const lines = ref<Line[]>(props.lines.map((l) => ({ ...l, quantity: String(l.quantity) })));
watch(
    () => props.lines,
    (v) => (lines.value = v.map((l) => ({ ...l, quantity: String(l.quantity) }))),
);

// --- product search ---
const q = ref('');
const found = ref<{ uuid: string; code: string; name: string; part_number: string | null; unit_code: string; is_eol: boolean }[]>([]);
let timer: ReturnType<typeof setTimeout> | undefined;
watch(q, (v) => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        found.value = v.trim().length >= 2 ? (await getJson<{ items: typeof found.value }>(route('finance.products.lookup'), { q: v })).items : [];
    }, 250);
});
async function add(p: (typeof found.value)[number]) {
    q.value = '';
    found.value = [];
    const existing = lines.value.find((l) => l.uuid === p.uuid);
    if (existing) return;
    const line: Line = { ...p, quantity: '1', cost: null };
    lines.value.push(line);
    const res = await sendJson<{ costs: Record<string, Cost> }>('POST', route('finance.calculations.evaluate'), { items: [p.uuid] });
    const l = lines.value.find((x) => x.uuid === p.uuid);
    if (l) l.cost = res.costs[p.uuid] ?? null;
}
const remove = (i: number) => lines.value.splice(i, 1);

// --- totals ---
const rate = computed(() => props.rates[form.currency_code] ?? null);
const unit = (l: Line) => (l.cost?.unit_inr === null || l.cost?.unit_inr === undefined || !rate.value ? null : l.cost.unit_inr / rate.value);
const lineTotal = (l: Line) => {
    const u = unit(l);
    return u === null ? null : u * (Number(l.quantity) || 0);
};
const total = computed(() => lines.value.reduce((s, l) => s + (lineTotal(l) ?? 0), 0));
const incomplete = computed(() => lines.value.filter((l) => !l.cost || l.cost.source !== 'costing' || l.cost.missing).length);
const money = (v: number | null) => (v === null ? '–' : v.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const others = computed(() =>
    props.currencies
        .filter((c) => c !== form.currency_code && props.rates[c] && rate.value)
        .map((c) => `${money((total.value * rate.value!) / props.rates[c])} ${c}`),
);

function save() {
    form.lines = lines.value.map((l) => ({ uuid: l.uuid, quantity: String(l.quantity) }));
    if (props.calculation) form.put(route('finance.calculations.update', props.calculation.uuid), { preserveScroll: true });
    else form.post(route('finance.calculations.store'));
}
function destroy() {
    if (props.calculation && confirm('Delete this calculation?')) router.delete(route('finance.calculations.destroy', props.calculation.uuid));
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="calculation?.name ?? 'New calculation'" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><FinanceTabs /></div>

            <div class="flex flex-wrap items-end gap-3 rounded-xl border p-4">
                <Link :href="route('finance.calculations.index')" class="self-center rounded p-1 text-muted-foreground hover:bg-accent"><ArrowLeft class="size-5" /></Link>
                <label class="grid min-w-64 flex-1 gap-1 text-sm">
                    Name
                    <input v-model="form.name" type="text" :disabled="!canEdit" class="h-9 rounded-md border border-input bg-background px-2" placeholder="e.g. Batch Q1 2027" />
                    <InputError :message="form.errors.name" />
                </label>
                <label class="grid gap-1 text-sm">
                    Currency
                    <select v-model="form.currency_code" class="h-9 rounded-md border border-input bg-background px-2">
                        <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
                    </select>
                </label>
                <template v-if="canEdit">
                    <Button :disabled="form.processing || !form.name" @click="save"><Save class="mr-1 size-4" /> Save</Button>
                    <Button v-if="calculation" variant="outline" as-child>
                        <a :href="route('finance.calculations.export', calculation.uuid)"><Download class="mr-1 size-4" /> Export</a>
                    </Button>
                    <Button v-if="calculation" variant="ghost" class="text-destructive" @click="destroy"><Trash2 class="size-4" /></Button>
                </template>
                <InputError class="w-full" :message="(form.errors as Record<string, string>).general" />
            </div>

            <div v-if="canEdit" class="relative max-w-xl">
                <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                <input
                    v-model="q"
                    type="search"
                    placeholder="Add product (with BOM): code, name, part number…"
                    class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                />
                <div v-if="found.length" class="absolute z-20 mt-1 max-h-80 w-full overflow-auto rounded-md border bg-popover shadow-lg">
                    <button v-for="p in found" :key="p.uuid" type="button" class="block w-full px-3 py-1.5 text-left text-sm hover:bg-accent" @click="add(p)">
                        <span class="font-medium">{{ p.part_number || p.code }}</span>
                        <span class="text-muted-foreground"> · {{ p.name }}</span>
                        <span v-if="p.is_eol" class="ml-1 rounded bg-muted px-1 text-[10px]">EOL</span>
                    </button>
                </div>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="px-3 py-2">Product</th>
                            <th class="w-32 px-3 py-2 text-right">Quantity</th>
                            <th class="px-3 py-2 text-right">Unit cost {{ form.currency_code }}</th>
                            <th class="px-3 py-2 text-right">Total {{ form.currency_code }}</th>
                            <th class="px-3 py-2">Based on</th>
                            <th class="w-10"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(l, i) in lines" :key="l.uuid" class="border-b">
                            <td class="px-3 py-1.5">
                                <div class="font-medium">{{ l.name }}</div>
                                <div class="text-xs text-muted-foreground">
                                    <span class="font-mono">{{ l.code }}</span> · {{ l.part_number }}<CopyText :text="l.part_number" />
                                </div>
                            </td>
                            <td class="px-3 py-1.5 text-right">
                                <input
                                    v-model="l.quantity"
                                    type="number"
                                    min="0"
                                    step="any"
                                    :disabled="!canEdit"
                                    class="h-8 w-24 rounded border border-input bg-background px-2 text-right"
                                />
                                <span class="ml-1 text-xs text-muted-foreground">{{ l.unit_code }}</span>
                            </td>
                            <td class="px-3 py-1.5 text-right tabular-nums">{{ money(unit(l)) }}</td>
                            <td class="px-3 py-1.5 text-right font-medium tabular-nums">{{ money(lineTotal(l)) }}</td>
                            <td class="px-3 py-1.5 text-xs">
                                <template v-if="!l.cost">…</template>
                                <Link v-else-if="l.cost.source === 'costing'" :href="route('finance.costings.show', l.uuid)" class="hover:underline">
                                    costing {{ date(l.cost.date) }} (rev {{ l.cost.revision }})
                                </Link>
                                <Link v-else-if="l.cost.source === 'components'" :href="route('finance.costings.show', l.uuid)" class="text-amber-700 hover:underline">
                                    no costing yet – components only
                                </Link>
                                <span v-else class="text-destructive">no BOM / no cost</span>
                                <span v-if="l.cost?.missing" class="ml-1 rounded bg-destructive/10 px-1.5 text-destructive">{{ l.cost.missing }} prices missing</span>
                            </td>
                            <td class="px-2 py-1.5">
                                <button v-if="canEdit" type="button" class="rounded p-1 text-muted-foreground hover:bg-accent" @click="remove(i)">
                                    <Trash2 class="size-4" />
                                </button>
                            </td>
                        </tr>
                        <tr v-if="!lines.length">
                            <td colspan="6" class="px-3 py-6 text-center text-muted-foreground">Add products above.</td>
                        </tr>
                    </tbody>
                    <tfoot v-if="lines.length">
                        <tr class="bg-muted/50">
                            <td colspan="3" class="px-3 py-2 text-right font-semibold">Total production cost</td>
                            <td class="px-3 py-2 text-right text-base font-semibold tabular-nums">{{ money(total) }} {{ form.currency_code }}</td>
                            <td colspan="2" class="px-3 py-2 text-xs text-muted-foreground">= {{ others.join(' · ') }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p v-if="!rate" class="text-sm text-destructive">No exchange rate for {{ form.currency_code }} – enter it in Currency rates.</p>
            <p v-if="incomplete" class="text-sm text-amber-700">{{ incomplete }} product(s) without a complete costing – the total may be too low.</p>

            <textarea
                v-model="form.note"
                rows="2"
                :disabled="!canEdit"
                placeholder="Note (optional)"
                class="w-full max-w-3xl rounded-md border border-input bg-background px-2 py-1 text-sm"
            />
        </div>
    </AppLayout>
</template>
