<script setup lang="ts">
import DecimalInput from '@/components/erp/DecimalInput.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { checkboxClass, fieldClass, selectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import ItemSuppliers from '@/components/inventory/ItemSuppliers.vue';
import QuickAddOption from '@/components/inventory/QuickAddOption.vue';
import type { SupplierLink } from '@/types/suppliers';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import { getJson, sendJson } from '@/lib/api';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ImageOff, Wand2 } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface AttributeDef {
    id: number;
    code: string;
    name: string;
    data_type: string;
    unit: string | null;
    description: string;
    is_required: boolean;
    options: { id: number; value: string; is_active: boolean }[];
}
interface Schema {
    attributes: AttributeDef[];
    hidden: string[];
    name_template: string | null;
    smd_packing_type_id: number | null;
}
type Option = { id: number; name: string };

const props = defineProps<{
    item: {
        uuid: string;
        code: string;
        version: number;
        image: string | null;
        default_image: string | null;
        package: string | null;
        category_chain: { id: number; name: string }[];
        cost_price: string | null;
        cost_currency?: string | null;
        values: Record<string, unknown>;
    } | null;
    categoryId: number | null;
    catalog: { categories: number[]; in: boolean } | null; // Products Catalog (Sales) – null = no permission
    schema: Schema | null;
    attributeValues: Record<string, unknown>;
    sections: Option[];
    categories: { id: number; section_id: number; name: string; level: number }[];
    manufacturers: Option[];
    packages: Option[];
    mountingTypes: Option[];
    packingTypes: Option[];
    units: { code: string; name: string }[];
    warehouses: Option[];
    defaultWarehouseId: number | null;
    choices: Record<string, Record<string, string>>;
    fieldLabels: Record<string, string>;
    supplierLinks: SupplierLink[] | null;
    supplierOptions: Option[];
}>();

const { can } = usePermissions();
const isNew = !props.item;
const v = (key: string, fallback: unknown = null) => (props.item?.values?.[key] ?? fallback) as never;

const breadcrumbs = [
    { title: 'Inventory', href: '/inventory' },
    { title: isNew ? 'New item' : `${props.item?.code}`, href: '#' },
];

// option lists the item form can extend without a reload ("+" next to the select)
const manufacturerList = ref([...props.manufacturers]);
const packageList = ref([...props.packages]);
const mountingList = ref([...props.mountingTypes]);
const packingList = ref([...props.packingTypes]);
const optionLists = { manufacturer_id: manufacturerList, package_id: packageList, mounting_type_id: mountingList, packing_type_id: packingList };
const added = (field: keyof typeof optionLists, o: { id: number; name: string }) => {
    const list = optionLists[field];
    if (!list.value.some((x) => x.id === o.id)) {
        list.value = [...list.value, o as Option].sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true }));
    }
    form[field] = o.id;
};
const canAddOptions = can('inventory.item.edit') || can('inventory.item.create');

const form = useForm({
    category_id: props.categoryId as number | null,
    name: v('name', ''),
    name_is_auto: v('name_is_auto', true) as boolean,
    description: v('description', ''),
    manufacturer_id: v('manufacturer_id'),
    part_number: v('part_number', ''),
    substitute_of: [] as string[], // items with the same part number to link as substitutes
    rohs: v('rohs', 'unknown'),
    package_id: v('package_id'),
    mounting_type_id: v('mounting_type_id'),
    packing_type_id: v('packing_type_id'),
    pack_quantity: v('pack_quantity', ''),
    production_moq: v('production_moq', ''),
    unit_code: v('unit_code', 'PCS'),
    status: v('status', 'active'),
    lifecycle: v('lifecycle', 'unknown'),
    msl: v('msl'),
    is_esd_sensitive: v('is_esd_sensitive', false) as boolean,
    min_stock: v('min_stock', '0'),
    reorder_qty: v('reorder_qty', ''),
    lead_time_days: v('lead_time_days', ''),
    hs_code: v('hs_code', ''),
    country_of_origin: v('country_of_origin', ''),
    weight_g: v('weight_g', ''),
    barcode: v('barcode', ''),
    datasheet_url: v('datasheet_url', ''),
    is_assembly: v('is_assembly', false) as boolean,
    is_preferred: v('is_preferred', false) as boolean,
    in_catalog: props.catalog?.in ?? false,
    comment: v('comment', ''),
    cost_price: props.item?.cost_price ?? '',
    attributes: { ...props.attributeValues } as Record<string, unknown>,
    image: null as File | null,
    remove_image: false,
    initial_quantity: '',
    initial_warehouse_id: props.defaultWarehouseId,
    version: props.item?.version ?? 0,
});

// --- category and its schema (attributes, hidden fields, name template) --------
const schema = ref<Schema | null>(props.schema);
const sectionId = ref<number | null>(props.categories.find((c) => c.id === props.categoryId)?.section_id ?? props.sections[0]?.id ?? null);
const sectionCategories = computed(() => props.categories.filter((c) => c.section_id === sectionId.value));

watch(
    () => form.category_id,
    async (id, old) => {
        if (!id || id === old) return;
        schema.value = await getJson<Schema>(route('inventory.items.schema', id));
        for (const a of schema.value.attributes) {
            if (!(String(a.id) in form.attributes)) {
                form.attributes[String(a.id)] = a.data_type === 'tristate' ? 'unknown' : a.data_type === 'boolean' ? false : '';
            }
        }
    },
);

const hidden = computed(() => new Set(schema.value?.hidden ?? []));

// SMD parts of some categories (resistors, capacitors) come on a reel: when "SMD" is chosen,
// the category's default packing is filled in. It can still be changed by hand.
let packingWasAutoSet = false;
watch(
    () => form.mounting_type_id,
    (id) => {
        const mounting = mountingList.value.find((m) => m.id === id);
        const smdPacking = schema.value?.smd_packing_type_id ?? null;
        if (mounting && mounting.name.trim().toLowerCase() === 'smd' && smdPacking) {
            if (!form.packing_type_id || packingWasAutoSet) {
                form.packing_type_id = smdPacking;
                packingWasAutoSet = true;
            }
        } else if (packingWasAutoSet) {
            form.packing_type_id = null;
            packingWasAutoSet = false;
        }
    },
);
watch(
    () => form.packing_type_id,
    (id) => {
        if (id !== (schema.value?.smd_packing_type_id ?? null)) packingWasAutoSet = false;
    },
);
const show = (field: string) => !hidden.value.has(field);
const errorFor = (key: string) => (form.errors as Record<string, string | undefined>)[key];

// --- automatic name preview -----------------------------------------------------
const preview = ref<string | null>(null);
let previewTimer: ReturnType<typeof setTimeout> | undefined;
watch(
    () => [form.category_id, form.attributes, form.part_number, form.manufacturer_id, form.package_id, form.mounting_type_id, form.packing_type_id],
    () => {
        clearTimeout(previewTimer);
        if (!schema.value?.name_template) {
            preview.value = null;
            return;
        }
        previewTimer = setTimeout(async () => {
            try {
                const result = await sendJson<{ name: string | null }>('POST', route('inventory.items.name-preview'), {
                    category_id: form.category_id,
                    attributes: form.attributes,
                    part_number: form.part_number,
                    manufacturer_id: form.manufacturer_id,
                    package_id: form.package_id,
                    mounting_type_id: form.mounting_type_id,
                    packing_type_id: form.packing_type_id,
                });
                preview.value = result.name;
            } catch {
                preview.value = null;
            }
        }, 300);
    },
    { deep: true, immediate: true },
);
const autoName = computed(() => form.name_is_auto && !!schema.value?.name_template);

// --- image -----------------------------------------------------------------------
const imagePreview = ref<string | null>(props.item?.image ?? null);
const showsDefault = computed(() => !imagePreview.value && !!props.item?.default_image);

// "use this photo as the default for the package" (in the item's category or a parent category)
const defaultCategoryId = ref<number | null>(props.item?.category_chain?.[props.item.category_chain.length - 1]?.id ?? null);
function useAsDefault() {
    if (!props.item || !defaultCategoryId.value) return;
    router.post(route('inventory.items.image-as-default', props.item.uuid), { category_id: defaultCategoryId.value }, { preserveScroll: true });
}
function onImage(e: Event) {
    const file = (e.target as HTMLInputElement).files?.[0] ?? null;
    form.image = file;
    form.remove_image = false;
    imagePreview.value = file ? URL.createObjectURL(file) : (props.item?.image ?? null);
}
function removeImage() {
    form.image = null;
    form.remove_image = true;
    imagePreview.value = null;
}

// --- the same part number in other items: link them as substitutes? (ticked by default) ---
interface SamePart {
    uuid: string;
    code: string;
    name: string;
    part_number: string;
    status: string;
    manufacturer: string | null;
    category: string;
    linked: boolean;
}
const sameParts = ref<SamePart[]>([]);
const sameTicked = ref<string[]>([]);
const sameOpen = ref(false);
const originalPn = String(v('part_number', '') ?? '');
const thisCategory = computed(() => {
    const c = props.categories.find((x) => x.id === form.category_id);
    const s = props.sections.find((x) => x.id === c?.section_id);
    return c ? `${s ? s.name + ' › ' : ''}${c.name}` : '—';
});
const thisMaker = computed(() => manufacturerList.value.find((m) => m.id === form.manufacturer_id)?.name ?? null);

async function submit() {
    const pn = String(form.part_number ?? '').trim();
    if (pn && (isNew || pn.toLowerCase() !== originalPn.trim().toLowerCase())) {
        try {
            const r = await getJson<{ items: SamePart[] }>(route('inventory.items.same-part', { part_number: pn, except: props.item?.uuid }));
            const open = r.items.filter((i) => !i.linked);
            if (open.length) {
                sameParts.value = r.items;
                sameTicked.value = open.map((i) => i.uuid);
                sameOpen.value = true;
                return;
            }
        } catch {
            // the check is a help only – save anyway
        }
    }
    send([]);
}
function confirmSame() {
    sameOpen.value = false;
    send(sameTicked.value);
}

function send(substituteOf: string[]) {
    (form as unknown as { substitute_of: string[] }).substitute_of = substituteOf;
    const options = { preserveScroll: true, forceFormData: true };
    if (isNew) {
        form.post(route('inventory.items.store'), options);
    } else {
        // multipart forms must be sent as POST with _method=PUT
        form.transform((data) => ({ ...data, _method: 'put' })).post(route('inventory.items.update', props.item?.uuid), options);
    }
}

const rawErrors = computed(() => Object.entries(form.errors as Record<string, string>).filter(([k]) => k.startsWith('attributes.')).length);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="isNew ? 'New item' : item?.code" />

        <form class="max-w-6xl space-y-8 px-4 py-6" @submit.prevent="submit">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 class="text-xl font-semibold">{{ isNew ? 'New item' : `Edit ${item?.code}` }}</h2>
                    <p class="text-sm text-muted-foreground">
                        {{ isNew ? 'The code (ARAD-…) is assigned automatically when saving.' : 'Everything except the code can be changed.' }}
                    </p>
                </div>
                <div class="flex gap-2">
                    <Button type="submit" :disabled="form.processing">{{ isNew ? 'Create item' : 'Save' }}</Button>
                    <Button variant="ghost" as-child>
                        <Link :href="isNew ? '/inventory' : `/inventory?item=${item?.uuid}`">Cancel</Link>
                    </Button>
                </div>
            </div>

            <FlashMessage />
            <p v-if="rawErrors" class="text-sm text-red-600">Some technical attributes are not valid – see below.</p>

            <!-- category + name on the left, photo on the right -->
            <div class="grid gap-6 lg:grid-cols-[1fr_200px]">
                <div class="space-y-4">
                    <!-- category -->
                    <section class="grid gap-4 sm:grid-cols-2">
                        <div class="grid gap-2">
                            <Label for="section">Section</Label>
                            <select id="section" v-model="sectionId" :class="selectClass" @change="form.category_id = null">
                                <option v-for="s in sections" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </div>
                        <div class="grid gap-2">
                            <Label for="category">Category</Label>
                            <select id="category" v-model="form.category_id" :class="selectClass" required>
                                <option :value="null" disabled>Choose a category…</option>
                                <option v-for="c in sectionCategories" :key="c.id" :value="c.id">{{ '   '.repeat(c.level) }}{{ c.name }}</option>
                            </select>
                            <InputError :message="form.errors.category_id" />
                        </div>
                    </section>

                    <template v-if="form.category_id && schema">
                        <!-- name -->
                        <section class="space-y-2">
                            <div class="flex items-center justify-between">
                                <Label for="name">Name</Label>
                                <label v-if="schema.name_template" class="flex items-center gap-2 text-sm">
                                    <input v-model="form.name_is_auto" type="checkbox" :class="checkboxClass" /> <Wand2 class="size-4" /> Build the name from attributes
                                </label>
                            </div>
                            <div v-if="autoName" class="flex h-10 items-center rounded-md border border-dashed bg-muted px-3 text-sm">
                                <span v-if="preview" class="font-medium">{{ preview }}</span>
                                <span v-else class="text-muted-foreground">Fill in the attributes below…</span>
                                <span class="ml-auto font-mono text-xs text-muted-foreground">{{ schema.name_template }}</span>
                            </div>
                            <Input v-else id="name" v-model="form.name" required />
                            <InputError :message="form.errors.name" />
                        </section>
                    </template>
                </div>
                <template v-if="form.category_id && schema">
                    <div class="space-y-2">
                        <Label>Photo (square)</Label>
                        <div class="flex aspect-square items-center justify-center overflow-hidden rounded-lg border bg-muted">
                            <img v-if="imagePreview" :src="imagePreview" alt="" class="size-full object-cover" />
                            <img v-else-if="showsDefault" :src="item?.default_image ?? undefined" alt="" class="size-full object-cover opacity-70" />
                            <ImageOff v-else class="size-8 text-muted-foreground" />
                        </div>
                        <input type="file" accept="image/jpeg,image/png,image/webp" class="text-xs" @change="onImage" />
                        <button v-if="imagePreview" type="button" class="text-xs text-red-600 underline" @click="removeImage">Remove photo</button>
                        <p v-if="showsDefault" class="text-xs text-muted-foreground">Default photo of package {{ item?.package }}. Upload a photo to replace it for this item only.</p>
                        <p class="text-xs text-muted-foreground">JPEG/PNG/WebP up to 10 MB; cropped to a square automatically.</p>
                        <div v-if="item?.image && item?.package && can('inventory.settings.manage') && !form.image" class="space-y-1 rounded border p-2">
                            <div class="text-xs font-medium">Use this photo as default for {{ item.package }} in</div>
                            <select v-model="defaultCategoryId" class="h-8 w-full rounded border border-input bg-background px-1 text-xs">
                                <option v-for="c in item.category_chain" :key="c.id" :value="c.id">{{ c.name }}</option>
                            </select>
                            <Button type="button" size="sm" variant="outline" class="w-full" @click="useAsDefault">Set as default photo</Button>
                        </div>
                        <InputError :message="form.errors.image" />
                    </div>
                </template>
            </div>

            <template v-if="form.category_id && schema">
                <!-- technical attributes -->
                <section v-if="schema.attributes.length" class="space-y-3">
                    <h3 class="text-lg font-medium">Technical attributes</h3>
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div v-for="a in schema.attributes" :key="a.id" class="grid content-start gap-2">
                            <Label :for="`attr${a.id}`">
                                {{ a.name }}<span v-if="a.unit" class="text-muted-foreground"> [{{ a.unit }}]</span>
                                <span v-if="a.is_required" class="text-red-600">*</span>
                            </Label>
                            <select v-if="a.data_type === 'option'" :id="`attr${a.id}`" v-model="form.attributes[a.id]" :class="selectClass">
                                <option value="">—</option>
                                <option
                                    v-for="o in a.options.filter((o) => o.is_active || String(o.id) === String(form.attributes[a.id]))"
                                    :key="o.id"
                                    :value="String(o.id)"
                                >
                                    {{ o.value }}
                                </option>
                            </select>
                            <select v-else-if="a.data_type === 'tristate'" :id="`attr${a.id}`" v-model="form.attributes[a.id]" :class="selectClass">
                                <option value="unknown">No info</option>
                                <option value="1">Yes</option>
                                <option value="0">No</option>
                            </select>
                            <label v-else-if="a.data_type === 'boolean'" class="flex h-10 items-center gap-2 text-sm">
                                <input v-model="form.attributes[a.id]" type="checkbox" :class="checkboxClass" /> Yes
                            </label>
                            <Input v-else-if="a.data_type === 'date'" :id="`attr${a.id}`" v-model="form.attributes[a.id]" type="date" />
                            <Input
                                v-else
                                :id="`attr${a.id}`"
                                v-model="form.attributes[a.id]"
                                :placeholder="a.data_type === 'quantity' ? 'e.g. 10k, 4k7, 100n' : ''"
                                :type="a.data_type === 'url' ? 'url' : 'text'"
                            />
                            <p v-if="a.description" class="text-xs text-muted-foreground">{{ a.description }}</p>
                            <InputError :message="errorFor(`attributes.${a.id}`)" />
                        </div>
                    </div>
                </section>

                <!-- main fields -->
                <section class="space-y-3">
                    <h3 class="text-lg font-medium">Item</h3>
                    <div class="rounded-xl border-2 border-primary/40 bg-accent/40 p-4 shadow-sm">
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div v-if="show('manufacturer_id')" class="grid gap-2">
                            <Label>Manufacturer</Label>
                            <div class="flex gap-1.5">
                                <select v-model="form.manufacturer_id" :class="selectClass">
                                    <option :value="null">—</option>
                                    <option v-for="m in manufacturerList" :key="m.id" :value="m.id">{{ m.name }}</option>
                                </select>
                                <QuickAddOption v-if="canAddOptions" list="manufacturers" label="Manufacturer" :existing="manufacturerList" @created="(o) => added('manufacturer_id', o)" />
                            </div>
                            <InputError :message="form.errors.manufacturer_id" />
                        </div>
                        <div v-if="show('part_number')" class="grid gap-2">
                            <Label>Part Number</Label>
                            <Input v-model="form.part_number" />
                            <InputError :message="form.errors.part_number" />
                        </div>
                        <div v-if="show('package_id')" class="grid gap-2">
                            <Label>Package</Label>
                            <div class="flex gap-1.5">
                                <select v-model="form.package_id" :class="selectClass">
                                    <option :value="null">—</option>
                                    <option v-for="p in packageList" :key="p.id" :value="p.id">{{ p.name }}</option>
                                </select>
                                <QuickAddOption v-if="canAddOptions" list="packages" label="Package" :existing="packageList" @created="(o) => added('package_id', o)" />
                            </div>
                        </div>
                        <div v-if="show('mounting_type_id')" class="grid gap-2">
                            <Label>Mounting</Label>
                            <div class="flex gap-1.5">
                                <select v-model="form.mounting_type_id" :class="selectClass">
                                    <option :value="null">—</option>
                                    <option v-for="m in mountingList" :key="m.id" :value="m.id">{{ m.name }}</option>
                                </select>
                                <QuickAddOption v-if="canAddOptions" list="mounting-types" label="Mounting type" :existing="mountingList" @created="(o) => added('mounting_type_id', o)" />
                            </div>
                        </div>
                        <div v-if="show('packing_type_id')" class="grid gap-2">
                            <Label>Packing</Label>
                            <div class="flex gap-1.5">
                                <select v-model="form.packing_type_id" :class="selectClass">
                                    <option :value="null">—</option>
                                    <option v-for="p in packingList" :key="p.id" :value="p.id">{{ p.name }}</option>
                                </select>
                                <QuickAddOption v-if="canAddOptions" list="packing-types" label="Packing type" :existing="packingList" @created="(o) => added('packing_type_id', o)" />
                            </div>
                        </div>
                        <div v-if="show('pack_quantity')" class="grid gap-2">
                            <Label>Quantity per package</Label>
                            <DecimalInput number :decimals="4" class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-1 text-sm shadow-sm" v-model="form.pack_quantity" placeholder="e.g. 5000" />
                            <InputError :message="form.errors.pack_quantity" />
                        </div>
                        <div v-if="show('production_moq')" class="grid gap-2">
                            <Label>Production MOQ</Label>
                            <DecimalInput number :decimals="4" class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-1 text-sm shadow-sm" v-model="form.production_moq" placeholder="minimum for the machine" />
                            <InputError :message="form.errors.production_moq" />
                        </div>
                        <div v-if="show('rohs')" class="grid gap-2">
                            <Label>RoHS</Label>
                            <select v-model="form.rohs" :class="selectClass">
                                <option v-for="(label, key) in choices.rohs" :key="key" :value="key">{{ label }}</option>
                            </select>
                        </div>
                    </div>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div class="grid gap-2">
                            <Label>Status</Label>
                            <select v-model="form.status" :class="selectClass">
                                <option v-for="(label, key) in choices.status" :key="key" :value="key">{{ label }}</option>
                            </select>
                        </div>
                        <div v-if="show('unit_code')" class="grid gap-2">
                            <Label>Unit</Label>
                            <select v-model="form.unit_code" :class="selectClass">
                                <option v-for="u in units" :key="u.code" :value="u.code">{{ u.code }} – {{ u.name }}</option>
                            </select>
                        </div>
                        <div v-if="show('min_stock')" class="grid gap-2">
                            <Label>Minimum stock</Label>
                            <DecimalInput number :decimals="4" class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-1 text-sm shadow-sm" v-model="form.min_stock" />
                            <InputError :message="form.errors.min_stock" />
                        </div>
                        <div v-if="show('reorder_qty')" class="grid gap-2">
                            <Label>Reorder quantity</Label>
                            <DecimalInput number :decimals="4" class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-1 text-sm shadow-sm" v-model="form.reorder_qty" />
                            <InputError :message="form.errors.reorder_qty" />
                        </div>
                        <div v-if="show('lead_time_days')" class="grid gap-2">
                            <Label>Lead time (days)</Label>
                            <Input v-model="form.lead_time_days" type="number" min="0" />
                            <InputError :message="form.errors.lead_time_days" />
                        </div>
                        <div v-if="show('lifecycle')" class="grid gap-2">
                            <Label>Lifecycle</Label>
                            <select v-model="form.lifecycle" :class="selectClass">
                                <option v-for="(label, key) in choices.lifecycle" :key="key" :value="key">{{ label }}</option>
                            </select>
                        </div>
                        <div v-if="show('msl')" class="grid gap-2">
                            <Label>MSL</Label>
                            <select v-model="form.msl" :class="selectClass">
                                <option :value="null">—</option>
                                <option v-for="(label, key) in choices.msl" :key="key" :value="key">{{ label }}</option>
                            </select>
                        </div>
                        <div v-if="show('hs_code')" class="grid gap-2">
                            <Label>HS code</Label>
                            <Input v-model="form.hs_code" placeholder="8533.21" />
                            <InputError :message="form.errors.hs_code" />
                        </div>
                        <div v-if="show('country_of_origin')" class="grid gap-2">
                            <Label>Country of origin</Label>
                            <Input v-model="form.country_of_origin" maxlength="2" placeholder="IN" class="uppercase" />
                            <InputError :message="form.errors.country_of_origin" />
                        </div>
                        <div v-if="show('weight_g')" class="grid gap-2">
                            <Label>Weight (g)</Label>
                            <DecimalInput number :decimals="4" class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-1 text-sm shadow-sm" v-model="form.weight_g" />
                            <InputError :message="form.errors.weight_g" />
                        </div>
                        <div v-if="show('barcode')" class="grid gap-2">
                            <Label>Barcode</Label>
                            <Input v-model="form.barcode" />
                            <InputError :message="form.errors.barcode" />
                        </div>
                        <div v-if="can('inventory.price.edit')" class="grid gap-2">
                            <Label>Cost price ({{ item?.cost_currency || 'INR' }})</Label>
                            <DecimalInput v-model="form.cost_price" class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-1 text-sm shadow-sm" />
                            <InputError :message="form.errors.cost_price" />
                        </div>
                        <div v-if="show('datasheet_url')" class="grid gap-2 sm:col-span-2">
                            <Label>Datasheet URL</Label>
                            <Input v-model="form.datasheet_url" type="url" placeholder="https://…" />
                            <InputError :message="form.errors.datasheet_url" />
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-6 text-sm">
                        <label v-if="show('is_esd_sensitive')" class="flex items-center gap-2"><input v-model="form.is_esd_sensitive" type="checkbox" :class="checkboxClass" /> ESD sensitive</label>
                        <label v-if="show('is_assembly')" class="flex items-center gap-2"><input v-model="form.is_assembly" type="checkbox" :class="checkboxClass" /> Enable Assembly (BOM)</label>
                        <label v-if="show('is_preferred')" class="flex items-center gap-2"><input v-model="form.is_preferred" type="checkbox" :class="checkboxClass" /> Preferred</label>
                        <label
                            v-if="catalog && form.category_id && catalog.categories.includes(form.category_id)"
                            class="flex items-center gap-2"
                            title="Sales can offer only products of the Products Catalog"
                        >
                            <input v-model="form.in_catalog" type="checkbox" :class="checkboxClass" /> Add to Products Catalog
                        </label>
                    </div>
                </section>

                <!-- texts -->
                <section>
                    <div class="space-y-4">
                        <div v-if="show('description')" class="grid gap-2">
                            <Label>Description</Label>
                            <textarea v-model="form.description" rows="3" :class="fieldClass"></textarea>
                        </div>
                        <div v-if="show('comment')" class="grid gap-2">
                            <Label>Comment</Label>
                            <textarea v-model="form.comment" rows="4" :class="fieldClass"></textarea>
                        </div>
                    </div>
                </section>

                <ItemSuppliers
                    v-if="item && supplierLinks"
                    :item-uuid="item.uuid"
                    :links="supplierLinks"
                    :suppliers="supplierOptions"
                    :can-manage="can('inventory.supplier.manage')"
                />

                <!-- initial stock (new items only) -->
                <section v-if="isNew && can('inventory.stock.move')" class="space-y-3">
                    <h3 class="text-lg font-medium">Initial stock</h3>
                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div class="grid gap-2">
                            <Label>Quantity ({{ form.unit_code }})</Label>
                            <DecimalInput number :decimals="4" class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-1 text-sm shadow-sm" v-model="form.initial_quantity" placeholder="0" />
                            <InputError :message="form.errors.initial_quantity" />
                        </div>
                        <div class="grid gap-2">
                            <Label>Warehouse</Label>
                            <select v-model="form.initial_warehouse_id" :class="selectClass">
                                <option v-for="w in warehouses" :key="w.id" :value="w.id">{{ w.name }}</option>
                            </select>
                            <InputError :message="form.errors.initial_warehouse_id" />
                        </div>
                    </div>
                    <p class="text-xs text-muted-foreground">Saved as an "initial" stock movement. Later changes go through stock movements.</p>
                </section>

                <InputError :message="form.errors.general" />
                <div class="flex gap-2">
                    <Button type="submit" :disabled="form.processing">{{ isNew ? 'Create item' : 'Save' }}</Button>
                    <Button variant="ghost" as-child>
                        <Link :href="isNew ? '/inventory' : `/inventory?item=${item?.uuid}`">Cancel</Link>
                    </Button>
                </div>
            </template>
        </form>
        <Dialog :open="sameOpen" @update:open="(o: boolean) => (sameOpen = o)">
            <DialogContent class="sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Part number {{ form.part_number }} exists already</DialogTitle>
                    <DialogDescription>
                        Part numbers are not unique – other manufacturers use the same numbers. Check the categories: when it is a different product, untick it.
                    </DialogDescription>
                </DialogHeader>
                <div class="rounded-md border bg-muted/40 px-3 py-2 text-sm">
                    <div class="text-xs uppercase text-muted-foreground">This item</div>
                    <b>{{ form.name || '(new item)' }}</b>
                    <div class="text-xs">{{ thisCategory }}<template v-if="thisMaker"> · {{ thisMaker }}</template></div>
                </div>
                <div class="space-y-1">
                    <label
                        v-for="s in sameParts"
                        :key="s.uuid"
                        :class="['flex items-start gap-2 rounded-md border px-3 py-2 text-sm', s.linked ? 'opacity-60' : 'cursor-pointer hover:bg-muted/40']"
                    >
                        <input v-if="!s.linked" v-model="sameTicked" type="checkbox" :value="s.uuid" class="mt-0.5 size-4" />
                        <span class="flex-1">
                            <span class="font-mono text-xs">{{ s.code }}</span> · <b>{{ s.name }}</b>
                            <span v-if="s.status === 'inactive'" class="text-xs text-muted-foreground"> (inactive)</span>
                            <div class="text-xs">{{ s.category }}<template v-if="s.manufacturer"> · {{ s.manufacturer }}</template></div>
                            <div class="text-xs" :class="s.linked ? 'text-muted-foreground' : 'text-primary'">
                                {{ s.linked ? 'already a substitute' : 'use as substitute (both ways)' }}
                            </div>
                        </span>
                    </label>
                </div>
                <DialogFooter class="gap-2">
                    <Button variant="outline" type="button" @click="sameOpen = false">Back to the form</Button>
                    <Button type="button" :disabled="form.processing" @click="confirmSame">
                        Save{{ sameTicked.length ? ` and link ${sameTicked.length} substitute(s)` : ' without linking' }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
