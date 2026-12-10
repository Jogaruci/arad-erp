<script setup lang="ts">
/** Settings of a mailbox (the shared sales mailbox or the own mailbox of a salesperson): SMTP for sending, IMAP for reading. */
import { fieldClass, selectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import type { MailboxInfo } from '@/lib/crm';
import { router, useForm } from '@inertiajs/vue3';
import { CheckCircle2, PlugZap, Trash2, TriangleAlert } from 'lucide-vue-next';


const props = defineProps<{
    box: MailboxInfo | null;
    kind: 'shared' | 'personal';
    presets: Record<string, { label: string; smtp_host: string; imap_host: string }>;
    saveUrl: string;
    defaultEmail?: string;
    defaultName?: string;
}>();

const form = useForm({
    email: props.box?.email ?? props.defaultEmail ?? '',
    display_name: props.box?.display_name ?? props.defaultName ?? '',
    username: props.box?.username ?? '',
    password: '',
    smtp_host: props.box?.smtp_host ?? '',
    smtp_port: props.box?.smtp_port ?? 465,
    smtp_encryption: props.box?.smtp_encryption ?? 'ssl',
    imap_host: props.box?.imap_host ?? '',
    imap_port: props.box?.imap_port ?? 993,
    imap_encryption: props.box?.imap_encryption ?? 'ssl',
    inbox_folder: props.box?.inbox_folder ?? 'INBOX',
    sent_folder: props.box?.sent_folder ?? 'Sent',
    read_sent: props.box?.read_sent ?? true,
    copy_to_sent: props.box?.copy_to_sent ?? false,
    enabled: props.box?.enabled ?? true,
});
function preset(e: Event) {
    const p = props.presets[(e.target as HTMLSelectElement).value];
    if (!p) return;
    Object.assign(form, { smtp_host: p.smtp_host, smtp_port: 465, smtp_encryption: 'ssl', imap_host: p.imap_host, imap_port: 993, imap_encryption: 'ssl' });
    (e.target as HTMLSelectElement).value = '';
}
const save = () => form.put(props.saveUrl, { preserveScroll: true, onSuccess: () => form.reset('password') });
const test = () => router.post(route('sales.crm.mailbox.test'), { kind: props.kind }, { preserveScroll: true });
function remove() {
    if (confirm('Remove your mailbox from the CRM? E-mails already filed to leads stay.')) router.delete(route('sales.crm.mailbox.delete'), { preserveScroll: true });
}
const errors = () => form.errors as Record<string, string>;
</script>

<template>
    <form class="space-y-3" @submit.prevent="save">
        <div v-if="box" :class="['flex items-start gap-2 rounded-md border px-3 py-2 text-sm', box.error ? 'border-red-300 bg-red-50 text-red-800 dark:bg-red-950 dark:text-red-200' : 'bg-muted/40']">
            <component :is="box.error ? TriangleAlert : CheckCircle2" :class="['mt-0.5 size-4 shrink-0', box.error ? '' : 'text-green-600']" />
            <span v-if="box.error">Last reading failed: {{ box.error }}</span>
            <span v-else-if="box.checked_local">Read last at {{ box.checked_local }}.</span>
            <span v-else>Not read yet (every 5 minutes, or with "Read mailboxes now").</span>
        </div>
        <div class="grid gap-3 sm:grid-cols-2">
            <label class="grid gap-1 text-sm">
                E-mail address *
                <input v-model="form.email" type="email" :class="fieldClass" required maxlength="190" />
                <InputError :message="errors().email" />
            </label>
            <label class="grid gap-1 text-sm">
                Name shown to customers
                <input v-model="form.display_name" :class="fieldClass" maxlength="120" :placeholder="kind === 'shared' ? 'e.g. ARAD Sales' : 'your name'" />
                <span v-if="kind === 'shared'" class="text-xs text-muted-foreground">Sent as "Salesperson – this name".</span>
            </label>
            <label class="grid gap-1 text-sm">
                Login (user name)
                <input v-model="form.username" :class="fieldClass" maxlength="190" placeholder="empty = the e-mail address" autocomplete="off" />
            </label>
            <label class="grid gap-1 text-sm">
                Password {{ box?.password_set ? '(saved – type only to change)' : '' }}
                <input v-model="form.password" type="password" :class="fieldClass" maxlength="500" autocomplete="new-password" />
                <span class="text-xs text-muted-foreground">Zoho with two-step login: an <b>application-specific password</b> (Zoho Accounts → Security → App passwords).</span>
            </label>
        </div>

        <label class="grid gap-1 text-sm sm:w-1/2">
            Fill in the servers for
            <select :class="selectClass" @change="preset">
                <option value="">choose…</option>
                <option v-for="(p, key) in presets" :key="key" :value="key">{{ p.label }}</option>
            </select>
            <span class="text-xs text-muted-foreground">The exact servers are in Zoho Mail → Settings → Mail Accounts → IMAP / SMTP. IMAP access must be switched on there.</span>
        </label>
        <div class="grid gap-3 sm:grid-cols-2">
            <div class="grid grid-cols-[1fr_80px_90px] gap-2">
                <label class="grid gap-1 text-sm">SMTP server (sending) <input v-model="form.smtp_host" :class="fieldClass" maxlength="190" /></label>
                <label class="grid gap-1 text-sm">Port <input v-model="form.smtp_port" type="number" :class="fieldClass" /></label>
                <label class="grid gap-1 text-sm">
                    Security
                    <select v-model="form.smtp_encryption" :class="selectClass"><option value="ssl">SSL</option><option value="tls">TLS</option><option value="none">none</option></select>
                </label>
            </div>
            <div class="grid grid-cols-[1fr_80px_90px] gap-2">
                <label class="grid gap-1 text-sm">IMAP server (reading) <input v-model="form.imap_host" :class="fieldClass" maxlength="190" /></label>
                <label class="grid gap-1 text-sm">Port <input v-model="form.imap_port" type="number" :class="fieldClass" /></label>
                <label class="grid gap-1 text-sm">
                    Security
                    <select v-model="form.imap_encryption" :class="selectClass"><option value="ssl">SSL</option><option value="tls">TLS</option><option value="none">none</option></select>
                </label>
            </div>
            <label class="grid gap-1 text-sm">Inbox folder <input v-model="form.inbox_folder" :class="fieldClass" maxlength="120" /></label>
            <label class="grid gap-1 text-sm">Sent folder <input v-model="form.sent_folder" :class="fieldClass" maxlength="120" /></label>
        </div>
        <InputError :message="errors().smtp_host || errors().imap_host" />
        <div class="space-y-1 text-sm">
            <label v-if="kind === 'personal'" class="flex items-start gap-2">
                <input v-model="form.read_sent" type="checkbox" class="mt-0.5 size-4" />
                <span>Also read the Sent folder – e-mails you write in Zoho to customers of your leads go to the leads too</span>
            </label>
            <label class="flex items-start gap-2">
                <input v-model="form.copy_to_sent" type="checkbox" class="mt-0.5 size-4" />
                <span>Put e-mails sent from the ERP into the Sent folder (switch on only if they do not appear in Zoho → Sent by themselves)</span>
            </label>
            <label class="flex items-center gap-2"><input v-model="form.enabled" type="checkbox" class="size-4" /> Mailbox switched on</label>
        </div>
        <div class="flex flex-wrap justify-end gap-2">
            <Button v-if="box && kind === 'personal'" type="button" variant="ghost" @click="remove"><Trash2 /> Remove</Button>
            <Button v-if="box" type="button" variant="outline" @click="test"><PlugZap /> Test</Button>
            <Button type="submit" :disabled="form.processing">Save</Button>
        </div>
    </form>
</template>
