<script setup lang="ts">
import { checkboxClass, selectClass, tableClass, tdClass, thClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/inventory/SettingsLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { CircleAlert, LoaderCircle, Play, Trash2 } from 'lucide-vue-next';
import { computed, ref } from 'vue';

type Target = { category_id?: number | null; create?: { name: string; parent_id: number | null; section_id: number | null } };
interface Category {
    id: number;
    name: string;
    depth: number;
    parent_id: number | null;
    section: string;
    section_id: number;
}
interface Preview {
    location: string | null;
    counts: Record<string, number>;
    categories: Record<string, number>;
    units: Record<string, number>;
    negative: { part_number: string; name: string; quantity: number }[];
    samples: { part_number: string; raw_name: string; name: string; legacy_category: string | null; attributes: Record<string, string>; package: string | null; mounting: string | null; packing: string | null; pack_quantity: number | null; quantity: number }[];
    others: { part_number: string; name: string; legacy_category: string | null; package: string | null; mounting: string | null; packing: string | null; pack_quantity: number | null; quantity: number }[];
    // rows whose part number has several items in Inventory (part numbers are not unique)
    matches?: {
        i: number;
        part_number: string;
        name: string;
        manufacturer: string | null;
        quantity: number | null;
        why: string;
        default: string | null;
        // correction: the part number is not in ERP – items whose part number starts with the same 4 characters
        similar?: boolean;
        candidates: {
            uuid: string;
            code: string;
            name: string;
            part_number: string | null;
            manufacturer: string | null;
            category: string | null;
            status: string;
            in_file?: boolean;
        }[];
    }[];
}

const props = defineProps<{
    batch: {
        id: number;
        kind: 'initial' | 'correction';
        status: 'uploaded' | 'running' | 'done' | 'failed';
        files: Record<string, { name: string }>;
        mapping: Record<string, Target>;
        options: { warehouse_id?: number; replace?: boolean; choices?: Record<string, string> };
        stats: Record<string, unknown> & { preview?: Preview };
        report: Record<string, unknown>[];
        version: number;
    };
    categories: Category[];
    sections: { id: number; name: string }[];
    warehouses: { id: number; name: string }[];
    isLive: boolean;
    itemsCount: number;
}>();

const breadcrumbs = [
    { title: 'Import', href: '/inventory/import' },
    { title: `#${props.batch.id}`, href: '#' },
];

const preview = computed(() => props.batch.stats.preview);
const editable = computed(() => props.batch.status === 'uploaded');

// category labels "Components › Electronic Components › Resistors"
const labels = computed(() => {
    const byId = new Map(props.categories.map((c) => [c.id, c]));
    const result = new Map<number, string>();
    for (const c of props.categories) {
        const names = [c.name];
        let p = c.parent_id ? byId.get(c.parent_id) : undefined;
        while (p) {
            names.unshift(p.name);
            p = p.parent_id ? byId.get(p.parent_id) : undefined;
        }
        result.set(c.id, `${c.section} › ${names.join(' › ')}`);
    }
    return result;
});
const sortedCategories = computed(() => [...props.categories].sort((a, b) => (labels.value.get(a.id) ?? '').localeCompare(labels.value.get(b.id) ?? '')));

// one row per old category: "existing" or "new"
const mapping = ref<Record<string, { mode: 'existing' | 'new'; category_id: number | null; name: string; parent: string }>>({});
for (const legacy of Object.keys(preview.value?.categories ?? {})) {
    const t = props.batch.mapping[legacy] ?? {};
    mapping.value[legacy] = t.create
        ? { mode: 'new', category_id: null, name: t.create.name, parent: t.create.parent_id ? `c:${t.create.parent_id}` : `s:${t.create.section_id ?? props.sections[0]?.id}` }
        : { mode: 'existing', category_id: t.category_id ?? null, name: legacy, parent: `s:${props.sections[0]?.id}` };
}

const form = useForm({
    mapping: {} as Record<string, Target>,
    warehouse_id: props.batch.options.warehouse_id ?? props.warehouses[0]?.id ?? null,
    replace: !!props.batch.options.replace,
    // row → item uuid | 'new' (initial: add as a new item, substitute) | 'skip' (correction)
    choices: Object.fromEntries((props.batch.stats.preview?.matches ?? []).map((m) => [String(m.i), props.batch.options.choices?.[m.i] ?? m.default ?? ''])) as Record<string, string>,
    version: props.batch.version,
});
const matches = computed(() => (form.replace ? [] : (preview.value?.matches ?? [])));
const unchosen = computed(() => matches.value.filter((m) => !form.choices[String(m.i)]).length);
function chooseAll(v: string) {
    matches.value.forEach((m) => {
        if (!form.choices[String(m.i)]) form.choices[String(m.i)] = v;
    });
}

function buildMapping(): Record<string, Target> {
    const out: Record<string, Target> = {};
    for (const [legacy, m] of Object.entries(mapping.value)) {
        if (m.mode === 'existing') {
            out[legacy] = { category_id: m.category_id };
        } else {
            const [kind, id] = m.parent.split(':');
            out[legacy] = { create: { name: m.name, parent_id: kind === 'c' ? Number(id) : null, section_id: kind === 's' ? Number(id) : null } };
        }
    }
    return out;
}

const missing = computed(() => Object.entries(mapping.value).filter(([, m]) => (m.mode === 'existing' ? !m.category_id : !m.name.trim())).map(([k]) => k));

function save(then?: () => void) {
    form.mapping = buildMapping();
    form.put(route('inventory.import.update', props.batch.id), { preserveScroll: true, preserveState: true, onSuccess: () => then?.() });
}

const running = ref(false);
function run() {
    const what =
        props.batch.kind === 'initial'
            ? (form.replace
                  ? `${preview.value?.counts.records ?? 0} items will be created.\n\nALL ${props.itemsCount} existing items and their stock will be DELETED first.`
                  : `Items of the file that are not in Inventory yet (by part number) will be added. The ${props.itemsCount} existing items stay as they are.`)
            : 'Quantities will be corrected (nothing else changes).';
    if (!confirm(`Run the import?\n\n${what}`)) return;
    save(() => {
        running.value = true;
        router.post(route('inventory.import.run', props.batch.id), {}, { onFinish: () => (running.value = false) });
    });
}

function remove() {
    if (confirm('Remove this import from the list? Items already imported stay.')) router.delete(route('inventory.import.destroy', props.batch.id));
}

const reportOf = (type: string) => props.batch.report.filter((r) => r.type === type);
const stat = (key: string) => props.batch.stats[key] as number | string | undefined;
const names = (r: Record<string, unknown>) => (Array.isArray(r.names) ? (r.names as string[]) : []);
const fmtAttrs = (a: Record<string, string>) => Object.entries(a).map(([k, v]) => `${k}: ${v}`).join(', ');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="`Import #${batch.id}`" />
        <SettingsLayout>
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h3 class="text-lg font-medium">{{ batch.kind === 'initial' ? 'Initial import' : 'Correction import' }} #{{ batch.id }}</h3>
                    <p class="text-sm text-muted-foreground">
                        {{ Object.values(batch.files ?? {}).map((f) => f.name).join(' + ') }} · status <b>{{ batch.status }}</b>
                        <span v-if="preview?.location"> · location in file: {{ preview.location }}</span>
                    </p>
                </div>
                <div class="flex gap-2">
                    <Button variant="ghost" as-child><Link :href="route('inventory.import.index')">All imports</Link></Button>
                    <Button v-if="batch.status !== 'running'" variant="outline" size="icon" title="Remove from the list" @click="remove"><Trash2 /></Button>
                </div>
            </div>

            <InputError :message="form.errors.general" />

            <!-- ============ result ============ -->
            <template v-if="batch.status === 'done' || batch.status === 'failed'">
                <div v-if="batch.status === 'failed'" class="flex gap-2 rounded-lg border border-red-300 bg-red-50 p-4 text-sm text-red-800">
                    <CircleAlert class="size-4 shrink-0" /> {{ stat('error') }}
                </div>
                <div v-else class="grid gap-3 sm:grid-cols-3 lg:grid-cols-5">
                    <template v-if="batch.kind === 'initial'">
                        <div class="rounded-lg border p-3"><div class="text-2xl font-semibold">{{ stat('created') }}</div><div class="text-xs text-muted-foreground">items created</div></div>
                        <div class="rounded-lg border p-3"><div class="text-2xl font-semibold">{{ stat('with_stock') }}</div><div class="text-xs text-muted-foreground">with stock</div></div>
                        <div class="rounded-lg border p-3"><div class="text-2xl font-semibold">{{ stat('attributes') }}</div><div class="text-xs text-muted-foreground">attribute values from names</div></div>
                        <div class="rounded-lg border p-3"><div class="text-2xl font-semibold">{{ stat('negative') }}</div><div class="text-xs text-muted-foreground">negative stock → 0</div></div>
                        <div class="rounded-lg border p-3"><div class="text-2xl font-semibold">{{ stat('unparsed_values') }}</div><div class="text-xs text-muted-foreground">values not recognised</div></div>
                    </template>
                    <template v-else>
                        <div class="rounded-lg border p-3"><div class="text-2xl font-semibold">{{ stat('updated') }}</div><div class="text-xs text-muted-foreground">quantities corrected</div></div>
                        <div class="rounded-lg border p-3"><div class="text-2xl font-semibold">{{ stat('unchanged') }}</div><div class="text-xs text-muted-foreground">unchanged</div></div>
                        <div class="rounded-lg border p-3"><div class="text-2xl font-semibold">{{ stat('not_found') }}</div><div class="text-xs text-muted-foreground">rows of the file not found</div></div>
                        <div class="rounded-lg border p-3"><div class="text-2xl font-semibold">{{ stat('missing_in_file') }}</div><div class="text-xs text-muted-foreground">active items not in the file</div></div>
                    </template>
                </div>

                <details v-for="[type, title] in [
                    ['negative', 'Negative stock in the file (imported as 0)'],
                    ['not_found', 'Rows of the file without a matching item'],
                    ['missing_in_file', 'Active items that are not in the file'],
                    ['skipped', 'Rows skipped by your choice'],
                    ['duplicate', 'Rows for an item already corrected by an earlier row (not used)'],
                ]" :key="type" v-show="reportOf(type).length" class="rounded-lg border p-3">
                    <summary class="cursor-pointer font-medium">{{ title }} ({{ reportOf(type).length }})</summary>
                    <table :class="[tableClass, 'mt-2']">
                        <tbody>
                            <tr v-for="(r, i) in reportOf(type)" :key="i">
                                <td :class="[tdClass, 'font-mono text-xs']">{{ r.code ?? r.part_number }}</td>
                                <td :class="tdClass">{{ r.name }}</td>
                                <td :class="[tdClass, 'text-right']">{{ r.quantity }}</td>
                            </tr>
                        </tbody>
                    </table>
                </details>
                <div v-for="r in batch.report.filter((x) => x.type === 'skipped_existing')" :key="'skip'" class="rounded-lg border p-3 text-sm">
                    <b>{{ r.count }}</b> items were already in Inventory and were skipped:
                    <span class="text-muted-foreground">{{ names(r).slice(0, 40).join(', ') }}<span v-if="names(r).length > 40"> …</span></span>
                </div>
                <div v-for="r in batch.report.filter((x) => String(x.type).startsWith('created_'))" :key="String(r.type)" class="rounded-lg border p-3 text-sm">
                    <b>{{ r.count }}</b> new {{ String(r.type).replace('created_', '') }}: <span class="text-muted-foreground">{{ names(r).slice(0, 40).join(', ') }}<span v-if="names(r).length > 40"> …</span></span>
                    <p v-if="r.type === 'created_manufacturers'" class="mt-1 text-xs">
                        Rename them in <Link :href="'/inventory/settings/lists/manufacturers'" class="underline">Inventory Settings → Manufacturers</Link>.
                    </p>
                </div>
                <Button as-child><Link href="/inventory">Open the inventory</Link></Button>
            </template>

            <!-- ============ check and settings before running ============ -->
            <template v-if="editable && preview">
                <div class="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
                    <div class="rounded-lg border p-3"><div class="text-2xl font-semibold">{{ preview.counts.records }}</div><div class="text-xs text-muted-foreground">items in the files</div></div>
                    <div class="rounded-lg border p-3"><div class="text-2xl font-semibold">{{ preview.counts.with_stock }}</div><div class="text-xs text-muted-foreground">with stock &gt; 0</div></div>
                    <div v-if="batch.kind === 'initial'" class="rounded-lg border p-3"><div class="text-2xl font-semibold">{{ preview.counts.with_attributes }}</div><div class="text-xs text-muted-foreground">attributes from names</div></div>
                    <div v-if="batch.kind === 'initial'" class="rounded-lg border p-3"><div class="text-2xl font-semibold">{{ preview.counts.with_cost }}</div><div class="text-xs text-muted-foreground">with cost price</div></div>
                    <div v-if="batch.kind === 'initial'" class="rounded-lg border p-3"><div class="text-2xl font-semibold">{{ preview.counts.renamed }}</div><div class="text-xs text-muted-foreground">names without (V)</div></div>
                    <div v-if="batch.kind === 'initial'" class="rounded-lg border p-3"><div class="text-2xl font-semibold">{{ preview.counts.not_in_stock_report }}</div><div class="text-xs text-muted-foreground">not in stock report (stock 0)</div></div>
                </div>

                <!-- categories -->
                <section v-if="batch.kind === 'initial'" class="space-y-2">
                    <h4 class="font-medium">Categories</h4>
                    <p class="text-sm text-muted-foreground">Where the items of each old category go. "New" creates the category during the import.</p>
                    <div class="overflow-x-auto rounded-lg border">
                        <table :class="tableClass">
                            <thead>
                                <tr>
                                    <th :class="thClass">Old category</th>
                                    <th :class="[thClass, 'text-right']">Items</th>
                                    <th :class="thClass">Target</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(count, legacy) in preview.categories" :key="legacy" :class="missing.includes(String(legacy)) ? 'bg-red-50' : ''">
                                    <td :class="[tdClass, 'font-medium']">{{ legacy }}</td>
                                    <td :class="[tdClass, 'text-right']">{{ count }}</td>
                                    <td :class="tdClass">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <select v-model="mapping[legacy].mode" :class="[selectClass, 'h-9 w-32']">
                                                <option value="existing">Existing</option>
                                                <option value="new">New</option>
                                            </select>
                                            <select v-if="mapping[legacy].mode === 'existing'" v-model="mapping[legacy].category_id" :class="[selectClass, 'h-9 max-w-md flex-1']">
                                                <option :value="null">— choose —</option>
                                                <option v-for="c in sortedCategories" :key="c.id" :value="c.id">{{ labels.get(c.id) }}</option>
                                            </select>
                                            <template v-else>
                                                <input v-model="mapping[legacy].name" class="h-9 w-48 rounded-md border border-input bg-background px-2 text-sm" placeholder="Name" />
                                                <span class="text-xs text-muted-foreground">under</span>
                                                <select v-model="mapping[legacy].parent" :class="[selectClass, 'h-9 max-w-sm flex-1']">
                                                    <option v-for="s in sections" :key="`s${s.id}`" :value="`s:${s.id}`">{{ s.name }} (top level)</option>
                                                    <option v-for="c in sortedCategories" :key="c.id" :value="`c:${c.id}`">{{ labels.get(c.id) }}</option>
                                                </select>
                                            </template>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <!-- samples -->
                <details v-if="batch.kind === 'initial'" class="rounded-lg border p-3" open>
                    <summary class="cursor-pointer font-medium">Values read from names (sample)</summary>
                    <div class="mt-2 overflow-x-auto">
                        <table :class="tableClass">
                            <thead>
                                <tr>
                                    <th :class="thClass">Name (after cleaning)</th>
                                    <th :class="thClass">Attributes</th>
                                    <th :class="thClass">Package</th>
                                    <th :class="thClass">Mounting</th>
                                    <th :class="thClass">Packing</th>
                                    <th :class="[thClass, 'text-right']">Stock</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(s, i) in [...preview.samples, ...preview.others]" :key="i">
                                    <td :class="tdClass">
                                        {{ s.name }}
                                        <div class="font-mono text-xs text-muted-foreground">{{ s.part_number }}</div>
                                    </td>
                                    <td :class="[tdClass, 'text-xs']">{{ 'attributes' in s ? fmtAttrs(s.attributes) : '' }}</td>
                                    <td :class="tdClass">{{ s.package }}</td>
                                    <td :class="tdClass">{{ s.mounting }}</td>
                                    <td :class="tdClass">{{ s.packing }}<span v-if="s.pack_quantity"> × {{ s.pack_quantity }}</span></td>
                                    <td :class="[tdClass, 'text-right']">{{ s.quantity }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </details>

                <div v-if="preview.negative.length" class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                    {{ preview.negative.length }} items have a negative stock in the file and will be imported with 0:
                    {{ preview.negative.map((n) => n.name).join('; ') }}
                </div>

                <!-- same part numbers: choose -->
                <section v-if="matches.length" class="space-y-2 rounded-lg border border-amber-300 p-4">
                    <div class="flex flex-wrap items-center gap-2">
                        <h3 class="font-semibold">
                            {{ batch.kind === 'initial' ? 'Same part number – choose the item' : 'Choose the item whose quantity is corrected' }} ({{ matches.length }})
                        </h3>
                        <span v-if="unchosen" class="rounded bg-amber-100 px-1.5 text-xs font-medium text-amber-900">{{ unchosen }} not chosen yet</span>
                        <Button v-if="unchosen" size="sm" variant="outline" class="ml-auto" @click="chooseAll(batch.kind === 'initial' ? 'new' : 'skip')">
                            Set the rest to “{{ batch.kind === 'initial' ? 'new item' : 'skip' }}”
                        </Button>
                    </div>
                    <p class="text-xs text-muted-foreground">
                        Part numbers are not unique – other manufacturers use the same numbers. The manufacturer of the file did not decide these rows.
                        <template v-if="batch.kind === 'initial'">Choose the existing item (= the same part, not added again) or “new item” (added and linked as a substitute).</template>
                        <template v-else>
                            Rows whose part number is not in ERP (and the name does not find one item) list the items whose part number <b>starts with the same 4
                            characters</b>, the closest first – the end of a part number may have been changed. Choose the item whose quantity is corrected, or skip
                            the row. The correction changes <b>only the quantity in stock</b>: no items are added, deleted or edited.
                        </template>
                    </p>
                    <div class="overflow-x-auto rounded-md border">
                        <table class="w-full text-left text-sm">
                            <thead class="bg-muted text-xs uppercase text-muted-foreground">
                                <tr>
                                    <th class="px-3 py-1.5">Row of the file</th>
                                    <th class="px-3 py-1.5">Item in ERP</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="m in matches" :key="m.i" :class="['border-t align-top', !form.choices[String(m.i)] ? 'bg-amber-50 dark:bg-amber-950/20' : '']">
                                    <td class="px-3 py-1.5">
                                        <b>{{ m.part_number }}</b> · {{ m.name }}
                                        <div class="text-xs text-muted-foreground">
                                            manufacturer: {{ m.manufacturer || 'none' }}<template v-if="m.quantity !== null"> · quantity {{ m.quantity }}</template> · {{ m.why }}
                                        </div>
                                    </td>
                                    <td class="px-3 py-1.5">
                                        <select v-model="form.choices[String(m.i)]" :class="[selectClass, 'h-8 w-full max-w-lg text-xs']">
                                            <option value="">— choose —</option>
                                            <option v-for="c in m.candidates" :key="c.uuid" :value="c.uuid">
                                                {{ batch.kind === 'initial' ? 'same as ' : '' }}{{ m.similar ? `${c.part_number} · ` : '' }}{{ c.code }} · {{ c.name }} · {{ c.manufacturer || 'no manufacturer' }}{{
                                                    c.category ? ` · ${c.category}` : ''
                                                }}{{ c.in_file ? ' (already matched by another row)' : '' }}
                                            </option>
                                            <option v-if="batch.kind === 'initial'" value="new">new item (substitute of the items above)</option>
                                            <option v-else value="skip">{{ m.similar ? 'not in ERP – skip' : 'skip – do not change any quantity' }}</option>
                                        </select>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <!-- options and run -->
                <section class="space-y-3 rounded-lg border p-4">
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="grid gap-2">
                            <Label>Warehouse for the stock</Label>
                            <select v-model="form.warehouse_id" :class="selectClass">
                                <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
                            </select>
                        </div>
                    </div>
                    <label v-if="batch.kind === 'initial' && !isLive" class="flex items-start gap-2 text-sm">
                        <input v-model="form.replace" type="checkbox" :class="[checkboxClass, 'mt-0.5']" />
                        <span>
                            <b>Replace the previous import</b> – first delete ALL {{ itemsCount }} items with their stock, counts and history, and start
                            the codes from ARAD-00000001 again. Only possible until go-live.
                        </span>
                    </label>
                    <p v-if="missing.length" class="text-sm text-red-600">Choose a target for: {{ missing.join(', ') }}</p>
                    <p v-if="unchosen" class="text-sm text-amber-700">Choose the item for {{ unchosen }} row(s) (above).</p>
                    <p v-if="batch.kind === 'correction'" class="text-sm text-muted-foreground">
                        The correction only sets the quantity in stock of the chosen warehouse (stock movements “adjustment”). Items, attributes, prices and
                        manufacturers are not changed, nothing is added or deleted.
                    </p>
                    <InputError :message="form.errors.replace" />
                    <div class="flex gap-2">
                        <Button variant="outline" :disabled="form.processing" @click="save()">Save settings</Button>
                        <Button :disabled="form.processing || running || missing.length > 0 || unchosen > 0" @click="run">
                            <LoaderCircle v-if="running" class="animate-spin" /><Play v-else /> {{ running ? 'Importing…' : 'Run import' }}
                        </Button>
                    </div>
                    <p v-if="running" class="text-xs text-muted-foreground">This takes up to a minute. Do not close the page.</p>
                </section>
            </template>
        </SettingsLayout>
    </AppLayout>
</template>
