<script setup lang="ts">
/** E-mails of the shared mailbox that belong to no lead: file them to a lead, make a new lead, or ignore them. */
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { fieldClass, toolbarSelectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { getJson } from '@/lib/api';
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowDownLeft, ArrowLeft, ArrowUpRight, EyeOff, Inbox, Paperclip, Plus, RotateCcw, Search } from 'lucide-vue-next';
import { ref, watch } from 'vue';

interface Row {
    uuid: string;
    direction: 'in' | 'out';
    from: string;
    to: string | null;
    subject: string | null;
    text: string;
    mailbox: string | null;
    when: string;
    files: string[];
    suggestions: { uuid: string; number: string; title: string; owner: string | null }[];
}

defineProps<{ status: 'unmatched' | 'ignored'; rows: Row[]; counts: { unmatched: number; ignored: number }; sources: { id: number; name: string }[] }>();

const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: 'CRM', href: '/sales/crm' },
    { title: 'Unmatched e-mails', href: '/sales/crm/inbox' },
];
const open = ref<string | null>(null);
const q = ref('');
const results = ref<{ uuid: string; number: string; title: string; status: string; company_name: string | null; owner: string | null }[]>([]);
let timer: ReturnType<typeof setTimeout> | undefined;
watch(q, (v) => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        results.value = v.trim().length >= 2 ? (await getJson<{ rows: typeof results.value }>(route('sales.crm.inbox.leads'), { q: v })).rows : [];
    }, 250);
});
watch(open, () => {
    q.value = '';
    results.value = [];
});
const source = ref<number | null>(null);
const fileTo = (email: string, lead: string) => router.post(route('sales.crm.inbox.file', email), { lead, remember: true }, { preserveScroll: true });
const newLead = (email: string) => router.post(route('sales.crm.inbox.lead', email), { source_id: source.value });
const ignore = (email: string) => router.post(route('sales.crm.inbox.ignore', email), {}, { preserveScroll: true });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Unmatched e-mails" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>
            <div class="flex flex-wrap items-center gap-3">
                <Link :href="route('sales.crm.index')" class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline"><ArrowLeft class="size-4" /> Leads</Link>
                <h2 class="flex items-center gap-2 text-lg font-semibold"><Inbox class="size-5" /> E-mails without a lead</h2>
                <div class="ml-auto flex gap-1 rounded-md border bg-background p-0.5 text-sm">
                    <Link :href="route('sales.crm.inbox')" :class="['rounded px-2 py-1', status === 'unmatched' ? 'bg-primary text-primary-foreground' : '']">Unmatched {{ counts.unmatched }}</Link>
                    <Link :href="route('sales.crm.inbox', { status: 'ignored' })" :class="['rounded px-2 py-1', status === 'ignored' ? 'bg-primary text-primary-foreground' : '']">Ignored {{ counts.ignored }}</Link>
                </div>
                <Button size="sm" variant="outline" @click="router.post(route('sales.crm.mail.check'), {}, { preserveScroll: true })">Read mailboxes now</Button>
            </div>
            <p class="text-sm text-muted-foreground">
                E-mails of the shared sales mailbox that the ERP could not give to a lead. File one to a lead – its sender becomes the e-mail of the lead, so the next e-mails go
                there by themselves – make a new lead from it, or ignore it (spam, newsletters).
            </p>

            <p v-if="!rows.length" class="rounded-xl border p-6 text-center text-muted-foreground">Nothing here.</p>
            <div v-for="r in rows" :key="r.uuid" class="space-y-2 rounded-xl border p-3">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <div class="flex items-center gap-1 text-xs text-muted-foreground">
                            <component :is="r.direction === 'in' ? ArrowDownLeft : ArrowUpRight" class="size-3" /> {{ r.when }} · {{ r.mailbox }}
                        </div>
                        <div class="font-medium">{{ r.subject || '(no subject)' }}</div>
                        <div class="text-sm">{{ r.from }} <span v-if="r.to" class="text-muted-foreground">→ {{ r.to }}</span></div>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button size="sm" variant="outline" @click="open = open === r.uuid ? null : r.uuid">File to a lead…</Button>
                        <Button v-if="status === 'unmatched'" size="sm" variant="ghost" @click="ignore(r.uuid)"><EyeOff /> Ignore</Button>
                        <Button v-else size="sm" variant="ghost" @click="ignore(r.uuid)"><RotateCcw /> Back to unmatched</Button>
                    </div>
                </div>
                <div class="max-h-40 overflow-hidden whitespace-pre-wrap break-words text-sm text-muted-foreground">{{ r.text }}</div>
                <div v-if="r.files.length" class="flex flex-wrap gap-1 text-xs text-muted-foreground"><Paperclip class="size-3" /> {{ r.files.join(', ') }}</div>
                <div v-if="r.suggestions.length" class="flex flex-wrap items-center gap-2 text-sm">
                    <span class="text-muted-foreground">Maybe:</span>
                    <button
                        v-for="s in r.suggestions"
                        :key="s.uuid"
                        type="button"
                        class="rounded border px-2 py-0.5 hover:bg-muted"
                        :title="`File to ${s.number}`"
                        @click="fileTo(r.uuid, s.uuid)"
                    >
                        {{ s.number }} {{ s.title }} <span class="text-xs text-muted-foreground">({{ s.owner ?? 'unassigned' }})</span>
                    </button>
                </div>
                <div v-if="open === r.uuid" class="space-y-2 rounded-md border bg-muted/30 p-2">
                    <div class="relative">
                        <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                        <input v-model="q" type="search" :class="fieldClass" class="pl-9" placeholder="Lead number, title, company, e-mail…" autofocus />
                    </div>
                    <button
                        v-for="l in results"
                        :key="l.uuid"
                        type="button"
                        class="block w-full rounded px-2 py-1 text-left text-sm hover:bg-accent"
                        @click="fileTo(r.uuid, l.uuid)"
                    >
                        <b>{{ l.number }}</b> {{ l.title }} <span class="text-muted-foreground">{{ l.company_name }} · {{ l.owner ?? 'unassigned' }} · {{ l.status }}</span>
                    </button>
                    <div class="flex flex-wrap items-center gap-2 border-t pt-2 text-sm">
                        or
                        <select v-model="source" :class="toolbarSelectClass">
                            <option :value="null">source: E-mail</option>
                            <option v-for="s in sources" :key="s.id" :value="s.id">{{ s.name }}</option>
                        </select>
                        <Button size="sm" @click="newLead(r.uuid)"><Plus /> New lead from this e-mail</Button>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
