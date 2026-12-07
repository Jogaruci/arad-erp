<script setup lang="ts">
import { checkboxClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/inventory/SettingsLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { watch } from 'vue';

const props = defineProps<{
    available: Record<string, string>;
    selected: string[];
    version: number;
    attributeColumns: { name: string; section: string; category: string | null }[];
}>();

const breadcrumbs = [
    { title: 'Inventory Settings', href: '/inventory/settings' },
    { title: 'List columns', href: '/inventory/settings/list-columns' },
];

const form = useForm({ columns: [...props.selected], version: props.version });
watch(
    () => props.version,
    (v) => (form.version = v),
);

function toggle(key: string) {
    form.columns = form.columns.includes(key) ? form.columns.filter((c) => c !== key) : [...form.columns, key];
}

const submit = () => form.put(route('inventory.settings.list-columns.update'), { preserveScroll: true, preserveState: true });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="List columns" />
        <SettingsLayout>
            <div>
                <h3 class="text-lg font-medium">List columns</h3>
                <p class="text-sm text-muted-foreground">
                    Default columns: Code, icon, Name, Part No., Category, Image. Choose additional columns for the item list. A section or category can
                    have its own columns in
                    <Link :href="route('inventory.settings.list-layouts.index')" class="underline">List layouts</Link>; this page sets the default.
                </p>
            </div>

            <form class="space-y-4" @submit.prevent="submit">
                <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                    <label
                        v-for="(label, key) in available"
                        :key="key"
                        :class="['flex cursor-pointer items-center gap-3 rounded-lg border p-3 text-sm', form.columns.includes(key) ? 'border-primary bg-muted' : '']"
                    >
                        <input type="checkbox" :class="checkboxClass" :checked="form.columns.includes(key)" @change="toggle(key)" />
                        {{ label }}
                    </label>
                </div>
                <InputError :message="form.errors.general" />
                <Button type="submit" :disabled="form.processing">Save</Button>
            </form>

            <div class="space-y-2">
                <h4 class="font-medium">Technical attribute columns</h4>
                <p class="text-sm text-muted-foreground">
                    Set per attribute in
                    <Link :href="route('inventory.settings.categories.index')" class="underline">Categories</Link>
                    (checkbox "List column"). Shown in the section where they are used, up to 6.
                </p>
                <ul class="list-inside list-disc text-sm">
                    <li v-for="(a, i) in attributeColumns" :key="i">{{ a.name }} <span class="text-muted-foreground">– {{ a.section }}{{ a.category ? ` › ${a.category}` : '' }}</span></li>
                    <li v-if="!attributeColumns.length" class="list-none text-muted-foreground">None yet.</li>
                </ul>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
