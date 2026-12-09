<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { fieldClass, selectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { stageColor } from '@/lib/crm';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowLeft, ArrowUp, Globe, Plus, Trash2 } from 'lucide-vue-next';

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
        share_days: number;
        web_source_id: number | null;
        web_owner_id: number | null;
        web_map: string;
    };
    colors: string[];
    users: { id: number; name: string }[];
    webTargets: string[];
    apiUrl: string;
    timezones: string[];
}>();

const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: 'CRM', href: '/sales/crm' },
    { title: 'Settings', href: '/sales/crm/settings' },
];
const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

const options = useForm({ ...props.options, work_days: [...props.options.work_days] });
const saveOptions = () => options.put(route('sales.crm.settings.options'), { preserveScroll: true });

const stages = useForm({ rows: props.stages.map((s) => ({ ...s })) });
const sources = useForm({ rows: props.sources.map((s) => ({ ...s })) });
const reasons = useForm({ rows: props.reasons.map((s) => ({ ...s })) });

function move<T>(rows: T[], i: number, d: number) {
    const j = i + d;
    if (j < 0 || j >= rows.length) return;
    [rows[i], rows[j]] = [rows[j], rows[i]];
}
const saveList = (list: 'stages' | 'sources' | 'reasons', form: typeof stages | typeof sources | typeof reasons) =>
    form.put(route('sales.crm.settings.list', list), { preserveScroll: true });

const yaml = `headers:\n  Authorization: 'Bearer PASTE_THE_TOKEN_HERE'`;
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="CRM settings" />
        <div class="space-y-4 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>
            <Link :href="route('sales.crm.index')" class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline"><ArrowLeft class="size-4" /> Leads</Link>

            <div class="grid gap-4 xl:grid-cols-2">
                <!-- options -->
                <section class="space-y-3 rounded-xl border p-4">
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
                    <label class="flex items-center gap-2 text-sm"><input v-model="options.digest" type="checkbox" class="size-4" /> Morning e-mail to each salesperson: leads due today and overdue</label>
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
                <section class="space-y-3 rounded-xl border p-4">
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
                <section class="space-y-3 rounded-xl border p-4">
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
                <section class="space-y-3 rounded-xl border p-4">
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

                <!-- website form -->
                <section class="space-y-3 rounded-xl border p-4 xl:col-span-2">
                    <h3 class="flex items-center gap-2 font-semibold"><Globe class="size-4" /> Enquiries from the website (Drupal Webform)</h3>
                    <ol class="list-decimal space-y-1 pl-5 text-sm">
                        <li>
                            Make a token: <Link :href="route('admin.api-tokens.index')" class="text-primary underline">Administration → API tokens</Link>, with
                            <code class="rounded bg-muted px-1">leads.create</code> only. The leads are added under the user of the token.
                        </li>
                        <li>In Drupal: Structure → Webforms → your form → <b>Settings → Emails / Handlers → Add handler → Remote post</b>.</li>
                        <li>
                            <b>Completed URL</b>: <code class="select-all rounded bg-muted px-1">{{ apiUrl }}</code>, method <b>POST</b>, post type <b>JSON</b> (or x-www-form-urlencoded).
                        </li>
                        <li>
                            <b>Custom options</b> (Advanced): <pre class="mt-1 inline-block rounded bg-muted px-2 py-1 text-xs">{{ yaml }}</pre>
                        </li>
                        <li>Send a test enquiry: it appears in CRM under "Unassigned" (or with the owner below), and the sales managers get an e-mail.</li>
                    </ol>
                    <p class="text-xs text-muted-foreground">
                        Fields are recognised by their usual names (name, first_name, email, phone, mobile, company, country, city, subject, product, message…). Anything else goes into
                        the description. Captcha and honeypot stay in Drupal. The same submission never makes two leads.
                    </p>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="grid gap-1 text-sm">
                            Source of these leads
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
                            Own field names (optional), one per line: <code class="text-xs">drupal_field = lead_field</code>
                            <textarea v-model="options.web_map" rows="4" :class="fieldClass" class="font-mono text-xs" placeholder="your_requirement = description&#10;organisation_type = industry&#10;newsletter = ignore"></textarea>
                            <span class="text-xs text-muted-foreground">Lead fields: {{ webTargets.join(', ') }}</span>
                        </label>
                    </div>
                    <div class="flex justify-end"><Button :disabled="options.processing" @click="saveOptions">Save</Button></div>
                </section>
            </div>
        </div>
    </AppLayout>
</template>
