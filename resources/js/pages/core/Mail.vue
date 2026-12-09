<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Inbox, Save, Send } from 'lucide-vue-next';
import { ref } from 'vue';

type Dict = Record<string, any>;
const props = defineProps<{ box: 'system' | 'purchase'; settings: { smtp: Dict; imap: Dict }; env: { mailer: string; from: string }; imapExtension: boolean }>();
const isPurchase = props.box === 'purchase';

const breadcrumbs = [{ title: 'E-mail', href: '/admin/mail' }];
const { password_set: smtpSet, ...smtp } = props.settings.smtp;
const { password_set: imapSet, ...imap } = props.settings.imap;
const form = useForm({
    box: props.box,
    smtp: { ...smtp, password: '', clear_password: false },
    imap: { ...imap, password: '', clear_password: false },
});
const save = () => form.put(route('admin.mail.update'), { preserveScroll: true, onSuccess: () => ((form.smtp.password = ''), (form.imap.password = '')) });
const to = ref('');
const testSmtp = () => router.post(route('admin.mail.test-smtp'), { to: to.value, box: props.box }, { preserveScroll: true });
const testImap = () => router.post(route('admin.mail.test-imap'), { box: props.box }, { preserveScroll: true });
const portFor = (kind: 'smtp' | 'imap', enc: string) => {
    if (kind === 'smtp') form.smtp.port = enc === 'ssl' ? 465 : enc === 'tls' ? 587 : 25;
    else form.imap.port = enc === 'ssl' ? 993 : 143;
};
const cls = 'mt-1 h-9 w-full rounded-md border border-input bg-background px-2 text-sm';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="System e-mail" />
        <form class="max-w-4xl space-y-6 px-4 py-6" @submit.prevent="save">
            <Heading
                :title="isPurchase ? 'Purchase mailbox' : 'System e-mail'"
                :description="
                    isPurchase
                        ? 'The mailbox of the purchase department: RFQs and POs are sent from it, replies of vendors are read from it (IMAP). Only a Super Admin sees this page.'
                        : 'The mailbox the ERP sends from (payslips, password resets, login codes). Only a Super Admin sees this page.'
                "
            />
            <nav class="inline-flex gap-1 rounded-lg border bg-muted/60 p-1 text-sm">
                <Link
                    v-for="b in [
                        { key: 'system', label: 'System e-mail' },
                        { key: 'purchase', label: 'Purchase mailbox' },
                    ]"
                    :key="b.key"
                    :href="route('admin.mail.edit', { box: b.key })"
                    :class="['rounded-md px-3 py-1.5 font-medium', box === b.key ? 'bg-primary text-primary-foreground shadow' : 'text-muted-foreground hover:bg-accent']"
                    >{{ b.label }}</Link
                >
            </nav>
            <FlashMessage />

            <section class="space-y-3 rounded-lg border p-4">
                <div class="flex items-center gap-2">
                    <Send class="size-5 text-primary" />
                    <h3 class="flex-1 font-medium">Sending (SMTP)</h3>
                    <label class="flex items-center gap-2 text-sm"><input v-model="form.smtp.enabled" type="checkbox" class="size-4" /> Use these settings</label>
                </div>
                <p v-if="!form.smtp.enabled && isPurchase" class="text-xs text-muted-foreground">
                    Off: RFQs and POs go out through the system e-mail. Fill at least “From – e-mail” (e.g. purchase@yourcompany.in) – the system server must allow
                    sending with that address.
                </p>
                <p v-else-if="!form.smtp.enabled" class="text-xs text-muted-foreground">Off: the values of .env are used (now: mailer “{{ env.mailer }}”{{ env.mailer === 'log' ? ' – e-mails are not sent, only written to the log' : '' }}).</p>
                <div class="grid gap-3 sm:grid-cols-4">
                    <label class="text-sm sm:col-span-2">Server (host)<input v-model="form.smtp.host" placeholder="smtp.gmail.com / smtp.office365.com / mail.yourdomain.in" :class="cls" /></label>
                    <label class="text-sm"
                        >Security
                        <select v-model="form.smtp.encryption" :class="cls" @change="portFor('smtp', form.smtp.encryption)">
                            <option value="tls">STARTTLS (587)</option>
                            <option value="ssl">SSL/TLS (465)</option>
                            <option value="none">None (25)</option>
                        </select>
                    </label>
                    <label class="text-sm">Port<input v-model.number="form.smtp.port" type="number" :class="cls" /></label>
                    <label class="text-sm sm:col-span-2">User name<input v-model="form.smtp.username" autocomplete="off" :class="cls" /></label>
                    <label class="text-sm sm:col-span-2"
                        >Password {{ smtpSet && !form.smtp.clear_password ? '(saved – type only to change)' : '' }}
                        <input v-model="form.smtp.password" type="password" autocomplete="new-password" :placeholder="smtpSet ? '••••••••' : ''" :class="cls" />
                    </label>
                    <label class="text-sm sm:col-span-2">From – e-mail<input v-model="form.smtp.from_address" type="email" placeholder="hr@yourcompany.in" :class="cls" /></label>
                    <label class="text-sm sm:col-span-2">From – name<input v-model="form.smtp.from_name" placeholder="ARAD HR" :class="cls" /></label>
                    <label class="text-sm sm:col-span-2">Reply-to (optional)<input v-model="form.smtp.reply_to" type="email" :class="cls" /></label>
                    <label class="text-sm">Timeout (s)<input v-model.number="form.smtp.timeout" type="number" :class="cls" /></label>
                    <label v-if="smtpSet" class="flex items-center gap-2 pt-6 text-sm"><input v-model="form.smtp.clear_password" type="checkbox" /> Remove the password</label>
                </div>
                <p class="text-xs text-muted-foreground">Gmail / Google Workspace and Microsoft 365 need an “app password” (with two-step login), not the normal password.</p>
                <div class="flex flex-wrap items-center gap-2 border-t pt-3">
                    <input v-model="to" type="email" placeholder="Send a test e-mail to…" class="h-9 w-64 rounded-md border px-2 text-sm" />
                    <Button type="button" variant="outline" :disabled="!to" @click="testSmtp"><Send /> Send test</Button>
                    <span class="text-xs text-muted-foreground">Save first – the test uses the saved settings.</span>
                </div>
            </section>

            <section class="space-y-3 rounded-lg border p-4">
                <div class="flex items-center gap-2">
                    <Inbox class="size-5 text-primary" />
                    <h3 class="flex-1 font-medium">Mailbox (IMAP)</h3>
                    <label class="flex items-center gap-2 text-sm"><input v-model="form.imap.enabled" type="checkbox" class="size-4" /> Use</label>
                </div>
                <p class="text-xs text-muted-foreground">
                    {{
                        isPurchase
                            ? 'Read every few minutes: a reply of a vendor to an RFQ or PO is shown with an envelope at that document. Usually the same account as above.'
                            : 'For reading incoming e-mails – used by later functions. Usually the same account as above.'
                    }}
                </p>
                <div class="grid gap-3 sm:grid-cols-4">
                    <label class="text-sm sm:col-span-2">Server (host)<input v-model="form.imap.host" placeholder="imap.gmail.com / outlook.office365.com" :class="cls" /></label>
                    <label class="text-sm"
                        >Security
                        <select v-model="form.imap.encryption" :class="cls" @change="portFor('imap', form.imap.encryption)">
                            <option value="ssl">SSL/TLS (993)</option>
                            <option value="tls">STARTTLS (143)</option>
                            <option value="none">None (143)</option>
                        </select>
                    </label>
                    <label class="text-sm">Port<input v-model.number="form.imap.port" type="number" :class="cls" /></label>
                    <label class="text-sm sm:col-span-2">User name<input v-model="form.imap.username" autocomplete="off" :class="cls" /></label>
                    <label class="text-sm sm:col-span-2"
                        >Password {{ imapSet && !form.imap.clear_password ? '(saved – type only to change)' : '' }}
                        <input v-model="form.imap.password" type="password" autocomplete="new-password" :placeholder="imapSet ? '••••••••' : ''" :class="cls" />
                    </label>
                    <label class="text-sm sm:col-span-2">Folder<input v-model="form.imap.folder" placeholder="INBOX" :class="cls" /></label>
                    <label v-if="imapSet" class="flex items-center gap-2 pt-6 text-sm"><input v-model="form.imap.clear_password" type="checkbox" /> Remove the password</label>
                </div>
                <div class="flex flex-wrap items-center gap-2 border-t pt-3">
                    <Button type="button" variant="outline" @click="testImap"><Inbox /> Test login</Button>
                    <span class="text-xs text-muted-foreground">Save first. {{ imapExtension ? '' : '(works without the PHP IMAP extension)' }}</span>
                </div>
            </section>

            <InputError :message="Object.values(form.errors)[0]" />
            <Button type="submit" :disabled="form.processing"><Save /> Save</Button>
            <p class="text-xs text-muted-foreground">Passwords are stored encrypted with the key of the server (.env APP_KEY).</p>
        </form>
    </AppLayout>
</template>
