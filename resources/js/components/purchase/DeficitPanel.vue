<script setup lang="ts">
import DecimalInput from '@/components/erp/DecimalInput.vue';
import CopyText from '@/components/erp/CopyText.vue';
import { Button } from '@/components/ui/button';
import { getJson, sendJson } from '@/lib/api';
import { Link } from '@inertiajs/vue3';
import { CheckCircle2, ExternalLink, FileQuestion, LoaderCircle, Star, TriangleAlert, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface Vendor {
    id: number;
    name: string;
    currency_code: string | null;
    country: string;
    linked: boolean;
    is_preferred: boolean;
    moq: string | null;
    supplier_part_number: string | null;
    price: string | null;
    price_currency: string | null;
    price_date: string | null;
    rfq_status: string | null;
    rfq_number: string | null;
    rfq_uuid: string | null;
    rfq_quantity: string | null;
    rfq_needed: string | null;
    in_category: boolean; // the vendor supplies the item's category (Vendors → categories)
}
interface Details {
    item: {
        uuid: string;
        code: string;
        name: string;
        part_number: string | null;
        unit: string;
        category: string;
        manufacturer: string | null;
        pack_quantity: string | null;
        production_moq: string | null;
        image: string | null;
    };
    numbers: { demand: string; min_stock: string; stock: string; on_order: string; required: string; shortage: string };
    requests: {
        uuid: string;
        kind: 'request' | 'work_order' | 'min_stock';
        number: string;
        product: string | null;
        quantity: string;
        needed_by: string | null;
        priority: number;
        note: string | null;
        requested_by: string | null;
    }[];
    orders: { uuid: string; number: string; status: string; vendor: string; quantity: string; received_quantity: string }[];
    vendors: Vendor[];
    can: { rfq: boolean; vendor: boolean; price: boolean };
}

const props = defineProps<{ uuid: string }>();
const emit = defineEmits<{ close: []; changed: [] }>();

const data = ref<Details | null>(null);
const loading = ref(false);
const error = ref<string | null>(null);
const qty = ref('');
const vendorQuery = ref('');
// which vendors are listed (and searched): this item's vendors | vendors of the item's category | all
const scope = ref<'item' | 'category' | 'all'>('item');
const scopeChosen = ref(false);
const busy = ref<number | null>(null);

async function load(keepQty = false) {
    loading.value = true;
    error.value = null;
    try {
        data.value = await getJson<Details>(route('purchase.deficit.show', props.uuid));
        if (!keepQty) qty.value = suggested.value.shortage;
        if (!scopeChosen.value) {
            // start with the narrowest list that has vendors
            const v = data.value.vendors;
            scope.value = v.some((x) => x.linked || x.rfq_status) ? 'item' : v.some((x) => x.in_category) ? 'category' : 'all';
        }
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        loading.value = false;
    }
}
watch(
    () => props.uuid,
    () => {
        vendorQuery.value = '';
        scopeChosen.value = false;
        load();
    },
    { immediate: true },
);

const n = (v: string | null | undefined) => (v === null || v === undefined || v === '' ? 0 : Number(v));
const fmt = (v: number) => String(Math.round(v * 10000) / 10000);

/** quantity suggestions: shortage, rounded to the package, production MOQ */
const suggested = computed(() => {
    const d = data.value;
    if (!d) return { shortage: '', pack: null as string | null, production: null as string | null };
    const shortage = n(d.numbers.shortage) || n(d.numbers.required);
    const pack = n(d.item.pack_quantity);
    const pmoq = n(d.item.production_moq);
    return {
        shortage: fmt(shortage),
        pack: pack > 0 ? fmt(Math.max(1, Math.ceil(shortage / pack)) * pack) : null,
        production: pmoq > 0 ? fmt(Math.max(shortage, pmoq)) : null,
    };
});

const statusText = computed(() => {
    const d = data.value;
    if (!d) return '';
    if (n(d.numbers.shortage) <= 0 && n(d.numbers.on_order) > 0) return 'Ordered – covered by purchase orders';
    if (n(d.numbers.shortage) <= 0) return 'Covered by stock';
    if (outdated.value.length) return 'RE-RFQ – quantity needed grew';
    if (d.vendors.some((v) => v.rfq_status)) return 'RFQ in progress';
    return 'To be ordered';
});

// RFQ lines made for a smaller shortage than now
const outdated = computed(() => (data.value?.vendors ?? []).filter((v) => v.rfq_status && n(v.rfq_needed) + 0.00005 < n(data.value?.numbers.shortage)));
const requoting = ref(false);
const requoted = ref<string | null>(null);
async function requote() {
    if (!data.value || !(n(qty.value) > 0)) return;
    requoting.value = true;
    try {
        const res = await sendJson<{ rfqs: string[] }>('POST', route('purchase.deficit.requote', props.uuid), { quantity: qty.value });
        await load(true);
        emit('changed');
        requoted.value = `Updated ${res.rfqs.join(', ')}. Sent RFQs went back to draft – send them again.`;
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        requoting.value = false;
    }
}
const linkedVendors = computed(() => data.value?.vendors.filter((v) => v.linked || v.rfq_status) ?? []);
const categoryVendors = computed(() => data.value?.vendors.filter((v) => v.in_category || v.linked || v.rfq_status) ?? []);
const visibleVendors = computed(() => {
    const list = scope.value === 'all' ? (data.value?.vendors ?? []) : scope.value === 'category' ? categoryVendors.value : linkedVendors.value;
    const q = vendorQuery.value.trim().toLowerCase();
    return q ? list.filter((v) => v.name.toLowerCase().includes(q)) : list;
});
function setScope(s: 'item' | 'category' | 'all') {
    scope.value = s;
    scopeChosen.value = true;
}

function qtyFor(v: Vendor): string {
    const q = n(qty.value);
    return fmt(Math.max(q, n(v.moq)));
}

async function toggle(v: Vendor) {
    if (!data.value || (v.rfq_status && v.rfq_status !== 'draft')) return;
    if (!v.rfq_status && !(n(qty.value) > 0)) {
        error.value = 'Enter the quantity first.';
        return;
    }
    busy.value = v.id;
    error.value = null;
    try {
        await sendJson('POST', route('purchase.deficit.rfq', props.uuid), { supplier_id: v.id, on: !v.rfq_status, quantity: v.rfq_status ? null : qtyFor(v) });
        await load(true);
        emit('changed');
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        busy.value = null;
    }
}

let qtyTimer: ReturnType<typeof setTimeout> | undefined;
watch(qty, (q, old) => {
    if (old === '' || !data.value?.vendors.some((v) => v.rfq_status === 'draft') || !(n(q) > 0)) return;
    clearTimeout(qtyTimer);
    qtyTimer = setTimeout(() => sendJson('PUT', route('purchase.deficit.quantity', props.uuid), { quantity: q }).catch(() => {}), 600);
});

async function togglePreferred(v: Vendor) {
    await sendJson('POST', route('purchase.deficit.preferred', props.uuid), { supplier_id: v.id });
    await load(true);
}
async function saveMoq(v: Vendor, e: Event) {
    const value = (e.target as HTMLInputElement).value.trim();
    if ((value || null) === v.moq) return;
    await sendJson('POST', route('purchase.deficit.moq', props.uuid), { supplier_id: v.id, moq: value === '' ? null : value });
    await load(true);
}

const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
</script>

<template>
    <aside class="flex h-full flex-col overflow-hidden rounded-xl border bg-background">
        <div class="flex items-center justify-between border-b px-4 py-2">
            <span class="text-sm font-medium text-muted-foreground">Purchase</span>
            <button type="button" class="rounded p-1 hover:bg-muted" title="Close (Esc)" @click="emit('close')"><X class="size-4" /></button>
        </div>

        <div v-if="loading && !data" class="flex flex-1 items-center justify-center"><LoaderCircle class="size-6 animate-spin text-muted-foreground" /></div>

        <div v-else-if="data" class="flex-1 space-y-5 overflow-y-auto p-4 text-sm">
            <div class="flex gap-3">
                <div class="flex size-24 shrink-0 items-center justify-center overflow-hidden rounded-lg border bg-white">
                    <img v-if="data.item.image" :src="data.item.image" :alt="data.item.name" class="size-full object-contain" />
                    <span v-else class="text-xs text-muted-foreground">no photo</span>
                </div>
                <div class="min-w-0">
                    <div class="font-mono text-xs text-muted-foreground">{{ data.item.code }} · {{ data.item.category }}</div>
                    <h3 class="text-base font-semibold">{{ data.item.name }}</h3>
                    <div class="text-muted-foreground">{{ data.item.part_number || '—' }}<CopyText :text="data.item.part_number" /> · {{ data.item.manufacturer || 'no manufacturer' }}</div>
                </div>
            </div>

            <!-- status + orders -->
            <section class="rounded-lg border p-3">
                <div class="flex items-center gap-2 font-medium">
                    <CheckCircle2 v-if="statusText.startsWith('Ordered') || statusText.startsWith('Covered')" class="size-4 text-primary" />
                    <FileQuestion v-else-if="statusText === 'RFQ in progress'" class="size-4 text-amber-600" />
                    <TriangleAlert v-else-if="outdated.length" class="size-4 text-red-600" />
                    <span :class="outdated.length ? 'text-red-700' : ''">{{ statusText }}</span>
                </div>
                <div v-if="outdated.length" class="mt-2 rounded-md bg-red-50 p-2 text-xs text-red-800 dark:bg-red-950/40">
                    Short now <b>{{ data.numbers.shortage }} {{ data.item.unit }}</b>; RFQ was for
                    <span v-for="(v, i) in outdated" :key="v.id">{{ i ? ', ' : '' }}{{ v.rfq_needed }} ({{ v.rfq_number }} · {{ v.name }})</span>.
                    <Button v-if="data.can.rfq" size="sm" class="mt-1.5 h-7 w-full bg-red-600 text-white hover:bg-red-700" :disabled="requoting" @click="requote">
                        RE-RFQ: update to {{ qty }} {{ data.item.unit }}
                    </Button>
                </div>
                <p v-if="requoted && !outdated.length" class="mt-2 rounded-md bg-green-50 p-2 text-xs text-green-800">{{ requoted }}</p>
                <ul v-if="data.orders.length" class="mt-2 space-y-1">
                    <li v-for="o in data.orders" :key="o.uuid" class="flex justify-between text-xs">
                        <span>{{ o.number }} · {{ o.vendor }} · {{ o.status }}</span>
                        <span>{{ o.received_quantity }} / {{ o.quantity }} {{ data.item.unit }}</span>
                    </li>
                </ul>
                <ul v-if="data.vendors.some((v) => v.rfq_status)" class="mt-2 space-y-1">
                    <li v-for="v in data.vendors.filter((x) => x.rfq_status)" :key="v.id" class="text-xs">
                        <Link :href="route('purchase.rfqs.show', v.rfq_uuid!)" class="text-primary hover:underline">{{ v.rfq_number }}</Link>
                        · {{ v.name }} · {{ v.rfq_status }}
                    </li>
                </ul>
            </section>

            <!-- where needed -->
            <section>
                <h4 class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Needed for</h4>
                <ul v-if="data.requests.length" class="divide-y rounded-lg border">
                    <li v-for="r in data.requests" :key="r.uuid" class="px-3 py-1.5">
                        <div class="flex justify-between">
                            <span class="font-medium">
                                <Link v-if="r.kind === 'work_order'" :href="route('production.wos.show', r.uuid)" class="text-primary hover:underline">{{ r.number }}</Link>
                                <template v-else-if="r.kind === 'min_stock'">Minimum stock (up to {{ r.quantity }})</template>
                                <template v-else>{{ r.number }}</template>
                                <span v-if="r.product" class="font-normal text-muted-foreground"> · {{ r.product }}</span>
                                <span v-if="r.priority === 2" class="ml-1 rounded bg-red-600 px-1 text-[10px] text-white">SUPER URGENT</span>
                                <span v-else-if="r.priority === 1" class="ml-1 rounded bg-amber-500 px-1 text-[10px] text-white">URGENT</span>
                            </span>
                            <span>{{ r.quantity }} {{ data.item.unit }}</span>
                        </div>
                        <div class="text-xs text-muted-foreground">
                            {{ r.requested_by }}<span v-if="r.needed_by"> · needed by {{ date(r.needed_by) }}</span><span v-if="r.note"> · {{ r.note }}</span>
                        </div>
                    </li>
                </ul>
                <p v-if="n(data.numbers.min_stock) > 0" class="mt-1 text-xs text-muted-foreground">
                    Minimum stock {{ data.numbers.min_stock }} {{ data.item.unit }}
                </p>
                <p v-if="!data.requests.length && !(n(data.numbers.min_stock) > 0)" class="text-xs text-muted-foreground">No open requests.</p>
            </section>

            <!-- quantity -->
            <section class="space-y-2 rounded-lg border p-3">
                <h4 class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Quantity to order</h4>
                <dl class="grid grid-cols-2 gap-x-4 gap-y-0.5 text-xs">
                    <dt class="text-muted-foreground">Required</dt>
                    <dd class="text-right">{{ data.numbers.required }} {{ data.item.unit }}</dd>
                    <dt class="text-muted-foreground">In stock</dt>
                    <dd class="text-right">{{ data.numbers.stock }}</dd>
                    <dt class="text-muted-foreground">On order</dt>
                    <dd class="text-right">{{ data.numbers.on_order }}</dd>
                    <dt class="font-medium">Shortage</dt>
                    <dd class="text-right font-medium">{{ data.numbers.shortage }}</dd>
                    <dt class="text-muted-foreground">Package</dt>
                    <dd class="text-right">{{ data.item.pack_quantity ?? '—' }}</dd>
                    <dt class="text-muted-foreground">Production MOQ</dt>
                    <dd class="text-right">{{ data.item.production_moq ?? '—' }}</dd>
                </dl>
                <div class="flex flex-wrap gap-1">
                    <Button size="sm" variant="outline" @click="qty = suggested.shortage">Shortage {{ suggested.shortage }}</Button>
                    <Button v-if="suggested.pack" size="sm" variant="outline" @click="qty = suggested.pack">Full packages {{ suggested.pack }}</Button>
                    <Button v-if="suggested.production" size="sm" variant="outline" @click="qty = suggested.production">Production MOQ {{ suggested.production }}</Button>
                </div>
                <div class="flex items-center gap-2">
                    <DecimalInput number :decimals="4" v-model="qty" class="h-9 w-32 rounded-md border border-input bg-background px-2 text-right" />
                    <span class="text-muted-foreground">{{ data.item.unit }}</span>
                </div>
                <p class="text-xs text-muted-foreground">A vendor with a higher MOQ gets its MOQ. Changing the quantity updates the draft RFQs.</p>
            </section>

            <!-- vendors -->
            <section>
                <h4 class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Add to RFQ</h4>
                <div class="mb-1.5 flex flex-wrap gap-x-3 gap-y-1 text-xs">
                    <label class="flex cursor-pointer items-center gap-1">
                        <input type="radio" class="size-3.5" :checked="scope === 'item'" @change="setScope('item')" /> This item's vendors ({{ linkedVendors.length }})
                    </label>
                    <label class="flex cursor-pointer items-center gap-1" :title="`Vendors who supply ${data.item.category} (set in Purchase → Vendors)`">
                        <input type="radio" class="size-3.5" :checked="scope === 'category'" @change="setScope('category')" /> Vendors of {{ data.item.category }} ({{
                            categoryVendors.length
                        }})
                    </label>
                    <label class="flex cursor-pointer items-center gap-1">
                        <input type="radio" class="size-3.5" :checked="scope === 'all'" @change="setScope('all')" /> All vendors ({{ data.vendors.length }})
                    </label>
                </div>
                <input
                    v-model="vendorQuery"
                    type="search"
                    :placeholder="scope === 'all' ? 'Find vendor…' : scope === 'category' ? `Find among vendors of ${data.item.category}…` : 'Find among this item\'s vendors…'"
                    class="mb-2 h-8 w-full rounded-md border border-input bg-background px-2 text-xs"
                />
                <ul class="divide-y rounded-lg border">
                    <li v-for="v in visibleVendors" :key="v.id" :class="['flex items-center gap-2 px-2 py-1.5', v.rfq_status ? 'bg-accent/60' : '']">
                        <input
                            type="checkbox"
                            class="size-4 accent-[hsl(var(--primary))]"
                            :checked="!!v.rfq_status"
                            :disabled="!data.can.rfq || busy === v.id || (!!v.rfq_status && v.rfq_status !== 'draft')"
                            :title="v.rfq_status && v.rfq_status !== 'draft' ? `In ${v.rfq_number} (${v.rfq_status})` : 'Add to RFQ'"
                            @change="toggle(v)"
                        />
                        <button
                            type="button"
                            :disabled="!data.can.vendor"
                            :title="v.is_preferred ? 'Preferred vendor' : 'Mark as preferred'"
                            @click="togglePreferred(v)"
                        >
                            <Star :class="['size-3.5', v.is_preferred ? 'fill-amber-400 text-amber-500' : 'text-muted-foreground/40']" />
                        </button>
                        <div class="min-w-0 flex-1">
                            <div :class="['truncate', v.is_preferred ? 'font-semibold text-primary' : '']">{{ v.name }}</div>
                            <div class="truncate text-xs text-muted-foreground">
                                {{ v.country }} · {{ v.currency_code }}
                                <span v-if="v.price"> · last {{ v.price }} {{ v.price_currency }} ({{ date(v.price_date) }})</span>
                                <span v-if="v.rfq_status"> · {{ v.rfq_number }}</span>
                            </div>
                        </div>
                        <label class="flex items-center gap-1 text-xs text-muted-foreground" title="Supplier MOQ">
                            MOQ
                            <input
                                :value="v.moq ?? ''"
                                type="number"
                                min="0"
                                step="any"
                                :disabled="!data.can.vendor"
                                class="h-7 w-16 rounded border border-input bg-background px-1 text-right"
                                @change="saveMoq(v, $event)"
                            />
                        </label>
                    </li>
                    <li v-if="!visibleVendors.length" class="px-3 py-2 text-xs text-muted-foreground">
                        <template v-if="vendorQuery">No vendor found here<template v-if="scope !== 'all'"> – try "All vendors"</template>.</template>
                        <template v-else-if="scope === 'item'">No vendors for this item yet – choose "Vendors of {{ data.item.category }}" or "All vendors".</template>
                        <template v-else-if="scope === 'category'">No vendor has the category {{ data.item.category }} yet (Purchase → Vendors → categories).</template>
                        <template v-else>No vendors.</template>
                    </li>
                </ul>
                <Link :href="route('purchase.rfqs.index')" class="mt-2 inline-flex items-center gap-1 text-xs text-primary hover:underline">
                    Go to RFQ list <ExternalLink class="size-3" />
                </Link>
            </section>

            <p v-if="error" class="text-sm text-red-600">{{ error }}</p>
        </div>
        <div v-else-if="error" class="p-4 text-sm text-red-600">{{ error }}</div>
    </aside>
</template>
