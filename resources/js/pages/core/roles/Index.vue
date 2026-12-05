<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { selectClass, tableClass, tdClass, thClass } from '@/components/erp/ui';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Lock, Plus } from 'lucide-vue-next';
import { ref } from 'vue';

interface Role {
    id: number;
    code: string;
    name: string;
    description: string;
    is_system: boolean;
    users_count: number;
    permissions_count: number;
}

defineProps<{ roles: Role[]; permissionsTotal: number }>();

const { can } = usePermissions();
const breadcrumbs = [{ title: 'Roles & Permissions', href: '/admin/roles' }];

const showForm = ref(false);
const form = useForm({ name: '', description: '', copy_from: null as number | null });
const submit = () => form.post(route('admin.roles.store'));
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Roles & Permissions" />
        <div class="space-y-6 px-4 py-6">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <Heading title="Roles & Permissions" description="A role is a set of permissions. Users can have several roles." />
                <Button v-if="can('core.role.manage')" @click="showForm = !showForm"><Plus /> New role</Button>
            </div>

            <FlashMessage />

            <form v-if="showForm" class="grid max-w-3xl gap-4 rounded-lg border p-4 sm:grid-cols-3" @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="name">Name</Label>
                    <Input id="name" v-model="form.name" required placeholder="Warehouse Clerk" />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="copy">Copy permissions from</Label>
                    <select id="copy" v-model="form.copy_from" :class="selectClass">
                        <option :value="null">— start empty —</option>
                        <option v-for="r in roles" :key="r.id" :value="r.id">{{ r.name }}</option>
                    </select>
                </div>
                <div class="grid gap-2">
                    <Label for="description">Description</Label>
                    <Input id="description" v-model="form.description" />
                </div>
                <div class="sm:col-span-3"><Button type="submit" :disabled="form.processing">Create and set permissions</Button></div>
            </form>

            <div class="overflow-x-auto rounded-lg border">
                <table :class="tableClass">
                    <thead>
                        <tr>
                            <th :class="thClass">Role</th>
                            <th :class="thClass">Description</th>
                            <th :class="[thClass, 'text-right']">Users</th>
                            <th :class="[thClass, 'text-right']">Permissions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in roles" :key="r.id" class="hover:bg-muted/50">
                            <td :class="[tdClass, 'font-medium']">
                                <Link :href="route('admin.roles.edit', r.id)" class="hover:underline">{{ r.name }}</Link>
                                <Lock v-if="r.is_system" class="ml-1 inline size-3.5 text-muted-foreground" title="System role (cannot be deleted)" />
                            </td>
                            <td :class="[tdClass, 'text-muted-foreground']">{{ r.description }}</td>
                            <td :class="[tdClass, 'text-right']">{{ r.users_count }}</td>
                            <td :class="[tdClass, 'text-right']">{{ r.permissions_count }} / {{ permissionsTotal }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
