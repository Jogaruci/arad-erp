<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { checkboxClass, tableClass, tdClass, thClass } from '@/components/erp/ui';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Trash2 } from 'lucide-vue-next';
import { computed, watch } from 'vue';

interface Permission {
    id: number;
    code: string;
    description: string;
    is_sensitive: boolean;
}
interface Group {
    module: string;
    name: string;
    resources: { resource: string; permissions: Permission[] }[];
}

const props = defineProps<{
    role: { id: number; code: string; name: string; description: string; is_system: boolean; version: number };
    groups: Group[];
    selected: number[];
    users: { id: number; name: string; email: string; is_active: boolean }[];
}>();

const { can } = usePermissions();
const canManage = can('core.role.manage');

const breadcrumbs = [
    { title: 'Roles & Permissions', href: '/admin/roles' },
    { title: props.role.name, href: '#' },
];

const form = useForm({
    name: props.role.name,
    description: props.role.description,
    permissions: [...props.selected],
    version: props.role.version,
});

// after saving, take the new version from the server
watch(
    () => props.role.version,
    (v) => (form.version = v),
);

const chosen = computed(() => new Set(form.permissions));

function toggle(id: number) {
    form.permissions = chosen.value.has(id) ? form.permissions.filter((p) => p !== id) : [...form.permissions, id];
}

function setAll(perms: Permission[], on: boolean) {
    const ids = new Set(perms.map((p) => p.id));
    form.permissions = on ? [...new Set([...form.permissions, ...ids])] : form.permissions.filter((p) => !ids.has(p));
}

const allOf = (g: Group) => g.resources.flatMap((r) => r.permissions);
const resourceLabel = (r: string) => r.charAt(0).toUpperCase() + r.slice(1).replace(/_/g, ' ');

function submit() {
    form.put(route('admin.roles.update', props.role.id), { preserveScroll: true, preserveState: true });
}

function remove() {
    if (confirm(`Delete role "${props.role.name}"?`)) {
        router.delete(route('admin.roles.destroy', props.role.id));
    }
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="role.name" />
        <form class="max-w-5xl space-y-6 px-4 py-6" @submit.prevent="submit">
            <div class="flex items-start justify-between gap-2">
                <Heading :title="`Role: ${role.name}`" :description="role.is_system ? 'System role – it cannot be deleted.' : 'Permissions of this role'" />
                <Button v-if="canManage && !role.is_system" type="button" variant="outline" @click="remove"><Trash2 /> Delete role</Button>
            </div>
            <FlashMessage />

            <div class="grid gap-4 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="name">Name</Label>
                    <Input id="name" v-model="form.name" required :disabled="!canManage" />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="description">Description</Label>
                    <Input id="description" v-model="form.description" :disabled="!canManage" />
                </div>
            </div>

            <div v-for="g in groups" :key="g.module" class="overflow-x-auto rounded-lg border">
                <table :class="tableClass">
                    <thead>
                        <tr>
                            <th :class="thClass" colspan="2">
                                <div class="flex items-center justify-between">
                                    <span class="text-sm normal-case text-foreground">{{ g.name }}</span>
                                    <span v-if="canManage" class="space-x-3 normal-case">
                                        <button type="button" class="underline" @click="setAll(allOf(g), true)">select all</button>
                                        <button type="button" class="underline" @click="setAll(allOf(g), false)">clear</button>
                                    </span>
                                </div>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in g.resources" :key="r.resource">
                            <td :class="[tdClass, 'w-40 align-top font-medium']">{{ resourceLabel(r.resource) }}</td>
                            <td :class="tdClass">
                                <div class="flex flex-wrap gap-x-6 gap-y-2">
                                    <label v-for="p in r.permissions" :key="p.id" class="flex items-center gap-2" :title="p.code">
                                        <input type="checkbox" :class="checkboxClass" :checked="chosen.has(p.id)" :disabled="!canManage" @change="toggle(p.id)" />
                                        <span :class="{ 'text-amber-700 dark:text-amber-400': p.is_sensitive }">{{ p.description }}</span>
                                    </label>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="text-xs text-muted-foreground">Permissions in amber are sensitive (deleting, prices, settings).</p>

            <InputError :message="form.errors.general" />
            <div class="flex gap-2">
                <Button v-if="canManage" type="submit" :disabled="form.processing">Save</Button>
                <Button variant="ghost" as-child><Link :href="route('admin.roles.index')">Back</Link></Button>
            </div>

            <section v-if="users.length" class="space-y-2">
                <h3 class="font-medium">Users with this role</h3>
                <ul class="text-sm">
                    <li v-for="u in users" :key="u.id" :class="{ 'opacity-50': !u.is_active }">
                        <Link :href="route('admin.users.edit', u.id)" class="hover:underline">{{ u.name }}</Link>
                        <span class="text-muted-foreground"> · {{ u.email }}</span>
                    </li>
                </ul>
            </section>
        </form>
    </AppLayout>
</template>
