<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { checkboxClass, tableClass, tdClass, thClass, toolbarSelectClass } from '@/components/erp/ui';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Check, Minus, ShieldAlert } from 'lucide-vue-next';
import { computed } from 'vue';

interface Permission {
    id: number;
    code: string;
    module_code: string;
    description: string;
    is_sensitive: boolean;
}

const props = defineProps<{
    user: {
        id: number;
        name: string;
        email: string;
        backup_email: string | null;
        is_active: boolean;
        is_super_admin: boolean;
        must_change_password: boolean;
        two_factor: 'default' | 'on' | 'off';
        last_login_at: string | null;
        version: number;
    } | null;
    roles: { id: number; code: string; name: string; description: string }[];
    userRoles: number[];
    overrides: Record<string, 'grant' | 'deny'>;
    permissionGroups: { module: string; name: string; permissions: Permission[] }[];
    rolePermissions: Record<string, string[]>;
    canManageRoles: boolean;
    canGrantSuperAdmin: boolean;
    canSecurity: boolean;
    passwordRules: string;
    twoFactorFromRole: string[];
    resetTo: string[];
    isSelf: boolean;
}>();

const { can } = usePermissions();
const isNew = !props.user;
const readOnly = !isNew && !can('core.user.edit');

const breadcrumbs = [
    { title: 'Users', href: '/admin/users' },
    { title: isNew ? 'New user' : props.user!.name, href: '#' },
];

const form = useForm({
    name: props.user?.name ?? '',
    email: props.user?.email ?? '',
    backup_email: props.user?.backup_email ?? '',
    must_change_password: props.user?.must_change_password ?? false,
    two_factor: props.user?.two_factor ?? 'default',
    password: '',
    password_confirmation: '',
    is_active: props.user?.is_active ?? true,
    is_super_admin: props.user?.is_super_admin ?? false,
    roles: [...props.userRoles],
    overrides: { ...props.overrides } as Record<string, 'grant' | 'deny' | null>,
    version: props.user?.version ?? 0,
});

/** Permissions given by the selected roles. */
const fromRoles = computed(() => {
    const result = new Set<string>();
    for (const roleId of form.roles) {
        for (const code of props.rolePermissions[String(roleId)] ?? []) result.add(code);
    }
    return result;
});

function effective(code: string): boolean {
    if (form.is_super_admin) return true;
    const o = form.overrides[code];
    if (o === 'deny') return false;
    if (o === 'grant') return true;
    return fromRoles.value.has(code);
}

function toggleRole(id: number) {
    form.roles = form.roles.includes(id) ? form.roles.filter((r) => r !== id) : [...form.roles, id];
}

function submit() {
    if (isNew) {
        form.post(route('admin.users.store'));
    } else {
        form.put(route('admin.users.update', props.user!.id), { preserveScroll: true });
    }
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="isNew ? 'New user' : user!.name" />
        <form class="max-w-5xl space-y-8 px-4 py-6" @submit.prevent="submit">
            <Heading :title="isNew ? 'New user' : user!.name" :description="isNew ? 'Create an account. The user can change the password later in Settings.' : user!.email" />
            <FlashMessage />

            <!-- account -->
            <section class="grid gap-4 sm:grid-cols-2">
                <div class="grid gap-2">
                    <Label for="name">Name</Label>
                    <Input id="name" v-model="form.name" required :disabled="readOnly" />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="email">Email (login)</Label>
                    <Input id="email" v-model="form.email" type="email" required :disabled="readOnly" />
                    <InputError :message="form.errors.email" />
                </div>
                <div class="grid gap-2 sm:col-span-2">
                    <Label for="backup_email">Backup e-mail (password reset and login codes – not for login)</Label>
                    <Input id="backup_email" v-model="form.backup_email" type="email" :disabled="readOnly" placeholder="e.g. a private e-mail" />
                    <InputError :message="form.errors.backup_email" />
                </div>
                <div class="grid gap-2">
                    <Label for="password">{{ isNew ? 'Password' : 'New password (leave empty to keep)' }}</Label>
                    <Input id="password" v-model="form.password" type="password" autocomplete="new-password" :required="isNew" :disabled="readOnly" />
                    <InputError :message="form.errors.password" />
                </div>
                <div class="grid gap-2">
                    <Label for="password_confirmation">Repeat password</Label>
                    <Input id="password_confirmation" v-model="form.password_confirmation" type="password" autocomplete="new-password" :disabled="readOnly" />
                </div>
                <div class="flex flex-wrap gap-6 text-sm sm:col-span-2">
                    <label class="flex items-center gap-2">
                        <input v-model="form.is_active" type="checkbox" :class="checkboxClass" :disabled="readOnly || isSelf" /> Active (can log in)
                    </label>
                    <label v-if="canGrantSuperAdmin" class="flex items-center gap-2">
                        <input v-model="form.is_super_admin" type="checkbox" :class="checkboxClass" /> Super Admin (full access to everything)
                    </label>
                </div>
                <div class="flex flex-wrap items-center gap-6 text-sm sm:col-span-2">
                    <label class="flex items-center gap-2">
                        <input v-model="form.must_change_password" type="checkbox" :class="checkboxClass" :disabled="readOnly" /> Must change the password at the next login
                    </label>
                    <label v-if="canSecurity" class="flex items-center gap-2"
                        >Two-step login (code by e-mail)
                        <select v-model="form.two_factor" class="h-8 rounded-md border border-input bg-background px-2 text-sm">
                            <option value="default">as the roles say{{ twoFactorFromRole.length ? ' (on – ' + twoFactorFromRole.join(', ') + ')' : ' (off)' }}</option>
                            <option value="on">always on</option>
                            <option value="off">off for this user</option>
                        </select>
                    </label>
                </div>
                <InputError :message="form.errors.is_active" class="sm:col-span-2" />
                <InputError :message="form.errors.two_factor" class="sm:col-span-2" />
                <p class="text-xs text-muted-foreground sm:col-span-2">{{ passwordRules }}</p>
                <div v-if="!isNew" class="flex flex-wrap items-center gap-3 rounded-lg border p-3 text-sm sm:col-span-2">
                    <span v-if="resetTo.length" class="flex-1">Reset link and login codes go to: <b>{{ resetTo.join(', ') }}</b></span>
                    <span v-else class="flex-1 text-destructive">No e-mail for the password reset – add a backup e-mail (and save).</span>
                    <Button
                        v-if="!readOnly"
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="!resetTo.length"
                        @click="router.post(route('admin.users.reset-link', user!.id), {}, { preserveScroll: true })"
                        >Send reset link</Button
                    >
                </div>
            </section>

            <!-- roles -->
            <section class="space-y-3">
                <h3 class="text-lg font-medium">Roles</h3>
                <p v-if="!canManageRoles" class="text-sm text-muted-foreground">You can see the roles, but changing them requires the "Create and edit roles" permission.</p>
                <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                    <label
                        v-for="role in roles"
                        :key="role.id"
                        :class="['flex cursor-pointer items-start gap-3 rounded-lg border p-3', form.roles.includes(role.id) ? 'border-primary bg-muted' : '']"
                    >
                        <input
                            type="checkbox"
                            :class="[checkboxClass, 'mt-0.5']"
                            :checked="form.roles.includes(role.id)"
                            :disabled="!canManageRoles || form.is_super_admin"
                            @change="toggleRole(role.id)"
                        />
                        <span>
                            <span class="block text-sm font-medium">{{ role.name }}</span>
                            <span v-if="role.description" class="block text-xs text-muted-foreground">{{ role.description }}</span>
                        </span>
                    </label>
                </div>
            </section>

            <!-- permissions -->
            <section class="space-y-3">
                <h3 class="text-lg font-medium">Permissions</h3>
                <p class="text-sm text-muted-foreground">
                    Permissions come from the roles. Use "Exception" only for individual cases: <b>Allow</b> adds a permission, <b>Deny</b> always
                    removes it.
                </p>
                <p v-if="form.is_super_admin" class="flex items-center gap-2 text-sm text-amber-700"><ShieldAlert class="size-4" /> A Super Admin has every permission.</p>

                <div v-for="group in permissionGroups" :key="group.module" class="overflow-x-auto rounded-lg border">
                    <table :class="tableClass">
                        <thead>
                            <tr>
                                <th :class="[thClass, 'w-1/2']">{{ group.name }}</th>
                                <th :class="[thClass, 'text-center']">From roles</th>
                                <th :class="thClass">Exception</th>
                                <th :class="[thClass, 'text-center']">Result</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in group.permissions" :key="p.id">
                                <td :class="tdClass">
                                    <div :class="{ 'text-amber-700 dark:text-amber-400': p.is_sensitive }">{{ p.description }}</div>
                                    <div class="font-mono text-xs text-muted-foreground">{{ p.code }}</div>
                                </td>
                                <td :class="[tdClass, 'text-center']">
                                    <Check v-if="fromRoles.has(p.code)" class="mx-auto size-4" />
                                    <Minus v-else class="mx-auto size-4 text-muted-foreground" />
                                </td>
                                <td :class="tdClass">
                                    <select v-model="form.overrides[p.code]" :class="[toolbarSelectClass, 'h-8 w-32 py-0']" :disabled="!canManageRoles || form.is_super_admin">
                                        <option :value="undefined">—</option>
                                        <option value="grant">Allow</option>
                                        <option value="deny">Deny</option>
                                    </select>
                                </td>
                                <td :class="[tdClass, 'text-center']">
                                    <span v-if="effective(p.code)" class="font-medium text-green-700 dark:text-green-400">Yes</span>
                                    <span v-else class="text-muted-foreground">No</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <InputError :message="form.errors.general" />
            <div class="flex gap-2">
                <Button v-if="!readOnly" type="submit" :disabled="form.processing">{{ isNew ? 'Create user' : 'Save' }}</Button>
                <Button variant="ghost" as-child><Link :href="route('admin.users.index')">Back</Link></Button>
            </div>
        </form>
    </AppLayout>
</template>
