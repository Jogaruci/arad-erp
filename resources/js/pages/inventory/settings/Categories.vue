<script setup lang="ts">
import { checkboxClass, selectClass, tableClass, tdClass, thClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/inventory/SettingsLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ChevronRight, FolderPlus, Plus, Trash2 } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface Section {
    id: number;
    name: string;
    icon_svg: string | null;
    is_active: boolean;
}
interface Category {
    id: number;
    parent_id: number | null;
    name: string;
    level: number;
    sort: number;
    name_template: string | null;
    label_template_id: number | null;
    smd_packing_type_id: number | null;
    is_active: boolean;
    version: number;
    items_count: number;
    children_count: number;
    catalog_allowed?: boolean;
    catalog_inherited?: boolean;
    catalog_count?: number;
}
interface Assignment {
    id: number;
    section_id: number | null;
    category_id: number | null;
    attribute_id: number;
    is_required: boolean;
    is_filter: boolean;
    show_in_list: boolean;
    sort: number;
    code: string;
    name: string;
    data_type: string;
    unit: string | null;
}
interface Attribute {
    id: number;
    code: string;
    name: string;
    data_type: string;
    unit: string | null;
}

const props = defineProps<{
    sections: Section[];
    section: Section | null;
    categories: Category[];
    assignments: Assignment[];
    attributes: Attribute[];
    labelTemplates: { id: number; name: string; is_default: boolean }[];
    packingTypes: { id: number; name: string }[];
    templateFields: string[];
    catalog: { manage: boolean } | null;
}>();

const breadcrumbs = [
    { title: 'Inventory Settings', href: '/inventory/settings' },
    { title: 'Categories', href: '/inventory/settings/categories' },
];

const initial = Number(new URLSearchParams(window.location.search).get('category')) || null;
const selectedId = ref<number | null>(initial);
const mode = ref<'edit' | 'new'>(initial ? 'edit' : 'new');

const selected = computed(() => props.categories.find((c) => c.id === selectedId.value) ?? null);

const form = useForm({
    section_id: props.section?.id ?? 0,
    parent_id: null as number | null,
    name: '',
    sort: 10,
    name_template: '',
    label_template_id: null as number | null,
    smd_packing_type_id: null as number | null,
    is_active: true,
    catalog_allowed: false,
    version: 0,
});

function fill(c: Category) {
    form.clearErrors();
    form.parent_id = c.parent_id;
    form.name = c.name;
    form.sort = c.sort;
    form.name_template = c.name_template ?? '';
    form.label_template_id = c.label_template_id;
    form.smd_packing_type_id = c.smd_packing_type_id;
    form.is_active = c.is_active;
    form.catalog_allowed = !!c.catalog_allowed;
    form.version = c.version;
}

function select(c: Category) {
    selectedId.value = c.id;
    mode.value = 'edit';
    fill(c);
    // keep the selection in the address (reload, back after save)
    const url = new URL(window.location.href);
    url.searchParams.set('category', String(c.id));
    window.history.replaceState(window.history.state, '', url);
}

function startNew(parent: Category | null) {
    mode.value = 'new';
    form.clearErrors();
    form.reset();
    form.section_id = props.section?.id ?? 0;
    form.parent_id = parent?.id ?? null;
    form.sort = 10 * ((parent ? parent.children_count : props.categories.filter((c) => !c.parent_id).length) + 1);
}

// after saving, the server sends fresh data: refresh the form with the new version
watch(
    () => props.categories,
    () => {
        if (mode.value === 'edit' && selected.value) fill(selected.value);
    },
);
if (selected.value) fill(selected.value);

function submit() {
    if (mode.value === 'edit' && selected.value) {
        form.put(route('inventory.settings.categories.update', selected.value.id), { preserveScroll: true, preserveState: true });
    } else {
        form.post(route('inventory.settings.categories.store'), { preserveScroll: true });
    }
}

/** Empty category: deleted at once. With items / subcategories: warning, items go to "Unsorted". */
function remove(c: Category) {
    const ids = new Set<number>([c.id]);
    let changed = true;
    while (changed) {
        changed = false;
        for (const x of props.categories) {
            if (x.parent_id && ids.has(x.parent_id) && !ids.has(x.id)) {
                ids.add(x.id);
                changed = true;
            }
        }
    }
    const items = props.categories.filter((x) => ids.has(x.id)).reduce((n, x) => n + Number(x.items_count ?? 0), 0);
    const subs = ids.size - 1;
    if (items > 0 || subs > 0) {
        const parts = [items ? `${items} item(s)` : '', subs ? `${subs} subcategory(ies)` : ''].filter(Boolean).join(' and ');
        if (!confirm(`"${c.name}" contains ${parts}.\n\nDelete it anyway? The subcategories are deleted too and all their items are moved to "Unsorted".`)) return;
    }
    router.delete(route('inventory.settings.categories.destroy', c.id), {
        data: { move: true },
        preserveScroll: true,
        onSuccess: () => startNew(null),
    });
}

/** Parents allowed for the edited category: not itself and not its descendants. */
const parentOptions = computed(() => {
    if (mode.value === 'new' || !selected.value) return props.categories;
    const excluded = new Set<number>([selected.value.id]);
    let changed = true;
    while (changed) {
        changed = false;
        for (const c of props.categories) {
            if (c.parent_id && excluded.has(c.parent_id) && !excluded.has(c.id)) {
                excluded.add(c.id);
                changed = true;
            }
        }
    }
    return props.categories.filter((c) => !excluded.has(c.id));
});

/** Chain from the root to the selected category. */
const ancestors = computed(() => {
    const chain: Category[] = [];
    let current = selected.value;
    while (current) {
        chain.unshift(current);
        current = props.categories.find((c) => c.id === current!.parent_id) ?? null;
    }
    return chain;
});

const ownAssignments = computed(() => props.assignments.filter((a) => a.category_id === selectedId.value));
const inheritedAssignments = computed(() => {
    const result: (Assignment & { from: string })[] = [];
    if (!props.section) return result;
    for (const a of props.assignments.filter((x) => x.section_id === props.section!.id)) {
        result.push({ ...a, from: `section ${props.section.name}` });
    }
    for (const c of ancestors.value.slice(0, -1)) {
        for (const a of props.assignments.filter((x) => x.category_id === c.id)) {
            result.push({ ...a, from: c.name });
        }
    }
    return result;
});

/** Nearest name template up the tree (used when the category has none). */
const effectiveTemplate = computed(() => {
    for (const c of [...ancestors.value].reverse()) {
        if (c.name_template) return { template: c.name_template, from: c.name };
    }
    return null;
});

const placeholders = computed(() => [
    ...props.templateFields,
    ...inheritedAssignments.value.map((a) => a.code),
    ...ownAssignments.value.map((a) => a.code),
]);

function insertPlaceholder(code: string) {
    form.name_template = `${form.name_template ? form.name_template.trimEnd() + ' ' : ''}{${code}}`;
}

// --- attributes of the selected category ---
const newAttributeId = ref<number | null>(null);
const usedIds = computed(() => new Set([...ownAssignments.value, ...inheritedAssignments.value].map((a) => a.attribute_id)));

function addAttribute(target: 'category' | 'section') {
    if (!newAttributeId.value) return;
    router.post(
        route('inventory.settings.assignments.store'),
        {
            category_id: target === 'category' ? selectedId.value : null,
            section_id: target === 'section' ? props.section?.id : null,
            attribute_id: newAttributeId.value,
            is_required: false,
            is_filter: true,
            show_in_list: false,
        },
        { preserveScroll: true, preserveState: true, onSuccess: () => (newAttributeId.value = null) },
    );
}

function toggle(a: Assignment, field: 'is_required' | 'is_filter' | 'show_in_list') {
    router.put(
        route('inventory.settings.assignments.update', a.id),
        { is_required: a.is_required, is_filter: a.is_filter, show_in_list: a.show_in_list, sort: a.sort, [field]: !a[field] },
        { preserveScroll: true, preserveState: true },
    );
}

function removeAssignment(a: Assignment) {
    if (confirm(`Remove attribute "${a.name}" from this category?`)) {
        router.delete(route('inventory.settings.assignments.destroy', a.id), { preserveScroll: true, preserveState: true });
    }
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Categories" />
        <SettingsLayout>
            <!-- section tabs -->
            <div class="flex flex-wrap gap-2 border-b pb-2">
                <Link
                    v-for="s in sections"
                    :key="s.id"
                    :href="route('inventory.settings.categories.index', { section: s.id })"
                    :class="[
                        'flex items-center gap-2 rounded-md px-3 py-1.5 text-sm [&>span>svg]:size-4',
                        s.id === section?.id ? 'bg-primary text-primary-foreground' : 'hover:bg-muted',
                    ]"
                >
                    <span v-html="s.icon_svg"></span>{{ s.name }}
                </Link>
            </div>

            <div v-if="!section" class="text-sm text-muted-foreground">Create a section first.</div>

            <div v-else class="grid gap-6 xl:grid-cols-[minmax(260px,1fr)_2fr]">
                <!-- tree -->
                <div class="rounded-lg border">
                    <div class="flex items-center justify-between border-b px-3 py-2">
                        <span class="text-sm font-medium">{{ section.name }}</span>
                        <Button size="sm" variant="outline" @click="startNew(null)"><Plus /> Category</Button>
                    </div>
                    <ul class="py-1 text-sm">
                        <li v-for="c in categories" :key="c.id">
                            <button
                                type="button"
                                :class="[
                                    'group flex w-full items-center gap-1 py-1.5 pr-2 text-left hover:bg-muted',
                                    c.id === selectedId && mode === 'edit' ? 'bg-muted font-medium' : '',
                                    !c.is_active ? 'opacity-50' : '',
                                ]"
                                :style="{ paddingLeft: `${12 + c.level * 18}px` }"
                                @click="select(c)"
                            >
                                <ChevronRight v-if="c.level > 0" class="size-3 text-muted-foreground" />
                                <span class="flex-1 truncate">{{ c.name }}</span>
                                <span
                                    v-if="c.catalog_allowed || c.catalog_inherited"
                                    :class="['rounded px-1 text-[10px]', c.catalog_allowed ? 'bg-primary/15 text-primary' : 'text-primary/70']"
                                    :title="`Products Catalog allowed${c.catalog_allowed ? '' : ' (by a parent category)'} – ${c.catalog_count ?? 0} product(s) in the catalog`"
                                    >catalog{{ c.catalog_count ? ` ${c.catalog_count}` : '' }}</span
                                >
                                <span class="text-xs text-muted-foreground">{{ c.items_count || '' }}</span>
                            </button>
                        </li>
                        <li v-if="!categories.length" class="px-3 py-2 text-muted-foreground">No categories yet.</li>
                    </ul>
                </div>

                <!-- editor -->
                <div class="space-y-6">
                    <form class="space-y-4 rounded-lg border p-4" @submit.prevent="submit">
                        <div class="flex items-center justify-between">
                            <h4 class="font-medium">{{ mode === 'edit' && selected ? `Category: ${selected.name}` : 'New category' }}</h4>
                            <div v-if="mode === 'edit' && selected" class="flex gap-2">
                                <Button type="button" size="sm" variant="outline" @click="startNew(selected)"><FolderPlus /> Subcategory</Button>
                                <Button type="button" size="sm" variant="ghost" title="Delete" @click="remove(selected)"><Trash2 /></Button>
                            </div>
                        </div>

                        <div class="grid gap-4 sm:grid-cols-2">
                            <div class="grid gap-2">
                                <Label for="name">Name</Label>
                                <Input id="name" v-model="form.name" required />
                                <InputError :message="form.errors.name" />
                            </div>
                            <div class="grid gap-2">
                                <Label for="parent">Parent category</Label>
                                <select id="parent" v-model="form.parent_id" :class="selectClass">
                                    <option :value="null">— top level —</option>
                                    <option v-for="c in parentOptions" :key="c.id" :value="c.id">{{ '— '.repeat(c.level) }}{{ c.name }}</option>
                                </select>
                                <InputError :message="form.errors.parent_id" />
                            </div>
                            <div class="grid gap-2">
                                <Label for="sort">Order</Label>
                                <Input id="sort" v-model="form.sort" type="number" min="0" />
                                <InputError :message="form.errors.sort" />
                            </div>
                            <div class="grid content-start gap-2">
                                <Label>Label</Label>
                                <Link
                                    :href="selectedId && mode === 'edit' ? `/inventory/settings/labels?category=${selectedId}` : '/inventory/settings/labels'"
                                    class="text-sm text-primary underline-offset-2 hover:underline"
                                    >Edit the label layout →</Link
                                >
                            </div>
                            <div class="grid gap-2">
                                <Label for="smdpacking">Default packing for SMD</Label>
                                <select id="smdpacking" v-model="form.smd_packing_type_id" :class="selectClass">
                                    <option :value="null">— inherit / none —</option>
                                    <option v-for="p in packingTypes" :key="p.id" :value="p.id">{{ p.name }}</option>
                                </select>
                                <p class="text-xs text-muted-foreground">Filled in automatically when Mounting = SMD (can be changed per item).</p>
                            </div>
                        </div>

                        <div class="grid gap-2">
                            <Label for="template">Name template</Label>
                            <Input id="template" v-model="form.name_template" placeholder="Resistor {resistance} {tolerance} {power} {package}" class="font-mono" />
                            <p v-if="!form.name_template && effectiveTemplate && mode === 'edit'" class="text-xs text-muted-foreground">
                                Inherited from {{ effectiveTemplate.from }}: <span class="font-mono">{{ effectiveTemplate.template }}</span>
                            </p>
                            <div class="flex flex-wrap gap-1">
                                <button
                                    v-for="p in placeholders"
                                    :key="p"
                                    type="button"
                                    class="rounded border px-1.5 py-0.5 font-mono text-xs hover:bg-muted"
                                    @click="insertPlaceholder(p)"
                                >
                                    {{ '{' + p + '}' }}
                                </button>
                            </div>
                            <p class="text-xs text-muted-foreground">
                                Item names are built from this template when "auto name" is on. Empty values are skipped. Leave empty to inherit.
                            </p>
                            <InputError :message="form.errors.name_template" />
                        </div>

                        <label class="flex items-center gap-2 text-sm"><input v-model="form.is_active" type="checkbox" :class="checkboxClass" /> Active</label>
                        <div v-if="catalog" class="space-y-1 rounded-md border p-2 text-sm">
                            <label class="flex items-center gap-2">
                                <input v-model="form.catalog_allowed" type="checkbox" :class="checkboxClass" :disabled="!catalog.manage" />
                                Products may be in the Products Catalog (Sales) – also all subcategories
                            </label>
                            <p v-if="selected?.catalog_inherited && mode === 'edit'" class="pl-6 text-xs text-primary">Already allowed by a parent category.</p>
                            <p v-if="mode === 'edit' && selected?.catalog_allowed && !form.catalog_allowed && !selected?.catalog_inherited && selected?.catalog_count" class="pl-6 text-xs text-amber-700 dark:text-amber-400">
                                {{ selected.catalog_count }} product(s) will disappear from the catalog (they come back when this is switched on again).
                            </p>
                            <p v-if="!catalog.manage" class="pl-6 text-xs text-muted-foreground">Only users with "Products Catalog: add and remove products" can change this.</p>
                        </div>
                        <InputError :message="form.errors.general" />
                        <Button type="submit" :disabled="form.processing">{{ mode === 'edit' ? 'Save' : 'Create' }}</Button>
                    </form>

                    <!-- attributes -->
                    <div v-if="mode === 'edit' && selected" class="space-y-3 rounded-lg border p-4">
                        <h4 class="font-medium">Technical attributes</h4>
                        <p class="text-sm text-muted-foreground">Attributes of this category are also used by all its subcategories.</p>

                        <table :class="tableClass">
                            <thead>
                                <tr>
                                    <th :class="thClass">Attribute</th>
                                    <th :class="thClass">Placeholder</th>
                                    <th :class="[thClass, 'text-center']">Required</th>
                                    <th :class="[thClass, 'text-center']">Search filter</th>
                                    <th :class="[thClass, 'text-center']">List column</th>
                                    <th :class="thClass"></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="a in inheritedAssignments" :key="`i${a.id}`" class="text-muted-foreground">
                                    <td :class="tdClass">{{ a.name }} <span class="text-xs">(from {{ a.from }})</span></td>
                                    <td :class="[tdClass, 'font-mono text-xs']">{{ '{' + a.code + '}' }}</td>
                                    <td :class="[tdClass, 'text-center']">{{ a.is_required ? '✓' : '' }}</td>
                                    <td :class="[tdClass, 'text-center']">{{ a.is_filter ? '✓' : '' }}</td>
                                    <td :class="[tdClass, 'text-center']">{{ a.show_in_list ? '✓' : '' }}</td>
                                    <td :class="tdClass"></td>
                                </tr>
                                <tr v-for="a in ownAssignments" :key="a.id">
                                    <td :class="[tdClass, 'font-medium']">{{ a.name }}<span v-if="a.unit" class="text-muted-foreground"> [{{ a.unit }}]</span></td>
                                    <td :class="[tdClass, 'font-mono text-xs']">{{ '{' + a.code + '}' }}</td>
                                    <td :class="[tdClass, 'text-center']"><input type="checkbox" :checked="a.is_required" :class="checkboxClass" @change="toggle(a, 'is_required')" /></td>
                                    <td :class="[tdClass, 'text-center']"><input type="checkbox" :checked="a.is_filter" :class="checkboxClass" @change="toggle(a, 'is_filter')" /></td>
                                    <td :class="[tdClass, 'text-center']"><input type="checkbox" :checked="a.show_in_list" :class="checkboxClass" @change="toggle(a, 'show_in_list')" /></td>
                                    <td :class="[tdClass, 'text-right']">
                                        <Button variant="ghost" size="icon" title="Remove" @click="removeAssignment(a)"><Trash2 /></Button>
                                    </td>
                                </tr>
                                <tr v-if="!ownAssignments.length && !inheritedAssignments.length">
                                    <td :class="[tdClass, 'text-muted-foreground']" colspan="6">No attributes yet.</td>
                                </tr>
                            </tbody>
                        </table>

                        <div class="flex flex-wrap items-center gap-2">
                            <select v-model="newAttributeId" :class="[selectClass, 'max-w-xs']">
                                <option :value="null">Add attribute…</option>
                                <option v-for="attr in attributes" :key="attr.id" :value="attr.id" :disabled="usedIds.has(attr.id)">
                                    {{ attr.name }}{{ attr.unit ? ` [${attr.unit}]` : '' }}
                                </option>
                            </select>
                            <Button size="sm" :disabled="!newAttributeId" @click="addAttribute('category')">Add to {{ selected.name }}</Button>
                            <Button size="sm" variant="outline" :disabled="!newAttributeId" @click="addAttribute('section')">Add to whole section</Button>
                            <Link :href="route('inventory.settings.attributes.index')" class="text-sm text-muted-foreground underline">Manage attributes</Link>
                        </div>
                    </div>
                </div>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
