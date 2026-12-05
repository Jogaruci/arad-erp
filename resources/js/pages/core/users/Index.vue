<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { tableClass, tdClass, thClass } from '@/components/erp/ui';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { Plus, ShieldCheck } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface UserRow {
    id: number;
    name: string;
    email: string;
    is_active: boolean;
    is_super_admin: boolean;
    last_login_at: string | null;
    roles: string;
}

const props = defineProps<{ users: UserRow[] }>();
const { can } = usePermissions();

const breadcrumbs = [{ title: 'Users', href: '/admin/users' }];
const search = ref('');
const showInactive = ref(false);

const filtered = computed(() => {
    const q = search.value.trim().toLowerCase();
    return props.users.filter(
        (u) => (showInactive.value || u.is_active) && (!q || `${u.name} ${u.email} ${u.roles}`.toLowerCase().includes(q)),
    );
});

const formatDate = (value: string | null) => {
    if (!value) return '—';
    const d = new Date(value);
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Users" />
        <div class="space-y-6 px-4 py-6">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <Heading title="Users" description="Accounts, roles and individual permissions" />
                <div class="flex items-center gap-3">
                    <label class="flex items-center gap-2 text-sm"><input v-model="showInactive" type="checkbox" /> Show inactive</label>
                    <Input v-model="search" placeholder="Search…" class="w-56" />
                    <Button v-if="can('core.user.create')" as-child>
                        <Link :href="route('admin.users.create')"><Plus /> New user</Link>
                    </Button>
                </div>
            </div>

            <FlashMessage />

            <div class="overflow-x-auto rounded-lg border">
                <table :class="tableClass">
                    <thead>
                        <tr>
                            <th :class="thClass">Name</th>
                            <th :class="thClass">Email</th>
                            <th :class="thClass">Roles</th>
                            <th :class="thClass">Last login</th>
                            <th :class="thClass">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="u in filtered" :key="u.id" :class="['hover:bg-muted/50', { 'opacity-50': !u.is_active }]">
                            <td :class="[tdClass, 'font-medium']">
                                <Link :href="route('admin.users.edit', u.id)" class="hover:underline">{{ u.name }}</Link>
                                <ShieldCheck v-if="u.is_super_admin" class="ml-1 inline size-4 text-amber-600" title="Super Admin" />
                            </td>
                            <td :class="tdClass">{{ u.email }}</td>
                            <td :class="tdClass">{{ u.is_super_admin ? 'Super Admin' : u.roles || '—' }}</td>
                            <td :class="tdClass">{{ formatDate(u.last_login_at) }}</td>
                            <td :class="tdClass">{{ u.is_active ? 'Active' : 'Inactive' }}</td>
                        </tr>
                        <tr v-if="!filtered.length">
                            <td :class="[tdClass, 'text-muted-foreground']" colspan="5">No users found.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
