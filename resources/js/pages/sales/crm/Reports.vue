<script setup lang="ts">
/** CRM reports: a period, the pipeline now, salespeople, sources, lost reasons, months, quotations. */
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { fieldClass, selectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { stageColor } from '@/lib/crm';
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeft, Download, TrendingUp } from 'lucide-vue-next';
import { computed, reactive } from 'vue';

interface Person {
    id: number | null;
    name: string;
    created: number;
    won: number;
    lost: number;
    win_rate: number | null;
    won_value: number;
    open: number;
    overdue: number;
    pipeline: number;
    sla: number | null;
    resp: number | null;
    calls: number;
    emails: number;
    meetings: number;
    whatsapp: number;
    notes: number;
    quotes: number;
    quotes_value: number;
}

const props = defineProps<{
    filters: { from: string; to: string; owner: number | null; source: number | null };
    presets: { label: string; from: string; to: string }[];
    isManager: boolean;
    users: { id: number; name: string }[];
    sources: { id: number; name: string }[];
    kpi: {
        created: number;
        won: number;
        lost: number;
        win_rate: number | null;
        won_value: number;
        won_days: number | null;
        orders: number;
        orders_value: number;
        open: number;
        pipeline: number;
        weighted: number;
        overdue: number;
        sla: number | null;
        resp_avg: number | null;
        resp_median: number | null;
        cohort: { open: number; won: number; lost: number; rejected: number };
    };
    pipeline: { name: string; color: string; probability: number; n: number; value: number }[];
    people: Person[];
    sourceRows: { name: string; n: number; won: number; lost: number; open: number; won_value: number; win_rate: number | null }[];
    campaigns: { name: string; n: number; won: number; lost: number; won_value: number }[];
    lost: { name: string; n: number; value: number }[];
    months: { month: string; created: number; won: number; lost: number; won_value: number }[];
    quotes: { quotations: number; pis: number; accepted: number; rejected: number; q_value: number; pi_value: number };
    missingRates: string[];
    timezone: string;
}>();

const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: 'CRM', href: '/sales/crm' },
    { title: 'Reports', href: '/sales/crm/reports' },
];

const f = reactive({ ...props.filters });
function apply(extra: Partial<typeof f> = {}) {
    Object.assign(f, extra);
    router.get(route('sales.crm.reports'), { from: f.from, to: f.to, owner: f.owner ?? undefined, source: f.source ?? undefined }, { preserveScroll: true });
}
const exportUrl = computed(() => route('sales.crm.reports.export', { from: props.filters.from, to: props.filters.to, owner: props.filters.owner ?? undefined, source: props.filters.source ?? undefined }));

/** Indian grouping, no decimals; large numbers as lakh / crore. */
const inr = (v: number) => '₹ ' + Math.round(v).toLocaleString('en-IN');
const short = (v: number) => (v >= 1e7 ? `₹ ${(v / 1e7).toFixed(2)} Cr` : v >= 1e5 ? `₹ ${(v / 1e5).toFixed(2)} L` : inr(v));
const pct = (v: number | null) => (v === null ? '–' : `${v} %`);
const hours = (v: number | null) => (v === null ? '–' : v < 24 ? `${v} h` : `${(v / 24).toFixed(1)} d`);
const date = (v: string) => v.split('-').reverse().join('/');

const maxStage = computed(() => Math.max(1, ...props.pipeline.map((s) => s.n)));
const maxLost = computed(() => Math.max(1, ...props.lost.map((s) => s.n)));
const lostTotal = computed(() => props.lost.reduce((a, b) => a + b.n, 0));
const maxMonth = computed(() => Math.max(1, ...props.months.map((m) => Math.max(m.created, m.won))));
const team = computed(() =>
    props.people.reduce(
        (t, p) => {
            (['calls', 'emails', 'meetings', 'whatsapp', 'notes', 'quotes'] as const).forEach((k) => (t[k] += p[k]));
            return t;
        },
        { calls: 0, emails: 0, meetings: 0, whatsapp: 0, notes: 0, quotes: 0 },
    ),
);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="CRM reports" />
        <div class="space-y-4 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>
            <Link :href="route('sales.crm.index')" class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline"><ArrowLeft class="size-4" /> Leads</Link>

            <!-- filters -->
            <div class="flex flex-wrap items-end gap-3 rounded-xl border p-3">
                <h2 class="mr-2 flex items-center gap-2 text-lg font-semibold"><TrendingUp class="size-5" /> {{ isManager ? 'CRM reports' : 'My results' }}</h2>
                <label class="grid gap-1 text-xs">
                    From
                    <input v-model="f.from" type="date" :class="fieldClass" @change="apply()" />
                </label>
                <label class="grid gap-1 text-xs">
                    To
                    <input v-model="f.to" type="date" :class="fieldClass" @change="apply()" />
                </label>
                <label v-if="isManager" class="grid gap-1 text-xs">
                    Salesperson
                    <select v-model="f.owner" :class="selectClass" @change="apply()">
                        <option :value="null">Everybody</option>
                        <option :value="-1">Unassigned</option>
                        <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option>
                    </select>
                </label>
                <label class="grid gap-1 text-xs">
                    Source
                    <select v-model="f.source" :class="selectClass" @change="apply()">
                        <option :value="null">All sources</option>
                        <option v-for="s in sources" :key="s.id" :value="s.id">{{ s.name }}</option>
                    </select>
                </label>
                <div class="flex flex-wrap gap-1">
                    <button
                        v-for="p in presets"
                        :key="p.label"
                        type="button"
                        :class="['rounded-md border px-2 py-1 text-xs', filters.from === p.from && filters.to === p.to ? 'bg-primary text-primary-foreground' : 'hover:bg-muted']"
                        @click="apply({ from: p.from, to: p.to })"
                    >
                        {{ p.label }}
                    </button>
                </div>
                <Button variant="outline" size="sm" class="ml-auto" as-child>
                    <a :href="exportUrl"><Download /> Leads (CSV)</a>
                </Button>
            </div>
            <p class="text-xs text-muted-foreground">
                {{ date(filters.from) }} – {{ date(filters.to) }}. Values in INR without GST (other currencies with the current company exchange rate).
                <template v-if="missingRates.length"> No exchange rate for {{ missingRates.join(', ') }} – those values count as 0.</template>
            </p>

            <!-- main numbers -->
            <div class="grid grid-cols-2 gap-2 md:grid-cols-4 xl:grid-cols-8">
                <div class="rounded-xl border p-3" title="Leads created in the period">
                    <div class="text-xs text-muted-foreground">New leads</div>
                    <div class="text-2xl font-semibold tabular-nums">{{ kpi.created }}</div>
                </div>
                <div class="rounded-xl border p-3" title="Leads closed as won in the period">
                    <div class="text-xs text-muted-foreground">Won</div>
                    <div class="text-2xl font-semibold tabular-nums">{{ kpi.won }}</div>
                    <div class="text-xs text-muted-foreground">{{ short(kpi.won_value) }}</div>
                </div>
                <div class="rounded-xl border p-3" title="Leads closed as lost in the period">
                    <div class="text-xs text-muted-foreground">Lost</div>
                    <div class="text-2xl font-semibold tabular-nums">{{ kpi.lost }}</div>
                </div>
                <div class="rounded-xl border p-3" title="Won ÷ (won + lost), leads closed in the period">
                    <div class="text-xs text-muted-foreground">Win rate</div>
                    <div class="text-2xl font-semibold tabular-nums">{{ pct(kpi.win_rate) }}</div>
                    <div v-if="kpi.won_days !== null" class="text-xs text-muted-foreground">won in {{ kpi.won_days }} days on average</div>
                </div>
                <div class="rounded-xl border p-3" title="Sales orders made from leads in the period">
                    <div class="text-xs text-muted-foreground">SO from CRM</div>
                    <div class="text-2xl font-semibold tabular-nums">{{ kpi.orders }}</div>
                    <div class="text-xs text-muted-foreground">{{ short(kpi.orders_value) }}</div>
                </div>
                <div class="rounded-xl border p-3" title="Open leads now (any date)">
                    <div class="text-xs text-muted-foreground">Open now</div>
                    <div class="text-2xl font-semibold tabular-nums">{{ kpi.open }}</div>
                    <div :class="['text-xs', kpi.overdue ? 'font-medium text-red-700 dark:text-red-400' : 'text-muted-foreground']">{{ kpi.overdue }} overdue</div>
                </div>
                <div class="rounded-xl border p-3" title="Estimated value of open leads; weighted = × probability of the stage (or of the lead)">
                    <div class="text-xs text-muted-foreground">Pipeline</div>
                    <div class="text-2xl font-semibold tabular-nums">{{ short(kpi.pipeline) }}</div>
                    <div class="text-xs text-muted-foreground">weighted {{ short(kpi.weighted) }}</div>
                </div>
                <div class="rounded-xl border p-3" title="New leads with a first-response time: answered in time (working hours)">
                    <div class="text-xs text-muted-foreground">First response in time</div>
                    <div class="text-2xl font-semibold tabular-nums">{{ pct(kpi.sla) }}</div>
                    <div class="text-xs text-muted-foreground">median {{ hours(kpi.resp_median) }} · avg {{ hours(kpi.resp_avg) }}</div>
                </div>
            </div>

            <div class="grid gap-4 xl:grid-cols-2">
                <!-- pipeline -->
                <section class="space-y-2 rounded-xl border p-4">
                    <h3 class="font-semibold">Open leads by stage (now)</h3>
                    <div v-for="s in pipeline" :key="s.name" class="grid grid-cols-[140px_1fr_110px] items-center gap-2 text-sm" :title="`${s.name}: ${s.n} lead(s), ${inr(s.value)} (probability ${s.probability} %)`">
                        <span class="flex items-center gap-1.5 truncate"><span :class="['size-2 shrink-0 rounded-full', stageColor(s.color).dot]" /> {{ s.name }}</span>
                        <div class="flex h-5 items-center gap-2">
                            <div class="h-4 rounded-r bg-primary/70" :style="{ width: `${(s.n / maxStage) * 100}%`, minWidth: s.n ? '4px' : '0' }" />
                            <span class="text-xs tabular-nums">{{ s.n }}</span>
                        </div>
                        <span class="text-right text-xs tabular-nums text-muted-foreground">{{ s.value ? short(s.value) : '' }}</span>
                    </div>
                    <p class="pt-1 text-xs text-muted-foreground">
                        Leads created in the period: {{ kpi.cohort.open }} still open, {{ kpi.cohort.won }} won, {{ kpi.cohort.lost }} lost<template v-if="kpi.cohort.rejected">, {{ kpi.cohort.rejected }} not accepted</template>.
                    </p>
                </section>

                <!-- months -->
                <section class="space-y-2 rounded-xl border p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="font-semibold">New and won leads by month</h3>
                        <div class="flex gap-3 text-xs text-muted-foreground">
                            <span class="flex items-center gap-1"><span class="size-2.5 rounded-sm bg-primary/30" /> New</span>
                            <span class="flex items-center gap-1"><span class="size-2.5 rounded-sm bg-primary" /> Won</span>
                        </div>
                    </div>
                    <div class="flex h-40 items-end gap-1 border-b">
                        <div
                            v-for="m in months"
                            :key="m.month"
                            class="flex h-full flex-1 items-end justify-center gap-0.5 hover:bg-muted/50"
                            :title="`${m.month}: ${m.created} new, ${m.won} won (${inr(m.won_value)}), ${m.lost} lost`"
                        >
                            <div class="w-2/5 rounded-t bg-primary/30" :style="{ height: `${(m.created / maxMonth) * 100}%` }" />
                            <div class="w-2/5 rounded-t bg-primary" :style="{ height: `${(m.won / maxMonth) * 100}%` }" />
                        </div>
                    </div>
                    <div class="flex gap-1">
                        <div v-for="m in months" :key="m.month" class="flex-1 text-center text-[10px] text-muted-foreground">{{ m.month }}</div>
                    </div>
                </section>
            </div>

            <!-- salespeople -->
            <section class="space-y-2 rounded-xl border p-4">
                <h3 class="font-semibold">{{ isManager ? 'Salespeople' : 'My work' }}</h3>
                <div class="overflow-x-auto">
                    <table class="w-full text-right text-sm">
                        <thead>
                            <tr class="border-b text-xs text-muted-foreground">
                                <th class="py-1 pr-3 text-left">Salesperson</th>
                                <th class="py-1 pr-3" title="Leads created in the period">New</th>
                                <th class="py-1 pr-3">Won</th>
                                <th class="py-1 pr-3">Lost</th>
                                <th class="py-1 pr-3">Win rate</th>
                                <th class="py-1 pr-3">Won value</th>
                                <th class="py-1 pr-3" title="Open leads now">Open</th>
                                <th class="py-1 pr-3">Overdue</th>
                                <th class="py-1 pr-3">Pipeline</th>
                                <th class="py-1 pr-3" title="First response in time / average time">Response</th>
                                <th class="py-1 pr-3">Calls</th>
                                <th class="py-1 pr-3" title="E-mails sent">E-mails</th>
                                <th class="py-1 pr-3" title="Meetings and demos">Meetings</th>
                                <th class="py-1 pr-3">WhatsApp</th>
                                <th class="py-1 pr-3">Notes</th>
                                <th class="py-1" title="Quotations and PI sent in the period">Quotations</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in people" :key="p.id ?? 0" class="border-b tabular-nums">
                                <td class="py-1 pr-3 text-left">
                                    <a v-if="isManager && p.id" href="#" class="font-medium hover:underline" @click.prevent="apply({ owner: p.id })">{{ p.name }}</a>
                                    <span v-else :class="p.id ? 'font-medium' : 'italic text-muted-foreground'">{{ p.name }}</span>
                                </td>
                                <td class="py-1 pr-3">{{ p.created }}</td>
                                <td class="py-1 pr-3">{{ p.won }}</td>
                                <td class="py-1 pr-3">{{ p.lost }}</td>
                                <td class="py-1 pr-3">{{ pct(p.win_rate) }}</td>
                                <td class="whitespace-nowrap py-1 pr-3">{{ p.won_value ? short(p.won_value) : '–' }}</td>
                                <td class="py-1 pr-3">{{ p.open }}</td>
                                <td :class="['py-1 pr-3', p.overdue ? 'font-semibold text-red-700 dark:text-red-400' : '']">{{ p.overdue }}</td>
                                <td class="whitespace-nowrap py-1 pr-3">{{ p.pipeline ? short(p.pipeline) : '–' }}</td>
                                <td class="whitespace-nowrap py-1 pr-3">{{ pct(p.sla) }} <span class="text-xs text-muted-foreground">{{ hours(p.resp) }}</span></td>
                                <td class="py-1 pr-3">{{ p.calls }}</td>
                                <td class="py-1 pr-3">{{ p.emails }}</td>
                                <td class="py-1 pr-3">{{ p.meetings }}</td>
                                <td class="py-1 pr-3">{{ p.whatsapp }}</td>
                                <td class="py-1 pr-3">{{ p.notes }}</td>
                                <td class="whitespace-nowrap py-1">{{ p.quotes }} <span v-if="p.quotes_value" class="text-xs text-muted-foreground">{{ short(p.quotes_value) }}</span></td>
                            </tr>
                            <tr v-if="!people.length">
                                <td colspan="16" class="py-6 text-center text-muted-foreground">No leads in the period.</td>
                            </tr>
                            <tr v-if="isManager && people.length > 1" class="font-medium tabular-nums">
                                <td class="py-1 pr-3 text-left">All</td>
                                <td class="py-1 pr-3">{{ kpi.created }}</td>
                                <td class="py-1 pr-3">{{ kpi.won }}</td>
                                <td class="py-1 pr-3">{{ kpi.lost }}</td>
                                <td class="py-1 pr-3">{{ pct(kpi.win_rate) }}</td>
                                <td class="whitespace-nowrap py-1 pr-3">{{ short(kpi.won_value) }}</td>
                                <td class="py-1 pr-3">{{ kpi.open }}</td>
                                <td class="py-1 pr-3">{{ kpi.overdue }}</td>
                                <td class="whitespace-nowrap py-1 pr-3">{{ short(kpi.pipeline) }}</td>
                                <td class="py-1 pr-3">{{ pct(kpi.sla) }}</td>
                                <td class="py-1 pr-3">{{ team.calls }}</td>
                                <td class="py-1 pr-3">{{ team.emails }}</td>
                                <td class="py-1 pr-3">{{ team.meetings }}</td>
                                <td class="py-1 pr-3">{{ team.whatsapp }}</td>
                                <td class="py-1 pr-3">{{ team.notes }}</td>
                                <td class="py-1">{{ team.quotes }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-muted-foreground">New, response = leads created in the period. Won, lost = closed in the period. Open, overdue, pipeline = now. Activities = written in the period.</p>
            </section>

            <div class="grid gap-4 xl:grid-cols-2">
                <!-- sources -->
                <section class="space-y-2 rounded-xl border p-4">
                    <h3 class="font-semibold">Where the leads come from</h3>
                    <table class="w-full text-right text-sm">
                        <thead>
                            <tr class="border-b text-xs text-muted-foreground">
                                <th class="py-1 pr-3 text-left">Source</th>
                                <th class="py-1 pr-3">New</th>
                                <th class="py-1 pr-3">Open</th>
                                <th class="py-1 pr-3">Won</th>
                                <th class="py-1 pr-3">Lost</th>
                                <th class="py-1 pr-3">Win rate</th>
                                <th class="py-1">Won value</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="s in sourceRows" :key="s.name" class="border-b tabular-nums">
                                <td class="py-1 pr-3 text-left">{{ s.name }}</td>
                                <td class="py-1 pr-3">{{ s.n }}</td>
                                <td class="py-1 pr-3">{{ s.open }}</td>
                                <td class="py-1 pr-3">{{ s.won }}</td>
                                <td class="py-1 pr-3">{{ s.lost }}</td>
                                <td class="py-1 pr-3">{{ pct(s.win_rate) }}</td>
                                <td class="whitespace-nowrap py-1">{{ s.won_value ? short(s.won_value) : '–' }}</td>
                            </tr>
                            <tr v-if="!sourceRows.length">
                                <td colspan="7" class="py-4 text-center text-muted-foreground">No leads in the period.</td>
                            </tr>
                        </tbody>
                    </table>
                    <p class="text-xs text-muted-foreground">By the leads created in the period and what happened to them so far.</p>
                    <template v-if="campaigns.length">
                        <h4 class="pt-2 text-sm font-semibold">Events and campaigns</h4>
                        <table class="w-full text-right text-sm">
                            <tbody>
                                <tr v-for="c in campaigns" :key="c.name" class="border-b tabular-nums">
                                    <td class="py-1 pr-3 text-left">
                                        <Link :href="route('sales.crm.index', { q: c.name })" class="hover:underline">{{ c.name }}</Link>
                                    </td>
                                    <td class="py-1 pr-3">{{ c.n }} new</td>
                                    <td class="py-1 pr-3">{{ c.won }} won</td>
                                    <td class="py-1 pr-3">{{ c.lost }} lost</td>
                                    <td class="whitespace-nowrap py-1">{{ c.won_value ? short(c.won_value) : '' }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </template>
                </section>

                <div class="space-y-4">
                    <!-- lost reasons -->
                    <section class="space-y-2 rounded-xl border p-4">
                        <h3 class="font-semibold">Why we lost</h3>
                        <p v-if="!lost.length" class="text-sm text-muted-foreground">No lost leads in the period.</p>
                        <div v-for="r in lost" :key="r.name" class="grid grid-cols-[170px_1fr_90px] items-center gap-2 text-sm" :title="`${r.name}: ${r.n} lead(s), ${inr(r.value)}`">
                            <span class="truncate">{{ r.name }}</span>
                            <div class="flex h-5 items-center gap-2">
                                <div class="h-4 rounded-r bg-primary/70" :style="{ width: `${(r.n / maxLost) * 100}%`, minWidth: '4px' }" />
                                <span class="text-xs tabular-nums">{{ r.n }} · {{ Math.round((100 * r.n) / lostTotal) }} %</span>
                            </div>
                            <span class="text-right text-xs tabular-nums text-muted-foreground">{{ r.value ? short(r.value) : '' }}</span>
                        </div>
                    </section>

                    <!-- quotations -->
                    <section class="space-y-2 rounded-xl border p-4">
                        <h3 class="font-semibold">Quotations and PI sent in the period</h3>
                        <div class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                            <div class="rounded-lg border p-2">
                                <div class="text-xs text-muted-foreground">Quotations</div>
                                <div class="text-lg font-semibold tabular-nums">{{ quotes.quotations }}</div>
                                <div class="text-xs text-muted-foreground">{{ short(quotes.q_value) }}</div>
                            </div>
                            <div class="rounded-lg border p-2">
                                <div class="text-xs text-muted-foreground">Proforma invoices</div>
                                <div class="text-lg font-semibold tabular-nums">{{ quotes.pis }}</div>
                                <div class="text-xs text-muted-foreground">{{ short(quotes.pi_value) }}</div>
                            </div>
                            <div class="rounded-lg border p-2">
                                <div class="text-xs text-muted-foreground">Accepted</div>
                                <div class="text-lg font-semibold tabular-nums">{{ quotes.accepted }}</div>
                            </div>
                            <div class="rounded-lg border p-2">
                                <div class="text-xs text-muted-foreground">Rejected</div>
                                <div class="text-lg font-semibold tabular-nums">{{ quotes.rejected }}</div>
                            </div>
                        </div>
                        <p class="text-xs text-muted-foreground">Without GST; only the newest revision of each document.</p>
                    </section>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
