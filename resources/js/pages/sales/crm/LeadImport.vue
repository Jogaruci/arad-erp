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
    users: { id: number; name: string }[];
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

async function read(e: Event) {
    const f = (e.target as HTMLInputElement).files?.[0];
    (e.target as HTMLInputElement).value = '';
    if (!f) return;
    busy.value = true;
    error.value = null;
    result.value = null;
    try {
        const fd = new FormData();
        fd.append('file', f);
        const r = await sendForm<{ headers: string[]; rows: string[][]; total: number; guess: Record<number, string> }>(route('sales.crm.import.read'), fd);
        fileName.value = f.name;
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

            <section class="space-y-2 rounded-xl border p-4">
                <h3 class="font-semibold">1. The file</h3>
                <p class="text-sm text-muted-foreground">
                    Excel (.xlsx) or CSV, the first row = column names (e.g. Name, Company, E-mail, Mobile, City, Remarks). Up to 2000 rows. Excel: only the first sheet is read.
                </p>
                <label class="inline-flex cursor-pointer items-center gap-2 rounded-md border px-3 py-2 text-sm hover:bg-muted">
                    <component :is="busy ? LoaderCircle : FileUp" :class="['size-4', busy ? 'animate-spin' : '']" /> Choose file
                    <input type="file" accept=".xlsx,.csv,.txt,text/csv" class="hidden" @change="read" />
                </label>
                <span v-if="fileName" class="ml-2 text-sm">{{ fileName }} · {{ total }} row(s)</span>
                <p v-if="error" class="text-sm text-destructive">{{ error }}</p>
            </section>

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
                                <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option>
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
