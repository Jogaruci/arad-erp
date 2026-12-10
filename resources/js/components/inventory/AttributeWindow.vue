<script setup lang="ts">
import DecimalInput from '@/components/erp/DecimalInput.vue';
import CopyText from '@/components/erp/CopyText.vue';
import { Button } from '@/components/ui/button';
import { getJson, sendJson } from '@/lib/api';
import { Link, router } from '@inertiajs/vue3';
import { ArrowLeftRight, ArrowRight, ClipboardCheck, ExternalLink, History as HistoryIcon, ImageOff, LoaderCircle, Pencil, Printer, Replace, Star, Trash2, X } from 'lucide-vue-next';
import { ref, watch } from 'vue';

interface Details {
    item: {
        uuid: string;
        code: string;
        name: string;
        status: 'active' | 'inactive';
        is_preferred: boolean;
        description: string | null;
        comment: string | null;
        image_large: string | null;
        image_is_default: boolean;
        version: number;
    };
    section: { name: string; icon_svg: string | null };
    categoryPath: string[];
    fields: { key: string; label: string; value: string | null; type: string }[];
    attributes: { name: string; value: string | null }[];
    substitutes: {
        link_id: number;
        uuid: string;
        code: string;
        name: string;
        status: string;
        is_preferred: boolean;
        direction: 'both' | 'forward';
        stock: string | null;
        unit_code: string;
    }[];
    stock?: {
        unit: string;
        min_stock: string | null;
        total: string;
        levels: { warehouse: string; location: string | null; quantity: string }[];
        reserved?: string;
        free?: string;
        reservations?: { number: string; product: string; quantity: string; url: string | null }[];
    };
    suppliers?: {
        name: string;
        supplier_part_number: string | null;
        product_url: string | null;
        is_preferred: boolean;
        price: string | null;
        currency_code: string | null;
        price_date: string | null;
    }[];
    cost?: { price: string | null; currency: string | null; updated_at: string | null; status?: string | null; note?: string | null };
    lastCount: { counted_at: string; user: string | null } | null;
    warehouses?: { id: number; name: string; is_default: boolean }[];
    can: { edit: boolean; delete: boolean; preferred: boolean; count: boolean; history: boolean; substitutes: boolean; label: boolean };
}
interface History {
    movements: { id: number; occurred_at: string; movement_type: string; quantity: string; reference_type: string | null; note: string | null; warehouse: string; user: string | null }[];
    counts: { counted_at: string; system_qty: string; counted_qty: string; difference: string; note: string | null; warehouse: string; user: string | null }[];
}

const props = defineProps<{ uuid: string }>();
const emit = defineEmits<{ close: []; open: [uuid: string]; changed: [] }>();

const data = ref<Details | null>(null);
const loading = ref(false);
const error = ref<string | null>(null);

async function load() {
    loading.value = true;
    error.value = null;
    try {
        data.value = await getJson<Details>(route('inventory.items.show', props.uuid));
    } catch (e) {
        error.value = (e as Error).message;
        data.value = null;
    } finally {
        loading.value = false;
    }
}
watch(() => props.uuid, load, { immediate: true });

async function togglePreferred() {
    if (!data.value) return;
    const result = await sendJson<{ is_preferred: boolean }>('POST', route('inventory.items.preferred', props.uuid));
    data.value.item.is_preferred = result.is_preferred;
    emit('changed');
}

function remove() {
    if (!data.value) return;
    if (confirm(`Delete item ${data.value.item.code} "${data.value.item.name}"?\n\nThe item is archived: its history (stock, prices, changes) is kept.`)) {
        // the list is loaded by the page itself: close the window and reload the list after deleting
        router.delete(route('inventory.items.destroy', props.uuid), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                emit('changed');
                emit('close');
            },
        });
    }
}

// --- label ---
const labelOpen = ref(false);
const labelCopies = ref(1);
function printLabel() {
    const copies = Math.min(500, Math.max(1, Math.floor(Number(labelCopies.value) || 1)));
    window.open(`${route('inventory.items.label', props.uuid)}?copies=${copies}`, '_blank');
    labelOpen.value = false;
}

// --- substitutes ---
const subOpen = ref(false);
const subQuery = ref('');
const subResults = ref<{ uuid: string; code: string; name: string; part_number: string | null; status: string; section: string }[]>([]);
const subDirection = ref<'both' | 'forward'>('both');
const subError = ref<string | null>(null);
let subTimer: ReturnType<typeof setTimeout> | undefined;

watch(subQuery, (q) => {
    clearTimeout(subTimer);
    subTimer = setTimeout(async () => {
        if (q.trim().length < 2) {
            subResults.value = [];
            return;
        }
        const r = await getJson<{ rows: typeof subResults.value }>(route('inventory.substitutes.lookup'), { q, exclude: props.uuid });
        subResults.value = r.rows;
    }, 250);
});

async function addSubstitute(uuid: string) {
    subError.value = null;
    try {
        await sendJson('POST', route('inventory.substitutes.store', props.uuid), { substitute_uuid: uuid, direction: subDirection.value });
        subOpen.value = false;
        subQuery.value = '';
        subResults.value = [];
        await load();
    } catch (e) {
        subError.value = (e as Error).message;
    }
}

async function toggleDirection(s: Details['substitutes'][number]) {
    await sendJson('PUT', route('inventory.substitutes.update', s.link_id), { direction: s.direction === 'both' ? 'forward' : 'both' });
    await load();
}

async function removeSubstitute(s: Details['substitutes'][number]) {
    if (!confirm(`Remove ${s.code} "${s.name}" from the substitutes?`)) return;
    await sendJson('DELETE', route('inventory.substitutes.destroy', s.link_id));
    await load();
}

// --- verify quantity (stock count) ---
const counting = ref(false);
const countForm = ref({ warehouse_id: null as number | null, counted_qty: '', note: '' });
const countError = ref<string | null>(null);
const countResult = ref<string | null>(null);

function startCount() {
    countError.value = null;
    countResult.value = null;
    countForm.value = { warehouse_id: data.value?.warehouses?.find((w) => w.is_default)?.id ?? data.value?.warehouses?.[0]?.id ?? null, counted_qty: '', note: '' };
    counting.value = true;
}

async function saveCount() {
    countError.value = null;
    try {
        const r = await sendJson<{ system: number; counted: number; difference: number }>('POST', route('inventory.items.count', props.uuid), countForm.value);
        countResult.value = r.difference === 0 ? 'Count saved – the quantity was correct.' : `Count saved – stock corrected by ${r.difference > 0 ? '+' : ''}${r.difference}.`;
        counting.value = false;
        await load();
        if (history.value) await loadHistory();
        emit('changed');
    } catch (e) {
        countError.value = (e as Error).message;
    }
}

// --- history of movements and counts ---
const history = ref<History | null>(null);
const historyOpen = ref(false);
async function loadHistory() {
    history.value = await getJson<History>(route('inventory.items.history', props.uuid));
}
async function toggleHistory() {
    historyOpen.value = !historyOpen.value;
    if (historyOpen.value && !history.value) await loadHistory();
}
watch(
    () => props.uuid,
    () => {
        history.value = null;
        historyOpen.value = false;
        counting.value = false;
        countResult.value = null;
    },
);

const movementLabel: Record<string, string> = {
    initial: 'Initial',
    receipt: 'Receipt',
    issue: 'Issue',
    adjustment: 'Correction',
    transfer_in: 'Transfer in',
    transfer_out: 'Transfer out',
    production_in: 'Production in',
    production_out: 'Production out',
    return: 'Return',
};
const formatDateTime = (v: string | null) => {
    if (!v) return '';
    const d = new Date(v);
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
};

const isUrl = (v: string | null) => !!v && /^https?:\/\//i.test(v);
const formatDate = (v: string | null) => (v ? v.split('-').reverse().join('/') : '');
</script>

<template>
    <aside class="flex h-full flex-col overflow-hidden rounded-xl border bg-background">
        <div class="flex items-center justify-between border-b px-4 py-2">
            <span class="text-sm font-medium text-muted-foreground">Attributes</span>
            <button type="button" class="rounded p-1 hover:bg-muted" title="Close (Esc)" @click="emit('close')"><X class="size-4" /></button>
        </div>

        <div v-if="loading && !data" class="flex flex-1 items-center justify-center"><LoaderCircle class="size-6 animate-spin text-muted-foreground" /></div>
        <div v-else-if="error" class="p-4 text-sm text-red-600">{{ error }}</div>

        <div v-else-if="data" class="flex-1 space-y-5 overflow-y-auto p-4 text-sm">
            <!-- header -->
            <div class="flex gap-4">
                <div
                    :class="[
                        'relative flex size-36 shrink-0 items-center justify-center overflow-hidden rounded-lg border bg-muted',
                        data.item.status === 'inactive' ? 'grayscale' : '',
                    ]"
                >
                    <template v-if="data.item.image_large">
                        <img :src="data.item.image_large" :alt="data.item.name" class="size-full object-cover" />
                        <span v-if="data.item.image_is_default" class="absolute bottom-1 left-1 rounded bg-background/90 px-1 text-[10px] text-muted-foreground"
                            >default photo</span
                        >
                    </template>
                    <ImageOff v-else class="size-8 text-muted-foreground" />
                </div>
                <div class="min-w-0 space-y-1">
                    <div class="font-mono text-xs text-muted-foreground">{{ data.item.code }}</div>
                    <div class="text-base font-semibold leading-snug">{{ data.item.name }}</div>
                    <div class="text-xs text-muted-foreground">{{ data.section.name }} › {{ data.categoryPath.join(' › ') }}</div>
                    <div class="flex flex-wrap gap-1 pt-1">
                        <span v-if="data.item.status === 'inactive'" class="rounded bg-muted px-1.5 py-0.5 text-xs">Inactive</span>
                        <span v-if="data.item.is_preferred" class="rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-800 dark:bg-amber-900 dark:text-amber-100">
                            Preferred
                        </span>
                    </div>
                </div>
            </div>

            <!-- actions -->
            <div class="flex flex-wrap gap-2">
                <Button v-if="data.can.edit" size="sm" as-child>
                    <Link :href="route('inventory.items.edit', data.item.uuid)"><Pencil /> Edit</Link>
                </Button>
                <Button v-if="data.can.label" size="sm" variant="outline" @click="labelOpen = !labelOpen"><Printer /> Label</Button>
                <Button v-if="data.can.preferred" size="sm" variant="outline" @click="togglePreferred">
                    <Star :class="data.item.is_preferred ? 'fill-amber-400 text-amber-500' : ''" />
                    {{ data.item.is_preferred ? 'Preferred' : 'Not preferred' }}
                </Button>
                <Button v-if="data.can.delete" size="sm" variant="outline" title="Delete" @click="remove"><Trash2 /></Button>
            </div>

            <form v-if="labelOpen" class="flex items-center gap-2 rounded-lg border border-primary/40 bg-accent/40 p-2 text-sm" @submit.prevent="printLabel">
                <label for="label-copies">Copies</label>
                <input id="label-copies" v-model="labelCopies" type="number" min="1" max="500" class="h-8 w-20 rounded border border-input bg-background px-2" />
                <Button type="submit" size="sm"><Printer /> Print</Button>
                <span class="text-xs text-muted-foreground">opens in a new tab</span>
            </form>

            <!-- technical attributes -->
            <section v-if="data.attributes.length">
                <h4 class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Technical attributes</h4>
                <dl class="divide-y rounded-lg border">
                    <div v-for="a in data.attributes" :key="a.name" class="flex justify-between gap-4 px-3 py-1.5">
                        <dt class="text-muted-foreground">{{ a.name }}</dt>
                        <dd class="text-right font-medium">{{ a.value ?? '' }}</dd>
                    </div>
                </dl>
            </section>

            <!-- stock -->
            <section v-if="data.stock">
                <div class="mb-1 flex items-center justify-between">
                    <h4 class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Stock</h4>
                    <div class="flex gap-1">
                        <Button v-if="data.can.count" size="sm" variant="outline" @click="startCount"><ClipboardCheck /> Verify quantity</Button>
                        <Button v-if="data.can.history" size="sm" variant="ghost" @click="toggleHistory"><HistoryIcon /> History</Button>
                    </div>
                </div>
                <p v-if="countResult" class="mb-2 rounded bg-green-50 px-2 py-1 text-xs text-green-800 dark:bg-green-950 dark:text-green-200">{{ countResult }}</p>
                <form v-if="counting" class="mb-2 space-y-2 rounded-lg border border-primary/40 bg-accent/40 p-3" @submit.prevent="saveCount">
                    <div class="text-xs text-muted-foreground">Enter the quantity you counted. The difference is corrected automatically and saved in the history.</div>
                    <div class="flex gap-2">
                        <select v-model="countForm.warehouse_id" class="h-9 flex-1 rounded-md border border-input bg-background px-2 text-sm">
                            <option v-for="w in data.warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
                        </select>
                        <DecimalInput number :decimals="4"
                            v-model="countForm.counted_qty"
                            required
                            placeholder="Counted"
                            class="h-9 w-28 rounded-md border border-input bg-background px-2 text-sm"
                        />
                    </div>
                    <input v-model="countForm.note" type="text" placeholder="Note (optional)" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm" />
                    <p v-if="countError" class="text-xs text-red-600">{{ countError }}</p>
                    <div class="flex gap-2">
                        <Button size="sm" type="submit">Save count</Button>
                        <Button size="sm" type="button" variant="ghost" @click="counting = false">Cancel</Button>
                    </div>
                </form>
                <div class="rounded-lg border">
                    <div class="flex justify-between px-3 py-1.5 font-medium">
                        <span>Total</span>
                        <span :class="data.stock.min_stock && Number(data.stock.total) < Number(data.stock.min_stock) ? 'text-red-600' : ''">
                            {{ data.stock.total }} {{ data.stock.unit }}
                        </span>
                    </div>
                    <div v-for="(l, i) in data.stock.levels" :key="i" class="flex justify-between border-t px-3 py-1.5 text-muted-foreground">
                        <span>{{ l.warehouse }}<span v-if="l.location"> · {{ l.location }}</span></span>
                        <span>{{ l.quantity }}</span>
                    </div>
                    <template v-if="data.stock.reservations?.length">
                        <div class="flex justify-between border-t px-3 py-1.5">
                            <span>Reserved for production</span>
                            <span class="text-amber-700 dark:text-amber-400">{{ data.stock.reserved }} {{ data.stock.unit }}</span>
                        </div>
                        <div v-for="r in data.stock.reservations" :key="r.number" class="flex justify-between px-3 pb-1 pl-6 text-xs text-muted-foreground">
                            <span><a v-if="r.url" :href="r.url" class="hover:underline">{{ r.number }}</a><template v-else>{{ r.number }}</template> · {{ r.product }}</span>
                            <span>{{ r.quantity }}</span>
                        </div>
                        <div class="flex justify-between border-t px-3 py-1.5 font-medium">
                            <span>Free</span>
                            <span :class="Number(data.stock.free) < 0 ? 'text-red-600' : ''">{{ data.stock.free }} {{ data.stock.unit }}</span>
                        </div>
                    </template>
                    <div class="border-t px-3 py-1.5 text-xs text-muted-foreground">
                        <template v-if="data.lastCount">Last counted {{ formatDateTime(data.lastCount.counted_at) }} by {{ data.lastCount.user ?? '—' }}</template>
                        <template v-else>Never counted</template>
                    </div>
                </div>

                <div v-if="historyOpen" class="mt-2 space-y-3">
                    <div v-if="!history" class="text-xs text-muted-foreground">Loading…</div>
                    <template v-else>
                        <div v-if="history.counts.length">
                            <div class="mb-1 text-xs font-medium text-muted-foreground">Counts</div>
                            <ul class="divide-y rounded-lg border text-xs">
                                <li v-for="(c, i) in history.counts" :key="`c${i}`" class="px-3 py-1.5">
                                    <div class="flex justify-between">
                                        <span>{{ formatDateTime(c.counted_at) }} · {{ c.user ?? '—' }}</span>
                                        <span :class="Number(c.difference) === 0 ? 'text-green-700' : 'font-medium text-amber-700'">
                                            {{ c.system_qty }} → {{ c.counted_qty }}
                                        </span>
                                    </div>
                                    <div v-if="c.note" class="text-muted-foreground">{{ c.note }}</div>
                                </li>
                            </ul>
                        </div>
                        <div>
                            <div class="mb-1 text-xs font-medium text-muted-foreground">Movements</div>
                            <ul v-if="history.movements.length" class="divide-y rounded-lg border text-xs">
                                <li v-for="m in history.movements" :key="m.id" class="px-3 py-1.5">
                                    <div class="flex justify-between gap-2">
                                        <span>{{ formatDateTime(m.occurred_at) }} · {{ movementLabel[m.movement_type] ?? m.movement_type }} · {{ m.warehouse }}</span>
                                        <span :class="Number(m.quantity) < 0 ? 'text-red-600' : 'text-green-700'">{{ Number(m.quantity) > 0 ? '+' : '' }}{{ m.quantity }}</span>
                                    </div>
                                    <div class="text-muted-foreground">{{ m.user ?? '—' }}<span v-if="m.note"> · {{ m.note }}</span></div>
                                </li>
                            </ul>
                            <p v-else class="text-xs text-muted-foreground">No movements.</p>
                        </div>
                    </template>
                </div>
            </section>

            <section v-if="data.cost">
                <h4 class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">{{ data.cost.status === 'costing' ? 'Production cost' : 'Cost price' }}</h4>
                <div class="flex justify-between rounded-lg border px-3 py-1.5">
                    <span :class="data.cost.status === 'unverified' ? 'text-muted-foreground/70' : 'font-medium'" :title="data.cost.status === 'unverified' ? 'Price not approved yet' : ''"
                        >{{ data.cost.price ? `${data.cost.price} ${data.cost.currency ?? ''}` : '—' }}</span
                    >
                    <span v-if="data.cost.updated_at" class="text-xs text-muted-foreground">{{ formatDateTime(data.cost.updated_at) }}</span>
                </div>
                <p v-if="data.cost.note" class="mt-1 text-xs text-muted-foreground">{{ data.cost.note }}</p>
            </section>

            <!-- built-in fields -->
            <section>
                <h4 class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Details</h4>
                <dl class="divide-y rounded-lg border">
                    <div v-for="f in data.fields" :key="f.key" class="flex justify-between gap-4 px-3 py-1.5">
                        <dt class="shrink-0 text-muted-foreground">{{ f.label }}</dt>
                        <dd class="min-w-0 truncate text-right">
                            <a v-if="isUrl(f.value)" :href="f.value ?? undefined" target="_blank" rel="noopener" class="inline-flex items-center gap-1 underline">
                                open <ExternalLink class="size-3" />
                            </a>
                            <span v-else>{{ f.value ?? '' }}<CopyText v-if="f.key === 'part_number'" :text="f.value" /></span>
                        </dd>
                    </div>
                </dl>
            </section>

            <section v-if="data.item.description || data.item.comment" class="space-y-3">
                <div v-if="data.item.description">
                    <h4 class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Description</h4>
                    <p class="whitespace-pre-line">{{ data.item.description }}</p>
                </div>
                <div v-if="data.item.comment">
                    <h4 class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Comment</h4>
                    <p class="whitespace-pre-line">{{ data.item.comment }}</p>
                </div>
            </section>

            <!-- substitutes -->
            <section>
                <div class="mb-1 flex items-center justify-between">
                    <h4 class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Substitutes</h4>
                    <Button v-if="data.can.substitutes" size="sm" variant="ghost" @click="subOpen = !subOpen"><Replace /> Add</Button>
                </div>
                <div v-if="subOpen" class="mb-2 space-y-2 rounded-lg border border-primary/40 bg-accent/40 p-3">
                    <input
                        v-model="subQuery"
                        type="search"
                        placeholder="Search code, name, part number…"
                        class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                        autofocus
                    />
                    <div class="flex gap-3 text-xs">
                        <label class="flex items-center gap-1"><input v-model="subDirection" type="radio" value="both" /> both ways (A ⇄ B)</label>
                        <label class="flex items-center gap-1"><input v-model="subDirection" type="radio" value="forward" /> only this item → the substitute</label>
                    </div>
                    <ul v-if="subResults.length" class="max-h-56 divide-y overflow-y-auto rounded border bg-background">
                        <li v-for="r in subResults" :key="r.uuid">
                            <button type="button" class="w-full px-2 py-1.5 text-left text-xs hover:bg-muted" @click="addSubstitute(r.uuid)">
                                <span class="font-mono">{{ r.code }}</span> · {{ r.name }}
                                <span class="text-muted-foreground"> · {{ r.part_number }} · {{ r.section }}</span>
                                <span v-if="r.status === 'inactive'" class="text-muted-foreground"> (inactive)</span>
                            </button>
                        </li>
                    </ul>
                    <p v-else-if="subQuery.trim().length >= 2" class="text-xs text-muted-foreground">Nothing found.</p>
                    <p v-if="subError" class="text-xs text-red-600">{{ subError }}</p>
                </div>
                <ul v-if="data.substitutes.length" class="divide-y rounded-lg border">
                    <li v-for="s in data.substitutes" :key="s.uuid" class="flex items-center">
                        <button
                            v-if="data.can.substitutes"
                            type="button"
                            class="px-2 py-1.5 text-muted-foreground hover:text-foreground"
                            :title="s.direction === 'both' ? 'Both ways – click for one way' : 'One way – click for both ways'"
                            @click="toggleDirection(s)"
                        >
                            <ArrowLeftRight v-if="s.direction === 'both'" class="size-3.5" />
                            <ArrowRight v-else class="size-3.5" />
                        </button>
                        <span v-else class="px-2 text-muted-foreground"><ArrowLeftRight v-if="s.direction === 'both'" class="size-3.5" /><ArrowRight v-else class="size-3.5" /></span>
                        <button type="button" class="flex min-w-0 flex-1 items-center gap-2 py-1.5 pr-2 text-left hover:bg-muted" @click="emit('open', s.uuid)">
                            <span class="font-mono text-xs">{{ s.code }}</span>
                            <span :class="['flex-1 truncate', s.status === 'inactive' ? 'text-muted-foreground line-through' : '']">{{ s.name }}</span>
                            <span v-if="s.stock !== null" class="shrink-0 text-xs text-muted-foreground">{{ s.stock }} {{ s.unit_code }}</span>
                            <Star v-if="s.is_preferred" class="size-3.5 shrink-0 fill-amber-400 text-amber-500" />
                        </button>
                        <button v-if="data.can.substitutes" type="button" class="px-2 text-muted-foreground hover:text-red-600" title="Remove" @click="removeSubstitute(s)">
                            <X class="size-3.5" />
                        </button>
                    </li>
                </ul>
                <p v-else class="text-muted-foreground">No substitutes.</p>
            </section>

            <!-- suppliers -->
            <section v-if="data.suppliers">
                <h4 class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Suppliers</h4>
                <ul v-if="data.suppliers.length" class="divide-y rounded-lg border">
                    <li v-for="(s, i) in data.suppliers" :key="i" class="px-3 py-1.5">
                        <!-- catalogue number first and big, the rest small -->
                        <div class="flex items-center font-mono text-sm font-semibold">
                            <span v-if="s.supplier_part_number">{{ s.supplier_part_number }}</span>
                            <span v-else class="font-sans text-xs font-normal text-muted-foreground">no catalogue number</span>
                            <CopyText v-if="s.supplier_part_number" :text="s.supplier_part_number" />
                        </div>
                        <div class="flex flex-wrap items-center gap-x-2 text-[11px] text-muted-foreground">
                            <span>{{ s.name }}</span>
                            <Star v-if="s.is_preferred" class="size-3 fill-amber-400 text-amber-500" />
                            <a v-if="s.product_url" :href="s.product_url" target="_blank" rel="noopener" class="inline-flex items-center gap-0.5 underline">
                                <ExternalLink class="size-3" /> link
                            </a>
                            <span v-if="s.price">{{ s.price }} {{ s.currency_code }} ({{ formatDate(s.price_date) }})</span>
                        </div>
                    </li>
                </ul>
                <p v-else class="text-muted-foreground">No suppliers yet.</p>
            </section>
        </div>
    </aside>
</template>
