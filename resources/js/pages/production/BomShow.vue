<script setup lang="ts">
import DecimalInput from '@/components/erp/DecimalInput.vue';
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import Attachments from '@/components/production/Attachments.vue';
import SerialSettings from '@/components/production/SerialSettings.vue';
import SubstitutesDialog from '@/components/production/SubstitutesDialog.vue';
import WoPlanner from '@/components/production/WoPlanner.vue';
import ItemPicker, { type PickedItem } from '@/components/production/ItemPicker.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import ProductionTabs from '@/layouts/production/ProductionTabs.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowLeft, ArrowLeftRight, ArrowUp, ClipboardPlus, CopyPlus, FileDown, FileUp, FlaskConical, ImageOff, Pencil, RadioTower, Replace, Search, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface Line {
    id: number | null;
    designators: string | null;
    quantity: string;
    is_optional: boolean;
    note: string | null;
    item_uuid: string;
    code: string;
    part_number: string | null;
    name: string;
    unit_code: string;
    status: string;
    cost_price: string | null;
    cost_status?: string | null;
    cost_currency: string | null;
    manufacturer: string | null;
    category: string | null;
    stock: string;
    reserved?: string; // by work orders (parts ordered)
    free?: string;
    thumb: string | null;
    replaced?: string | null; // part shown before a replacement in this edit
}
interface Revision {
    id: number;
    revision: string;
    is_current: boolean;
    note: string | null;
    version: number;
    created_at: string;
    created_by: string | null;
}

const props = defineProps<{
    product: {
        uuid: string;
        code: string;
        name: string;
        part_number: string | null;
        category: string | null;
        status: string;
        image: string | null;
        serial: { tracking: boolean; source: string; prefix: string | null; digits: number | null; count: number };
    };
    bom: { uuid: string; is_eol: boolean; instructions: string | null; version: number; requires_rnd_approval: boolean; aster_send: boolean } | null;
    revisions: Revision[];
    revisionId: number;
    lines: Line[];
    subs: Record<number, { uuid: string; code: string; part_number: string | null; name: string; stock: string; reserved: string; free: string; inactive: boolean; is_original: boolean; rank: number }[]>;
    files: { uuid: string; name: string; mime: string; size: number }[];
    workOrders: { uuid: string; number: string; status: string; quantity: string; completed_quantity: string; created_at: string; revision: string }[];
    can: { edit: boolean; price: boolean; createWo: boolean; import: boolean; rndFlag: boolean };
    currentEmpty: boolean;
}>();

const breadcrumbs = [
    { title: 'Production', href: '/production' },
    { title: props.product.name, href: `/production/boms/${props.product.uuid}` },
];

const revision = computed(() => props.revisions.find((r) => r.id === props.revisionId) ?? null);
const editing = ref(false);
const form = useForm({ version: 0, lines: [] as Line[] });
function startEdit() {
    form.defaults({ version: revision.value?.version ?? 0, lines: props.lines.map((l) => ({ ...l })) });
    form.reset();
    form.clearErrors();
    replacing.value = null;
    editing.value = true;
}
watch(
    () => [props.revisionId, revision.value?.version],
    () => (editing.value = false),
);
function addItem(i: PickedItem) {
    form.lines.push({
        id: null, designators: '', quantity: '1', is_optional: false, note: null, item_uuid: i.uuid, code: i.code, part_number: i.part_number,
        name: i.name, unit_code: i.unit_code, status: i.status, cost_price: null, cost_currency: null, manufacturer: i.manufacturer, category: i.category,
        stock: '', thumb: null,
    });
}
function move(i: number, d: -1 | 1) {
    const j = i + d;
    if (j < 0 || j >= form.lines.length) return;
    [form.lines[i], form.lines[j]] = [form.lines[j], form.lines[i]];
}
function save() {
    form.transform((d) => ({
        version: d.version,
        lines: d.lines.map((l) => ({ id: l.id, item_uuid: l.item_uuid, designators: l.designators, quantity: l.quantity, is_optional: l.is_optional, note: l.note })),
    })).put(route('production.boms.lines', [props.product.uuid, props.revisionId]), { preserveScroll: true, onSuccess: () => (editing.value = false) });
}

function createBom() {
    const rev = prompt('First revision name', 'A');
    if (rev) router.post(route('production.boms.store', props.product.uuid), { revision: rev }, { preserveScroll: true });
}
function newRevision() {
    const next = revision.value ? String.fromCharCode(revision.value.revision.toUpperCase().charCodeAt(0) + 1) : 'A';
    const rev = prompt(`New revision (copy of ${revision.value?.revision}). It becomes the current one; running work orders keep their revision.`, next);
    if (rev) router.post(route('production.boms.revision', [props.product.uuid, props.revisionId]), { revision: rev });
}
function setCurrent() {
    if (confirm(`Make revision ${revision.value?.revision} the current one (used by new work orders)?`)) {
        router.post(route('production.boms.current', [props.product.uuid, props.revisionId]), {}, { preserveScroll: true });
    }
}
function showRevision(id: number) {
    router.get(route('production.boms.show', props.product.uuid), { revision: id }, { preserveScroll: true });
}

const bomForm = useForm({ version: props.bom?.version ?? 0, is_eol: props.bom?.is_eol ?? false, instructions: props.bom?.instructions ?? '' });
watch(
    () => props.bom?.version,
    () => {
        bomForm.defaults({ version: props.bom?.version ?? 0, is_eol: props.bom?.is_eol ?? false, instructions: props.bom?.instructions ?? '' });
        bomForm.reset();
    },
);
const saveBom = () => bomForm.put(route('production.boms.update', props.product.uuid), { preserveScroll: true });
function toggleEol() {
    bomForm.is_eol = !bomForm.is_eol;
    saveBom();
}

// --- new work order ---
function toggleRnd(e: Event) {
    const on = (e.target as HTMLInputElement).checked;
    if (!confirm(on ? 'Work orders of this product will need R & D approval before the parts are ordered. Continue?' : 'Remove the R & D approval requirement?')) {
        (e.target as HTMLInputElement).checked = !on;
        return;
    }
    router.put(route('rnd.flag', props.bom!.uuid), { requires: on }, { preserveScroll: true });
}
function toggleAster(e: Event) {
    const on = (e.target as HTMLInputElement).checked;
    router.put(route('production.boms.aster', props.bom!.uuid), { send: on }, { preserveScroll: true });
}
const woOpen = ref(false);
const woForm = useForm({ item_uuid: props.product.uuid, quantity: '', due_date: '', priority: 0, instructions: '', subs: {} as Record<number, string> });
const createWo = () => woForm.post(route('production.wos.store'));

const rows = computed(() => (editing.value ? form.lines : props.lines));

// search in the list of parts (part no., name, code, designator, manufacturer, category, note)
const search = ref('');
const shown = computed(() => {
    const words = search.value.toLowerCase().split(/\s+/).filter(Boolean);
    const all = rows.value.map((l, i) => ({ l, i }));
    if (!words.length) return all;
    return all.filter(({ l }) => {
        const text = [l.part_number, l.name, l.code, l.designators, l.manufacturer, l.category, l.note, ...subsOf(l).map((s) => s.part_number || s.code)]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();
        return words.every((w) => text.includes(w));
    });
});

// substitutes of a BOM part (dialog); the list in the BOM is reloaded after a change
const subsLine = ref<number | null>(null);
const reloadSubs = () => router.reload({ only: ['subs'] });
const subsOf = (l: Line) => (l.id ? (props.subs[l.id] ?? []) : []);

// replace the part of a line by another item (quantity, designators, optional and note stay)
const replacing = ref<number | null>(null);
function replaceItem(i: number, it: PickedItem) {
    const l = form.lines[i];
    if (!l) return;
    if (it.uuid !== l.item_uuid) {
        const before = l.replaced ?? `${l.part_number || l.code} · ${l.name}`;
        Object.assign(l, {
            item_uuid: it.uuid, code: it.code, part_number: it.part_number, name: it.name, unit_code: it.unit_code, status: it.status,
            manufacturer: it.manufacturer, category: it.category, cost_price: null, cost_currency: null, stock: '', thumb: null, replaced: before,
        });
    }
    replacing.value = null;
}
const totalParts = computed(() => props.lines.filter((l) => !l.is_optional).reduce((s, l) => s + Number(l.quantity), 0));
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="`BOM ${product.name}`" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><ProductionTabs /></div>

            <div class="flex flex-wrap items-start gap-4 rounded-xl border p-4">
                <div class="flex size-40 shrink-0 items-center justify-center overflow-hidden rounded-lg border bg-white">
                    <img v-if="product.image" :src="product.image" :alt="product.name" class="size-full object-contain" />
                    <ImageOff v-else class="size-8 text-muted-foreground" />
                </div>
                <div class="min-w-0 flex-1 space-y-1">
                    <Link :href="route('production.boms.index')" class="inline-flex items-center gap-1 text-xs text-muted-foreground hover:underline">
                        <ArrowLeft class="size-3" /> BOM list
                    </Link>
                    <h2 class="text-xl font-semibold">
                        {{ product.name }}
                        <span v-if="bom?.is_eol" class="ml-1 rounded bg-muted-foreground px-1.5 text-xs font-semibold text-white">EOL</span>
                    </h2>
                    <label v-if="bom && (can.rndFlag || bom.requires_rnd_approval)" class="inline-flex cursor-pointer items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            class="size-4 accent-[#57ace9]"
                            :checked="bom.requires_rnd_approval"
                            :disabled="!can.rndFlag"
                            @change="toggleRnd"
                        />
                        <FlaskConical class="size-4 text-[#57ace9]" /> Requires R &amp; D approval before production
                    </label>
                    <label v-if="bom && (can.edit || bom.aster_send)" class="ml-4 inline-flex cursor-pointer items-center gap-2 text-sm" title="Work orders of this product are sent to Aster Data while in production">
                        <input type="checkbox" class="size-4 accent-green-600" :checked="bom.aster_send" :disabled="!can.edit" @change="toggleAster" />
                        <RadioTower class="size-4 text-green-600" /> Aster Data send enable
                    </label>
                    <div class="text-sm text-muted-foreground"><span class="font-mono">{{ product.code }}</span> · {{ product.part_number || 'no part number' }}<CopyText :text="product.part_number" /> · {{ product.category }}</div>
                    <div v-if="revisions.length" class="flex flex-wrap items-center gap-1 pt-2 text-sm">
                        <span class="text-muted-foreground">Revision:</span>
                        <button
                            v-for="r in revisions"
                            :key="r.id"
                            type="button"
                            :class="['rounded-md border px-2 py-0.5', r.id === revisionId ? 'border-primary bg-primary text-primary-foreground' : 'hover:bg-muted']"
                            :title="`${r.note ?? ''} ${date(r.created_at)} ${r.created_by ?? ''}`"
                            @click="showRevision(r.id)"
                        >
                            {{ r.revision }}<span v-if="r.is_current" class="ml-1 text-[10px]">current</span>
                        </button>
                    </div>
                    <div v-if="revisions.length" class="text-sm text-muted-foreground">{{ lines.length }} lines · {{ totalParts }} parts per product (without optional)</div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button v-if="can.createWo && revision?.is_current && lines.length && !bom?.is_eol" variant="secondary" @click="woOpen = !woOpen">
                        <ClipboardPlus /> Create WO
                    </Button>
                    <template v-if="can.edit && bom">
                        <Button v-if="!editing" variant="outline" @click="startEdit"><Pencil /> Edit BOM</Button>
                        <Button variant="outline" @click="newRevision"><CopyPlus /> New revision</Button>
                        <Button v-if="revision && !revision.is_current" variant="outline" @click="setCurrent">Make current</Button>
                        <Button variant="ghost" @click="toggleEol">{{ bom.is_eol ? 'Not EOL' : 'Mark as EOL' }}</Button>
                    </template>
                    <Button v-if="can.edit && !bom" @click="createBom">Create BOM</Button>
                    <Button v-if="can.import && currentEmpty" variant="outline" as-child title="Import the parts list from CSV">
                        <Link :href="route('production.boms.import', product.uuid)"><FileUp /> Import</Link>
                    </Button>
                    <Button v-else-if="can.import" variant="outline" disabled title="The BOM has parts. Remove all parts of the current revision to import a CSV again.">
                        <FileUp /> Import
                    </Button>
                    <Button v-if="revisionId" variant="outline" as-child title="CSV with substitutes – can be imported again">
                        <a :href="route('production.boms.export', product.uuid) + `?revision=${revisionId}`"><FileDown /> Export CSV</a>
                    </Button>
                    <Button v-if="revisionId" variant="outline" as-child title="Formatted BOM for an assembly quotation (before a work order), with the substitutes">
                        <a :href="route('production.boms.export-xlsx', product.uuid) + `?revision=${revisionId}`"><FileDown /> Export XLSX</a>
                    </Button>
                </div>
            </div>

            <form v-if="woOpen" class="grid gap-3 rounded-xl border border-primary/40 bg-accent/30 p-4 md:grid-cols-[1fr_1fr_auto]" @submit.prevent="createWo">
                <!-- quantity of the product and of the linked sub-assembly WOs -->
                <WoPlanner
                    v-model:quantity="woForm.quantity"
                    v-model:subs="woForm.subs"
                    class="md:col-span-3"
                    :item-uuid="product.uuid"
                    :product-name="product.part_number || product.name"
                    unit=""
                    quantity-editable
                />
                <label class="grid gap-1 text-sm">Due date (optional) <input v-model="woForm.due_date" type="date" class="h-9 rounded-md border border-input bg-background px-2" /></label>
                <label class="grid gap-1 text-sm">
                    Priority
                    <select v-model="woForm.priority" class="h-9 rounded-md border border-input bg-background px-2">
                        <option :value="0">Normal</option>
                        <option :value="1">Urgent</option>
                        <option :value="2">Super urgent</option>
                    </select>
                </label>
                <div class="flex items-end"><Button type="submit" :disabled="woForm.processing || !Number(woForm.quantity)">
                        {{ Object.keys(woForm.subs).length ? `Create ${Object.keys(woForm.subs).length + 1} work orders` : 'Create work order' }}
                    </Button></div>
                <InputError class="md:col-span-3" :message="woForm.errors.item_uuid || woForm.errors.quantity || (woForm.errors as Record<string, string>).subs" />
            </form>

            <div v-if="!bom" class="rounded-xl border px-3 py-8 text-center text-muted-foreground">This product has no BOM yet.</div>

            <template v-else>
                <div v-if="rows.length" class="flex flex-wrap items-center gap-2">
                    <div class="relative min-w-56 flex-1 sm:max-w-md">
                        <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                        <input
                            v-model="search"
                            type="search"
                            placeholder="Search in this BOM: part no., name, code, designator, manufacturer…"
                            class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                        />
                    </div>
                    <span v-if="search" class="text-xs text-muted-foreground">{{ shown.length }} of {{ rows.length }} line(s)</span>
                </div>
                <div class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-muted">
                            <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                <th class="w-8 px-2 py-2">#</th>
                                <th class="w-12 px-2 py-2">Photo</th>
                                <th class="px-3 py-2">Part No.</th>
                                <th class="px-3 py-2">Name</th>
                                <th class="px-3 py-2" title="Part numbers of the substitutes, in the order of this BOM (green – free stock)">Substitute</th>
                                <th class="px-3 py-2">Designator</th>
                                <th class="px-3 py-2 text-right">Qty</th>
                                <th class="px-3 py-2">Manufacturer</th>
                                <th class="px-3 py-2">Category</th>
                                <th class="px-3 py-2 text-center">Optional</th>
                                <th v-if="!editing" class="px-3 py-2 text-right">Stock</th>
                                <th v-if="can.price && !editing" class="px-3 py-2 text-right">Price</th>
                                <th v-if="editing" class="px-2 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="{ l, i } in shown" :key="`${l.id ?? 'n'}-${i}`" :class="['border-b', l.replaced ? 'bg-amber-50 dark:bg-amber-950/30' : l.is_optional ? 'bg-muted/40' : '']">
                                <td class="px-2 py-1 text-muted-foreground">{{ i + 1 }}</td>
                                <td class="px-2 py-1">
                                    <img v-if="l.thumb" :src="l.thumb" alt="" loading="lazy" class="size-9 rounded border object-cover" />
                                    <div v-else class="size-9 rounded border bg-muted"></div>
                                </td>
                                <td :class="['px-3 py-1', editing && replacing === i ? 'min-w-80' : 'whitespace-nowrap']">
                                    <template v-if="editing && replacing === i">
                                        <ItemPicker placeholder="Replace with: type part no., code, name…" autofocus @pick="(it: PickedItem) => replaceItem(i, it)" />
                                        <button type="button" class="mt-0.5 text-xs text-muted-foreground hover:underline" @click="replacing = null">cancel</button>
                                    </template>
                                    <template v-else>
                                        {{ l.part_number || '—' }}<CopyText :text="l.part_number" />
                                        <button
                                            v-if="editing"
                                            type="button"
                                            class="ml-1 inline-flex align-middle text-muted-foreground hover:text-primary"
                                            title="Replace this part by another item"
                                            @click="replacing = i"
                                        >
                                            <Replace class="size-4" />
                                        </button>
                                        <button
                                            v-if="editing"
                                            type="button"
                                            class="ml-1 inline-flex align-middle text-muted-foreground hover:text-primary disabled:cursor-not-allowed disabled:opacity-30"
                                            :disabled="!l.id || !!l.replaced"
                                            :title="l.id && !l.replaced ? 'Substitutes: add, direction, order in this BOM' : 'Save the BOM first, then add substitutes'"
                                            @click="l.id && (subsLine = l.id)"
                                        >
                                            <ArrowLeftRight class="size-4" />
                                        </button>
                                        <div v-if="l.replaced" class="text-[11px] text-amber-700 dark:text-amber-400">replaces {{ l.replaced }}</div>
                                    </template>
                                </td>
                                <td class="px-3 py-1">
                                    <span :class="l.status === 'inactive' ? 'line-through' : ''">{{ l.name }}</span>
                                    <div class="font-mono text-[11px] text-muted-foreground">{{ l.code }}</div>
                                </td>
                                <td class="px-3 py-1">
                                    <component
                                        :is="can.edit && l.id && !l.replaced ? 'button' : 'div'"
                                        v-if="subsOf(l).length > 1 && !l.replaced"
                                        type="button"
                                        class="flex flex-col items-start gap-0.5 text-left text-xs"
                                        :title="can.edit ? 'Substitutes and their order in this BOM' : 'Order of preference in this BOM'"
                                        @click="can.edit && l.id && (subsLine = l.id)"
                                    >
                                        <span
                                            v-for="s in subsOf(l).filter((x) => !x.is_original)"
                                            :key="s.uuid"
                                            :class="['rounded px-1', s.is_original ? 'bg-muted' : Number(s.free) > 0 ? 'bg-green-100 text-green-800 dark:bg-green-950/40 dark:text-green-300' : 'bg-red-50 text-red-700 dark:bg-red-950/30 dark:text-red-300']"
                                            :title="`${s.rank}. ${s.part_number || s.code} – ${s.name}, free ${s.free} (stock ${s.stock}, reserved ${s.reserved})${s.is_original ? ' (BOM part)' : ''}`"
                                        >
                                            {{ s.part_number || s.code }}
                                        </span>
                                    </component>
                                </td>
                                <td class="px-3 py-1">
                                    <input v-if="editing" v-model="l.designators" class="h-8 w-40 rounded border border-input bg-background px-2 text-xs" placeholder="R1, R2…" />
                                    <span v-else class="text-xs">{{ l.designators }}</span>
                                </td>
                                <td class="whitespace-nowrap px-3 py-1 text-right">
                                    <DecimalInput number :decimals="4" v-if="editing" v-model="l.quantity" class="h-8 w-20 rounded border border-input bg-background px-2 text-right" />
                                    <template v-else>{{ l.quantity }}</template>
                                    <span class="text-xs text-muted-foreground"> {{ l.unit_code }}</span>
                                </td>
                                <td class="px-3 py-1 text-muted-foreground">{{ l.manufacturer }}</td>
                                <td class="px-3 py-1 text-muted-foreground">{{ l.category }}</td>
                                <td class="px-3 py-1 text-center">
                                    <input v-if="editing" v-model="l.is_optional" type="checkbox" class="size-4" />
                                    <span v-else-if="l.is_optional" class="rounded bg-amber-100 px-1.5 text-xs text-amber-800">optional</span>
                                </td>
                                <td v-if="!editing" class="whitespace-nowrap px-3 py-1 text-right">
                                    {{ l.stock }}
                                    <div v-if="Number(l.reserved)" class="text-[11px] text-muted-foreground" title="Reserved by work orders (parts ordered, not taken yet)">
                                        reserved {{ l.reserved }} · free <span :class="Number(l.free) < 0 ? 'text-red-600' : ''">{{ l.free }}</span>
                                    </div>
                                </td>
                                <td v-if="can.price && !editing" class="whitespace-nowrap px-3 py-1 text-right">
                                    <span v-if="l.cost_price" :class="l.cost_status === 'unverified' ? 'text-muted-foreground/70' : ''">{{ l.cost_price }} {{ l.cost_currency }}</span>
                                </td>
                                <td v-if="editing" class="whitespace-nowrap px-2 py-1">
                                    <button type="button" class="text-muted-foreground hover:text-foreground" @click="move(i, -1)"><ArrowUp class="size-4" /></button>
                                    <button type="button" class="text-muted-foreground hover:text-foreground" @click="move(i, 1)"><ArrowDown class="size-4" /></button>
                                    <button type="button" class="text-muted-foreground hover:text-red-600" @click="form.lines.splice(i, 1)"><X class="size-4" /></button>
                                </td>
                            </tr>
                            <tr v-if="rows.length && !shown.length">
                                <td colspan="13" class="px-3 py-6 text-center text-muted-foreground">No part matches "{{ search }}".</td>
                            </tr>
                            <tr v-if="!rows.length">
                                <td colspan="13" class="px-3 py-6 text-center text-muted-foreground">No parts yet{{ can.edit ? ' – click "Edit BOM"' : '' }}.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <p v-if="Object.keys(subs).length" class="text-xs text-muted-foreground">
                    Substitute = part numbers of the substitutes in the order of this BOM (green – free stock, red – none; point at one for stock and reserved;
                    click to change them with <ArrowLeftRight class="inline size-3" />). A new work order takes the first one that has enough free stock for the whole
                    quantity, or the first one when none has enough.
                </p>
                <SubstitutesDialog :line-id="subsLine" :can-edit="can.edit" @close="subsLine = null" @changed="reloadSubs" />

                <div v-if="editing" class="space-y-3 rounded-xl border border-primary/40 p-4">
                    <ItemPicker placeholder="Add part: search code, name, part no., value…" @pick="addItem" />
                    <InputError :message="Object.values(form.errors)[0]" />
                    <div class="flex gap-2">
                        <Button :disabled="form.processing" @click="save">Save revision {{ revision?.revision }}</Button>
                        <Button variant="ghost" @click="editing = false">Cancel</Button>
                        <span class="self-center text-xs text-muted-foreground">Work orders not started yet follow the change; their substitutes stay.</span>
                    </div>
                </div>

                <div class="grid gap-4 lg:grid-cols-2">
                    <div class="space-y-2 rounded-xl border p-4">
                        <h4 class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Instructions (for every work order)</h4>
                        <textarea
                            v-if="can.edit"
                            v-model="bomForm.instructions"
                            rows="6"
                            class="w-full rounded-md border border-input bg-background px-2 py-1 text-sm"
                        ></textarea>
                        <p v-else class="whitespace-pre-line text-sm">{{ bom.instructions || '—' }}</p>
                        <Button v-if="can.edit" size="sm" :disabled="bomForm.processing || !bomForm.isDirty" @click="saveBom">Save instructions</Button>
                    </div>
                    <div class="space-y-4 rounded-xl border p-4">
                        <SerialSettings :product-uuid="product.uuid" :serial="product.serial" :can-edit="can.edit" />
                        <Attachments
                            title="Files (for every work order)"
                            :files="files"
                            :upload-url="can.edit ? route('production.boms.files.store', product.uuid) : null"
                            :remove-url="can.edit ? (f: string) => route('production.boms.files.destroy', [product.uuid, f]) : null"
                        />
                        <div>
                            <h4 class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Work orders</h4>
                            <ul v-if="workOrders.length" class="divide-y rounded-lg border text-sm">
                                <li v-for="w in workOrders" :key="w.uuid" class="flex justify-between px-3 py-1.5">
                                    <Link :href="route('production.wos.show', w.uuid)" class="text-primary hover:underline">{{ w.number }}</Link>
                                    <span class="text-muted-foreground">rev {{ w.revision }} · {{ w.status }} · {{ w.completed_quantity }}/{{ w.quantity }} · {{ date(w.created_at) }}</span>
                                </li>
                            </ul>
                            <p v-else class="text-xs text-muted-foreground">None yet.</p>
                        </div>
                    </div>
                </div>
            </template>
        </div>
    </AppLayout>
</template>
