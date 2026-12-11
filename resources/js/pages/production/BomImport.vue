<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import ItemPicker, { type PickedItem } from '@/components/production/ItemPicker.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import ProductionTabs from '@/layouts/production/ProductionTabs.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft, CheckCircle2, CircleAlert, FileUp, LoaderCircle, X } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface Matched {
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    status: string;
    manufacturer: string | null;
    unit_code: string;
    category?: string | null;
}
interface Sub {
    part_number: string;
    name: string;
    manufacturer: string;
    item: Matched | null;
    use: boolean;
}
interface Line {
    sr: string;
    part_number: string;
    name: string;
    manufacturer: string;
    designators: string;
    quantity: string;
    uom: string;
    is_optional: boolean;
    item: Matched | null;
    hint: { deleted: string | null; similar: Matched[]; choose?: string } | null; // choose = several items with this part number
    substitutes: Sub[];
    skip: boolean;
}

const props = defineProps<{
    product: { uuid: string; code: string; name: string; part_number: string | null };
    current: { id: number; revision: string } | null;
    openWos: number;
    currentLines: number;
}>();

const breadcrumbs = [
    { title: 'Production', href: '/production' },
    { title: props.product.name, href: `/production/boms/${props.product.uuid}` },
    { title: 'Import', href: `/production/boms/${props.product.uuid}/import` },
];

const lines = ref<Line[] | null>(null);
const fileName = ref('');
const loading = ref(false);
const error = ref<string | null>(null);
const revision = ref(props.current?.revision ?? 'A');
const saving = ref(false);
const saveError = ref<string | null>(null);

function xsrf(): string {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}
async function upload(e: Event) {
    const file = (e.target as HTMLInputElement).files?.[0];
    if (!file) return;
    loading.value = true;
    error.value = null;
    const body = new FormData();
    body.append('file', file);
    try {
        const res = await fetch(route('production.boms.import.preview', props.product.uuid), {
            method: 'POST',
            body,
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf() },
        });
        const data = await res.json();
        if (!res.ok) throw new Error(data.message ?? `Upload failed (${res.status})`);
        lines.value = (data.preview as Omit<Line, 'skip'>[]).map((l) => ({
            ...l,
            skip: false,
            substitutes: l.substitutes.map((s) => ({ ...s, use: !!s.item })),
        }));
        fileName.value = data.fileName;
    } catch (err) {
        error.value = (err as Error).message;
    } finally {
        loading.value = false;
        (e.target as HTMLInputElement).value = '';
    }
}

const matched = computed(() => lines.value?.filter((l) => l.item).length ?? 0);
const missing = computed(() => lines.value?.filter((l) => !l.item && !l.skip).length ?? 0);
const subsMissing = computed(() => lines.value?.reduce((n, l) => n + l.substitutes.filter((s) => !s.item).length, 0) ?? 0);

function pick(l: Line, i: PickedItem) {
    l.item = { uuid: i.uuid, code: i.code, name: i.name, part_number: i.part_number, status: i.status, manufacturer: i.manufacturer, unit_code: i.unit_code };
}

function save() {
    if (!lines.value) return;
    saving.value = true;
    saveError.value = null;
    router.post(
        route('production.boms.import.store', props.product.uuid),
        {
            revision: revision.value,
            lines: lines.value
                .filter((l) => l.item && !l.skip)
                .map((l) => ({
                    item_uuid: l.item!.uuid,
                    designators: l.designators,
                    quantity: l.quantity,
                    is_optional: l.is_optional,
                    substitutes: l.substitutes.filter((s) => s.item && s.use).map((s) => s.item!.uuid),
                })),
        },
        {
            onError: (errs) => (saveError.value = Object.values(errs)[0] ?? 'Import failed'),
            onFinish: () => (saving.value = false),
        },
    );
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="`Import BOM – ${product.name}`" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><ProductionTabs /></div>

            <div class="space-y-2 rounded-xl border p-4">
                <Link :href="route('production.boms.show', product.uuid)" class="inline-flex items-center gap-1 text-xs text-muted-foreground hover:underline">
                    <ArrowLeft class="size-3" /> {{ product.name }}
                </Link>
                <h2 class="text-xl font-semibold">Import BOM – {{ product.name }}</h2>
                <p class="text-sm text-muted-foreground">
                    CSV export of the old system (columns part_number, default_quantity, reference_designator, is_optional, is_substitute, substitute_for…).
                    Parts are matched with Inventory by part number; substitute rows become substitutes in Inventory.
                </p>
                <label class="inline-flex cursor-pointer items-center gap-2 rounded-md border bg-background px-3 py-2 text-sm hover:bg-muted">
                    <LoaderCircle v-if="loading" class="size-4 animate-spin" /><FileUp v-else class="size-4" />
                    {{ lines ? 'Choose another file' : 'Choose CSV file' }}
                    <input type="file" accept=".csv,.txt" class="hidden" @change="upload" />
                </label>
                <span v-if="fileName" class="ml-2 text-sm">{{ fileName }}</span>
                <InputError :message="error ?? undefined" />
            </div>

            <template v-if="lines">
                <div class="flex flex-wrap gap-4 rounded-xl border p-3 text-sm">
                    <span class="text-primary">{{ matched }} of {{ lines.length }} parts found in Inventory</span>
                    <span v-if="missing" class="text-red-600">{{ missing }} not found – choose the item or skip the line</span>
                    <span v-if="subsMissing" class="text-amber-700">{{ subsMissing }} substitute(s) not in Inventory – they are left out</span>
                </div>

                <div class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-muted">
                            <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                <th class="px-2 py-2">#</th>
                                <th class="px-3 py-2">In the file</th>
                                <th class="px-3 py-2">Inventory item</th>
                                <th class="px-3 py-2">Designators</th>
                                <th class="px-3 py-2 text-right">Qty</th>
                                <th class="px-3 py-2 text-center">Optional</th>
                                <th class="px-3 py-2">Substitutes</th>
                                <th class="px-2 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="(l, i) in lines"
                                :key="i"
                                :class="[
                                    'border-b align-top',
                                    l.skip
                                        ? 'bg-muted/50 text-muted-foreground line-through'
                                        : !l.item
                                          ? l.hint?.choose
                                              ? 'bg-amber-50 dark:bg-amber-950/20'
                                              : 'bg-red-50 dark:bg-red-950/20'
                                          : '',
                                ]"
                            >
                                <td class="px-2 py-1.5">{{ l.sr }}</td>
                                <td class="px-3 py-1.5">
                                    <div class="font-medium">{{ l.part_number }}</div>
                                    <div class="text-xs text-muted-foreground">{{ l.name }} · {{ l.manufacturer }}</div>
                                </td>
                                <td class="min-w-72 px-3 py-1.5">
                                    <div v-if="l.item" class="flex items-start gap-1">
                                        <CheckCircle2 class="mt-0.5 size-4 shrink-0 text-primary" />
                                        <div>
                                            <span class="font-mono text-xs">{{ l.item.code }}</span> · {{ l.item.name }}
                                            <span v-if="l.item.status === 'inactive'" class="text-xs text-amber-700">(inactive)</span>
                                        </div>
                                        <button v-if="!l.skip" type="button" class="ml-auto text-muted-foreground hover:text-foreground" title="Choose another item" @click="l.item = null">
                                            <X class="size-4" />
                                        </button>
                                    </div>
                                    <div v-else-if="!l.skip" class="space-y-1">
                                        <div v-if="l.hint?.choose" class="flex items-center gap-1 text-xs font-medium text-amber-700 dark:text-amber-400">
                                            <CircleAlert class="size-3.5" /> choose the item: {{ l.hint.choose }}
                                        </div>
                                        <div v-else class="flex items-center gap-1 text-xs text-red-600">
                                            <CircleAlert class="size-3.5" /> not found
                                            <span v-if="l.hint?.deleted" class="text-muted-foreground">(item {{ l.hint.deleted }} with this part number was deleted)</span>
                                        </div>
                                        <div v-if="l.hint?.similar.length" class="space-y-0.5">
                                            <div class="text-[11px] text-muted-foreground">{{ l.hint.choose ? 'Items with this part number:' : 'Similar part numbers:' }}</div>
                                            <button
                                                v-for="s in l.hint.similar"
                                                :key="s.uuid"
                                                type="button"
                                                class="block w-full rounded border border-dashed px-2 py-0.5 text-left text-xs hover:bg-muted"
                                                @click="l.item = s"
                                            >
                                                use <b>{{ s.part_number }}</b> · {{ s.name }}
                                                <span v-if="l.hint.choose" class="text-muted-foreground"
                                                    >· <span class="font-mono">{{ s.code }}</span> · {{ s.manufacturer || 'no manufacturer' }}{{ s.category ? ` · ${s.category}` : '' }}</span
                                                >
                                            </button>
                                        </div>
                                        <ItemPicker :placeholder="`Find item for ${l.part_number}…`" @pick="(it: PickedItem) => pick(l, it)" />
                                    </div>
                                </td>
                                <td class="max-w-56 px-3 py-1.5 text-xs">{{ l.designators }}</td>
                                <td class="whitespace-nowrap px-3 py-1.5 text-right">{{ l.quantity }} <span class="text-xs text-muted-foreground">{{ l.uom }}</span></td>
                                <td class="px-3 py-1.5 text-center"><input v-model="l.is_optional" type="checkbox" class="size-4" :disabled="l.skip" /></td>
                                <td class="px-3 py-1.5 text-xs">
                                    <label v-for="(s, j) in l.substitutes" :key="j" class="flex items-center gap-1" :class="s.item ? '' : 'text-muted-foreground'">
                                        <input v-model="s.use" type="checkbox" class="size-3.5" :disabled="!s.item || l.skip" />
                                        {{ s.part_number }} <span v-if="!s.item">(not in Inventory)</span>
                                    </label>
                                </td>
                                <td class="px-2 py-1.5">
                                    <label class="flex items-center gap-1 text-xs"><input v-model="l.skip" type="checkbox" class="size-3.5" /> skip</label>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="space-y-3 rounded-xl border p-4">
                    <div class="flex flex-wrap items-center gap-4 text-sm">
                        <span v-if="current">Parts go into revision <b>{{ current.revision }}</b> (now empty).</span>
                        <label v-else class="flex items-center gap-2">
                            First revision <input v-model="revision" class="h-8 w-20 rounded border border-input bg-background px-2" />
                        </label>
                    </div>
                    <p v-if="current && openWos" class="text-xs text-amber-700">
                        {{ openWos }} work order(s) not started yet use revision {{ current.revision }} and will follow the new parts list.
                    </p>
                    <div class="flex items-center gap-3">
                        <Button :disabled="saving || missing > 0" @click="save">Import {{ lines.filter((l) => l.item && !l.skip).length }} parts</Button>
                        <span v-if="missing" class="text-sm text-red-600">Choose or skip the parts not found first.</span>
                        <InputError :message="saveError ?? undefined" />
                    </div>
                </div>
            </template>
        </div>
    </AppLayout>
</template>
