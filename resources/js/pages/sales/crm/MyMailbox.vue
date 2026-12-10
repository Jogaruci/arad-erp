<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { fieldClass } from '@/components/erp/ui';
import MailboxForm from '@/components/sales/crm/MailboxForm.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import type { MailboxInfo } from '@/lib/crm';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Mail } from 'lucide-vue-next';

const props = defineProps<{
    mode: 'off' | 'shared' | 'personal';
    mailbox: MailboxInfo | null;
    shared: { email: string; ready: boolean } | null;
    fallback: boolean;
    signature: string;
    presets: Record<string, { label: string; smtp_host: string; imap_host: string }>;
    user: { name: string; email: string };
}>();

const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: 'CRM', href: '/sales/crm' },
    { title: 'My e-mail', href: '/sales/crm/mailbox' },
];
const sig = useForm({ signature: props.signature });
const saveSig = () => sig.put(route('sales.crm.mailbox.signature'), { preserveScroll: true });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="My e-mail" />
        <div class="max-w-4xl space-y-4 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>
            <Link :href="route('sales.crm.index')" class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline"><ArrowLeft class="size-4" /> Leads</Link>

            <section class="space-y-2 rounded-xl border p-4">
                <h3 class="flex items-center gap-2 font-semibold"><Mail class="size-4" /> E-mail in CRM</h3>
                <p v-if="mode === 'off'" class="text-sm">E-mail from CRM is switched off. E-mails can be pasted into leads. (Sales → Settings → E-mail.)</p>
                <template v-else-if="mode === 'shared'">
                    <p class="text-sm">
                        E-mails from leads go out from the shared sales mailbox <b>{{ shared?.email ?? '(not set up yet)' }}</b> with your name. The customers' answers come back to
                        it and are filed to the leads.
                    </p>
                    <p v-if="shared" class="text-sm text-muted-foreground">
                        Writing from your own mailbox (Zoho)? Put <b>{{ shared.email }}</b> in <b>BCC</b> – the e-mail is filed to the lead of the customer.
                    </p>
                </template>
                <template v-else>
                    <p class="text-sm">
                        E-mails from leads go out from <b>your own mailbox</b> – connect it below. The ERP reads your Inbox (and Sent folder) every 5 minutes and takes
                        <b>only e-mails of your leads</b> (same thread, the lead number in the subject, or the e-mail of the customer). Other e-mails are not read into the ERP.
                    </p>
                    <p v-if="!mailbox && fallback && shared" class="text-sm text-muted-foreground">Until you connect it, e-mails go out from the shared mailbox {{ shared.email }}.</p>
                </template>
            </section>

            <section v-if="mode === 'personal'" class="space-y-3 rounded-xl border p-4">
                <h3 class="font-semibold">My mailbox</h3>
                <MailboxForm :box="mailbox" kind="personal" :presets="presets" :save-url="route('sales.crm.mailbox.save')" :default-email="user.email" :default-name="user.name" />
            </section>

            <section v-if="mode !== 'off'" class="space-y-2 rounded-xl border p-4">
                <h3 class="font-semibold">My signature</h3>
                <p class="text-xs text-muted-foreground">Added under every e-mail you write in CRM.</p>
                <textarea v-model="sig.signature" rows="5" :class="fieldClass" maxlength="2000" placeholder="Best regards,&#10;Name&#10;Sales Engineer | ARAD Technologies&#10;+91 …"></textarea>
                <div class="flex justify-end"><Button :disabled="sig.processing" @click="saveSig">Save signature</Button></div>
            </section>
        </div>
    </AppLayout>
</template>
