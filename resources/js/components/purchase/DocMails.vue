<script setup lang="ts">
/** E-mails of an RFQ / PO: what we sent and the vendor's replies found in the purchase mailbox. */
import { router } from '@inertiajs/vue3';
import { ArrowDownLeft, ArrowUpRight, Mail, RefreshCw } from 'lucide-vue-next';
import { ref } from 'vue';

interface DocMailRow {
    id: number;
    direction: 'in' | 'out';
    from_address: string | null;
    from_name: string | null;
    to_addresses: string | null;
    cc_addresses: string | null;
    subject: string | null;
    attachments: string | null;
    body: string | null;
    mail_at: string;
    sent_by: string | null;
    new: boolean;
}
defineProps<{ mails: DocMailRow[]; state: { checked_at: string | null; error: string | null; ready: boolean } }>();
const openId = ref<number | null>(null);
const checking = ref(false);
const check = () => {
    checking.value = true;
    router.post(route('purchase.mail.check'), {}, { preserveScroll: true, onFinish: () => (checking.value = false) });
};
const dt = (v: string | null) => (v ? new Date(v).toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '–');
</script>

<template>
    <div class="rounded-xl border p-4">
        <div class="mb-2 flex flex-wrap items-center gap-2">
            <Mail class="size-4 text-primary" />
            <div class="flex-1 text-sm font-medium">E-mails</div>
            <span v-if="state.ready" class="text-xs text-muted-foreground" :title="state.error ?? ''"
                >{{ state.error ? 'Mailbox error – ' : '' }}mailbox checked {{ dt(state.checked_at) }}</span
            >
            <button
                v-if="state.ready"
                type="button"
                class="inline-flex items-center gap-1 rounded-md border px-2 py-1 text-xs hover:bg-accent"
                :disabled="checking"
                @click="check"
            >
                <RefreshCw :class="['size-3.5', checking ? 'animate-spin' : '']" /> Check now
            </button>
        </div>
        <div v-if="!mails.length" class="text-sm text-muted-foreground">
            No e-mails yet.{{ state.ready ? ' Replies of the vendor appear here (the number must be in the subject, or a reply to our e-mail).' : '' }}
        </div>
        <div v-for="m in mails" :key="m.id" class="border-b py-1.5 text-sm last:border-0">
            <button type="button" class="flex w-full items-center gap-2 text-left" @click="openId = openId === m.id ? null : m.id">
                <ArrowDownLeft v-if="m.direction === 'in'" class="size-4 shrink-0 text-green-600" />
                <ArrowUpRight v-else class="size-4 shrink-0 text-muted-foreground" />
                <span class="w-36 shrink-0 text-muted-foreground">{{ dt(m.mail_at) }}</span>
                <span class="w-56 shrink-0 truncate">{{
                    m.direction === 'in' ? m.from_name || m.from_address : 'to ' + m.to_addresses + (m.sent_by ? ' · ' + m.sent_by : '')
                }}</span>
                <span class="min-w-0 flex-1 truncate" :class="{ 'font-semibold': m.new }">{{ m.subject }}</span>
                <span v-if="m.new" class="rounded bg-green-100 px-1.5 py-0.5 text-xs font-medium text-green-800">new</span>
            </button>
            <div v-if="openId === m.id" class="mt-2 space-y-1 rounded-md bg-muted/50 p-3 text-xs">
                <div><b>From:</b> {{ m.from_name }} &lt;{{ m.from_address }}&gt;</div>
                <div><b>To:</b> {{ m.to_addresses }}<template v-if="m.cc_addresses"> · <b>CC:</b> {{ m.cc_addresses }}</template></div>
                <div v-if="m.attachments"><b>Attachments:</b> {{ m.attachments }}</div>
                <pre class="mt-2 whitespace-pre-wrap font-sans text-sm">{{ m.body || '(no text)' }}</pre>
                <div v-if="m.direction === 'in'" class="text-muted-foreground">Attachments of the vendor's e-mail are in the purchase mailbox.</div>
            </div>
        </div>
    </div>
</template>
