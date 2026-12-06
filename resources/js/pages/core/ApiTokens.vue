<script setup lang="ts">
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { selectClass } from '@/components/erp/ui';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';

const props = defineProps<{
    tokens: {
        id: number;
        name: string;
        token_hint: string;
        abilities: string[];
        last_used_at: string | null;
        last_used_ip: string | null;
        revoked_at: string | null;
        created_at: string;
        user: string | null;
        created_by: string | null;
    }[];
    abilities: Record<string, string>;
    users: { id: number; name: string; email: string }[];
    newToken: string | null;
    baseUrl: string;
}>();

const breadcrumbs = [{ title: 'API tokens', href: '/admin/api-tokens' }];
const form = useForm({ name: 'Aster Data', user_id: props.users[0]?.id ?? null, abilities: Object.keys(props.abilities) });
const submit = () => form.post(route('admin.api-tokens.store'), { preserveScroll: true });
const revoke = (id: number, name: string) => confirm(`Revoke the token "${name}"? Systems using it stop working at once.`) && router.post(route('admin.api-tokens.revoke', id), {}, { preserveScroll: true });
const dt = (v: string | null) => (v ? new Date(v).toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '–');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="API tokens" />
        <div class="max-w-5xl space-y-6 px-4 py-6">
            <Heading title="API tokens" description="Access for other systems (Aster Data, later the distributor portal). Each system gets its own token; revoke it when it is no longer used." />
            <FlashMessage />

            <div v-if="newToken" class="space-y-2 rounded-lg border border-amber-300 bg-amber-50 p-4 text-amber-950">
                <div class="font-semibold">New token – copy it now, it is shown only once:</div>
                <div class="flex items-center gap-2 rounded bg-white p-2 font-mono text-sm break-all">{{ newToken }}<CopyText :text="newToken" /></div>
                <div class="text-xs">Send it with every request: <code>Authorization: Bearer &lt;token&gt;</code> · API address: <code>{{ baseUrl }}</code></div>
            </div>

            <form class="grid gap-3 rounded-lg border p-4 sm:grid-cols-[1fr_1fr_auto]" @submit.prevent="submit">
                <div class="grid gap-1.5">
                    <Label>Name (system)</Label>
                    <Input v-model="form.name" required />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-1.5">
                    <Label>Acts as user (shown in the history)</Label>
                    <select v-model="form.user_id" :class="selectClass">
                        <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }} ({{ u.email }})</option>
                    </select>
                </div>
                <div class="flex items-end"><Button type="submit" :disabled="form.processing || !form.abilities.length">Create token</Button></div>
                <div class="space-y-1 sm:col-span-3">
                    <Label>May do</Label>
                    <label v-for="(label, key) in abilities" :key="key" class="flex items-center gap-2 text-sm">
                        <input v-model="form.abilities" type="checkbox" :value="key" class="size-4" /> {{ label }} <code class="text-xs text-muted-foreground">{{ key }}</code>
                    </label>
                    <InputError :message="form.errors.abilities" />
                </div>
            </form>

            <div class="overflow-x-auto rounded-lg border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="px-3 py-2">Name</th>
                            <th class="px-3 py-2">May do</th>
                            <th class="px-3 py-2">Acts as</th>
                            <th class="px-3 py-2">Last used</th>
                            <th class="px-3 py-2">Created</th>
                            <th class="px-3 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="t in tokens" :key="t.id" :class="['border-b', t.revoked_at ? 'text-muted-foreground line-through' : '']">
                            <td class="px-3 py-2">
                                <div class="font-medium">{{ t.name }}</div>
                                <div class="font-mono text-xs text-muted-foreground">…{{ t.token_hint }}</div>
                            </td>
                            <td class="px-3 py-2 text-xs">{{ t.abilities.join(', ') }}</td>
                            <td class="px-3 py-2">{{ t.user }}</td>
                            <td class="px-3 py-2 text-xs">{{ dt(t.last_used_at) }} <span v-if="t.last_used_ip">· {{ t.last_used_ip }}</span></td>
                            <td class="px-3 py-2 text-xs">{{ dt(t.created_at) }} · {{ t.created_by }}</td>
                            <td class="px-3 py-2 text-right">
                                <Button v-if="!t.revoked_at" variant="ghost" size="sm" class="text-destructive" @click="revoke(t.id, t.name)">Revoke</Button>
                                <span v-else class="text-xs no-underline">revoked {{ dt(t.revoked_at) }}</span>
                            </td>
                        </tr>
                        <tr v-if="!tokens.length">
                            <td colspan="6" class="px-3 py-6 text-center text-muted-foreground">No tokens.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
