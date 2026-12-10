<script setup lang="ts">
/** Customer 360°: everything about one customer on one page. */
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { stageColor } from '@/lib/crm';
import { Head, Link } from '@inertiajs/vue3';
import { ArrowDownLeft, ArrowLeft, ArrowUpRight, Building2, Mail, Pencil, Phone, Plus, Star } from 'lucide-vue-next';
import { computed } from 'vue';

const props = defineProps<{
    customer: Record<string, string | number | boolean | null> & { id: number; name: string; created: string | null };
    contacts: { name: string; role: string | null; email: string | null; phone: string | null; is_primary: boolean }[];
    addresses: { label: string; address: string; city: string | null; state: string | null; postal_code: string | null; gstin: string | null; is_default: boolean }[];
    leads: { uuid: string; number: string; title: string; status: string; stage: string; color: string; owner: string | null; value: string | null; created: string }[];
    quotes: { uuid: string; kind: string; label: string; status: string; quote_date: string; amount: string }[];
    orders: { uuid: string; number: string; status: string; qty: string; shipped: string; value: string | null; due_date: string | null; customer_ref: string | null; name: string; part_number: string | null }[];
    deliveries: { uuid: string; number: string; status: string; delivery_date: string; lines: number }[];
    returns: { uuid: string; number: string; status: string; created: string; lines: number }[];
    emails: { direction: string; subject: string | null; from_address: string | null; when: string; lead_uuid: string; number: string }[];
    totals: { currency: string; orders: number; value: string }[];
    fyStart: string;
    can: { crm: boolean; edit: boolean };
}>();

const c = computed(() => props.customer);
const breadcrumbs = computed(() => [
    { title: 'Sales', href: '/sales' },
    { title: 'Customers', href: '/sales/customers' },
    { title: c.value.name, href: `/sales/customers/${c.value.id}/overview` },
]);
const openLeads = computed(() => props.leads.filter((l) => ['open', 'pending'].includes(l.status)).length);
const wonLeads = computed(() => props.leads.filter((l) => l.status === 'won').length);
const openQuotes = computed(() => props.quotes.filter((q) => ['draft', 'sent', 'accepted'].includes(q.status)).length);
const activeOrders = computed(() => props.orders.filter((o) => !['cancelled'].includes(o.status) && Number(o.shipped) < Number(o.qty)).length);
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const ORDER_STATUS: Record<string, string> = { draft: 'Draft', sent: 'Sent to production', approved: 'Approved', converted: 'In production', cancelled: 'Cancelled' };
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="c.name" />
        <div class="space-y-4 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>

            <div class="space-y-3 rounded-xl border p-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <Link :href="route('sales.customers.index')" class="inline-flex items-center gap-1 text-xs text-muted-foreground hover:underline"><ArrowLeft class="size-3" /> Customers</Link>
                        <h2 class="flex flex-wrap items-center gap-2 text-xl font-semibold">
                            <Building2 class="size-5" /> {{ c.name }}
                            <span v-if="c.code" class="font-mono text-sm text-muted-foreground">{{ c.code }}</span>
                            <span v-if="c.category" class="rounded-full bg-muted px-2 py-0.5 text-xs">{{ c.category }} · {{ c.price_percent }} %</span>
                            <span v-if="!c.is_active" class="rounded-full bg-gray-200 px-2 py-0.5 text-xs">inactive</span>
                        </h2>
                        <div class="text-sm text-muted-foreground">
                            {{ [c.address, c.city, c.state, c.postal_code, c.country].filter(Boolean).join(', ') }}
                            <span v-if="c.gstin"> · GSTIN {{ c.gstin }}</span>
                        </div>
                        <div class="flex flex-wrap gap-x-4 text-sm">
                            <a v-if="c.email" :href="`mailto:${c.email}`" class="inline-flex items-center gap-1 text-primary hover:underline"><Mail class="size-3.5" /> {{ c.email }}</a>
                            <a v-if="c.phone" :href="`tel:${c.phone}`" class="inline-flex items-center gap-1 text-primary hover:underline"><Phone class="size-3.5" /> {{ c.phone }}</a>
                            <span v-if="c.currency_code" class="text-muted-foreground">{{ c.currency_code }}</span>
                            <span v-if="c.payment_terms" class="text-muted-foreground">· {{ c.payment_terms }}</span>
                            <span class="text-muted-foreground">· salesperson <b class="text-foreground">{{ c.owner ?? 'nobody' }}</b></span>
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button v-if="can.crm" size="sm" variant="secondary" as-child>
                            <Link :href="route('sales.quotes.create', { customer: c.id })"><Plus /> New quotation</Link>
                        </Button>
                        <Button v-if="can.edit" size="sm" variant="outline" as-child>
                            <Link :href="route('sales.customers.index', { q: c.name })"><Pencil /> Edit</Link>
                        </Button>
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">
                    <div v-if="can.crm" class="rounded-lg border p-2"><div class="text-xs text-muted-foreground">Open leads</div><div class="text-lg font-semibold">{{ openLeads }}</div></div>
                    <div v-if="can.crm" class="rounded-lg border p-2"><div class="text-xs text-muted-foreground">Won leads</div><div class="text-lg font-semibold">{{ wonLeads }}</div></div>
                    <div v-if="can.crm" class="rounded-lg border p-2"><div class="text-xs text-muted-foreground">Open quotations / PI</div><div class="text-lg font-semibold">{{ openQuotes }}</div></div>
                    <div class="rounded-lg border p-2"><div class="text-xs text-muted-foreground">Orders not shipped</div><div class="text-lg font-semibold">{{ activeOrders }}</div></div>
                    <div class="rounded-lg border p-2 sm:col-span-2">
                        <div class="text-xs text-muted-foreground">Sales orders since {{ fyStart }}</div>
                        <div v-if="!totals.length" class="text-lg font-semibold">0</div>
                        <div v-for="t in totals" :key="t.currency" class="text-lg font-semibold tabular-nums">{{ t.value }} {{ t.currency }} <span class="text-xs font-normal text-muted-foreground">({{ t.orders }} SO)</span></div>
                    </div>
                </div>
            </div>

            <div class="grid gap-4 xl:grid-cols-[minmax(0,1fr)_380px]">
                <div class="space-y-4">
                    <section v-if="can.crm" class="space-y-2 rounded-xl border p-4">
                        <h3 class="font-semibold">Leads</h3>
                        <p v-if="!leads.length" class="text-sm text-muted-foreground">No leads.</p>
                        <Link v-for="l in leads" :key="l.uuid" :href="route('sales.crm.show', l.uuid)" class="flex flex-wrap items-center justify-between gap-2 rounded border px-2 py-1 text-sm hover:bg-muted/50">
                            <span><b>{{ l.number }}</b> {{ l.title }} <span class="text-xs text-muted-foreground">· {{ l.created }} · {{ l.owner ?? 'unassigned' }}</span></span>
                            <span class="flex items-center gap-2">
                                <span v-if="l.value" class="text-xs tabular-nums">{{ l.value }}</span>
                                <span :class="['rounded-full px-2 py-0.5 text-xs', stageColor(l.color).chip]">{{ l.status === 'open' || l.status === 'pending' ? l.stage : l.status }}</span>
                            </span>
                        </Link>
                    </section>

                    <section v-if="can.crm" class="space-y-2 rounded-xl border p-4">
                        <h3 class="font-semibold">Quotations and PI</h3>
                        <p v-if="!quotes.length" class="text-sm text-muted-foreground">No quotations.</p>
                        <Link v-for="q in quotes" :key="q.uuid" :href="route('sales.quotes.show', q.uuid)" class="flex items-center justify-between gap-2 rounded border px-2 py-1 text-sm hover:bg-muted/50">
                            <span><b>{{ q.label }}</b> <span v-if="q.kind === 'pi'" class="rounded bg-violet-100 px-1 text-[11px] text-violet-800">PI</span> · {{ date(q.quote_date) }}</span>
                            <span class="flex items-center gap-2"><span class="tabular-nums">{{ q.amount }}</span><span class="rounded bg-muted px-1.5 text-xs">{{ q.status }}</span></span>
                        </Link>
                    </section>

                    <section class="space-y-2 rounded-xl border p-4">
                        <h3 class="font-semibold">Sales orders</h3>
                        <p v-if="!orders.length" class="text-sm text-muted-foreground">No sales orders.</p>
                        <div v-else class="overflow-x-auto">
                            <table class="w-full text-left text-sm">
                                <thead>
                                    <tr class="border-b text-xs uppercase text-muted-foreground">
                                        <th class="py-1 pr-2">SO</th>
                                        <th class="py-1 pr-2">Product</th>
                                        <th class="py-1 pr-2 text-right">Qty</th>
                                        <th class="py-1 pr-2 text-right">Shipped</th>
                                        <th class="py-1 pr-2 text-right">Value</th>
                                        <th class="py-1 pr-2">Due</th>
                                        <th class="py-1">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="o in orders" :key="o.uuid" :class="['border-b', o.status === 'cancelled' ? 'text-muted-foreground' : '']">
                                        <td class="py-1 pr-2"><Link :href="route('sales.orders.show', o.uuid)" class="font-medium hover:underline">{{ o.number }}</Link><div v-if="o.customer_ref" class="text-xs text-muted-foreground">PO {{ o.customer_ref }}</div></td>
                                        <td class="py-1 pr-2">{{ o.name }} <span class="text-xs text-muted-foreground">{{ o.part_number }}</span></td>
                                        <td class="py-1 pr-2 text-right tabular-nums">{{ o.qty }}</td>
                                        <td :class="['py-1 pr-2 text-right tabular-nums', Number(o.shipped) >= Number(o.qty) ? 'text-green-700' : '']">{{ o.shipped }}</td>
                                        <td class="whitespace-nowrap py-1 pr-2 text-right tabular-nums">{{ o.value }}</td>
                                        <td class="py-1 pr-2">{{ date(o.due_date) }}</td>
                                        <td class="py-1 text-xs">{{ ORDER_STATUS[o.status] ?? o.status }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <div class="grid gap-4 lg:grid-cols-2">
                        <section class="space-y-2 rounded-xl border p-4">
                            <h3 class="font-semibold">Delivery notes</h3>
                            <p v-if="!deliveries.length" class="text-sm text-muted-foreground">None.</p>
                            <Link v-for="d in deliveries" :key="d.uuid" :href="route('sales.deliveries.show', d.uuid)" class="flex justify-between rounded border px-2 py-1 text-sm hover:bg-muted/50">
                                <span><b>{{ d.number }}</b> · {{ date(d.delivery_date) }} · {{ d.lines }} line(s)</span><span class="rounded bg-muted px-1.5 text-xs">{{ d.status }}</span>
                            </Link>
                        </section>
                        <section class="space-y-2 rounded-xl border p-4">
                            <h3 class="font-semibold">Returns (RMA)</h3>
                            <p v-if="!returns.length" class="text-sm text-muted-foreground">None.</p>
                            <Link v-for="r in returns" :key="r.uuid" :href="route('sales.returns.show', r.uuid)" class="flex justify-between rounded border px-2 py-1 text-sm hover:bg-muted/50">
                                <span><b>{{ r.number }}</b> · {{ r.created }} · {{ r.lines }} line(s)</span><span class="rounded bg-muted px-1.5 text-xs">{{ r.status }}</span>
                            </Link>
                        </section>
                    </div>
                </div>

                <div class="space-y-4">
                    <section class="space-y-2 rounded-xl border p-4">
                        <h3 class="font-semibold">Contacts</h3>
                        <p v-if="!contacts.length" class="text-sm text-muted-foreground">No contacts.</p>
                        <div v-for="(p, i) in contacts" :key="i" class="rounded border px-2 py-1 text-sm">
                            <div class="font-medium"><Star v-if="p.is_primary" class="inline size-3.5 fill-amber-400 text-amber-500" /> {{ p.name }} <span v-if="p.role" class="font-normal text-muted-foreground">· {{ p.role }}</span></div>
                            <a v-if="p.email" :href="`mailto:${p.email}`" class="block text-primary hover:underline">{{ p.email }}</a>
                            <a v-if="p.phone" :href="`tel:${p.phone}`" class="block text-primary hover:underline">{{ p.phone }}</a>
                        </div>
                    </section>
                    <section class="space-y-2 rounded-xl border p-4">
                        <h3 class="font-semibold">Delivery addresses</h3>
                        <p v-if="!addresses.length" class="text-sm text-muted-foreground">Only the billing address.</p>
                        <div v-for="(a, i) in addresses" :key="i" class="rounded border px-2 py-1 text-sm">
                            <div class="font-medium"><Star v-if="a.is_default" class="inline size-3.5 fill-amber-400 text-amber-500" /> {{ a.label }}</div>
                            <div class="whitespace-pre-line text-muted-foreground">{{ [a.address, [a.city, a.state, a.postal_code].filter(Boolean).join(', ')].filter(Boolean).join('\n') }}</div>
                            <div v-if="a.gstin" class="text-xs text-muted-foreground">GSTIN {{ a.gstin }}</div>
                        </div>
                    </section>
                    <section v-if="can.crm" class="space-y-2 rounded-xl border p-4">
                        <h3 class="font-semibold">Last e-mails</h3>
                        <p v-if="!emails.length" class="text-sm text-muted-foreground">No e-mails in CRM.</p>
                        <Link v-for="(m, i) in emails" :key="i" :href="route('sales.crm.show', m.lead_uuid)" class="block rounded border px-2 py-1 text-sm hover:bg-muted/50">
                            <div class="flex items-center gap-1 text-xs text-muted-foreground">
                                <component :is="m.direction === 'in' ? ArrowDownLeft : ArrowUpRight" class="size-3" /> {{ m.when }} · {{ m.number }}
                            </div>
                            <div class="truncate">{{ m.subject || '(no subject)' }}</div>
                        </Link>
                    </section>
                    <section v-if="c.notes" class="space-y-1 rounded-xl border p-4">
                        <h3 class="font-semibold">Notes</h3>
                        <p class="whitespace-pre-wrap text-sm">{{ c.notes }}</p>
                    </section>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
