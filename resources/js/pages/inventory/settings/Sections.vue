<script setup lang="ts">
import { checkboxClass, fieldClass, tableClass, tdClass, thClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/inventory/SettingsLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Pencil, Plus, Trash2 } from 'lucide-vue-next';
import { ref } from 'vue';

interface Section {
    id: number;
    code: string;
    name: string;
    icon_svg: string | null;
    sort: number;
    is_active: boolean;
    version: number;
    categories_count: number;
    items_count: number;
}

defineProps<{ sections: Section[] }>();

const breadcrumbs = [
    { title: 'Inventory Settings', href: '/inventory/settings' },
    { title: 'Sections', href: '/inventory/settings/sections' },
];

const editingId = ref<number | null>(null);
const showForm = ref(false);

const form = useForm({ code: '', name: '', icon_svg: '', sort: 10, is_active: true, version: 0 });

function startNew() {
    editingId.value = null;
    form.reset();
    form.clearErrors();
    showForm.value = true;
}

function startEdit(s: Section) {
    editingId.value = s.id;
    form.clearErrors();
    form.code = s.code;
    form.name = s.name;
    form.icon_svg = s.icon_svg ?? '';
    form.sort = s.sort;
    form.is_active = s.is_active;
    form.version = s.version;
    showForm.value = true;
}

function submit() {
    const options = { preserveScroll: true, onSuccess: () => (showForm.value = false) };
    if (editingId.value) {
        form.put(route('inventory.settings.sections.update', editingId.value), options);
    } else {
        form.post(route('inventory.settings.sections.store'), options);
    }
}

function remove(s: Section) {
    if (confirm(`Delete section "${s.name}"?`)) {
        router.delete(route('inventory.settings.sections.destroy', s.id), { preserveScroll: true });
    }
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Sections" />
        <SettingsLayout>
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-lg font-medium">Sections</h3>
                    <p class="text-sm text-muted-foreground">Top level of the inventory, shown as tabs above the item list.</p>
                </div>
                <Button @click="startNew"><Plus /> New section</Button>
            </div>

            <form v-if="showForm" class="space-y-4 rounded-lg border p-4" @submit.prevent="submit">
                <h4 class="font-medium">{{ editingId ? 'Edit section' : 'New section' }}</h4>
                <div class="grid gap-4 sm:grid-cols-3">
                    <div class="grid gap-2">
                        <Label for="code">Code</Label>
                        <Input id="code" v-model="form.code" :disabled="!!editingId" placeholder="components" />
                        <InputError :message="form.errors.code" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="name">Name</Label>
                        <Input id="name" v-model="form.name" required placeholder="Components" />
                        <InputError :message="form.errors.name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="sort">Order</Label>
                        <Input id="sort" v-model="form.sort" type="number" min="0" />
                        <InputError :message="form.errors.sort" />
                    </div>
                </div>
                <div class="grid gap-2">
                    <Label for="icon">Icon (SVG markup)</Label>
                    <div class="flex gap-4">
                        <textarea id="icon" v-model="form.icon_svg" rows="4" :class="[fieldClass, 'font-mono text-xs']" placeholder="<svg ...>...</svg>"></textarea>
                        <!-- preview only; the server removes anything unsafe before saving -->
                        <div class="flex size-20 shrink-0 items-center justify-center rounded-lg border bg-muted [&>svg]:size-10" v-html="form.icon_svg"></div>
                    </div>
                    <p class="text-xs text-muted-foreground">Paste an SVG icon, e.g. from lucide.dev (Copy SVG). Scripts and links are removed on save.</p>
                    <InputError :message="form.errors.icon_svg" />
                </div>
                <label class="flex items-center gap-2 text-sm">
                    <input v-model="form.is_active" type="checkbox" :class="checkboxClass" /> Active
                </label>
                <InputError :message="form.errors.general" />
                <div class="flex gap-2">
                    <Button type="submit" :disabled="form.processing">Save</Button>
                    <Button type="button" variant="ghost" @click="showForm = false">Cancel</Button>
                </div>
            </form>

            <div class="overflow-x-auto rounded-lg border">
                <table :class="tableClass">
                    <thead>
                        <tr>
                            <th :class="[thClass, 'w-14']">Icon</th>
                            <th :class="thClass">Name</th>
                            <th :class="thClass">Code</th>
                            <th :class="[thClass, 'text-right']">Categories</th>
                            <th :class="[thClass, 'text-right']">Items</th>
                            <th :class="thClass">Order</th>
                            <th :class="thClass">Status</th>
                            <th :class="thClass"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="s in sections" :key="s.id" :class="{ 'opacity-60': !s.is_active }">
                            <td :class="tdClass"><div class="flex size-8 items-center justify-center [&>svg]:size-6" v-html="s.icon_svg"></div></td>
                            <td :class="[tdClass, 'font-medium']">{{ s.name }}</td>
                            <td :class="[tdClass, 'font-mono text-xs']">{{ s.code }}</td>
                            <td :class="[tdClass, 'text-right']">{{ s.categories_count }}</td>
                            <td :class="[tdClass, 'text-right']">{{ s.items_count }}</td>
                            <td :class="tdClass">{{ s.sort }}</td>
                            <td :class="tdClass">{{ s.is_active ? 'Active' : 'Inactive' }}</td>
                            <td :class="[tdClass, 'whitespace-nowrap text-right']">
                                <Button variant="ghost" size="icon" title="Edit" @click="startEdit(s)"><Pencil /></Button>
                                <Button variant="ghost" size="icon" title="Delete" @click="remove(s)"><Trash2 /></Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
