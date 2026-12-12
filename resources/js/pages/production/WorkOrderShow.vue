<script setup lang="ts">
import DecimalInput from '@/components/erp/DecimalInput.vue';
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import Attachments from '@/components/production/Attachments.vue';
import WoSerials from '@/components/production/WoSerials.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/AppLayout.vue';
import ProductionTabs from '@/layouts/production/ProductionTabs.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Ban, FileDown, FlaskConical, ImageOff, Play, ShoppingCart, Star, Trash2, TriangleAlert, Undo2 } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface Candidate {
    id: number;
    code: string;
    name: string;
    part_number: string | null;
    is_preferred: boolean;
    is_original: boolean;
    stock: string;
    reserved: string; // by other work orders
    free: string; // stock − reserved
    inactive: boolean;
}
interface Line {
    id: number;
    designators: string | null;
    quantity_per: string;
    is_optional: boolean;
    is_skipped: boolean;
    consumed_quantity: string;
    item_id: number;
    bom_item_id: number;
    bom_code: string;
    bom_part_number: string | null;
    bom_name: string;
    uuid: string;
    code: string;
    part_number: string | null;
    name: string;
    unit_code: string;
    manufacturer: string | null;
    category: string | null;
    cost_price: string | null;
    cost_currency: string | null;
    thumb: string | null;
    stock: string;
    reserved: string;
    free: string;
    required: string;
    short: boolean;
    candidates: Candidate[];
    sub_wos: { uuid: string; number: string; status: string; quantity: string; completed: string }[];
}
interface SetWo {
    uuid: string;
    number: string;
    status: string;
    quantity: string;
    completed_quantity: string;
    name: string;
    part_number: string | null;
    is_top: boolean;
    is_this: boolean;
    is_child: boolean;
    is_parent: boolean;
}
type FileRow = { uuid: string; name: string; mime: string; size: number };

const props = defineProps<{
    wo: {
        uuid: string;
        number: string;
        status: string;
        priority: number;
        quantity: string;
        started_quantity: string;
        completed_quantity: string;
        due_date: string | null;
        instructions: string | null;
        version: number;
        created_at: string;
        parts_ordered_at: string | null;
        revision: string;
        revision_is_current: boolean;
        source_ref: string | null;
        stage: string | null;
    };
    product: { uuid: string; code: string; name: string; part_number: string | null; unit: string; image: string | null };
    lines: Line[];
    bomInstructions: string | null;
    bomFiles: FileRow[];
    files: FileRow[];
    soFiles: { order: string; files: (FileRow & { added: string; late: boolean; by: string | null })[] }[];
    events: { event: string; quantity: string | null; note: string | null; created_at: string; user: string | null; stage: string | null }[];
    statuses: Record<string, string>;
    priorities: Record<number, string>;
    stages: { id: number; name: string }[];
    startCheck: {
        max: number;
        remaining: string;
        missing: { code: string; name: string; part_number: string | null; unit: string; needed: string; stock: string; missing: string }[];
    } | null;
    set: SetWo[];
    aster: { active: boolean; main: string | null } | null;
    rnd: {
        required: boolean;
        status: 'pending' | 'approved' | 'returned' | null;
        top_uuid: string;
        top_number: string;
        is_top: boolean;
        requested_by: string | null;
        requested_at: string | null;
        approved_by: string | null;
        approved_at: string | null;
        note: string | null;
    };
    can: {
        edit: boolean;
        serials: boolean;
        skip: boolean;
        order: boolean;
        rndSend: boolean;
        cancel: boolean;
        delete: boolean;
        files: boolean;
        price: boolean;
        start: boolean;
        stage: boolean;
        complete: boolean;
    };
}>();

const breadcrumbs = [
    { title: 'Production', href: '/production' },
    { title: 'Work Orders', href: '/production/work-orders' },
    { title: props.wo.number, href: `/production/work-orders/${props.wo.uuid}` },
];

const fromProps = () => ({
    version: props.wo.version,
    quantity: props.wo.quantity,
    due_date: props.wo.due_date ?? '',
    priority: props.wo.priority,
    instructions: props.wo.instructions ?? '',
    lines: props.lines.map((l) => ({ id: l.id, item_id: l.item_id, is_skipped: l.is_skipped })),
});
const form = useForm(fromProps());
watch(
    () => props.wo.version,
    () => {
        form.defaults(fromProps());
        form.reset();
    },
);
const lineState = (id: number) => form.lines.find((l) => l.id === id)!;
const save = () => form.put(route('production.wos.update', props.wo.uuid), { preserveScroll: true });

function post(name: string, question: string, extra: Record<string, unknown> = {}) {
    if (form.isDirty && !confirm('There are unsaved changes. Continue without saving?')) return;
    if (question && !confirm(question)) return;
    router.post(route(name, props.wo.uuid), { version: props.wo.version, ...extra }, { preserveScroll: true });
}
// "Order parts" for linked WOs: popup with all draft WOs of the set, all ticked
// R & D approval (one for linked WOs, kept on the top WO)
const rndBlocks = computed(() => props.rnd.required && props.rnd.status !== 'approved');
const orderOpen = ref(false);
const orderPick = ref<Record<string, boolean>>({});
const linkedDrafts = computed(() => props.set.filter((w) => w.status === 'draft' && !w.is_this));
function orderParts() {
    if (!linkedDrafts.value.length) {
        post('production.wos.order', 'Send the parts of this work order to Purchase (Production Deficit)?');
        return;
    }
    if (form.isDirty && !confirm('There are unsaved changes. Continue without saving?')) return;
    orderPick.value = Object.fromEntries([[props.wo.uuid, true], ...linkedDrafts.value.map((w) => [w.uuid, true])]);
    orderOpen.value = true;
}
const orderCount = computed(() => Object.values(orderPick.value).filter(Boolean).length);
function confirmOrder() {
    const also = linkedDrafts.value.filter((w) => orderPick.value[w.uuid]).map((w) => w.uuid);
    router.post(
        route('production.wos.order', props.wo.uuid),
        { version: props.wo.version, this: !!orderPick.value[props.wo.uuid], also },
        { preserveScroll: true, onSuccess: () => (orderOpen.value = false) },
    );
}
function cancelWo() {
    const note = prompt(`Cancel ${props.wo.number}? Reason (optional):`);
    if (note !== null) post('production.wos.cancel', '', { note });
}
function destroy() {
    if (confirm(`Delete ${props.wo.number} completely? This cannot be undone.`)) router.delete(route('production.wos.destroy', props.wo.uuid));
}

// --- production ---
const partialQty = ref('');
const stageId = ref<number | null>(null);
const open = computed(() => Number(props.wo.started_quantity) - Number(props.wo.completed_quantity));
const doneQty = ref(String(open.value));
const partQty = ref('');
const rest = ref<'scrap' | 'return'>('return');
const doneNote = ref('');
watch(open, (v) => (doneQty.value = String(v)));
function start(quantity: string, partial: boolean) {
    const q = Number(quantity);
    if (!(q > 0)) return;
    const text = partial ? `Start partial production of ${q}?` : `Start production of ${q}?`;
    post('production.wos.start', `${text} The parts are taken from stock and the parts list is frozen.`, { quantity: q });
}
function setStage() {
    if (stageId.value) post('production.wos.stage', '', { stage_id: stageId.value });
}
function donePartial() {
    const q = Number(partQty.value);
    if (q > 0) post('production.wos.complete', `Put ${q} finished products into stock? The work order stays open.`, { quantity: q, final: false });
}
function done() {
    const q = Number(doneQty.value);
    const notMade = open.value - q;
    const restText = notMade > 0 ? ` The parts for ${notMade} units not made are ${rest.value === 'return' ? 'returned to stock' : 'written off as scrap'}.` : '';
    post('production.wos.complete', `Close ${props.wo.number}: ${q} products into stock.${restText}`, { quantity: q, final: true, rest: rest.value, note: doneNote.value });
}

const chosen = (l: Line) => l.candidates.find((c) => c.id === lineState(l.id).item_id);
const qty = computed(() => Number(form.quantity) - Number(props.wo.started_quantity));
const lineShort = (l: Line) => !lineState(l.id).is_skipped && Number(chosen(l)?.free ?? l.free) < Number(l.quantity_per) * qty.value;
const shortCount = computed(() => props.lines.filter(lineShort).length);
const editable = computed(() => props.can.edit || props.can.skip);

const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const time = (v: string) => `${date(v)} ${v.slice(11, 16)}`;
const fmt = (n: number) => String(Math.round(n * 10000) / 10000);
const statusClass: Record<string, string> = {
    draft: 'bg-muted text-foreground',
    parts_ordered: 'bg-amber-100 text-amber-800',
    in_production: 'bg-blue-100 text-blue-800',
    done: 'bg-green-100 text-green-800',
    cancelled: 'bg-muted text-muted-foreground',
};
const eventText: Record<string, string> = {
    created: 'Created',
    edited: 'Edited',
    parts_ordered: 'Parts ordered',
    started: 'Production started',
    stage: 'Stage',
    completed_partial: 'Partly done',
    completed: 'Done',
    cancelled: 'Cancelled',
    reopened: 'Back to draft',
    rnd_requested: 'Sent to R & D',
    rnd_approved: 'Approved by R & D',
    rnd_returned: 'Returned by R & D',
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="wo.number" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><ProductionTabs /></div>

            <!-- R & D approval -->
            <div
                v-if="rnd.required && rnd.status"
                :class="[
                    'flex flex-wrap items-center gap-x-2 rounded-xl border px-3 py-2 text-sm',
                    rnd.status === 'approved' ? 'border-green-300 bg-green-50 text-green-900' : rnd.status === 'returned' ? 'border-red-300 bg-red-50 text-red-900' : 'border-[#57ace9]/50 bg-[#57ace9]/10 text-[#1f6a9e]',
                ]"
            >
                <FlaskConical class="size-4" />
                <template v-if="rnd.status === 'approved'">
                    Approved for production by R &amp; D: <b>{{ rnd.approved_by }}</b>, {{ date(rnd.approved_at) }}
                </template>
                <template v-else-if="rnd.status === 'pending'">
                    Waiting for R &amp; D approval – sent by {{ rnd.requested_by }}, {{ date(rnd.requested_at) }}
                </template>
                <template v-else>Returned by R &amp; D: {{ rnd.note }} – correct and send again.</template>
                <span v-if="!rnd.is_top" class="text-xs opacity-80">
                    (for the linked work orders, kept on
                    <Link :href="route('production.wos.show', rnd.top_uuid)" class="underline">{{ rnd.top_number }}</Link>)
                </span>
            </div>

            <!-- linked work orders: product + sub-assemblies -->
            <div v-if="set.length > 1" class="rounded-xl border border-sky-300 bg-sky-50/60 px-3 py-2 text-sm dark:bg-sky-950/30">
                <div class="mb-1 text-xs font-semibold uppercase tracking-wide text-sky-800 dark:text-sky-300">Linked work orders</div>
                <div class="flex flex-wrap gap-x-5 gap-y-1">
                    <component
                        :is="w.is_this ? 'span' : Link"
                        v-for="w in set"
                        :key="w.uuid"
                        :href="w.is_this ? undefined : route('production.wos.show', w.uuid)"
                        :class="['inline-flex items-center gap-1', w.is_this ? 'font-semibold' : 'text-primary hover:underline']"
                    >
                        <span v-if="!w.is_top" class="text-muted-foreground">↳</span>
                        <span class="font-mono text-xs">{{ w.number }}</span>
                        {{ w.part_number || w.name }} × {{ w.quantity }}
                        <span class="text-xs text-muted-foreground">
                            ({{ statuses[w.status] }}{{ w.is_parent ? ' · uses this WO' : w.is_child ? ' · made for this WO' : '' }}{{ w.is_this ? ' · this WO' : '' }})
                        </span>
                    </component>
                </div>
            </div>

            <div class="flex flex-wrap items-start gap-4 rounded-xl border p-4">
                <div class="flex size-32 shrink-0 items-center justify-center overflow-hidden rounded-lg border bg-white">
                    <img v-if="product.image" :src="product.image" :alt="product.name" class="size-full object-contain" />
                    <ImageOff v-else class="size-8 text-muted-foreground" />
                </div>
                <div class="min-w-0 flex-1 space-y-1">
                    <Link :href="route('production.wos.index')" class="inline-flex items-center gap-1 text-xs text-muted-foreground hover:underline">
                        <ArrowLeft class="size-3" /> Work orders
                    </Link>
                    <h2 class="flex flex-wrap items-center gap-2 text-xl font-semibold">
                        {{ wo.number }}
                        <span :class="['rounded-full px-2 py-0.5 text-xs font-medium', statusClass[wo.status]]">{{ statuses[wo.status] }}</span>
                        <span v-if="wo.priority === 2" class="rounded bg-red-600 px-1.5 text-xs font-semibold text-white">SUPER URGENT</span>
                        <span v-else-if="wo.priority === 1" class="rounded bg-amber-500 px-1.5 text-xs font-semibold text-white">URGENT</span>
                        <span
                            v-if="aster"
                            :class="['inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide', aster.active ? 'border-green-300 bg-green-50 text-green-800' : 'text-muted-foreground']"
                            :title="aster.active ? (aster.main ? `Sent to Aster Data inside ${aster.main}` : 'Sent to Aster Data') : 'Sent to Aster Data when production starts'"
                        >
                            <span :class="['size-1.5 rounded-full', aster.active ? 'bg-green-500' : 'bg-gray-400']" />
                            Aster Data<template v-if="aster.main"> · in {{ aster.main }}</template>
                        </span>
                    </h2>
                    <div class="text-lg">
                        <Link :href="route('production.boms.show', product.uuid)" class="hover:underline">{{ product.name }}</Link>
                        <span class="text-sm text-muted-foreground"> · {{ product.part_number }}<CopyText :text="product.part_number" /> · BOM rev {{ wo.revision }}</span>
                        <span v-if="!wo.revision_is_current" class="ml-1 text-xs text-amber-700">(not the current revision)</span>
                    </div>
                    <div class="text-sm text-muted-foreground">
                        created {{ date(wo.created_at) }}<span v-if="wo.parts_ordered_at"> · parts ordered {{ date(wo.parts_ordered_at) }}</span>
                        <span v-if="wo.stage"> · stage {{ wo.stage }}</span>
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="can.order && !rndBlocks" @click="orderParts">
                        <ShoppingCart /> Order parts
                    </Button>
                    <!-- product needs R & D approval before the parts go to Purchase -->
                    <Button
                        v-if="can.rndSend && rndBlocks && rnd.status !== 'pending'"
                        class="bg-[#57ace9] text-white hover:bg-[#3f9ad9]"
                        @click="post('production.wos.rnd', rnd.is_top ? 'Send this work order to R & D for approval?' : `Send ${rnd.top_number} with its linked work orders to R & D for approval?`)"
                    >
                        <FlaskConical /> Send to R &amp; D approval
                    </Button>
                    <span
                        v-if="rnd.required && rnd.status === 'pending'"
                        class="inline-flex items-center gap-1.5 rounded-md bg-[#57ace9]/15 px-3 py-2 text-sm font-medium text-[#2b7cb5]"
                    >
                        <FlaskConical class="size-4" /> Waiting for R &amp; D approval
                    </span>
                    <Button v-if="can.edit && wo.status === 'parts_ordered'" variant="outline" @click="post('production.wos.draft', 'Back to draft? The parts disappear from the deficit list until you order them again.')">
                        <Undo2 /> Back to draft
                    </Button>
                    <Button variant="outline" as-child title="Parts list (chosen parts only) for production or a subcontractor">
                        <a :href="route('production.wos.export', wo.uuid)"><FileDown /> Export XLSX</a>
                    </Button>
                    <Button v-if="can.cancel" variant="ghost" @click="cancelWo"><Ban /> Cancel WO</Button>
                    <Button v-if="can.delete" variant="ghost" size="icon" title="Delete (Super Admin)" @click="destroy"><Trash2 /></Button>
                </div>
            </div>

            <!-- production -->
            <div v-if="can.start || can.stage || can.complete" class="grid gap-4 rounded-xl border border-primary/40 p-4 lg:grid-cols-3">
                <div v-if="can.start && startCheck" class="space-y-2">
                    <h4 class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Start production</h4>
                    <template v-if="!startCheck.missing.length">
                        <p class="text-sm text-primary">All parts in stock for {{ startCheck.remaining }} units.</p>
                        <Button @click="start(startCheck.remaining, false)"><Play /> Start production of {{ startCheck.remaining }}</Button>
                    </template>
                    <template v-else>
                        <p class="text-sm text-red-600">
                            Missing parts for {{ startCheck.remaining }} units of this WO – {{ startCheck.missing.length }} part(s), marked red in the table below.
                        </p>
                        <template v-if="startCheck.max > 0">
                            <p class="text-sm">You can produce <b>{{ startCheck.max }}</b> units now with the parts in stock.</p>
                            <Button @click="start(String(startCheck.max), true)"><Play /> Start {{ startCheck.max }} units</Button>
                            <div class="flex items-center gap-2">
                                <DecimalInput number :decimals="4"
                                    v-model="partialQty"
                                    :max="startCheck.max"
                                    :placeholder="`fewer, max ${startCheck.max}`"
                                    class="h-9 w-32 rounded-md border border-input bg-background px-2 text-sm"
                                />
                                <Button variant="outline" :disabled="!(Number(partialQty) > 0) || Number(partialQty) > startCheck.max" @click="start(partialQty, true)">
                                    Start fewer
                                </Button>
                            </div>
                        </template>
                        <p v-else class="text-sm text-muted-foreground">
                            Not enough parts for even one unit. Buy the missing parts, choose a substitute with stock, or untick optional parts.
                        </p>
                    </template>
                </div>

                <div v-if="can.stage" class="space-y-2">
                    <h4 class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Stage</h4>
                    <p class="text-sm">Now: <b>{{ wo.stage ?? '—' }}</b></p>
                    <div class="flex items-center gap-2">
                        <select v-model="stageId" class="h-9 flex-1 rounded-md border border-input bg-background px-2 text-sm">
                            <option :value="null" disabled>Choose stage…</option>
                            <option v-for="s in stages" :key="s.id" :value="s.id">{{ s.name }}</option>
                        </select>
                        <Button variant="outline" :disabled="!stageId" @click="setStage">Set</Button>
                    </div>
                </div>

                <div v-if="can.complete" class="space-y-3">
                    <h4 class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Finished products ({{ open }} in production)</h4>
                    <div class="flex items-center gap-2">
                        <DecimalInput number :decimals="4" v-model="partQty" :max="open" placeholder="quantity" class="h-9 w-28 rounded-md border border-input bg-background px-2 text-sm" />
                        <Button variant="outline" :disabled="!(Number(partQty) > 0)" @click="donePartial">Done partial</Button>
                    </div>
                    <div class="space-y-2 rounded-md border border-dashed p-2">
                        <label class="flex items-center gap-2 text-sm">
                            Good products
                            <DecimalInput number :decimals="4" v-model="doneQty" :max="open" class="h-8 w-24 rounded-md border border-input bg-background px-2" />
                        </label>
                        <template v-if="Number(doneQty) < open">
                            <p class="text-xs">Parts for the other {{ open - Number(doneQty) }} units:</p>
                            <label class="flex items-center gap-2 text-xs"><input v-model="rest" type="radio" value="return" /> return to stock (not used, e.g. order reduced)</label>
                            <label class="flex items-center gap-2 text-xs"><input v-model="rest" type="radio" value="scrap" /> write off as scrap (damaged)</label>
                        </template>
                        <input v-model="doneNote" type="text" placeholder="note (optional)" class="h-8 w-full rounded-md border border-input bg-background px-2 text-sm" />
                        <Button class="w-full" @click="done">Mark as done – close WO</Button>
                    </div>
                </div>
            </div>

            <!-- header data -->
            <div class="grid gap-3 rounded-xl border p-4 sm:grid-cols-4">
                <label class="grid gap-1 text-sm">
                    Quantity ({{ product.unit }})
                    <DecimalInput number :decimals="4" v-model="form.quantity" :disabled="!can.edit" class="h-9 rounded-md border border-input bg-background px-2" />
                </label>
                <label class="grid gap-1 text-sm">
                    Due date
                    <input v-model="form.due_date" type="date" :disabled="!can.edit" class="h-9 rounded-md border border-input bg-background px-2" />
                </label>
                <label class="grid gap-1 text-sm">
                    Priority
                    <select v-model="form.priority" :disabled="!can.edit" class="h-9 rounded-md border border-input bg-background px-2">
                        <option v-for="(label, key) in priorities" :key="key" :value="Number(key)">{{ label }}</option>
                    </select>
                </label>
                <div class="text-sm">
                    <div>Started: {{ wo.started_quantity }}</div>
                    <div>Done: {{ wo.completed_quantity }}</div>
                </div>
            </div>

            <!-- parts -->
            <div class="overflow-x-auto rounded-xl border">
                <div class="flex items-center justify-between border-b bg-muted px-3 py-2 text-sm">
                    <span class="font-semibold">Parts for {{ fmt(qty) }} {{ product.unit }}</span>
                    <span v-if="shortCount" class="inline-flex items-center gap-1 text-red-600"><TriangleAlert class="size-4" /> {{ shortCount }} part(s) not enough in stock</span>
                    <span v-else class="text-primary">All parts in stock</span>
                </div>
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted/60">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-12 px-2 py-2"></th>
                            <th class="px-3 py-2">Part used (BOM part or substitute)</th>
                            <th class="px-3 py-2" title="Part numbers of the other parts that can be used (substitutes; BOM = the part in the BOM)">Substitute</th>
                            <th class="px-3 py-2">Designator</th>
                            <th class="px-3 py-2 text-right">Per unit</th>
                            <th class="px-3 py-2 text-right">Required</th>
                            <th class="px-3 py-2 text-right" title="Stock minus the parts reserved by other work orders">Free stock</th>
                            <th class="px-3 py-2">Manufacturer</th>
                            <th class="px-3 py-2 text-center">Use</th>
                            <th v-if="can.price" class="px-3 py-2 text-right">Price</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="l in lines"
                            :key="l.id"
                            :class="['border-b', lineState(l.id).is_skipped ? 'bg-muted/50 text-muted-foreground line-through' : lineShort(l) ? 'bg-red-50 dark:bg-red-950/20' : '']"
                        >
                            <td class="px-2 py-1">
                                <img v-if="l.thumb" :src="l.thumb" alt="" loading="lazy" class="size-9 rounded border object-cover" />
                                <div v-else class="size-9 rounded border bg-muted"></div>
                            </td>
                            <td class="px-3 py-1">
                                <select
                                    v-if="can.edit && l.candidates.length > 1"
                                    v-model="lineState(l.id).item_id"
                                    class="h-8 max-w-md rounded border border-input bg-background px-1 text-sm no-underline"
                                >
                                    <option v-for="c in l.candidates" :key="c.id" :value="c.id">
                                        {{ c.is_preferred ? '★ ' : '' }}{{ c.part_number || c.code }} · {{ c.name }} · free {{ c.free }}{{ Number(c.reserved) ? ` (stock ${c.stock})` : '' }}{{ c.is_original ? ' (BOM)' : '' }}{{ c.inactive ? ' – inactive' : '' }}
                                    </option>
                                </select>
                                <div v-else class="font-medium">
                                    <Star v-if="chosen(l)?.is_preferred" class="inline size-3.5 fill-amber-400 text-amber-500" />
                                    {{ l.part_number || l.code }}<CopyText :text="l.part_number" /> · {{ l.name }}
                                </div>
                                <div class="text-[11px] text-muted-foreground">
                                    <template v-if="l.candidates.length > 1 && chosen(l)?.part_number">Part No. {{ chosen(l)?.part_number }}<CopyText :text="chosen(l)?.part_number" /> · </template>
                                    <template v-if="lineState(l.id).item_id !== l.bom_item_id">substitute for {{ l.bom_part_number || l.bom_code }} · </template>
                                    <template v-if="l.candidates.length > 1">{{ l.candidates.length - 1 }} substitute(s) · </template>
                                    {{ l.category }}
                                </div>
                            </td>
                            <td class="px-3 py-1 text-xs">
                                <div v-for="c in l.candidates.filter((x) => x.id !== lineState(l.id).item_id)" :key="c.id" class="whitespace-nowrap">
                                    {{ c.part_number || c.code }}<span v-if="c.is_original" class="text-muted-foreground"> (BOM)</span>
                                </div>
                            </td>
                            <td class="max-w-48 truncate px-3 py-1 text-xs" :title="l.designators ?? ''">{{ l.designators }}</td>
                            <td class="whitespace-nowrap px-3 py-1 text-right">{{ l.quantity_per }} <span class="text-xs text-muted-foreground">{{ l.unit_code }}</span></td>
                            <td class="whitespace-nowrap px-3 py-1 text-right font-medium">{{ fmt(Number(l.quantity_per) * qty) }}</td>
                            <td :class="['whitespace-nowrap px-3 py-1 text-right', lineShort(l) ? 'font-semibold text-red-600' : '']">{{ chosen(l)?.free ?? l.free }}
                                <div v-if="Number(chosen(l)?.reserved ?? l.reserved)" class="text-[11px] font-normal text-muted-foreground" title="Reserved by other work orders">
                                    stock {{ chosen(l)?.stock ?? l.stock }} − reserved {{ chosen(l)?.reserved ?? l.reserved }}
                                </div>
                                <div v-for="sw in l.sub_wos" :key="sw.uuid" class="text-[11px] font-normal">
                                    <Link :href="route('production.wos.show', sw.uuid)" class="text-sky-700 hover:underline" @click.stop>
                                        made by {{ sw.number }} ({{ sw.completed }}/{{ sw.quantity }})
                                    </Link>
                                </div>
                            </td>
                            <td class="px-3 py-1 text-muted-foreground">{{ l.manufacturer }}</td>
                            <td class="px-3 py-1 text-center">
                                <input
                                    v-if="l.is_optional"
                                    type="checkbox"
                                    class="size-4"
                                    :checked="!lineState(l.id).is_skipped"
                                    :disabled="!can.skip"
                                    title="Optional part: untick to leave it out in this work order"
                                    @change="lineState(l.id).is_skipped = !($event.target as HTMLInputElement).checked"
                                />
                                <span v-else class="text-xs text-muted-foreground">required</span>
                            </td>
                            <td v-if="can.price" class="whitespace-nowrap px-3 py-1 text-right text-xs">
                                <template v-if="l.cost_price">{{ l.cost_price }} {{ l.cost_currency }}</template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="editable" class="flex items-center gap-3">
                <Button :disabled="form.processing || !form.isDirty" @click="save">Save</Button>
                <span v-if="form.isDirty" class="text-sm text-amber-700">Unsaved changes</span>
                <InputError :message="Object.values(form.errors)[0]" />
            </div>

            <WoSerials :wo-uuid="wo.uuid" :can-manage="can.serials" />

            <div class="grid gap-4 lg:grid-cols-2">
                <div class="space-y-3 rounded-xl border p-4">
                    <h4 class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Instructions</h4>
                    <p v-if="bomInstructions" class="whitespace-pre-line rounded-md bg-muted/50 p-2 text-sm">{{ bomInstructions }}</p>
                    <label class="block text-xs text-muted-foreground">For this work order</label>
                    <textarea v-if="can.edit" v-model="form.instructions" rows="4" class="w-full rounded-md border border-input bg-background px-2 py-1 text-sm"></textarea>
                    <p v-else class="whitespace-pre-line text-sm">{{ wo.instructions || '—' }}</p>
                </div>
                <div class="space-y-4 rounded-xl border p-4">
                    <Attachments
                        v-for="s in soFiles"
                        :key="s.order"
                        :title="`From Sales – order ${s.order}`"
                        :files="s.files"
                        :file-url="(f: string) => route('sales.orders.files.show', f)"
                        late-label="added during production"
                    />
                    <Attachments title="Files of the product (BOM)" :files="bomFiles" />
                    <Attachments
                        title="Files of this work order"
                        :files="files"
                        :upload-url="can.files ? route('production.wos.files.store', wo.uuid) : null"
                        :remove-url="can.files ? (f: string) => route('production.wos.files.destroy', [wo.uuid, f]) : null"
                    />
                </div>
            </div>

            <div class="rounded-xl border p-4">
                <h4 class="mb-2 text-xs font-medium uppercase tracking-wide text-muted-foreground">History</h4>
                <ul class="space-y-1 text-sm">
                    <li v-for="(e, i) in events" :key="i" class="flex flex-wrap gap-2">
                        <span class="w-36 shrink-0 text-muted-foreground">{{ time(e.created_at) }}</span>
                        <span class="font-medium">{{ eventText[e.event] ?? e.event }}<template v-if="e.stage">: {{ e.stage }}</template></span>
                        <span v-if="e.quantity">{{ e.quantity }} {{ product.unit }}</span>
                        <span v-if="e.note" class="text-muted-foreground">– {{ e.note }}</span>
                        <span class="text-muted-foreground">· {{ e.user }}</span>
                    </li>
                </ul>
            </div>
        </div>
        <Dialog :open="orderOpen" @update:open="(v: boolean) => (orderOpen = v)">
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Order parts</DialogTitle>
                    <DialogDescription>This work order is linked with others. The parts of the ticked work orders go to Purchase (Production Deficit).</DialogDescription>
                </DialogHeader>
                <div class="space-y-1">
                    <label class="flex cursor-pointer items-center gap-2 rounded-md border px-3 py-2 text-sm">
                        <input v-model="orderPick[wo.uuid]" type="checkbox" class="size-4" />
                        <span class="font-mono text-xs">{{ wo.number }}</span> {{ product.part_number || product.name }} × {{ wo.quantity }}
                        <span class="text-xs text-muted-foreground">(this WO)</span>
                    </label>
                    <label v-for="w in linkedDrafts" :key="w.uuid" class="flex cursor-pointer items-center gap-2 rounded-md border px-3 py-2 text-sm">
                        <input v-model="orderPick[w.uuid]" type="checkbox" class="size-4" />
                        <span v-if="!w.is_top" class="text-muted-foreground">↳</span>
                        <span class="font-mono text-xs">{{ w.number }}</span> {{ w.part_number || w.name }} × {{ w.quantity }}
                    </label>
                </div>
                <DialogFooter>
                    <Button variant="ghost" @click="orderOpen = false">Cancel</Button>
                    <Button :disabled="!orderCount" @click="confirmOrder"><ShoppingCart /> Order parts ({{ orderCount }} WO)</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
