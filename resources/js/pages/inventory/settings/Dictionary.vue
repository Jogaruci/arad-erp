<script setup lang="ts">
import { checkboxClass, fieldClass, tableClass, tdClass, thClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/inventory/SettingsLayout.vue';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Check, Pencil, Plus, Trash2 } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface Field {
    key: string;
    label: string;
    type: 'text' | 'url' | 'textarea' | 'integer' | 'boolean' | 'code';
    default: unknown;
}
type Row = Record<string, unknown> & { id: number; version: number };

const props = defineProps<{
    list: string;
    lists: { key: string; title: string }[];
    title: string;
    singular: string;
    description: string;
    fields: Field[];
    rows: Row[];
    usage: Record<string, number> | null;
}>();

const breadcrumbs = computed(() => [
    { title: 'Inventory Settings', href: '/inventory/settings' },
    { title: props.title, href: `/inventory/settings/lists/${props.list}` },
]);

const search = ref('');
const filtered = computed(() => {
    const q = search.value.trim().toLowerCase();
    if (!q) return props.rows;
    return props.rows.filter((r) =>
        props.fields.some((f) => typeof r[f.key] === 'string' && (r[f.key] as string).toLowerCase().includes(q)),
    );
});

function emptyValues(): Record<string, unknown> {
    const values: Record<string, unknown> = { version: 0 };
    for (const f of props.fields) {
        values[f.key] = f.default ?? (f.type === 'boolean' ? false : f.type === 'integer' ? 0 : '');
    }
    return values;
}

const form = useForm(emptyValues());
const editingId = ref<number | null>(null);
const showForm = ref(false);

function startNew() {
    editingId.value = null;
    form.defaults(emptyValues());
    form.reset();
    form.clearErrors();
    showForm.value = true;
}

function startEdit(row: Row) {
    editingId.value = row.id;
    form.clearErrors();
    for (const f of props.fields) {
        (form as unknown as Record<string, unknown>)[f.key] = row[f.key] ?? (f.type === 'boolean' ? false : '');
    }
    (form as unknown as Record<string, unknown>).version = row.version;
    showForm.value = true;
}

function submit() {
    const options = { preserveScroll: true, onSuccess: () => (showForm.value = false) };
    if (editingId.value) {
        form.put(route('inventory.settings.lists.update', { list: props.list, id: editingId.value }), options);
    } else {
        form.post(route('inventory.settings.lists.store', { list: props.list }), options);
    }
}

// deleting a used entry: choose the entry that replaces it on all items
const used = (row: Row) => props.usage?.[String(row.id)] ?? 0;
const replacing = ref<Row | null>(null);
const replaceWith = ref<number | null>(null);
const replaceSearch = ref('');
const replaceOptions = computed(() => {
    const q = replaceSearch.value.trim().toLowerCase();
    return props.rows.filter((r) => r.id !== replacing.value?.id && (!q || String(r.name ?? '').toLowerCase().includes(q)));
});
const deleting = ref(false);
function remove(row: Row) {
    const name = (row.name ?? row.code ?? '') as string;
    if (props.usage && used(row) > 0) {
        replacing.value = row;
        replaceWith.value = null;
        replaceSearch.value = '';
        return;
    }
    if (confirm(`Delete ${props.singular} "${name}"?`)) {
        router.delete(route('inventory.settings.lists.destroy', { list: props.list, id: row.id }), { preserveScroll: true });
    }
}
function replaceAndDelete() {
    if (!replacing.value || !replaceWith.value) return;
    deleting.value = true;
    router.delete(route('inventory.settings.lists.destroy', { list: props.list, id: replacing.value.id }), {
        data: { replace_with: replaceWith.value },
        preserveScroll: true,
        onSuccess: () => (replacing.value = null),
        onFinish: () => (deleting.value = false),
    });
}

const errors = computed(() => form.errors as Record<string, string | undefined>);
const values = computed(() => form as unknown as Record<string, unknown>);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="title" />
        <SettingsLayout>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="text-lg font-medium">{{ title }}</h3>
                    <p class="text-sm text-muted-foreground">{{ description }}</p>
                </div>
                <div class="flex gap-2">
                    <Input v-model="search" placeholder="Search…" class="w-48" />
                    <Button @click="startNew"><Plus /> Add {{ singular }}</Button>
                </div>
            </div>

            <form v-if="showForm" class="space-y-4 rounded-lg border p-4" @submit.prevent="submit">
                <h4 class="font-medium">{{ editingId ? `Edit ${singular}` : `New ${singular}` }}</h4>
                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <template v-for="f in fields" :key="f.key">
                        <label v-if="f.type === 'boolean'" class="flex items-center gap-2 self-end pb-2 text-sm">
                            <input v-model="values[f.key]" type="checkbox" :class="checkboxClass" /> {{ f.label }}
                        </label>
                        <div v-else :class="['grid gap-2', f.type === 'textarea' ? 'sm:col-span-2 lg:col-span-3' : '']">
                            <Label :for="f.key">{{ f.label }}</Label>
                            <textarea v-if="f.type === 'textarea'" :id="f.key" v-model="values[f.key]" rows="2" :class="fieldClass"></textarea>
                            <Input
                                v-else
                                :id="f.key"
                                v-model="values[f.key]"
                                :type="f.type === 'integer' ? 'number' : f.type === 'url' ? 'url' : 'text'"
                                :class="f.type === 'code' ? 'font-mono uppercase' : ''"
                            />
                            <InputError :message="errors[f.key]" />
                        </div>
                    </template>
                </div>
                <InputError :message="errors.general" />
                <div class="flex gap-2">
                    <Button type="submit" :disabled="form.processing">Save</Button>
                    <Button type="button" variant="ghost" @click="showForm = false">Cancel</Button>
                </div>
            </form>

            <div class="overflow-x-auto rounded-lg border">
                <table :class="tableClass">
                    <thead>
                        <tr>
                            <th v-for="f in fields" :key="f.key" :class="[thClass, f.type === 'boolean' ? 'text-center' : '']">{{ f.label }}</th>
                            <th v-if="usage" :class="[thClass, 'text-right']">Items</th>
                            <th :class="thClass"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in filtered" :key="row.id" :class="{ 'opacity-50': row.is_active === false }">
                            <td v-for="f in fields" :key="f.key" :class="[tdClass, f.type === 'boolean' ? 'text-center' : '', f.type === 'code' ? 'font-mono' : '']">
                                <Check v-if="f.type === 'boolean' && row[f.key]" class="mx-auto size-4" />
                                <a v-else-if="f.type === 'url' && row[f.key]" :href="String(row[f.key])" target="_blank" rel="noopener" class="underline">
                                    {{ row[f.key] }}
                                </a>
                                <span v-else-if="f.type !== 'boolean'" class="whitespace-pre-line">{{ row[f.key] }}</span>
                            </td>
                            <td v-if="usage" :class="[tdClass, 'text-right tabular-nums text-muted-foreground']">{{ used(row) || '–' }}</td>
                            <td :class="[tdClass, 'whitespace-nowrap text-right']">
                                <Button variant="ghost" size="icon" title="Edit" @click="startEdit(row)"><Pencil /></Button>
                                <Button variant="ghost" size="icon" title="Delete" @click="remove(row)"><Trash2 /></Button>
                            </td>
                        </tr>
                        <tr v-if="!filtered.length">
                            <td :class="[tdClass, 'text-muted-foreground']" :colspan="fields.length + (usage ? 2 : 1)">Nothing found.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </SettingsLayout>

        <Dialog :open="!!replacing" @update:open="(v: boolean) => !v && (replacing = null)">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Delete {{ singular }} “{{ replacing?.name }}”</DialogTitle>
                    <DialogDescription>
                        It is used by {{ replacing ? used(replacing) : 0 }} item(s). Choose the {{ singular }} that replaces it – all these items move to it, then “{{
                            replacing?.name
                        }}” is deleted.
                    </DialogDescription>
                </DialogHeader>
                <input v-model="replaceSearch" :class="fieldClass" placeholder="Find…" />
                <div class="max-h-64 overflow-y-auto rounded-md border">
                    <label
                        v-for="r in replaceOptions"
                        :key="r.id"
                        :class="['flex cursor-pointer items-center gap-2 border-b px-3 py-1.5 text-sm last:border-0', replaceWith === r.id ? 'bg-accent' : 'hover:bg-muted']"
                    >
                        <input v-model="replaceWith" type="radio" :value="r.id" />
                        <span class="flex-1" :class="{ 'opacity-50': r.is_active === false }">{{ r.name }}</span>
                        <span class="text-xs text-muted-foreground">{{ used(r) || '' }}</span>
                    </label>
                    <p v-if="!replaceOptions.length" class="px-3 py-2 text-sm text-muted-foreground">Nothing found.</p>
                </div>
                <DialogFooter>
                    <Button variant="ghost" @click="replacing = null">Cancel</Button>
                    <Button variant="destructive" :disabled="!replaceWith || deleting" @click="replaceAndDelete">Replace and delete</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
