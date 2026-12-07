<script setup lang="ts">
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/inventory/SettingsLayout.vue';
import { getJson } from '@/lib/api';
import { Head, router } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, LoaderCircle, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface Category {
    id: number;
    section_id: number;
    parent_id: number | null;
    name: string;
    level: number;
}
interface Available {
    key: string;
    label: string;
    group: 'Fields' | 'Parameters';
    editable: boolean;
    where?: string;
}
interface Scope {
    own: string[] | null;
    version: number;
    inherited: { columns: string[]; source: { type: string; name: string } };
    available: Available[];
}

const props = defineProps<{
    enabled: boolean;
    sections: { id: number; name: string }[];
    categories: Category[];
    own: { section_id: number | null; category_id: number | null; view: 'list' | 'edit' }[];
}>();

const breadcrumbs = [
    { title: 'Inventory Settings', href: '/inventory/settings' },
    { title: 'List layouts', href: '/inventory/settings/list-layouts' },
];

const sectionId = ref<number | null>(props.sections[0]?.id ?? null);
const categoryId = ref<number | null>(null);
const view = ref<'list' | 'edit'>('list');
const scope = ref<Scope | null>(null);
const columns = ref<string[] | null>(null); // own columns being edited (null = inherits)
const loading = ref(false);
const saving = ref(false);
const error = ref<string | null>(null);

const tree = computed(() => props.categories.filter((c) => c.section_id === sectionId.value));
const hasOwn = (sec: number | null, cat: number | null, v: string) =>
    props.own.some((o) => o.view === v && (cat ? o.category_id === cat : o.section_id === sec && !o.category_id));
const scopeName = computed(() =>
    categoryId.value ? (props.categories.find((c) => c.id === categoryId.value)?.name ?? '') : (props.sections.find((s) => s.id === sectionId.value)?.name ?? ''),
);
const labels = computed(() => Object.fromEntries((scope.value?.available ?? []).map((a) => [a.key, a.label])));
const label = (k: string) => labels.value[k] ?? k;
const addable = computed(() => (scope.value?.available ?? []).filter((a) => !(columns.value ?? []).includes(a.key)));
const addFields = computed(() => addable.value.filter((a) => a.group === 'Fields'));
const addParams = computed(() => addable.value.filter((a) => a.group === 'Parameters'));
const dirty = computed(() => JSON.stringify(columns.value) !== JSON.stringify(scope.value?.own ?? null));

async function load() {
    if (!sectionId.value) return;
    loading.value = true;
    error.value = null;
    try {
        scope.value = await getJson<Scope>(route('inventory.settings.list-layouts.show'), { section: sectionId.value, category: categoryId.value, view: view.value });
        columns.value = scope.value.own ? [...scope.value.own] : null;
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        loading.value = false;
    }
}
watch([sectionId, categoryId, view], load, { immediate: true });
watch(sectionId, () => (categoryId.value = null));

function move(i: number, d: number) {
    if (!columns.value) return;
    const c = [...columns.value];
    const j = i + d;
    if (j < 0 || j >= c.length) return;
    [c[i], c[j]] = [c[j], c[i]];
    columns.value = c;
}
function add(e: Event) {
    const el = e.target as HTMLSelectElement;
    if (el.value && columns.value) columns.value = [...columns.value, el.value];
    el.value = '';
}
const params = () => ({ section: sectionId.value, category: categoryId.value, view: view.value });
function save() {
    saving.value = true;
    router.put(
        route('inventory.settings.list-layouts.update', params()),
        { columns: columns.value ?? [], version: scope.value?.version ?? 0 },
        { preserveScroll: true, preserveState: true, onSuccess: load, onFinish: () => (saving.value = false), onError: (e) => (error.value = Object.values(e)[0] ?? 'Not saved.') },
    );
}
function inherit() {
    if (!scope.value?.own) {
        columns.value = null;
        return;
    }
    if (!confirm(`Remove own columns of "${scopeName.value}"? The inherited columns will be used.`)) return;
    router.delete(route('inventory.settings.list-layouts.destroy', params()), { preserveScroll: true, preserveState: true, onSuccess: load });
}
const toggle = () => router.put(route('inventory.settings.list-layouts.toggle'), { enabled: !props.enabled }, { preserveScroll: true });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="List layouts" />
        <SettingsLayout>
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h3 class="text-lg font-medium">List layouts</h3>
                    <p class="max-w-2xl text-sm text-muted-foreground">
                        Columns of the item list for a section or a category. Code and Name are always shown. A category without its own columns uses
                        the columns of its parent category, then of the section; the section uses the default (Part No., Category, “List column”
                        parameters, List columns, Image). Category columns are used when the list is filtered to that category or when all found
                        items are in it. <b>Edit view</b> = second set of columns, switched on the list top right; empty parameters are marked and
                        can be filled in directly in the cell.
                    </p>
                </div>
                <label class="flex shrink-0 cursor-pointer select-none items-center gap-2 text-sm font-medium">
                    <button
                        type="button"
                        role="switch"
                        :aria-checked="enabled"
                        :class="['relative h-5 w-9 rounded-full transition-colors', enabled ? 'bg-primary' : 'bg-input']"
                        @click="toggle"
                    >
                        <span :class="['absolute top-0.5 size-4 rounded-full bg-background shadow transition-all', enabled ? 'left-[18px]' : 'left-0.5']"></span>
                    </button>
                    {{ enabled ? 'Layouts on' : 'Layouts off (list as before)' }}
                </label>
            </div>

            <div class="flex flex-col gap-4 lg:flex-row">
                <!-- scope -->
                <div class="w-full space-y-2 lg:w-72 lg:shrink-0">
                    <select v-model="sectionId" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm">
                        <option v-for="s in sections" :key="s.id" :value="s.id">{{ s.name }}</option>
                    </select>
                    <ul class="max-h-[60vh] overflow-auto rounded-lg border text-sm">
                        <li>
                            <button
                                type="button"
                                :class="['flex w-full items-center justify-between gap-2 px-3 py-1.5 text-left font-medium hover:bg-muted', !categoryId ? 'bg-accent' : '']"
                                @click="categoryId = null"
                            >
                                Whole section
                                <span class="flex gap-1 text-[10px]">
                                    <span v-if="hasOwn(sectionId, null, 'list')" class="rounded bg-primary px-1 text-primary-foreground" title="Own list columns">L</span>
                                    <span v-if="hasOwn(sectionId, null, 'edit')" class="rounded bg-amber-500 px-1 text-white" title="Own Edit view columns">E</span>
                                </span>
                            </button>
                        </li>
                        <li v-for="c in tree" :key="c.id">
                            <button
                                type="button"
                                :class="['flex w-full items-center justify-between gap-2 py-1.5 pr-3 text-left hover:bg-muted', categoryId === c.id ? 'bg-accent' : '']"
                                :style="{ paddingLeft: `${0.75 + (c.level + 1) * 0.9}rem` }"
                                @click="categoryId = c.id"
                            >
                                {{ c.name }}
                                <span class="flex gap-1 text-[10px]">
                                    <span v-if="hasOwn(null, c.id, 'list')" class="rounded bg-primary px-1 text-primary-foreground" title="Own list columns">L</span>
                                    <span v-if="hasOwn(null, c.id, 'edit')" class="rounded bg-amber-500 px-1 text-white" title="Own Edit view columns">E</span>
                                </span>
                            </button>
                        </li>
                    </ul>
                </div>

                <!-- columns -->
                <div class="min-w-0 flex-1 space-y-3 rounded-xl border p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h4 class="font-semibold">{{ scopeName }}</h4>
                        <nav class="flex gap-1 rounded-lg bg-muted p-1">
                            <button
                                v-for="v in ['list', 'edit'] as const"
                                :key="v"
                                type="button"
                                :class="['rounded-md px-3 py-1 text-sm font-medium', view === v ? 'bg-background shadow' : 'text-muted-foreground']"
                                @click="view = v"
                            >
                                {{ v === 'list' ? 'List view' : 'Edit view' }}
                            </button>
                        </nav>
                    </div>
                    <div v-if="loading" class="flex justify-center py-6"><LoaderCircle class="size-5 animate-spin text-muted-foreground" /></div>
                    <p v-if="error" class="text-sm text-red-600">{{ error }}</p>

                    <template v-if="scope && !loading">
                        <!-- inherits -->
                        <div v-if="columns === null" class="space-y-3">
                            <p class="text-sm text-muted-foreground">
                                No own columns – uses <b>{{ scope.inherited.source.type === 'default' ? 'the default' : scope.inherited.source.name }}</b>:
                            </p>
                            <div class="flex flex-wrap gap-1.5">
                                <span class="rounded border bg-muted px-2 py-0.5 text-xs">Code</span>
                                <span class="rounded border bg-muted px-2 py-0.5 text-xs">Name</span>
                                <span v-for="k in scope.inherited.columns" :key="k" class="rounded border px-2 py-0.5 text-xs">{{ label(k) }}</span>
                            </div>
                            <Button size="sm" @click="columns = [...scope.inherited.columns]">Set own columns for {{ scopeName }}</Button>
                        </div>

                        <!-- own -->
                        <div v-else class="space-y-3">
                            <ol class="divide-y rounded-lg border text-sm">
                                <li class="flex items-center gap-2 px-3 py-1.5 text-muted-foreground">Code, Name <span class="text-xs">(always)</span></li>
                                <li v-for="(k, i) in columns" :key="k" class="flex items-center gap-2 px-3 py-1">
                                    <span class="flex-1">{{ label(k) }}</span>
                                    <button type="button" class="rounded p-1 hover:bg-muted disabled:opacity-30" :disabled="i === 0" title="Up" @click="move(i, -1)">
                                        <ArrowUp class="size-4" />
                                    </button>
                                    <button
                                        type="button"
                                        class="rounded p-1 hover:bg-muted disabled:opacity-30"
                                        :disabled="i === columns.length - 1"
                                        title="Down"
                                        @click="move(i, 1)"
                                    >
                                        <ArrowDown class="size-4" />
                                    </button>
                                    <button type="button" class="rounded p-1 text-red-600 hover:bg-muted" title="Remove" @click="columns = columns!.filter((c) => c !== k)">
                                        <X class="size-4" />
                                    </button>
                                </li>
                                <li v-if="!columns.length" class="px-3 py-2 text-muted-foreground">No more columns.</li>
                            </ol>
                            <select class="h-9 w-full max-w-sm rounded-md border border-input bg-background px-2 text-sm" @change="add">
                                <option value="">+ Add column…</option>
                                <optgroup label="Parameters">
                                    <option v-for="a in addParams" :key="a.key" :value="a.key">{{ a.label }}{{ a.where ? ` – ${a.where}` : '' }}</option>
                                </optgroup>
                                <optgroup label="Fields">
                                    <option v-for="a in addFields" :key="a.key" :value="a.key">{{ a.label }}{{ view === 'edit' && !a.editable ? ' (read only)' : '' }}</option>
                                </optgroup>
                            </select>
                            <div class="flex flex-wrap gap-2">
                                <Button size="sm" :disabled="saving || !dirty" @click="save">Save</Button>
                                <Button size="sm" variant="outline" @click="inherit">{{ scope.own ? 'Remove own columns (inherit)' : 'Cancel' }}</Button>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
