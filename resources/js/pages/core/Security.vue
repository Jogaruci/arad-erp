<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Save, ShieldCheck } from 'lucide-vue-next';

const props = defineProps<{
    settings: {
        password_min: number;
        password_mixed: boolean;
        password_numbers: boolean;
        password_symbols: boolean;
        weak_password_change: boolean;
        session_minutes: number;
        code_minutes: number;
        remember_days: number;
    };
    roles: { id: number; name: string; code: string; two_factor: boolean; users: number }[];
    users: { id: number; name: string; email: string; two_factor: 'on' | 'off' }[];
    mustChange: number;
    mailOn: boolean;
}>();

const breadcrumbs = [{ title: 'Security', href: '/admin/security' }];
const form = useForm({ ...props.settings });
const save = () => form.put(route('admin.security.update'), { preserveScroll: true });
const toggleRole = (r: { id: number; name: string; two_factor: boolean }) => {
    const on = !r.two_factor;
    if (on && !props.mailOn && !confirm('The system e-mail does not seem to be set up – users would not get the code. Switch on anyway?')) return;
    router.put(route('admin.security.role', r.id), { two_factor: on }, { preserveScroll: true });
};
const inp = 'mt-1 h-9 w-28 rounded-md border border-input bg-background px-2 text-sm';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Security" />
        <div class="max-w-4xl space-y-6 px-4 py-6">
            <FlashMessage />
            <Heading title="Security" description="Password rules, session length and two-step login with a code sent by e-mail." />

            <form class="space-y-6" @submit.prevent="save">
                <section class="rounded-xl border p-4">
                    <h3 class="mb-3 font-semibold">Password rules</h3>
                    <div class="flex flex-wrap items-end gap-6 text-sm">
                        <label>Minimum length<input v-model.number="form.password_min" type="number" min="6" max="64" :class="inp" /></label>
                        <label class="flex items-center gap-2"><input v-model="form.password_mixed" type="checkbox" class="size-4" /> Upper and lower case letters</label>
                        <label class="flex items-center gap-2"><input v-model="form.password_numbers" type="checkbox" class="size-4" /> At least one digit</label>
                        <label class="flex items-center gap-2"><input v-model="form.password_symbols" type="checkbox" class="size-4" /> At least one symbol</label>
                    </div>
                    <label class="mt-4 flex items-start gap-2 text-sm">
                        <input v-model="form.weak_password_change" type="checkbox" class="mt-0.5 size-4" />
                        <span
                            >When a user logs in with a password that does not meet these rules, open the password page at once – the user can work only after changing it.
                            <span class="text-muted-foreground">(The ERP can check a password only at login, it never stores it readable.)</span></span
                        >
                    </label>
                    <p class="mt-2 text-xs text-muted-foreground">
                        The rules apply to every new password: new accounts, password change, reset, accounts made by HR. Users waiting to change the password now:
                        <b>{{ mustChange }}</b>. To ask one user, tick “Must change the password at the next login” on the user page.
                    </p>
                    <InputError :message="form.errors.password_min" />
                </section>

                <section class="rounded-xl border p-4">
                    <h3 class="mb-3 font-semibold">Session and two-step login</h3>
                    <div class="flex flex-wrap items-end gap-6 text-sm">
                        <label
                            >Log out after inactivity (minutes)<input v-model.number="form.session_minutes" type="number" min="5" max="10080" :class="inp"
                        /></label>
                        <label>Login code valid (minutes)<input v-model.number="form.code_minutes" type="number" min="2" max="60" :class="inp" /></label>
                        <label
                            >Do not ask for the code again in the same browser for (days, 0 = every login)<input
                                v-model.number="form.remember_days"
                                type="number"
                                min="0"
                                max="365"
                                :class="inp"
                        /></label>
                    </div>
                    <InputError :message="form.errors.session_minutes || form.errors.code_minutes || form.errors.remember_days" />
                </section>

                <Button type="submit" :disabled="form.processing"><Save /> Save</Button>
            </form>

            <section class="rounded-xl border p-4">
                <h3 class="mb-1 flex items-center gap-2 font-semibold"><ShieldCheck class="size-4 text-primary" /> Two-step login by role</h3>
                <p class="mb-3 text-sm text-muted-foreground">
                    After the password, the user enters a 6-digit code sent to the account e-mail and the backup e-mail. Switched on here for everyone with the role, or for
                    a single user on the user page (Administration → Users: “always on” / “off for this user”).
                </p>
                <p v-if="!mailOn" class="mb-3 rounded-md bg-amber-50 p-2 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
                    The system e-mail is not set up (Administration → E-mail) – set it up before switching two-step login on.
                </p>
                <div class="divide-y rounded-lg border">
                    <div v-for="r in roles" :key="r.id" class="flex items-center gap-3 px-3 py-2 text-sm">
                        <span class="flex-1">{{ r.name }} <span class="text-xs text-muted-foreground">· {{ r.users }} user(s)</span></span>
                        <button
                            type="button"
                            :class="['rounded px-2.5 py-1 text-xs font-medium', r.two_factor ? 'bg-green-100 text-green-800 dark:bg-green-950 dark:text-green-300' : 'bg-muted text-muted-foreground']"
                            @click="toggleRole(r)"
                        >
                            {{ r.two_factor ? 'On' : 'Off' }}
                        </button>
                    </div>
                </div>
                <div v-if="users.length" class="mt-4">
                    <h4 class="mb-1 text-sm font-medium">Users with their own setting</h4>
                    <div class="divide-y rounded-lg border text-sm">
                        <div v-for="u in users" :key="u.id" class="flex items-center gap-3 px-3 py-1.5">
                            <Link :href="route('admin.users.edit', u.id)" class="flex-1 hover:underline">{{ u.name }}</Link>
                            <span :class="u.two_factor === 'on' ? 'text-green-700' : 'text-muted-foreground'">{{ u.two_factor === 'on' ? 'always on' : 'off' }}</span>
                            <button type="button" class="text-xs text-primary hover:underline" @click="router.delete(route('admin.security.devices', u.id), { preserveScroll: true })">
                                Forget trusted browsers
                            </button>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
