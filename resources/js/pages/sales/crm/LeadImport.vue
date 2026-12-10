<script setup lang="ts">
/** Many leads at once from a CSV / Excel file (visitors of a trade fair, a list from a partner …). */
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { fieldClass, selectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { sendForm, sendJson } from '@/lib/api';
import { inputDate } from '@/lib/crm';
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, CheckCircle2, FileUp, LoaderCircle, Upload } from 'lucide-vue-next';
import { computed, reactive, ref } from 'vue';

const props = defineProps<{
    targets: Record<string, string>;
    sources: { id: number; name: string }[];
    stages: { id: number; name: string }[];
    users: { id: number; name: string; crm: boolean }[];
    nextTypes: Record<string, string>;
    priorities: Record<string, string>;
    isManager: boolean;
    approvalRequired: boolean;
    timezone: string;
}>();

const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: 'CRM', href: '/sales/crm' },
    { title: 'Import leads', href: '/sales/crm/import' },
];

const fileName = ref('');
const headers = ref<string[]>([]);
const rows = ref<string[][]>([]);
const total = ref(0);
const mapping = ref<string[]>([]);
const busy = ref(false);
const error = ref<string | null>(null);
const result = ref<{ created: number; duplicates: string[]; invalid: string[]; pending: boolean } | null>(null);

// --- HYPX ("Prospects" export of the HYPX app) ---
interface HypxItem {
    row: number;
    contact_name: string | null;
    contact_role: string | null;
    company_name: string | null;
    email: string | null;
    phone: string | null;
    city: string | null;
    state: string | null;
    country: string | null;
    industry: string | null;
    hypx_source: 'manual' | 'scan';
    follow_up_at: string | null;
    follow_up_note: string | null;
    existing: { number: string; status: string; owner: string | null } | null;
}
const hypx = ref<HypxItem[]>([]);
const hypxResult = ref<{ created: string[]; updated: string[]; skipped: string[]; pending: boolean } | null>(null);
const hypxOpt = reactive({
    owner_id: null as number | null,
    source_id: null as number | null,
    scan_source_id: props.sources.find((s) => /expo|fair/i.test(s.name))?.id ?? null,
    campaign: '',
    stage_id: props.stages[0]?.id ?? null,
    priority: 'warm',
    next_action_at: inputDate(24, props.timezone),
    next_action_note: 'Follow up',
});
const ownerName = computed(() => props.users.find((u) => u.id === hypxOpt.owner_id));
const fmt = (v: string | null) => (v ? v.slice(8, 10) + '.' + v.slice(5, 7) + '.' + v.slice(0, 4) + ' ' + v.slice(11, 16) : '—');
const isPast = (v: string | null) => !!v && v < inputDate(0, props.timezone);

async function runHypx() {
    busy.value = true;
    error.value = null;
    try {
        hypxResult.value = await sendJson<NonNullable<typeof hypxResult.value>>('POST', route('sales.crm.import.hypx'), { ...hypxOpt, items: hypx.value });
        hypx.value = [];
    } catch (err) {
        error.value = (err as Error).message;
    } finally {
        busy.value = false;
    }
}

const common = reactive({
    source_id: props.sources.find((s) => /expo|fair/i.test(s.name))?.id ?? null,
    campaign: '',
    owner_id: null as number | null,
    stage_id: props.stages[0]?.id ?? null,
    priority: 'warm',
    next_action_type: 'follow_up',
    next_action_at: inputDate(48, props.timezone),
    next_action_note: 'Follow up after the fair',
    met: true,
    skip_duplicates: true,
});

async function read(e: Event, asHypx = false) {
    const f = (e.target as HTMLInputElement).files?.[0];
    (e.target as HTMLInputElement).value = '';
    if (!f) return;
    busy.value = true;
    error.value = null;
    result.value = null;
    hypxResult.value = null;
    try {
        const fd = new FormData();
        fd.append('file', f);
        if (asHypx) fd.append('hypx', '1');
        const r = await sendForm<{ format?: 'hypx'; items?: HypxItem[]; headers: string[]; rows: string[][]; total: number; guess: Record<number, string> }>(route('sales.crm.import.read'), fd);
        fileName.value = f.name;
        if (r.format === 'hypx') {
            hypx.value = r.items ?? [];
            headers.value = [];
            rows.value = [];
            return;
        }
        hypx.value = [];
        headers.value = r.headers;
        rows.value = r.rows;
        total.value = r.total;
        mapping.value = r.headers.map((_, i) => r.guess[i] ?? 'note');
    } catch (err) {
        error.value = (err as Error).message;
    } finally {
        busy.value = false;
    }
}

/** A row of the file as lead fields; several "add to the description" columns are joined as "Column: value". */
function mapped(r: string[]) {
    const out: Record<string, string> = {};
    const notes: string[] = [];
    mapping.value.forEach((t, i) => {
        const v = (r[i] ?? '').trim();
        if (!v || t === 'ignore') return;
        if (t === 'note') notes.push(`${headers.value[i]}: ${v}`);
        else out[t] = out[t] ? `${out[t]} ${v}` : v;
    });
    if (notes.length) out.note = notes.join('\n');
    return out;
}
const preview = computed(() => rows.value.slice(0, 8).map(mapped));
const shown = computed(() => ['title', 'contact_name', 'first_name', 'last_name', 'company_name', 'email', 'phone', 'city'].filter((k) => mapping.value.includes(k)));
const hasContact = computed(() => ['email', 'phone', 'whatsapp', 'company_name', 'contact_name', 'first_name'].some((k) => mapping.value.includes(k)));

async function run() {
    busy.value = true;
    error.value = null;
    try {
        result.value = await sendJson<NonNullable<typeof result.value>>('POST', route('sales.crm.import.store'), { ...common, rows: rows.value.map(mapped) });
        rows.value = [];
        headers.value = [];
    } catch (err) {
        error.value = (err as Error).message;
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Import leads" />
        <div class="max-w-6xl space-y-4 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>
            <Link :href="route('sales.crm.index')" class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline"><ArrowLeft class="size-4" /> Leads</Link>

            <div class="grid gap-4 md:grid-cols-2">
                <section class="space-y-2 rounded-xl border border-primary/40 p-4">
                    <h3 class="font-semibold">Import from HYPX</h3>
                    <p class="text-sm text-muted-foreground">
                        The "Prospects" export of the HYPX app (Excel). Columns are recognised automatically; a prospect who is already in CRM is updated, not added twice.
                    </p>
                    <label class="inline-flex cursor-pointer items-center gap-2 rounded-md bg-primary px-3 py-2 text-sm text-primary-foreground hover:bg-primary/90">
                        <component :is="busy ? LoaderCircle : FileUp" :class="['size-4', busy ? 'animate-spin' : '']" /> Choose HYPX file
                        <input type="file" accept=".xlsx,.csv" class="hidden" @change="read($event, true)" />
                    </label>
                </section>
                <section class="space-y-2 rounded-xl border p-4">
                    <h3 class="font-semibold">Other Excel / CSV file</h3>
                    <p class="text-sm text-muted-foreground">
                        Excel (.xlsx) or CSV, the first row = column names (e.g. Name, Company, E-mail, Mobile, City, Remarks). Up to 2000 rows. Excel: only the first sheet is read.
                    </p>
                    <label class="inline-flex cursor-pointer items-center gap-2 rounded-md border px-3 py-2 text-sm hover:bg-muted">
                        <component :is="busy ? LoaderCircle : FileUp" :class="['size-4', busy ? 'animate-spin' : '']" /> Choose file
                        <input type="file" accept=".xlsx,.csv,.txt,text/csv" class="hidden" @change="read" />
                    </label>
                </section>
            </div>
            <p v-if="fileName" class="text-sm">{{ fileName }} · {{ total }} row(s)<span v-if="hypx.length"> · HYPX export, {{ hypx.length }} prospect(s)</span></p>
            <p v-if="error" class="text-sm text-destructive">{{ error }}</p>

            <!-- HYPX result -->
            <div v-if="hypxResult" class="space-y-2 rounded-xl border border-green-600 bg-green-50 p-4 text-sm dark:bg-green-950/20">
                <div class="flex items-center gap-2 font-semibold">
                    <CheckCircle2 class="size-5 text-green-600" /> HYPX: {{ hypxResult.created.length }} new lead(s), {{ hypxResult.updated.length }} updated<template v-if="hypxResult.skipped.length">, {{ hypxResult.skipped.length }} skipped</template>.
                </div>
                <p v-if="hypxResult.pending">The new leads wait for the approval of the sales manager.</p>
                <details v-if="hypxResult.created.length" open>
                    <summary class="cursor-pointer">New</summary>
                    <ul class="mt-1 list-disc pl-5 text-xs"><li v-for="d in hypxResult.created" :key="d">{{ d }}</li></ul>
                </details>
                <details v-if="hypxResult.updated.length" open>
                    <summary class="cursor-pointer">Already in CRM – updated</summary>
                    <ul class="mt-1 list-disc pl-5 text-xs"><li v-for="d in hypxResult.updated" :key="d">{{ d }}</li></ul>
                </details>
                <details v-if="hypxResult.skipped.length" open>
                    <summary class="cursor-pointer text-destructive">Skipped</summary>
                    <ul class="mt-1 list-disc pl-5 text-xs"><li v-for="d in hypxResult.skipped" :key="d">{{ d }}</li></ul>
                </details>
                <Link :href="route('sales.crm.index')" class="text-primary underline">Open the leads</Link>
            </div>

            <!-- HYPX: settings and check -->
            <template v-if="hypx.length">
                <section class="space-y-3 rounded-xl border p-4">
                    <h3 class="font-semibold">HYPX – settings</h3>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        <label v-if="isManager" class="grid gap-1 text-sm">
                            Assign to (salesperson)
                            <select v-model="hypxOpt.owner_id" :class="selectClass">
                                <option :value="null">— Unassigned (assign later) —</option>
                                <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}{{ u.crm ? '' : ' (no CRM access)' }}</option>
                            </select>
                            <span v-if="ownerName && !ownerName.crm" class="text-xs text-destructive">{{ ownerName.name }} has no Sales / Sales Manager role and will not see the leads.</span>
                            <span v-else class="text-xs text-muted-foreground">Also given to leads already in CRM that have no owner.</span>
                        </label>
                        <label class="grid gap-1 text-sm">
                            Source (typed in HYPX)
                            <select v-model="hypxOpt.source_id" :class="selectClass">
                                <option :value="null">—</option>
                                <option v-for="s in sources" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm">
                            Source (scanned card)
                            <select v-model="hypxOpt.scan_source_id" :class="selectClass">
                                <option :value="null">—</option>
                                <option v-for="s in sources" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm">
                            Event / campaign
                            <input v-model="hypxOpt.campaign" :class="fieldClass" maxlength="150" placeholder="empty = HYPX" />
                        </label>
                        <label class="grid gap-1 text-sm">
                            Stage
                            <select v-model="hypxOpt.stage_id" :class="selectClass">
                                <option v-for="s in stages" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm">
                            Priority
                            <select v-model="hypxOpt.priority" :class="selectClass">
                                <option v-for="(label, key) in priorities" :key="key" :value="key">{{ label }}</option>
                            </select>
                        </label>
                    </div>
                    <div class="grid gap-2 sm:grid-cols-[200px_1fr]">
                        <div class="text-sm font-medium sm:col-span-2">Next step for prospects without a follow-up date <span class="font-normal text-muted-foreground">(time in {{ timezone }})</span></div>
                        <input v-model="hypxOpt.next_action_at" type="datetime-local" :class="fieldClass" />
                        <input v-model="hypxOpt.next_action_note" :class="fieldClass" maxlength="500" />
                    </div>
                    <p v-if="!isManager" class="text-xs text-muted-foreground">The leads will be yours<template v-if="approvalRequired"> and wait for the approval of the sales manager</template>.</p>
                </section>

                <section class="space-y-2 rounded-xl border p-4">
                    <h3 class="font-semibold">HYPX – check and import</h3>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead>
                                <tr class="border-b uppercase text-muted-foreground">
                                    <th class="py-1 pr-3">Row</th>
                                    <th class="py-1 pr-3">Company / contact</th>
                                    <th class="py-1 pr-3">Phone / e-mail</th>
                                    <th class="py-1 pr-3">Place</th>
                                    <th class="py-1 pr-3">Follow-up</th>
                                    <th class="py-1 pr-3">Note</th>
                                    <th class="py-1">In CRM</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="p in hypx" :key="p.row" class="border-b align-top">
                                    <td class="py-1 pr-3">{{ p.row }}</td>
                                    <td class="py-1 pr-3">
                                        <b>{{ p.company_name }}</b>
                                        <div>{{ p.contact_name }}<span v-if="p.contact_role" class="text-muted-foreground"> · {{ p.contact_role }}</span></div>
                                        <div class="text-muted-foreground">{{ p.industry }}<span v-if="p.hypx_source === 'scan'"> · scanned card</span></div>
                                    </td>
                                    <td class="py-1 pr-3">{{ p.phone }}<div>{{ p.email }}</div></td>
                                    <td class="py-1 pr-3">{{ [p.city, p.state, p.country].filter(Boolean).join(', ') }}</td>
                                    <td :class="['whitespace-nowrap py-1 pr-3', isPast(p.follow_up_at) ? 'text-red-700 dark:text-red-400' : '']">{{ fmt(p.follow_up_at) }}</td>
                                    <td class="max-w-xs whitespace-pre-wrap py-1 pr-3 text-muted-foreground">{{ p.follow_up_note }}</td>
                                    <td class="py-1">
                                        <span v-if="!p.existing" class="rounded bg-green-100 px-1.5 text-green-800">new</span>
                                        <span v-else-if="['open', 'pending'].includes(p.existing.status)" class="rounded bg-blue-100 px-1.5 text-blue-800" :title="p.existing.owner ?? 'unassigned'">update {{ p.existing.number }}</span>
                                        <span v-else class="rounded bg-muted px-1.5">skip – {{ p.existing.number }} {{ p.existing.status }}</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="text-xs text-muted-foreground">Red = the follow-up date is already over (the lead will be overdue). The follow-up note goes to the timeline of the lead.</p>
                    <div class="flex justify-end">
                        <Button :disabled="busy" @click="runHypx">
                            <component :is="busy ? LoaderCircle : Upload" :class="busy ? 'animate-spin' : ''" /> Import {{ hypx.length }} prospect(s) from HYPX
                        </Button>
                    </div>
                </section>
            </template>

            <div v-if="result" class="space-y-2 rounded-xl border border-green-600 bg-green-50 p-4 text-sm dark:bg-green-950/20">
                <div class="flex items-center gap-2 font-semibold"><CheckCircle2 class="size-5 text-green-600" /> {{ result.created }} lead(s) imported.</div>
                <p v-if="result.pending">They wait for the approval of the sales manager.</p>
                <details v-if="result.duplicates.length">
                    <summary class="cursor-pointer">{{ result.duplicates.length }} skipped as duplicates</summary>
                    <ul class="mt-1 list-disc pl-5 text-xs">
                        <li v-for="d in result.duplicates" :key="d">{{ d }}</li>
                    </ul>
                </details>
                <details v-if="result.invalid.length">
                    <summary class="cursor-pointer text-destructive">{{ result.invalid.length }} not imported</summary>
                    <ul class="mt-1 list-disc pl-5 text-xs">
                        <li v-for="d in result.invalid" :key="d">{{ d }}</li>
                    </ul>
                </details>
                <Link :href="route('sales.crm.index', { q: common.campaign })" class="text-primary underline">Open the leads</Link>
            </div>

            <template v-if="headers.length">
                <section class="space-y-2 rounded-xl border p-4">
                    <h3 class="font-semibold">2. What is in each column</h3>
                    <p class="text-xs text-muted-foreground">Recognised from the column names – check it. "Add to the description" keeps the column with its name in the description of the lead.</p>
                    <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                        <label v-for="(h, i) in headers" :key="i" class="grid gap-1 rounded-md border p-2 text-sm">
                            <span class="truncate font-medium">{{ h }}</span>
                            <span class="truncate text-xs text-muted-foreground">{{ rows.slice(0, 3).map((r) => r[i]).filter(Boolean).join(' · ') || '(empty)' }}</span>
                            <select v-model="mapping[i]" :class="selectClass">
                                <option v-for="(label, key) in targets" :key="key" :value="key">{{ label }}</option>
                            </select>
                        </label>
                    </div>
                    <p v-if="!hasContact" class="text-sm text-destructive">Choose at least one column with a name, company, e-mail or phone.</p>
                </section>

                <section class="space-y-3 rounded-xl border p-4">
                    <h3 class="font-semibold">3. For all leads of the file</h3>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        <label class="grid gap-1 text-sm">
                            Source
                            <select v-model="common.source_id" :class="selectClass">
                                <option :value="null">—</option>
                                <option v-for="s in sources" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm">
                            Event / campaign
                            <input v-model="common.campaign" :class="fieldClass" maxlength="150" placeholder="e.g. Electronica India 2027" />
                        </label>
                        <label v-if="isManager" class="grid gap-1 text-sm">
                            Owner
                            <select v-model="common.owner_id" :class="selectClass">
                                <option :value="null">— Unassigned (assign later) —</option>
                                <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}{{ u.crm ? '' : ' (no CRM access)' }}</option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm">
                            Stage
                            <select v-model="common.stage_id" :class="selectClass">
                                <option v-for="s in stages" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm">
                            Priority (if the file has none)
                            <select v-model="common.priority" :class="selectClass">
                                <option v-for="(label, key) in priorities" :key="key" :value="key">{{ label }}</option>
                            </select>
                        </label>
                    </div>
                    <div class="grid gap-2 sm:grid-cols-[160px_200px_1fr]">
                        <div class="text-sm font-medium sm:col-span-3">Next step <span class="font-normal text-muted-foreground">(time in {{ timezone }})</span></div>
                        <select v-model="common.next_action_type" :class="selectClass">
                            <option v-for="(label, key) in nextTypes" :key="key" :value="key">{{ label }}</option>
                        </select>
                        <input v-model="common.next_action_at" type="datetime-local" :class="fieldClass" />
                        <input v-model="common.next_action_note" :class="fieldClass" maxlength="500" />
                    </div>
                    <label class="flex items-center gap-2 text-sm"><input v-model="common.met" type="checkbox" class="size-4" /> We already met these people (no first-response timer)</label>
                    <label class="flex items-center gap-2 text-sm"><input v-model="common.skip_duplicates" type="checkbox" class="size-4" /> Skip people who already have an open lead (same e-mail, phone or company)</label>
                    <p v-if="!isManager && approvalRequired" class="text-xs text-muted-foreground">The leads will be yours and wait for the approval of the sales manager.</p>
                </section>

                <section class="space-y-2 rounded-xl border p-4">
                    <h3 class="font-semibold">4. Check and import</h3>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead>
                                <tr class="border-b uppercase text-muted-foreground">
                                    <th v-for="k in shown" :key="k" class="py-1 pr-3">{{ targets[k] }}</th>
                                    <th class="py-1">Description</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(p, i) in preview" :key="i" class="border-b align-top">
                                    <td v-for="k in shown" :key="k" class="py-1 pr-3">{{ p[k] }}</td>
                                    <td class="max-w-xs whitespace-pre-wrap py-1 text-muted-foreground">{{ [p.description, p.note].filter(Boolean).join('\n') }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="text-xs text-muted-foreground">The first {{ preview.length }} of {{ rows.length }} rows.</p>
                    <div class="flex justify-end">
                        <Button :disabled="busy || !hasContact" @click="run">
                            <component :is="busy ? LoaderCircle : Upload" :class="busy ? 'animate-spin' : ''" /> Import {{ rows.length }} lead(s)
                        </Button>
                    </div>
                </section>
            </template>
        </div>
    </AppLayout>
</template>
