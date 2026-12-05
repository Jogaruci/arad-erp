<script setup lang="ts">
import { selectClass, tableClass, tdClass, thClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/inventory/SettingsLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { ImageOff, Trash2, Wand2 } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface Row {
    id: number;
    package: string;
    category: string;
    section: string;
    thumb: string;
    large: string;
    items_total: number;
    items_own: number;
}

const props = defineProps<{
    rows: Row[];
    packages: { id: number; name: string }[];
    categories: { id: number; name: string; parent_id: number | null; section: string }[];
}>();

const breadcrumbs = [
    { title: 'Inventory Settings', href: '/inventory/settings' },
    { title: 'Package photos', href: '/inventory/settings/package-images' },
];

// "Components › Electronic Components › Resistors"
const categoryLabel = computed(() => {
    const byId = new Map(props.categories.map((c) => [c.id, c]));
    const labels = new Map<number, string>();
    for (const c of props.categories) {
        const names = [c.name];
        let p = c.parent_id ? byId.get(c.parent_id) : undefined;
        while (p) {
            names.unshift(p.name);
            p = p.parent_id ? byId.get(p.parent_id) : undefined;
        }
        labels.set(c.id, `${c.section} › ${names.join(' › ')}`);
    }
    return labels;
});
const sortedCategories = computed(() => [...props.categories].sort((a, b) => (categoryLabel.value.get(a.id) ?? '').localeCompare(categoryLabel.value.get(b.id) ?? '')));

const form = useForm({ package_id: null as number | null, category_id: null as number | null, image: null as File | null });
const preview = ref<string | null>(null);
function pick(e: Event) {
    const file = (e.target as HTMLInputElement).files?.[0] ?? null;
    form.image = file;
    preview.value = file ? URL.createObjectURL(file) : null;
}
function submit() {
    form.post(route('inventory.settings.package-images.store'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            form.reset('image');
            preview.value = null;
        },
    });
}

function apply(r: Row) {
    const text = r.items_own
        ? `Apply to all: ${r.items_own} items of package ${r.package} in ${r.category} have their own photo. They will drop it and show this default photo. Continue?`
        : `All ${r.items_total} items of package ${r.package} in ${r.category} have no own photo, so they already show this default photo. Check again anyway?`;
    if (confirm(text)) {
        router.post(route('inventory.settings.package-images.apply', r.id), {}, { preserveScroll: true });
    }
}
function remove(r: Row) {
    if (confirm(`Remove the default photo of ${r.package} in ${r.category}?`)) {
        router.delete(route('inventory.settings.package-images.destroy', r.id), { preserveScroll: true });
    }
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Package photos" />
        <SettingsLayout>
            <div>
                <h3 class="text-lg font-medium">Package photos</h3>
                <p class="text-sm text-muted-foreground">
                    A default photo per package (footprint) and category, e.g. 0402 in Resistors and 0402 in Capacitors. Items without their own photo
                    show it automatically, new items too. It also applies to all subcategories.
                </p>
            </div>

            <form class="grid gap-4 rounded-lg border p-4 sm:grid-cols-[1fr_1fr_1fr_auto]" @submit.prevent="submit">
                <div class="grid content-start gap-2">
                    <Label>Package</Label>
                    <select v-model="form.package_id" :class="selectClass" required>
                        <option :value="null" disabled>Choose…</option>
                        <option v-for="p in packages" :key="p.id" :value="p.id">{{ p.name }}</option>
                    </select>
                    <InputError :message="form.errors.package_id" />
                </div>
                <div class="grid content-start gap-2">
                    <Label>Category</Label>
                    <select v-model="form.category_id" :class="selectClass" required>
                        <option :value="null" disabled>Choose…</option>
                        <option v-for="c in sortedCategories" :key="c.id" :value="c.id">{{ categoryLabel.get(c.id) }}</option>
                    </select>
                    <InputError :message="form.errors.category_id" />
                </div>
                <div class="grid content-start gap-2">
                    <Label>Photo</Label>
                    <input type="file" accept="image/jpeg,image/png,image/webp" class="text-sm" required @change="pick" />
                    <InputError :message="form.errors.image" />
                </div>
                <div class="flex items-end gap-3">
                    <div class="flex size-16 items-center justify-center overflow-hidden rounded border bg-muted">
                        <img v-if="preview" :src="preview" alt="" class="size-full object-cover" />
                        <ImageOff v-else class="size-5 text-muted-foreground" />
                    </div>
                    <Button type="submit" :disabled="form.processing">Save</Button>
                </div>
                <p class="text-xs text-muted-foreground sm:col-span-4">
                    The same package and category again replaces the photo. You can also set a photo from the item form: "Set as default photo".
                </p>
            </form>

            <div class="overflow-x-auto rounded-lg border">
                <table :class="tableClass">
                    <thead>
                        <tr>
                            <th :class="[thClass, 'w-16']">Photo</th>
                            <th :class="thClass">Package</th>
                            <th :class="thClass">Category</th>
                            <th :class="[thClass, 'text-right']">Items</th>
                            <th :class="[thClass, 'text-right']">Show this photo</th>
                            <th :class="[thClass, 'text-right']">With own photo</th>
                            <th :class="thClass"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.id">
                            <td :class="tdClass">
                                <a :href="r.large" target="_blank" rel="noopener"><img :src="r.thumb" alt="" class="size-10 rounded border object-cover" /></a>
                            </td>
                            <td :class="[tdClass, 'font-medium']">{{ r.package }}</td>
                            <td :class="tdClass">{{ r.section }} › {{ r.category }}</td>
                            <td :class="[tdClass, 'text-right']">{{ r.items_total }}</td>
                            <td :class="[tdClass, 'text-right']">{{ r.items_total - r.items_own }}</td>
                            <td :class="[tdClass, 'text-right']">{{ r.items_own }}</td>
                            <td :class="[tdClass, 'whitespace-nowrap text-right']">
                                <Button size="sm" variant="outline" title="All items of this package and category show this photo" @click="apply(r)">
                                    <Wand2 /> Apply to all
                                </Button>
                                <Button size="icon" variant="ghost" title="Remove" @click="remove(r)"><Trash2 /></Button>
                            </td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td :class="[tdClass, 'text-muted-foreground']" colspan="7">No default photos yet.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
