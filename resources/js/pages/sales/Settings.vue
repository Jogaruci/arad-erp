<script setup lang="ts">
import { fieldClass, selectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import MailboxForm from '@/components/sales/crm/MailboxForm.vue';
import SettingsLayout from '@/layouts/sales/SettingsLayout.vue';
import type { MailboxInfo } from '@/lib/crm';
import { stageColor } from '@/lib/crm';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-vue-next';

interface StageRow {
    id: number | null;
    name: string;
    kind: 'open' | 'won' | 'lost';
    probability: number;
    color: string;
    is_active: boolean;
    used?: number;
}
interface SourceRow {
    id: number | null;
    name: string;
    sla_hours: string;
    is_active: boolean;
    used?: number;
}
interface ReasonRow {
    id: number | null;
    name: string;
    is_active: boolean;
    used?: number;
}

const props = defineProps<{
    section: 'crm' | 'stages' | 'sources' | 'reasons' | 'website' | 'quotes' | 'mail';
    sharedBox: MailboxInfo | null;
    personalBoxes: { name: string; email: string | null; enabled: boolean | null; checked_local: string | null; error: string | null; smtp_host: string | null; imap_host: string | null }[];
    presets: Record<string, { label: string; smtp_host: string; imap_host: string }>;
    unmatched: number;
    quotes: {
        home_state: string;
        tax_percent: number;
        validity_days: number;
        quote_terms: string;
        quote_payment_terms: string;
        pi_terms: string;
        pi_payment_terms: string;
        delivery_terms: string;
        bank_details: string;
    };
    stages: StageRow[];
    sources: SourceRow[];
    reasons: ReasonRow[];
    options: {
        approval_required: boolean;
        see_colleagues: boolean;
        sla_hours: number;
        escalate_hours: number;
        work_days: number[];
        work_start: string;
        work_end: string;
        timezone: string;
        use_holidays: boolean;
        digest: boolean;
        notify: boolean;
        remind_mode: 'off' | 'summary' | 'each';
        remind_every_hours: number;
        escalate_mail: boolean;
        notify_new: boolean;
        share_days: number;
        web_source_id: number | null;
        web_owner_id: number | null;
        web_map: string;
        mail_mode: 'off' | 'shared' | 'personal';
        mail_fallback: boolean;
        mail_subject_number: boolean;
        mail_notify_owner: boolean;
        mail_sync_days: number;
    };
    colors: string[];
    users: { id: number; name: string }[];
    webTargets: string[];
    apiUrl: string;
    timezones: string[];
}>();

const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: 'Settings', href: '/sales/settings' },
];
const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

const options = useForm({ ...props.options, work_days: [...props.options.work_days] });
const saveOptions = () => options.put(route('sales.settings.options'), { preserveScroll: true });

const quotes = useForm({ ...props.quotes });
const saveQuotes = () => quotes.put(route('sales.settings.quotes'), { preserveScroll: true });

const stages = useForm({ rows: props.stages.map((s) => ({ ...s })) });
const sources = useForm({ rows: props.sources.map((s) => ({ ...s })) });
const reasons = useForm({ rows: props.reasons.map((s) => ({ ...s })) });

function move<T>(rows: T[], i: number, d: number) {
    const j = i + d;
    if (j < 0 || j >= rows.length) return;
    [rows[i], rows[j]] = [rows[j], rows[i]];
}
const saveList = (list: 'stages' | 'sources' | 'reasons', form: typeof stages | typeof sources | typeof reasons) =>
    form.put(route('sales.settings.list', list), { preserveScroll: true });

const yaml = `headers:\n  Authorization: 'Bearer PASTE_THE_TOKEN_HERE'`;
const host = window.location.origin;
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Sales settings" />
        <SettingsLayout>
            <div class="max-w-4xl space-y-4">
                <!-- options -->
                <section v-if="section === 'crm'" class="space-y-3 rounded-xl border p-4">
                    <h3 class="font-semibold">Rules and timers</h3>
                    <label class="flex items-start gap-2 text-sm">
                        <input v-model="options.approval_required" type="checkbox" class="mt-0.5 size-4" />
                        <span>Leads added by a salesperson wait for the approval of the sales manager</span>
                    </label>
                    <label class="flex items-start gap-2 text-sm">
                        <input v-model="options.see_colleagues" type="checkbox" class="mt-0.5 size-4" />
                        <span>Salespeople can look at leads of colleagues (read only). Off: everybody sees only own leads.</span>
                    </label>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="grid gap-1 text-sm">
                            First response (working hours)
                            <input v-model="options.sla_hours" type="number" min="0.5" step="0.5" :class="fieldClass" />
                            <span class="text-xs text-muted-foreground">Default; a source may have its own (below).</span>
                        </label>
                        <label class="grid gap-1 text-sm">
                            Tell the sales manager after (hours over time)
                            <input v-model="options.escalate_hours" type="number" min="1" step="1" :class="fieldClass" />
                        </label>
                    </div>
                    <div class="space-y-1 text-sm">
                        Working days
                        <div class="flex flex-wrap gap-3">
                            <label v-for="(d, i) in DAYS" :key="d" class="flex items-center gap-1"><input v-model="options.work_days" type="checkbox" :value="i + 1" class="size-4" /> {{ d }}</label>
                        </div>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="grid gap-1 text-sm">From <input v-model="options.work_start" type="time" :class="fieldClass" /></label>
                        <label class="grid gap-1 text-sm">To <input v-model="options.work_end" type="time" :class="fieldClass" /></label>
                        <label class="grid gap-1 text-sm">
                            Time zone
                            <select v-model="options.timezone" :class="selectClass">
                                <option v-for="t in timezones" :key="t" :value="t">{{ t }}</option>
                            </select>
                        </label>
                    </div>
                    <InputError :message="options.errors.work_end" />
                    <label class="flex items-center gap-2 text-sm"><input v-model="options.use_holidays" type="checkbox" class="size-4" /> Holidays from HR are not working days</label>
                    <div class="space-y-2 rounded-lg border p-3">
                        <h4 class="text-sm font-semibold">Automatic e-mails</h4>
                        <label class="flex items-center gap-2 text-sm font-medium">
                            <input v-model="options.notify" type="checkbox" class="size-4" /> Send automatic CRM e-mails
                        </label>
                        <p v-if="!options.notify" class="rounded bg-amber-50 px-2 py-1 text-xs text-amber-900 dark:bg-amber-950/30 dark:text-amber-200">
                            Switched off: no reminders, escalations, morning e-mails or new-enquiry e-mails (e.g. while testing). Timers still work on screen; overdue
                            leads are not e-mailed later when this is switched on again.
                        </p>
                        <fieldset :disabled="!options.notify" class="space-y-2 pl-6 disabled:opacity-50">
                            <label class="grid gap-1 text-sm sm:w-2/3">
                                When the timer of a lead runs out
                                <select v-model="options.remind_mode" :class="selectClass">
                                    <option value="summary">One summary e-mail per person (all overdue leads together)</option>
                                    <option value="each">One e-mail for every lead</option>
                                    <option value="off">No e-mail (only on screen)</option>
                                </select>
                            </label>
                            <label v-if="options.remind_mode === 'summary'" class="grid gap-1 text-sm sm:w-1/3">
                                Summary at most every (hours)
                                <input v-model="options.remind_every_hours" type="number" min="0.25" max="168" step="0.25" :class="fieldClass" />
                            </label>
                            <label class="flex items-center gap-2 text-sm"><input v-model="options.escalate_mail" type="checkbox" class="size-4" /> Tell the sales managers about leads not handled for long</label>
                            <label class="flex items-center gap-2 text-sm"><input v-model="options.digest" type="checkbox" class="size-4" /> Morning e-mail to each salesperson: leads due today and overdue</label>
                            <label class="flex items-center gap-2 text-sm"><input v-model="options.notify_new" type="checkbox" class="size-4" /> E-mail about a new enquiry from the website</label>
                        </fieldset>
                    </div>
                    <label class="grid gap-1 text-sm sm:w-1/2">
                        Links with documents for customers are valid (days)
                        <input v-model="options.share_days" type="number" min="1" max="365" :class="fieldClass" />
                    </label>
                    <p class="text-xs text-muted-foreground">
                        When a timer runs out, the owner gets an e-mail (nobody owns the lead: the sales managers). The e-mails go out through the system e-mail (Administration →
                        E-mail).
                    </p>
                    <div class="flex justify-end"><Button :disabled="options.processing" @click="saveOptions">Save</Button></div>
                </section>

                <!-- stages -->
                <section v-if="section === 'stages'" class="space-y-3 rounded-xl border p-4">
                    <h3 class="font-semibold">Stages</h3>
                    <p class="text-xs text-muted-foreground">
                        In this order on the board. "Won" and "Lost" close the lead. The probability is suggested when a lead moves to the stage. A stage that is used cannot be deleted – it is
                        switched off.
                    </p>
                    <div v-for="(r, i) in stages.rows" :key="i" class="flex flex-wrap items-center gap-2">
                        <span :class="['size-3 rounded-full', stageColor(r.color).dot]"></span>
                        <input v-model="r.name" :class="fieldClass" class="!w-44" maxlength="100" />
                        <select v-model="r.kind" :class="selectClass" class="!w-24">
                            <option value="open">open</option>
                            <option value="won">won</option>
                            <option value="lost">lost</option>
                        </select>
                        <input v-model.number="r.probability" type="number" min="0" max="100" :class="fieldClass" class="!w-20" title="Probability %" />
                        <select v-model="r.color" :class="selectClass" class="!w-28">
                            <option v-for="c in colors" :key="c" :value="c">{{ c }}</option>
                        </select>
                        <label class="flex items-center gap-1 text-xs"><input v-model="r.is_active" type="checkbox" class="size-4" /> active</label>
                        <span class="text-xs text-muted-foreground">{{ r.used ? `${r.used} leads` : '' }}</span>
                        <span class="ml-auto flex">
                            <button type="button" class="rounded p-1 hover:bg-muted" @click="move(stages.rows, i, -1)"><ArrowUp class="size-4" /></button>
                            <button type="button" class="rounded p-1 hover:bg-muted" @click="move(stages.rows, i, 1)"><ArrowDown class="size-4" /></button>
                            <button type="button" class="rounded p-1 hover:bg-muted hover:text-destructive" @click="stages.rows.splice(i, 1)"><Trash2 class="size-4" /></button>
                        </span>
                    </div>
                    <InputError :message="(stages.errors as Record<string, string>).general" />
                    <div class="flex justify-between">
                        <Button
                            size="sm"
                            variant="outline"
                            @click="stages.rows.splice(stages.rows.filter((r) => r.kind === 'open').length, 0, { id: null, name: '', kind: 'open', probability: 50, color: 'blue', is_active: true })"
                        >
                            <Plus /> Stage
                        </Button>
                        <Button :disabled="stages.processing" @click="saveList('stages', stages)">Save stages</Button>
                    </div>
                </section>

                <!-- sources -->
                <section v-if="section === 'sources'" class="space-y-3 rounded-xl border p-4">
                    <h3 class="font-semibold">Sources (where leads come from)</h3>
                    <p class="text-xs text-muted-foreground">With the time for the first response in working hours (empty = the default above).</p>
                    <div v-for="(r, i) in sources.rows" :key="i" class="flex flex-wrap items-center gap-2">
                        <input v-model="r.name" :class="fieldClass" class="!w-60" maxlength="100" />
                        <input v-model="r.sla_hours" type="number" min="0.5" step="0.5" :class="fieldClass" class="!w-24" placeholder="hours" title="First response, working hours" />
                        <span class="text-xs text-muted-foreground">h</span>
                        <label class="flex items-center gap-1 text-xs"><input v-model="r.is_active" type="checkbox" class="size-4" /> active</label>
                        <span class="text-xs text-muted-foreground">{{ r.used ? `${r.used} leads` : '' }}</span>
                        <span class="ml-auto flex">
                            <button type="button" class="rounded p-1 hover:bg-muted" @click="move(sources.rows, i, -1)"><ArrowUp class="size-4" /></button>
                            <button type="button" class="rounded p-1 hover:bg-muted" @click="move(sources.rows, i, 1)"><ArrowDown class="size-4" /></button>
                            <button type="button" class="rounded p-1 hover:bg-muted hover:text-destructive" @click="sources.rows.splice(i, 1)"><Trash2 class="size-4" /></button>
                        </span>
                    </div>
                    <InputError :message="(sources.errors as Record<string, string>).general" />
                    <div class="flex justify-between">
                        <Button size="sm" variant="outline" @click="sources.rows.push({ id: null, name: '', sla_hours: '', is_active: true })"><Plus /> Source</Button>
                        <Button :disabled="sources.processing" @click="saveList('sources', sources)">Save sources</Button>
                    </div>
                </section>

                <!-- lost reasons -->
                <section v-if="section === 'reasons'" class="space-y-3 rounded-xl border p-4">
                    <h3 class="font-semibold">Reasons for lost leads</h3>
                    <div v-for="(r, i) in reasons.rows" :key="i" class="flex flex-wrap items-center gap-2">
                        <input v-model="r.name" :class="fieldClass" class="!w-72" maxlength="100" />
                        <label class="flex items-center gap-1 text-xs"><input v-model="r.is_active" type="checkbox" class="size-4" /> active</label>
                        <span class="text-xs text-muted-foreground">{{ r.used ? `${r.used} leads` : '' }}</span>
                        <span class="ml-auto flex">
                            <button type="button" class="rounded p-1 hover:bg-muted" @click="move(reasons.rows, i, -1)"><ArrowUp class="size-4" /></button>
                            <button type="button" class="rounded p-1 hover:bg-muted" @click="move(reasons.rows, i, 1)"><ArrowDown class="size-4" /></button>
                            <button type="button" class="rounded p-1 hover:bg-muted hover:text-destructive" @click="reasons.rows.splice(i, 1)"><Trash2 class="size-4" /></button>
                        </span>
                    </div>
                    <InputError :message="(reasons.errors as Record<string, string>).general" />
                    <div class="flex justify-between">
                        <Button size="sm" variant="outline" @click="reasons.rows.push({ id: null, name: '', is_active: true })"><Plus /> Reason</Button>
                        <Button :disabled="reasons.processing" @click="saveList('reasons', reasons)">Save reasons</Button>
                    </div>
                </section>

                <!-- e-mail -->
                <template v-if="section === 'mail'">
                    <section class="space-y-3 rounded-xl border p-4">
                        <h3 class="font-semibold">E-mail from CRM</h3>
                        <label class="flex items-start gap-2 text-sm">
                            <input v-model="options.mail_mode" type="radio" value="off" class="mt-1" />
                            <span><b>Off</b> – e-mails are pasted into leads by hand.</span>
                        </label>
                        <label class="flex items-start gap-2 text-sm">
                            <input v-model="options.mail_mode" type="radio" value="shared" class="mt-1" />
                            <span>
                                <b>One shared sales mailbox</b> (e.g. sales@…) – all e-mails from leads go out from it with the name of the salesperson; the answers come back to it and
                                are filed to the leads by themselves. E-mails that belong to no lead wait in "Unmatched e-mails". Salespeople writing from their own mailbox put the
                                shared address in BCC.
                            </span>
                        </label>
                        <label class="flex items-start gap-2 text-sm">
                            <input v-model="options.mail_mode" type="radio" value="personal" class="mt-1" />
                            <span>
                                <b>Each salesperson's own mailbox</b> – everybody connects the own Zoho mailbox in CRM → My e-mail. E-mails go out from it; its Inbox and Sent folder
                                are read, but only e-mails of the salesperson's leads are taken (private e-mails never come into the ERP).
                            </span>
                        </label>
                        <div v-if="options.mail_mode !== 'off'" class="space-y-1 border-t pt-3 text-sm">
                            <label v-if="options.mail_mode === 'personal'" class="flex items-start gap-2">
                                <input v-model="options.mail_fallback" type="checkbox" class="mt-0.5 size-4" />
                                <span>A salesperson without an own mailbox sends from the shared mailbox (below)</span>
                            </label>
                            <label class="flex items-start gap-2">
                                <input v-model="options.mail_subject_number" type="checkbox" class="mt-0.5 size-4" />
                                <span>Put the lead number in the subject, e.g. "Quotation for controllers [LD/26-27/0042]" – answers are always found, even from another address</span>
                            </label>
                            <label v-if="options.mail_mode === 'shared'" class="flex items-start gap-2">
                                <input v-model="options.mail_notify_owner" type="checkbox" class="mt-0.5 size-4" />
                                <span>Tell the owner of the lead by e-mail when the customer writes</span>
                            </label>
                            <label class="flex items-center gap-2">
                                First reading of a mailbox: e-mails of the last
                                <input v-model="options.mail_sync_days" type="number" min="1" max="90" :class="fieldClass" class="!h-8 !w-20" /> days
                            </label>
                        </div>
                        <div class="flex flex-wrap justify-end gap-2">
                            <Button v-if="options.mail_mode !== 'off'" variant="outline" @click="router.post(route('sales.crm.mail.check'), {}, { preserveScroll: true })">Read mailboxes now</Button>
                            <Link v-if="unmatched" :href="route('sales.crm.inbox')" class="inline-flex items-center rounded-md border px-3 text-sm hover:bg-muted">Unmatched e-mails ({{ unmatched }})</Link>
                            <Button :disabled="options.processing" @click="saveOptions">Save</Button>
                        </div>
                    </section>

                    <section class="space-y-3 rounded-xl border p-4">
                        <h3 class="font-semibold">Shared sales mailbox</h3>
                        <p class="text-xs text-muted-foreground">
                            Needed for "one shared sales mailbox"; with "each salesperson's own mailbox" it is optional (for salespeople without an own mailbox, and for BCC). Best a
                            separate Zoho mailbox, e.g. sales@ or crm@ your domain.
                        </p>
                        <MailboxForm :box="sharedBox" kind="shared" :presets="presets" :save-url="route('sales.settings.mail.shared')" />
                    </section>

                    <section v-if="options.mail_mode === 'personal'" class="space-y-2 rounded-xl border p-4">
                        <h3 class="font-semibold">Mailboxes of the salespeople</h3>
                        <table class="w-full text-left text-sm">
                            <thead>
                                <tr class="border-b text-xs uppercase text-muted-foreground">
                                    <th class="py-1">Salesperson</th>
                                    <th class="py-1">Mailbox</th>
                                    <th class="py-1">Read last</th>
                                    <th class="py-1">State</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="b in personalBoxes" :key="b.name" class="border-b">
                                    <td class="py-1">{{ b.name }}</td>
                                    <td class="py-1">{{ b.email ?? '—' }}</td>
                                    <td class="py-1">{{ b.checked_local ?? '' }}</td>
                                    <td class="py-1 text-xs">
                                        <span v-if="!b.email" class="text-muted-foreground">not connected{{ options.mail_fallback && sharedBox ? ' – uses the shared mailbox' : '' }}</span>
                                        <span v-else-if="b.error" class="text-destructive">{{ b.error }}</span>
                                        <span v-else-if="!b.enabled" class="text-muted-foreground">switched off</span>
                                        <span v-else class="text-green-700">OK</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <p class="text-xs text-muted-foreground">Each salesperson connects the own mailbox in CRM → My e-mail (passwords are stored encrypted).</p>
                    </section>
                </template>

                <!-- quotations and PI -->
                <section v-if="section === 'quotes'" class="space-y-3 rounded-xl border p-4">
                    <h3 class="font-semibold">Quotations and proforma invoices</h3>
                    <p class="text-xs text-muted-foreground">Defaults for new documents – each quotation / PI can change them.</p>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <label class="grid gap-1 text-sm">
                            State of the company
                            <input v-model="quotes.home_state" :class="fieldClass" maxlength="100" placeholder="e.g. Karnataka" />
                            <span class="text-xs text-muted-foreground">Customer in this state: CGST + SGST, elsewhere in India: IGST, abroad: export.</span>
                        </label>
                        <label class="grid gap-1 text-sm">
                            GST %
                            <input v-model="quotes.tax_percent" type="number" min="0" max="100" step="0.01" :class="fieldClass" />
                        </label>
                        <label class="grid gap-1 text-sm">
                            Valid for (days)
                            <input v-model="quotes.validity_days" type="number" min="1" max="365" :class="fieldClass" />
                        </label>
                    </div>
                    <label class="grid gap-1 text-sm">
                        Delivery terms
                        <input v-model="quotes.delivery_terms" :class="fieldClass" maxlength="500" placeholder="e.g. Ex-works Bengaluru" />
                    </label>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div class="space-y-2">
                            <div class="text-sm font-medium">Quotation</div>
                            <label class="grid gap-1 text-sm">
                                Payment terms
                                <input v-model="quotes.quote_payment_terms" :class="fieldClass" maxlength="500" />
                            </label>
                            <label class="grid gap-1 text-sm">
                                Terms and conditions
                                <textarea v-model="quotes.quote_terms" rows="6" :class="fieldClass"></textarea>
                            </label>
                        </div>
                        <div class="space-y-2">
                            <div class="text-sm font-medium">Proforma invoice</div>
                            <label class="grid gap-1 text-sm">
                                Payment terms
                                <input v-model="quotes.pi_payment_terms" :class="fieldClass" maxlength="500" />
                            </label>
                            <label class="grid gap-1 text-sm">
                                Terms and conditions
                                <textarea v-model="quotes.pi_terms" rows="6" :class="fieldClass"></textarea>
                            </label>
                        </div>
                    </div>
                    <label class="grid gap-1 text-sm">
                        Bank details (printed on the PI)
                        <textarea v-model="quotes.bank_details" rows="5" :class="fieldClass" placeholder="Bank: …&#10;Account name: …&#10;Account no.: …&#10;IFSC: …&#10;SWIFT: …"></textarea>
                        <span class="text-xs text-muted-foreground">Empty: a new PI takes the bank account from Administration → Company.</span>
                    </label>
                    <div class="flex justify-end"><Button :disabled="quotes.processing" @click="saveQuotes">Save</Button></div>
                </section>

                <!-- website form -->
                <section v-if="section === 'website'" class="space-y-4 rounded-xl border p-4">
                    <h3 class="font-semibold">Enquiries from the website (Drupal Webform)</h3>
                    <p class="text-sm text-muted-foreground">Each submission of the form on the website becomes a lead in CRM. Drupal sends it with the handler "Remote post" of the Webform module – nothing to install.</p>

                    <div class="space-y-2 text-sm">
                        <div class="font-medium">1. In the ERP: a token</div>
                        <p>
                            <Link :href="route('admin.api-tokens.index')" class="text-primary underline">Administration → API tokens</Link> → name e.g. "Website", user e.g. the sales manager, tick only
                            <code class="rounded bg-muted px-1">leads.create</code> → Create token → copy it (it is shown once).
                        </p>
                    </div>

                    <div class="space-y-2 text-sm">
                        <div class="font-medium">2. In Drupal: the handler</div>
                        <p>Structure → Webforms → your form → <b>Settings</b> → <b>Emails / Handlers</b> → <b>+ Add handler</b> → <b>Remote post</b> → Add handler. Fill in:</p>
                        <table class="w-full text-left text-sm">
                            <tbody>
                                <tr class="border-b"><td class="w-56 py-1 pr-3 text-muted-foreground">Title</td><td>ERP CRM</td></tr>
                                <tr class="border-b"><td class="py-1 pr-3 text-muted-foreground">Completed URL</td><td><code class="select-all rounded bg-muted px-1">{{ apiUrl }}</code></td></tr>
                                <tr class="border-b"><td class="py-1 pr-3 text-muted-foreground">Updated URL, Deleted URL</td><td>empty</td></tr>
                                <tr class="border-b"><td class="py-1 pr-3 text-muted-foreground">Method</td><td>POST</td></tr>
                                <tr class="border-b"><td class="py-1 pr-3 text-muted-foreground">Post type</td><td>JSON</td></tr>
                                <tr class="border-b"><td class="py-1 pr-3 text-muted-foreground">Excluded data</td><td>nothing needed (captcha, honeypot and Drupal data are ignored by the ERP)</td></tr>
                                <tr class="border-b">
                                    <td class="py-1 pr-3 align-top text-muted-foreground">Custom options (Advanced)</td>
                                    <td><pre class="inline-block rounded bg-muted px-2 py-1 text-xs">{{ yaml }}</pre><div class="text-xs text-muted-foreground">two spaces before Authorization; the token after "Bearer "</div></td>
                                </tr>
                                <tr class="border-b">
                                    <td class="py-1 pr-3 align-top text-muted-foreground">Completed custom data (optional)</td>
                                    <td><pre class="inline-block rounded bg-muted px-2 py-1 text-xs">source: 'Website'&#10;campaign: 'Contact form'</pre><div class="text-xs text-muted-foreground">source = a name from Sources; campaign = shown in the lead</div></td>
                                </tr>
                            </tbody>
                        </table>
                        <p>Save. Then send a test enquiry from the website: it appears in CRM → <b>Unassigned</b> (or with the owner below) and the sales managers get an e-mail. With "Enable debugging" (Development) Drupal shows the answer of the ERP.</p>
                    </div>

                    <div class="space-y-2 text-sm">
                        <div class="font-medium">3. The fields of the form</div>
                        <p>
                            The ERP recognises the usual <b>keys</b> of the form elements (Drupal: Build → the "Key" of each element): <code>name</code>, <code>first_name</code> + <code>last_name</code>,
                            <code>email</code>, <code>phone</code> / <code>mobile</code>, <code>whatsapp</code>, <code>company</code> / <code>organization</code>, <code>designation</code>,
                            <code>country</code>, <code>state</code>, <code>city</code>, <code>website</code>, <code>industry</code>, <code>subject</code> / <code>product</code>, <code>message</code> /
                            <code>requirement</code>. Other keys go into the description of the lead. Other names can be mapped below. The form needs an e-mail or a phone number.
                        </p>
                    </div>

                    <div class="grid gap-3 border-t pt-3 sm:grid-cols-2">
                        <label class="grid gap-1 text-sm">
                            Source of these leads (when the form does not send one)
                            <select v-model="options.web_source_id" :class="selectClass">
                                <option :value="null">"Website"</option>
                                <option v-for="s in sources.rows.filter((x) => x.id)" :key="s.id!" :value="s.id">{{ s.name }}</option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm">
                            Owner
                            <select v-model="options.web_owner_id" :class="selectClass">
                                <option :value="null">— Unassigned (the sales manager assigns) —</option>
                                <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm sm:col-span-2">
                            Own field keys (optional), one per line: <code class="text-xs">drupal_key = lead_field</code>
                            <textarea v-model="options.web_map" rows="4" :class="fieldClass" class="font-mono text-xs" placeholder="your_requirement = description&#10;organisation_type = industry&#10;newsletter = ignore"></textarea>
                            <span class="text-xs text-muted-foreground">Lead fields: {{ webTargets.join(', ') }}</span>
                        </label>
                    </div>
                    <div class="flex justify-end"><Button :disabled="options.processing" @click="saveOptions">Save</Button></div>
                    <p class="text-xs text-muted-foreground">ERP address used above: {{ host }}. The same submission never makes two leads.</p>
                </section>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
