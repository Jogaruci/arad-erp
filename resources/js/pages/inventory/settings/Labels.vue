<script setup lang="ts">
import { toolbarSelectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/inventory/SettingsLayout.vue';
import { getJson, sendJson } from '@/lib/api';
import { Head, router } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, Plus, QrCode, X } from 'lucide-vue-next';
import { computed, nextTick, onMounted, ref, watch } from 'vue';

interface Category {
    id: number;
    name: string;
    parent_id: number | null;
    depth: number;
    section: string;
    has_own: boolean;
}
type Token = { t: 'field' | 'attr'; k: string } | { t: 'text'; v: string };
interface CatalogEntry {
    t: 'field' | 'attr';
    k: string;
    label: string;
}
interface Layout {
    lines: Token[][];
    own: boolean;
    inherited_from: string | null;
    catalog: CatalogEntry[];
    samples: { uuid: string; code: string; name: string }[];
}

const props = defineProps<{ categories: Category[] }>();

const breadcrumbs = [
    { title: 'Inventory Settings', href: '/inventory/settings' },
    { title: 'Labels', href: '/inventory/settings/labels' },
];

const LINE_NAMES = ['Line 1 – small', 'Line 2 – big', 'Line 3 – small'];

const selectedId = ref<number | null>(Number(new URLSearchParams(window.location.search).get('category')) || null);
const layout = ref<Layout | null>(null);
const lines = ref<Token[][]>([[], [], []]);
const sample = ref<string | null>(null);
const svg = ref('');
const missing = ref<string[]>([]);
const MAX_PER_LINE = 5;
const dirty = ref(false);
const saving = ref(false);
const message = ref<{ ok: boolean; text: string } | null>(null);
const addText = ref<string[]>(['', '', '']);
const previewBox = ref<HTMLElement | null>(null);

const selected = computed(() => props.categories.find((c) => c.id === selectedId.value) ?? null);
const usesPartNumber = computed(() => lines.value.some((l) => l.some((t) => t.t === 'field' && t.k === 'part_number')));

function tokenLabel(t: Token): string {
    if (t.t === 'text') return `"${t.v}"`;
    return layout.value?.catalog.find((c) => c.t === t.t && c.k === t.k)?.label ?? t.k;
}

async function open(c: Category) {
    if (dirty.value && !confirm('Discard the unsaved changes of this label?')) return;
    selectedId.value = c.id;
    const url = new URL(window.location.href);
    url.searchParams.set('category', String(c.id));
    window.history.replaceState(window.history.state, '', url);
    message.value = null;
    layout.value = await getJson<Layout>(route('inventory.settings.labels.show', c.id));
    lines.value = layout.value.lines.map((l) => l.map((t) => ({ ...t })));
    sample.value = layout.value.samples[0]?.uuid ?? null;
    dirty.value = false;
    await preview();
}

let previewTimer: ReturnType<typeof setTimeout> | undefined;
async function preview() {
    if (!selectedId.value) return;
    const r = await sendJson<{ svg: string; missing: string[] }>('POST', route('inventory.settings.labels.preview', selectedId.value), {
        lines: lines.value,
        item_uuid: sample.value,
    });
    svg.value = r.svg;
    missing.value = r.missing;
    await nextTick();
    if (document.fonts) await document.fonts.ready;
    if (previewBox.value) fitLabels(previewBox.value);
}
function changed() {
    dirty.value = true;
    clearTimeout(previewTimer);
    previewTimer = setTimeout(preview, 200);
}
watch(sample, () => preview());

/** same rule as the print page: shrink to 60 %, then squeeze */
function fitLabels(root: HTMLElement) {
    root.querySelectorAll<SVGTextElement>('text[data-fit]').forEach((t) => {
        const max = parseFloat(t.getAttribute('data-fit') ?? '0');
        let size = parseFloat(t.getAttribute('font-size') ?? '4');
        const min = size * 0.6;
        let w = t.getComputedTextLength();
        while (w > max && size > min) {
            size = Math.max(min, size * 0.95);
            t.setAttribute('font-size', String(size));
            w = t.getComputedTextLength();
        }
        if (w > max) {
            t.setAttribute('textLength', String(max));
            t.setAttribute('lengthAdjust', 'spacingAndGlyphs');
        }
    });
}

function addToken(i: number, event: Event) {
    const select = event.target as HTMLSelectElement;
    const [t, k] = select.value.split(':');
    select.value = '';
    if (!k || lines.value[i].length >= MAX_PER_LINE) return;
    lines.value[i].push({ t: t as 'field' | 'attr', k });
    changed();
}
function isMissing(t: Token): boolean {
    return t.t !== 'text' && missing.value.includes(`${t.t}:${t.k}`);
}
function addFixedText(i: number) {
    const v = addText.value[i].trim();
    if (!v || lines.value[i].length >= MAX_PER_LINE) return;
    lines.value[i].push({ t: 'text', v });
    addText.value[i] = '';
    changed();
}
function move(i: number, j: number, d: -1 | 1) {
    const line = lines.value[i];
    const k = j + d;
    if (k < 0 || k >= line.length) return;
    [line[j], line[k]] = [line[k], line[j]];
    changed();
}
function removeToken(i: number, j: number) {
    lines.value[i].splice(j, 1);
    changed();
}

async function save() {
    if (!selectedId.value) return;
    saving.value = true;
    try {
        await sendJson('PUT', route('inventory.settings.labels.update', selectedId.value), { lines: lines.value });
        dirty.value = false;
        message.value = { ok: true, text: 'Label saved. Subcategories without their own label use it too.' };
        router.reload({ only: ['categories'] });
        if (layout.value) {
            layout.value.own = true;
            layout.value.inherited_from = null;
        }
    } catch (e) {
        message.value = { ok: false, text: (e as Error).message };
    } finally {
        saving.value = false;
    }
}
async function useParent() {
    if (!selected.value || !confirm(`Remove the own label of ${selected.value.name} and use the parent category's label?`)) return;
    await sendJson('DELETE', route('inventory.settings.labels.destroy', selected.value.id));
    dirty.value = false;
    router.reload({ only: ['categories'] });
    await open(selected.value);
}

onMounted(() => {
    if (!document.getElementById('poppins-font')) {
        const link = document.createElement('link');
        link.id = 'poppins-font';
        link.rel = 'stylesheet';
        link.href = 'https://fonts.googleapis.com/css2?family=Poppins:wght@500&display=swap';
        document.head.appendChild(link);
    }
    if (selected.value) open(selected.value);
});
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Labels" />
        <SettingsLayout>
            <div>
                <h3 class="text-lg font-medium">Labels</h3>
                <p class="text-sm text-muted-foreground">
                    Label 100 × 25 mm with three lines. Put fields, attributes or fixed text into each line. The QR code (part number) is printed only
                    when the Part Number is used in one of the lines. Subcategories use the label of the nearest category above them.
                </p>
            </div>

            <div class="grid gap-4 lg:grid-cols-[260px_1fr]">
                <!-- categories -->
                <ul class="max-h-[70vh] overflow-y-auto rounded-lg border py-1 text-sm">
                    <template v-for="(c, idx) in categories" :key="c.id">
                        <li
                            v-if="idx === 0 || categories[idx - 1].section !== c.section"
                            class="px-3 pb-1 pt-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground"
                        >
                            {{ c.section }}
                        </li>
                        <li>
                            <button
                                type="button"
                                :class="['flex w-full items-center gap-2 py-1 pr-2 text-left hover:bg-muted', c.id === selectedId ? 'bg-accent font-medium' : '']"
                                :style="{ paddingLeft: `${12 + (c.depth - 1) * 14}px` }"
                                @click="open(c)"
                            >
                                <span class="flex-1 truncate">{{ c.name }}</span>
                                <span v-if="c.has_own" class="size-2 shrink-0 rounded-full bg-primary" title="Has its own label"></span>
                            </button>
                        </li>
                    </template>
                </ul>

                <!-- editor -->
                <div v-if="selected && layout" class="space-y-4">
                    <div class="flex flex-wrap items-center gap-2">
                        <h4 class="font-medium">{{ selected.name }}</h4>
                        <span v-if="layout.inherited_from && !dirty" class="text-xs text-muted-foreground">
                            uses the label of <b>{{ layout.inherited_from }}</b> – change it to give this category its own
                        </span>
                        <span v-else-if="layout.own" class="text-xs text-primary">own label</span>
                    </div>

                    <div v-for="(line, i) in lines" :key="i" class="space-y-2 rounded-lg border p-3">
                        <div class="text-xs font-medium uppercase tracking-wide text-muted-foreground">{{ LINE_NAMES[i] }}</div>
                        <div class="flex min-h-8 flex-wrap items-center gap-1.5">
                            <span
                                v-for="(t, j) in line"
                                :key="j"
                                :class="[
                                    'inline-flex items-center gap-0.5 rounded-md border px-1 py-0.5 text-sm',
                                    t.t === 'text' ? 'border-dashed' : 'bg-accent',
                                    t.t === 'field' && t.k === 'part_number' ? 'border-primary' : '',
                                    isMissing(t) ? 'opacity-50' : '',
                                ]"
                                :title="isMissing(t) ? 'No value for the preview item – nothing printed' : undefined"
                            >
                                <button type="button" class="text-muted-foreground hover:text-foreground" title="Move left" @click="move(i, j, -1)">
                                    <ChevronLeft class="size-3.5" />
                                </button>
                                {{ tokenLabel(t) }}
                                <button type="button" class="text-muted-foreground hover:text-foreground" title="Move right" @click="move(i, j, 1)">
                                    <ChevronRight class="size-3.5" />
                                </button>
                                <button type="button" class="text-muted-foreground hover:text-red-600" title="Remove" @click="removeToken(i, j)">
                                    <X class="size-3.5" />
                                </button>
                            </span>
                            <span v-if="!line.length" class="text-xs text-muted-foreground">empty</span>
                            <span class="ml-auto text-xs text-muted-foreground">{{ line.length }}/{{ MAX_PER_LINE }}</span>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <select :class="[toolbarSelectClass, 'w-56']" :disabled="line.length >= MAX_PER_LINE" @change="addToken(i, $event)">
                                <option value="">{{ line.length >= MAX_PER_LINE ? `max ${MAX_PER_LINE} per line` : '+ Add field or attribute…' }}</option>
                                <optgroup label="Fields">
                                    <option v-for="c in layout.catalog.filter((x) => x.t === 'field')" :key="c.k" :value="`field:${c.k}`">{{ c.label }}</option>
                                </optgroup>
                                <optgroup label="Attributes">
                                    <option v-for="c in layout.catalog.filter((x) => x.t === 'attr')" :key="c.k" :value="`attr:${c.k}`">{{ c.label }}</option>
                                </optgroup>
                            </select>
                            <input
                                v-model="addText[i]"
                                type="text"
                                maxlength="60"
                                placeholder="fixed text"
                                class="h-9 w-36 rounded-md border border-input bg-background px-2 text-sm"
                                @keydown.enter.prevent="addFixedText(i)"
                            />
                            <Button type="button" size="sm" variant="outline" :disabled="!addText[i].trim() || line.length >= MAX_PER_LINE" @click="addFixedText(i)"><Plus /> Text</Button>
                        </div>
                    </div>

                    <div class="space-y-2 rounded-lg border p-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Preview</span>
                            <select v-if="layout.samples.length" v-model="sample" :class="[toolbarSelectClass, 'max-w-sm']">
                                <option v-for="s in layout.samples" :key="s.uuid" :value="s.uuid">{{ s.code }} · {{ s.name }}</option>
                            </select>
                            <span v-else class="text-xs text-muted-foreground">no items in this category yet – showing field names</span>
                            <span class="flex items-center gap-1 text-xs" :class="usesPartNumber ? 'text-primary' : 'text-muted-foreground'">
                                <QrCode class="size-3.5" /> {{ usesPartNumber ? 'QR code: part number' : 'no QR code (Part Number not used)' }}
                            </span>
                        </div>
                        <div ref="previewBox" class="label-preview inline-block max-w-full border bg-white shadow-sm" v-html="svg"></div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <Button :disabled="saving || (!dirty && layout.own)" @click="save">Save label for {{ selected.name }}</Button>
                        <Button v-if="layout.own" variant="outline" @click="useParent">Use parent category label</Button>
                        <span v-if="message" :class="['text-sm', message.ok ? 'text-primary' : 'text-red-600']">{{ message.text }}</span>
                    </div>
                </div>
                <p v-else class="text-sm text-muted-foreground">Choose a category on the left.</p>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>

<style scoped>
.label-preview :deep(svg) {
    display: block;
    width: 600px;
    max-width: 100%;
    height: auto;
}
</style>
