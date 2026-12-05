<script setup lang="ts">
import { checkboxClass, fieldClass, selectClass, tableClass, tdClass, thClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/inventory/SettingsLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Pencil, Plus, Trash2 } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface Attribute {
    id: number;
    code: string;
    name: string;
    data_type: string;
    unit: string | null;
    show_unit_in_name: boolean;
    description: string;
    is_active: boolean;
    version: number;
    assignments_count: number;
    values_count: number;
    options: string[];
}

const props = defineProps<{ attributes: Attribute[]; dataTypes: Record<string, string> }>();

const breadcrumbs = [
    { title: 'Inventory Settings', href: '/inventory/settings' },
    { title: 'Attributes', href: '/inventory/settings/attributes' },
];

const search = ref('');
const filtered = computed(() => {
    const q = search.value.trim().toLowerCase();
    return q ? props.attributes.filter((a) => `${a.name} ${a.code} ${a.unit ?? ''}`.toLowerCase().includes(q)) : props.attributes;
});

const editingId = ref<number | null>(null);
const showForm = ref(false);
const optionsText = ref('');

const form = useForm({
    code: '',
    name: '',
    data_type: 'text',
    unit: '',
    show_unit_in_name: true,
    description: '',
    is_active: true,
    options: [] as string[],
    version: 0,
});

const editing = computed(() => props.attributes.find((a) => a.id === editingId.value) ?? null);

function startNew() {
    editingId.value = null;
    form.reset();
    form.clearErrors();
    optionsText.value = '';
    showForm.value = true;
}

function startEdit(a: Attribute) {
    editingId.value = a.id;
    form.clearErrors();
    form.code = a.code;
    form.name = a.name;
    form.data_type = a.data_type;
    form.unit = a.unit ?? '';
    form.show_unit_in_name = a.show_unit_in_name;
    form.description = a.description;
    form.is_active = a.is_active;
    form.version = a.version;
    optionsText.value = a.options.join('\n');
    showForm.value = true;
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

/** Suggest a code from the name: "Forward Voltage" -> forward_voltage */
function suggestCode() {
    if (!editingId.value && !form.code) {
        form.code = form.name
            .toLowerCase()
            .normalize('NFD')
            .replace(/[^a-z0-9]+/g, '_')
            .replace(/^_+|_+$/g, '')
            .replace(/^(\d)/, 'a_$1');
    }
}

function submit() {
    form.options = optionsText.value.split('\n').map((s) => s.trim()).filter(Boolean);
    const options = { preserveScroll: true, onSuccess: () => (showForm.value = false) };
    if (editingId.value) {
        form.put(route('inventory.settings.attributes.update', editingId.value), options);
    } else {
        form.post(route('inventory.settings.attributes.store'), options);
    }
}

function remove(a: Attribute) {
    if (confirm(`Delete attribute "${a.name}"? It will also be removed from all categories.`)) {
        router.delete(route('inventory.settings.attributes.destroy', a.id), { preserveScroll: true });
    }
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Attributes" />
        <SettingsLayout>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="text-lg font-medium">Technical attributes</h3>
                    <p class="text-sm text-muted-foreground">Fields such as Resistance or Capacitance. Assign them to categories in Categories.</p>
                </div>
                <div class="flex gap-2">
                    <Input v-model="search" placeholder="Search…" class="w-48" />
                    <Button @click="startNew"><Plus /> New attribute</Button>
                </div>
            </div>

            <form v-if="showForm" class="space-y-4 rounded-lg border p-4" @submit.prevent="submit">
                <h4 class="font-medium">{{ editingId ? `Edit attribute: ${editing?.name}` : 'New attribute' }}</h4>
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div class="grid gap-2">
                        <Label for="name">Name</Label>
                        <Input id="name" v-model="form.name" required placeholder="Forward Voltage" @blur="suggestCode" />
                        <InputError :message="form.errors.name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="code">Code (used in name templates)</Label>
                        <Input id="code" v-model="form.code" :disabled="!!editingId" placeholder="forward_voltage" class="font-mono" />
                        <InputError :message="form.errors.code" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="type">Type</Label>
                        <select id="type" v-model="form.data_type" :class="selectClass" :disabled="!!editing && editing.values_count > 0">
                            <option v-for="(label, key) in dataTypes" :key="key" :value="key">{{ label }}</option>
                        </select>
                        <InputError :message="form.errors.data_type" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="unit">Unit</Label>
                        <Input id="unit" v-model="form.unit" placeholder="Ω, F, W, V, A, %" />
                        <InputError :message="form.errors.unit" />
                    </div>
                </div>

                <div v-if="form.data_type === 'option'" class="grid gap-2">
                    <Label for="options">Options (one per line, in display order)</Label>
                    <textarea id="options" v-model="optionsText" rows="6" :class="fieldClass" placeholder="X7R&#10;X5R&#10;C0G/NP0"></textarea>
                    <p class="text-xs text-muted-foreground">Removed options are hidden for new items but kept in items that already use them.</p>
                    <InputError :message="form.errors.options" />
                </div>

                <div class="grid gap-2">
                    <Label for="description">Description</Label>
                    <Input id="description" v-model="form.description" placeholder="Optional help text shown next to the field" />
                </div>

                <div class="flex flex-wrap gap-6 text-sm">
                    <label class="flex items-center gap-2">
                        <input v-model="form.show_unit_in_name" type="checkbox" :class="checkboxClass" /> Show unit in item name (125mW, but 10k without Ω)
                    </label>
                    <label class="flex items-center gap-2"><input v-model="form.is_active" type="checkbox" :class="checkboxClass" /> Active</label>
                </div>
                <p v-if="form.data_type === 'quantity'" class="text-xs text-muted-foreground">
                    Values are typed as 10k, 4k7, 100n, 125m and stored also as numbers, so the search can filter ranges (e.g. 9k–11k).
                </p>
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
                            <th :class="thClass">Name</th>
                            <th :class="thClass">Code</th>
                            <th :class="thClass">Type</th>
                            <th :class="thClass">Unit</th>
                            <th :class="[thClass, 'text-right']">Categories</th>
                            <th :class="[thClass, 'text-right']">Values</th>
                            <th :class="thClass"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="a in filtered" :key="a.id" :class="{ 'opacity-50': !a.is_active }">
                            <td :class="[tdClass, 'font-medium']">
                                {{ a.name }}
                                <div v-if="a.options.length" class="max-w-md truncate text-xs font-normal text-muted-foreground">{{ a.options.join(', ') }}</div>
                            </td>
                            <td :class="[tdClass, 'font-mono text-xs']">{{ a.code }}</td>
                            <td :class="tdClass">{{ dataTypes[a.data_type] ?? a.data_type }}</td>
                            <td :class="tdClass">{{ a.unit }}</td>
                            <td :class="[tdClass, 'text-right']">{{ a.assignments_count }}</td>
                            <td :class="[tdClass, 'text-right']">{{ a.values_count }}</td>
                            <td :class="[tdClass, 'whitespace-nowrap text-right']">
                                <Button variant="ghost" size="icon" title="Edit" @click="startEdit(a)"><Pencil /></Button>
                                <Button variant="ghost" size="icon" title="Delete" :disabled="a.values_count > 0" @click="remove(a)"><Trash2 /></Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
