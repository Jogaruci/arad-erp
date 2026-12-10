<script setup lang="ts">
import DecimalInput from '@/components/erp/DecimalInput.vue';
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import Attachments from '@/components/production/Attachments.vue';
import { Button } from '@/components/ui/button';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { getJson } from '@/lib/api';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Ban, CheckCircle2, Send, Undo2, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface Product {
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    unit_code: string;
    list_price: string | null;
    list_currency: string | null;
    stock: string;
}
interface Order {
    uuid: string;
    number: string;
    status: string;
    version: number;
    customer_id: number;
    address_id: number | null;
    quantity: string;
    unit_price: string | null;
    suggested_price: string | null;
    currency_code: string;
    due_date: string | null;
    priority: number;
    customer_ref: string | null;
    production_note: string | null;
    internal_note: string | null;
    production_quantity: string | null;
    created_at: string;
    sent_at: string | null;
    approved_at: string | null;
    approved_by: string | null;
    converted_at: string | null;
}

const props = defineProps<{
    order: Order | null;
    item: Product | null;
    wo: { uuid: string; number: string; status: string; quantity: string; completed_quantity: string } | null;
    files: { uuid: string; name: string; mime: string; size: number; added: string; late: boolean; by: string | null }[];
    canFiles: boolean;
    canRemoveFiles: boolean;
    statuses: Record<string, string>;
    customers: { id: number; name: string; currency_code: string; category: string | null; price_percent: string | null }[];
    addresses: { id: number; customer_id: number; label: string; address: string; city: string | null; is_default: boolean }[];
    currencies: string[];
    prefill?: {
        lead_uuid: string;
        lead_number: string;
        customer_id: number | null;
        currency_code: string;
        address_id: number | null;
        quantity: string;
        unit_price?: string;
        customer_ref: string | null;
        internal_note: string;
        quote_line_id?: number;
        quote_label?: string;
    } | null;
    leads?: { uuid: string; number: string; title: string }[];
    quotes?: { uuid: string; kind: string; label: string }[];
}>();
const { can } = usePermissions();

const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: props.order?.number ?? 'New sales order', href: props.order ? `/sales/orders/${props.order.uuid}` : '/sales/orders/create' },
];
const editable = computed(() => can('sales.order.manage') && (!props.order || props.order.status === 'draft'));

const fromProps = () => ({
    version: props.order?.version ?? 0,
    customer_id: props.order?.customer_id ?? props.prefill?.customer_id ?? (null as number | null),
    address_id: props.order?.address_id ?? props.prefill?.address_id ?? (null as number | null),
    item_uuid: props.item?.uuid ?? '',
    quantity: props.order?.quantity ?? props.prefill?.quantity ?? '',
    unit_price: props.order?.unit_price ?? props.prefill?.unit_price ?? '',
    currency_code: props.order?.currency_code ?? props.prefill?.currency_code ?? 'INR',
    due_date: props.order?.due_date ?? '',
    priority: props.order?.priority ?? 0,
    customer_ref: props.order?.customer_ref ?? props.prefill?.customer_ref ?? '',
    production_note: props.order?.production_note ?? '',
    internal_note: props.order?.internal_note ?? props.prefill?.internal_note ?? '',
    lead_uuid: props.order ? '' : (props.prefill?.lead_uuid ?? ''),
    quote_line_id: props.order ? null : (props.prefill?.quote_line_id ?? null),
});
const form = useForm(fromProps());
watch(
    () => props.order?.version,
    () => {
        form.defaults(fromProps());
        form.reset();
    },
);

const product = ref<Product | null>(props.item);
const customer = computed(() => props.customers.find((c) => c.id === form.customer_id) ?? null);
const customerAddresses = computed(() => props.addresses.filter((a) => a.customer_id === form.customer_id));
watch(
    () => form.customer_id,
    (id, old) => {
        if (old === undefined || !editable.value) return;
        const c = props.customers.find((x) => x.id === id);
        if (c) form.currency_code = c.currency_code;
        form.address_id = customerAddresses.value.find((a) => a.is_default)?.id ?? customerAddresses.value[0]?.id ?? null;
    },
);

// --- product picker ---
const q = ref('');
const results = ref<Product[]>([]);
let timer: ReturnType<typeof setTimeout> | undefined;
watch(q, (v) => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        results.value = v.trim().length >= 2 ? (await getJson<{ rows: Product[] }>(route('sales.products.lookup'), { q: v, for: 'order' })).rows : [];
    }, 250);
});
function pick(p: Product) {
    product.value = p;
    form.item_uuid = p.uuid;
    q.value = '';
    results.value = [];
}

// --- suggested price: list price x category % ---
const suggested = ref<number | null>(props.order?.suggested_price ? Number(props.order.suggested_price) : null);
async function loadSuggestion() {
    if (!form.item_uuid || !form.currency_code) {
        suggested.value = null;
        return;
    }
    const r = await getJson<{ price: number | null }>(route('sales.orders.suggest'), {
        item_uuid: form.item_uuid,
        customer_id: form.customer_id,
        currency: form.currency_code,
    });
    suggested.value = r.price;
    if (editable.value && (form.unit_price === '' || form.unit_price === null) && r.price !== null) form.unit_price = String(r.price);
}
watch(() => [form.item_uuid, form.customer_id, form.currency_code], () => editable.value && loadSuggestion());

const total = computed(() => (form.unit_price !== '' && form.quantity !== '' ? Number(form.unit_price) * Number(form.quantity) : null));
const money = (v: number) => v.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

function save() {
    if (props.order) form.put(route('sales.orders.update', props.order.uuid), { preserveScroll: true });
    else form.post(route('sales.orders.store'));
}
function setStatus(status: string, question: string) {
    if (!props.order) return;
    if (form.isDirty && !confirm('There are unsaved changes. Continue without saving?')) return;
    if (confirm(question)) router.post(route('sales.orders.status', props.order.uuid), { status, version: props.order.version }, { preserveScroll: true });
}
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const done = computed(() => props.wo?.status === 'done');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="order?.number ?? 'New sales order'" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>

            <div :class="['flex flex-wrap items-start justify-between gap-3 rounded-xl border p-4', done ? 'border-green-600 bg-green-50 dark:bg-green-950/20' : '']">
                <div>
                    <Link :href="route('sales.orders.index')" class="inline-flex items-center gap-1 text-xs text-muted-foreground hover:underline">
                        <ArrowLeft class="size-3" /> Sales orders
                    </Link>
                    <h2 class="flex items-center gap-2 text-xl font-semibold">
                        {{ order?.number ?? 'New sales order' }}
                        <span v-if="done" class="inline-flex items-center gap-1 rounded-full bg-green-600 px-2 py-0.5 text-xs text-white"><CheckCircle2 class="size-3" /> Done</span>
                        <span v-else-if="order" class="rounded-full bg-muted px-2 py-0.5 text-xs font-medium">{{ statuses[order.status] }}</span>
                    </h2>
                    <div v-if="order" class="text-sm text-muted-foreground">
                        created {{ date(order.created_at) }}<span v-if="order.sent_at"> · sent {{ date(order.sent_at) }}</span>
                        <span v-if="order.approved_at"> · approved {{ date(order.approved_at) }} by {{ order.approved_by }} for {{ order.production_quantity }}</span>
                    </div>
                    <div v-if="!order && prefill" class="mt-1 inline-flex items-center gap-1 rounded-md bg-blue-50 px-2 py-0.5 text-xs text-blue-900 dark:bg-blue-950 dark:text-blue-200">
                        <template v-if="prefill.quote_label">From {{ prefill.quote_label }}<template v-if="prefill.lead_number">, </template></template>
                        <template v-if="prefill.lead_number">
                            CRM lead <Link :href="route('sales.crm.show', prefill.lead_uuid)" class="font-medium underline">{{ prefill.lead_number }}</Link> – the lead becomes won when you save.
                        </template>
                    </div>
                    <div v-if="quotes?.length" class="text-sm">
                        From:
                        <template v-for="(qt, i) in quotes" :key="qt.uuid">
                            <span v-if="i">, </span><Link :href="route('sales.quotes.show', qt.uuid)" class="underline">{{ qt.label }}</Link>
                        </template>
                    </div>
                    <div v-if="leads?.length" class="text-sm">
                        CRM lead:
                        <template v-for="(l, i) in leads" :key="l.uuid">
                            <span v-if="i">, </span><Link :href="route('sales.crm.show', l.uuid)" class="underline">{{ l.number }}</Link> {{ l.title }}
                        </template>
                    </div>
                    <div v-if="wo" class="text-sm">
                        Work order <b>{{ wo.number }}</b> · {{ wo.status }} · done {{ wo.completed_quantity }} of {{ wo.quantity }}
                    </div>
                </div>
                <div v-if="order && can('sales.order.manage')" class="flex flex-wrap gap-2">
                    <Button v-if="order.status === 'draft'" @click="setStatus('sent', `Send ${order.number} to production?`)"><Send /> Send to production</Button>
                    <Button v-if="order.status === 'sent'" variant="outline" @click="setStatus('draft', 'Take it back from production to change it?')"><Undo2 /> Take back</Button>
                    <Button v-if="['draft', 'sent'].includes(order.status)" variant="ghost" @click="setStatus('cancelled', `Cancel ${order.number}?`)"><Ban /> Cancel</Button>
                </div>
            </div>

            <fieldset :disabled="!editable" class="grid gap-4 lg:grid-cols-2">
                <section class="space-y-3 rounded-xl border p-4">
                    <h3 class="font-semibold">Customer</h3>
                    <select v-model="form.customer_id" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm" required>
                        <option :value="null" disabled>Choose customer…</option>
                        <option v-for="c in customers" :key="c.id" :value="c.id">{{ c.name }}{{ c.category ? ` (${c.category})` : '' }}</option>
                    </select>
                    <InputError :message="form.errors.customer_id" />
                    <p v-if="customer" class="text-xs text-muted-foreground">
                        Category {{ customer.category ?? '—' }}<span v-if="customer.price_percent"> · {{ Number(customer.price_percent) }} % of the list price</span>
                    </p>
                    <label class="grid gap-1 text-sm">
                        Delivery address
                        <select v-model="form.address_id" class="h-9 rounded-md border border-input bg-background px-2">
                            <option :value="null">— billing address —</option>
                            <option v-for="a in customerAddresses" :key="a.id" :value="a.id">{{ a.label }} · {{ a.address }} {{ a.city }}</option>
                        </select>
                    </label>
                    <label class="grid gap-1 text-sm">
                        Customer PO / reference
                        <input v-model="form.customer_ref" class="h-9 rounded-md border border-input bg-background px-2" />
                    </label>
                </section>

                <section class="space-y-3 rounded-xl border p-4">
                    <h3 class="font-semibold">Product</h3>
                    <div v-if="product" class="flex items-center gap-2 rounded-md border bg-background px-2 py-1.5 text-sm">
                        <span class="font-mono text-xs">{{ product.code }}</span>
                        <span class="flex-1">{{ product.name }} <span class="text-muted-foreground">{{ product.part_number }}</span><CopyText :text="product.part_number" /></span>
                        <span class="text-xs text-muted-foreground">in stock {{ Number(product.stock) }}</span>
                        <button v-if="editable" type="button" @click="(product = null), (form.item_uuid = '')"><X class="size-4" /></button>
                    </div>
                    <div v-else class="relative">
                        <input v-model="q" type="search" placeholder="Search product (with BOM)…" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm" />
                        <ul v-if="results.length" class="absolute z-20 mt-1 max-h-64 w-full overflow-y-auto rounded-md border bg-background shadow">
                            <li v-for="p in results" :key="p.uuid">
                                <button type="button" class="w-full px-2 py-1.5 text-left text-sm hover:bg-muted" @click="pick(p)">
                                    <span class="font-mono text-xs">{{ p.code }}</span> · {{ p.name }} <span class="text-muted-foreground">{{ p.part_number }}</span>
                                    <span class="text-xs text-muted-foreground"> · stock {{ Number(p.stock) }}</span>
                                </button>
                            </li>
                        </ul>
                    </div>
                    <InputError :message="form.errors.item_uuid" />
                    <div class="grid grid-cols-2 gap-3">
                        <label class="grid gap-1 text-sm">
                            Quantity
                            <DecimalInput number :decimals="4" v-model="form.quantity" required class="h-9 rounded-md border border-input bg-background px-2" />
                            <InputError :message="form.errors.quantity" />
                        </label>
                        <label class="grid gap-1 text-sm">
                            Due date
                            <input v-model="form.due_date" type="date" class="h-9 rounded-md border border-input bg-background px-2" />
                        </label>
                        <label class="grid gap-1 text-sm">
                            Priority
                            <select v-model="form.priority" class="h-9 rounded-md border border-input bg-background px-2">
                                <option :value="0">Normal</option>
                                <option :value="1">Urgent</option>
                                <option :value="2">Super urgent</option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm">
                            Currency
                            <select v-model="form.currency_code" class="h-9 rounded-md border border-input bg-background px-2">
                                <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
                            </select>
                        </label>
                    </div>
                </section>

                <section class="space-y-3 rounded-xl border p-4">
                    <h3 class="font-semibold">Price</h3>
                    <div class="flex flex-wrap items-end gap-3">
                        <label class="grid gap-1 text-sm">
                            Unit price ({{ form.currency_code }})
                            <DecimalInput v-model="form.unit_price" class="h-9 w-40 rounded-md border border-input bg-background px-2" />
                        </label>
                        <div class="text-sm">
                            <div class="text-muted-foreground">
                                Suggested:
                                <b v-if="suggested !== null">{{ form.currency_code }} {{ money(suggested) }}</b>
                                <span v-else>no list price</span>
                            </div>
                            <button v-if="editable && suggested !== null" type="button" class="text-xs text-primary hover:underline" @click="form.unit_price = String(suggested)">
                                use suggested price
                            </button>
                        </div>
                        <div v-if="total !== null" class="ml-auto text-right">
                            <div class="text-xs text-muted-foreground">Total</div>
                            <div class="text-lg font-semibold">{{ form.currency_code }} {{ money(total) }}</div>
                        </div>
                    </div>
                    <p class="text-xs text-muted-foreground">Suggested = list price × customer category %. Production does not see prices.</p>
                </section>

                <section class="space-y-3 rounded-xl border p-4">
                    <label class="grid gap-1 text-sm">
                        Note for production
                        <textarea v-model="form.production_note" rows="3" class="rounded-md border border-input bg-background px-2 py-1"></textarea>
                    </label>
                    <label class="grid gap-1 text-sm">
                        Internal note (Sales only)
                        <textarea v-model="form.internal_note" rows="2" class="rounded-md border border-input bg-background px-2 py-1"></textarea>
                    </label>
                </section>
            </fieldset>
            <!-- outside the fieldset: files can be added also after the order was sent -->
            <section class="space-y-2 rounded-xl border p-4">
                <Attachments
                    v-if="order"
                    title="Files for production (instructions, drawings…)"
                    :files="files"
                    :file-url="(f: string) => route('sales.orders.files.show', f)"
                    :upload-url="canFiles ? route('sales.orders.files.store', order.uuid) : null"
                    :remove-url="canRemoveFiles ? (f: string) => route('sales.orders.files.destroy', [order!.uuid, f]) : null"
                    late-label="added after sending"
                />
                <p v-else class="text-xs text-muted-foreground">Files for production can be attached after the first save.</p>
                <p v-if="order && order.status !== 'draft' && canFiles" class="text-xs text-muted-foreground">
                    Files added now go to production marked as added later (with the date).
                </p>
            </section>

            <div v-if="editable" class="flex items-center gap-3">
                <Button :disabled="form.processing" @click="save">{{ order ? 'Save' : 'Save as draft' }}</Button>
                <InputError :message="(form.errors as Record<string, string>).general" />
            </div>
            <p v-else-if="order && order.status !== 'draft'" class="text-sm text-muted-foreground">
                {{ order.status === 'sent' ? 'Sent to production – take it back to change it.' : 'Approved by production – it cannot be changed or cancelled any more.' }}
            </p>
        </div>
    </AppLayout>
</template>
