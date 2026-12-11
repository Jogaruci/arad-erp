<script setup lang="ts">
import DecimalInput from '@/components/erp/DecimalInput.vue';
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import CustomOrderForm from '@/components/purchase/CustomOrderForm.vue';
import { Button } from '@/components/ui/button';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import PurchaseTabs from '@/layouts/purchase/PurchaseTabs.vue';
import { getJson } from '@/lib/api';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { Check, ImageOff, Plus, RotateCcw, Search, TriangleAlert, X } from 'lucide-vue-next';
import { reactive, ref, watch } from 'vue';

interface Row {
    uuid: string;
    number: string;
    quantity: string;
    needed_by: string | null;
    note: string | null;
    status: 'open' | 'closed' | 'cancelled';
    source: string;
    source_ref: string | null;
    created_at: string;
    closed_at: string | null;
    requested_by_id: number | null;
    requested_by: string | null;
    closed_by: string | null;
    item_uuid: string | null;
    code: string | null;
    name: string | null;
    part_number: string | null;
    unit_code: string | null;
    // custom request (text, not an item): its lines are on its custom RFQ
    custom_kind: 'goods' | 'service' | null;
    custom_lines: { description: string; quantity: string; unit: string | null }[];
    rfq_uuid: string | null;
    rfq_number: string | null;
    rfq_status: string | null;
    vendor: string | null;
    po_uuid: string | null;
    po_number: string | null;
    approved_at: string | null;
    approved_by: string | null;
    thumb: string | null;
}
interface Item {
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    unit_code: string;
    status: string;
}

const props = defineProps<{ rows: Row[]; filters: { status: string; q: string; from: string; to: string }; vendors: { id: number; name: string }[] }>();
const showCustom = ref(false);
const { can } = usePermissions();
const userId = (usePage().props as { auth: { user: { id: number } } }).auth.user.id;

const breadcrumbs = [
    { title: 'Purchase', href: '/purchase' },
    { title: 'Requests', href: '/purchase/requests' },
];

const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('purchase.requests.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const reset = () => Object.assign(filters, { status: 'open', q: '', from: '', to: '' });

// --- new request ---
const showForm = ref(false);
const itemQuery = ref('');
const items = ref<Item[]>([]);
const picked = ref<Item | null>(null);
const form = useForm({ item_uuid: '', quantity: '', needed_by: '', note: '', add_to_deficit: can('purchase.request.approve') });
let lookupTimer: ReturnType<typeof setTimeout> | undefined;
watch(itemQuery, (q) => {
    clearTimeout(lookupTimer);
    lookupTimer = setTimeout(async () => {
        items.value = q.trim().length >= 2 ? (await getJson<{ rows: Item[] }>(route('purchase.items.lookup'), { q })).rows : [];
    }, 250);
});
function pick(i: Item) {
    picked.value = i;
    form.item_uuid = i.uuid;
    items.value = [];
    itemQuery.value = '';
}
function submit() {
    form.post(route('purchase.requests.store'), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            picked.value = null;
        },
    });
}

function setStatus(r: Row, status: 'closed' | 'cancelled' | 'open') {
    const text = { closed: 'Close (done / not needed any more)', cancelled: 'Cancel (entered by mistake)', open: 'Open again' }[status];
    if (confirm(`${text}: ${r.number} – ${r.name ?? r.custom_lines[0]?.description ?? ''}?${r.custom_kind && status === 'cancelled' ? '\nIts custom RFQ is cancelled too.' : ''}`)) {
        router.post(route('purchase.requests.status', r.uuid), { status }, { preserveScroll: true });
    }
}
function approve(r: Row, on: boolean) {
    router.post(route('purchase.requests.approve', r.uuid), { on }, { preserveScroll: true });
}
const mayChange = (r: Row) => r.requested_by_id === userId || can('purchase.request.manage');
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const statusClass: Record<string, string> = { open: 'bg-amber-100 text-amber-800', closed: 'bg-green-100 text-green-800', cancelled: 'bg-muted text-muted-foreground' };
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Purchase requests" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><PurchaseTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input
                        v-model="filters.q"
                        type="search"
                        placeholder="Search number, item, part no., note…"
                        class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                    />
                </div>
                <select v-model="filters.status" :class="[toolbarSelectClass, 'w-32']">
                    <option value="open">Open</option>
                    <option value="waiting">Waiting for approval</option>
                    <option value="added">Approved (in deficit)</option>
                    <option value="custom">Custom (open)</option>
                    <option value="closed">Closed</option>
                    <option value="cancelled">Cancelled</option>
                    <option value="all">All</option>
                </select>
                <label class="flex items-center gap-1 text-sm">From <input v-model="filters.from" type="date" :class="toolbarSelectClass" /></label>
                <label class="flex items-center gap-1 text-sm">To <input v-model="filters.to" type="date" :class="toolbarSelectClass" /></label>
                <Button variant="outline" size="sm" @click="reset"><RotateCcw /> Reset</Button>
                <Button v-if="can('purchase.request.create')" size="sm" variant="secondary" @click="showForm = !showForm"><Plus /> New request</Button>
                <Button v-if="can('purchase.request.custom')" size="sm" variant="secondary" @click="showCustom = !showCustom"><Plus /> New custom request</Button>
            </div>

            <CustomOrderForm v-if="showCustom" target="request" :vendors="vendors" @close="showCustom = false" />

            <form v-if="showForm" class="space-y-3 rounded-xl border border-primary/40 bg-accent/30 p-4" @submit.prevent="submit">
                <div class="grid gap-3 md:grid-cols-[2fr_1fr_1fr]">
                    <div class="relative space-y-1">
                        <label class="text-sm font-medium">Item</label>
                        <div v-if="picked" class="flex items-center gap-2 rounded-md border bg-background px-2 py-1.5 text-sm">
                            <span class="font-mono text-xs">{{ picked.code }}</span>
                            <span class="flex-1 truncate">{{ picked.name }} <span class="text-muted-foreground">{{ picked.part_number }}</span></span>
                            <button type="button" @click="(picked = null), (form.item_uuid = '')"><X class="size-4" /></button>
                        </div>
                        <input
                            v-else
                            v-model="itemQuery"
                            type="search"
                            placeholder="Search item: code, name, part no., value…"
                            class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                        />
                        <ul v-if="items.length" class="absolute z-20 max-h-64 w-full overflow-y-auto rounded-md border bg-background shadow">
                            <li v-for="i in items" :key="i.uuid">
                                <button type="button" class="w-full px-2 py-1.5 text-left text-sm hover:bg-muted" @click="pick(i)">
                                    <span class="font-mono text-xs">{{ i.code }}</span> · {{ i.name }}
                                    <span class="text-muted-foreground">{{ i.part_number }}</span>
                                </button>
                            </li>
                        </ul>
                        <InputError :message="form.errors.item_uuid" />
                    </div>
                    <div class="space-y-1">
                        <label class="text-sm font-medium">Quantity {{ picked ? `(${picked.unit_code})` : '' }}</label>
                        <DecimalInput number :decimals="4" v-model="form.quantity" required class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm" />
                        <InputError :message="form.errors.quantity" />
                    </div>
                    <div class="space-y-1">
                        <label class="text-sm font-medium">Needed by</label>
                        <input v-model="form.needed_by" type="date" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm" />
                    </div>
                </div>
                <div class="space-y-1">
                    <label class="text-sm font-medium">Note (what for)</label>
                    <input v-model="form.note" type="text" maxlength="500" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm" />
                </div>
                <label v-if="can('purchase.request.approve')" class="flex items-center gap-2 text-sm">
                    <input v-model="form.add_to_deficit" type="checkbox" class="size-4" /> Approve at once (goes to the Production Deficit)
                </label>
                <Button type="submit" :disabled="form.processing || !form.item_uuid">Add request</Button>
            </form>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-12 px-2 py-2">Photo</th>
                            <th class="px-3 py-2">Number</th>
                            <th class="px-3 py-2">Date</th>
                            <th class="px-3 py-2">Item</th>
                            <th class="px-3 py-2 text-right">Quantity</th>
                            <th class="px-3 py-2">Needed by</th>
                            <th class="px-3 py-2">Note</th>
                            <th class="px-3 py-2">Requested by</th>
                            <th class="px-3 py-2">Status</th>
                            <th class="px-3 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.uuid" :class="['border-b', r.custom_kind ? 'bg-violet-50 dark:bg-violet-950/20' : '']">
                            <td class="px-2 py-1">
                                <div
                                    v-if="r.custom_kind"
                                    class="flex size-9 items-center justify-center rounded border border-violet-300 bg-violet-100 text-[9px] font-bold uppercase text-violet-800"
                                >
                                    {{ r.custom_kind === 'service' ? 'SERV' : 'GOODS' }}
                                </div>
                                <img v-else-if="r.thumb" :src="r.thumb" alt="" loading="lazy" class="size-9 rounded border object-cover" />
                                <div v-else class="flex size-9 items-center justify-center rounded border bg-muted"><ImageOff class="size-4 text-muted-foreground" /></div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 font-mono text-xs">{{ r.number }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5">{{ date(r.created_at) }}</td>
                            <td v-if="r.custom_kind" class="px-3 py-1.5">
                                <span class="rounded bg-violet-600 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-white">custom · {{ r.custom_kind }}</span>
                                <div v-for="(l, i) in r.custom_lines" :key="i" class="mt-0.5 whitespace-pre-line">
                                    {{ l.description }} <span class="text-muted-foreground">– {{ l.quantity }} {{ l.unit ?? '' }}</span>
                                </div>
                                <div class="mt-0.5 text-xs text-muted-foreground">
                                    <Link v-if="r.rfq_uuid && can('purchase.list.view')" :href="route('purchase.rfqs.show', r.rfq_uuid)" class="underline" @click.stop>{{ r.rfq_number }}</Link>
                                    <span v-else>{{ r.rfq_number }}</span>
                                    · {{ r.rfq_status }} · {{ r.vendor ?? 'no vendor yet' }}
                                    <template v-if="r.po_number">
                                        ·
                                        <Link v-if="r.po_uuid && can('purchase.list.view')" :href="route('purchase.pos.show', r.po_uuid)" class="underline" @click.stop>{{ r.po_number }}</Link>
                                        <span v-else>{{ r.po_number }}</span>
                                    </template>
                                </div>
                            </td>
                            <td v-else class="px-3 py-1.5">
                                <div class="font-medium">{{ r.name }}</div>
                                <div class="text-xs text-muted-foreground">{{ r.code }} · {{ r.part_number }}<CopyText :text="r.part_number" /></div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">{{ r.custom_kind ? `${r.custom_lines.length} line(s)` : `${r.quantity} ${r.unit_code}` }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5">{{ date(r.needed_by) }}</td>
                            <td class="px-3 py-1.5 text-muted-foreground">{{ r.source === 'work_order' ? r.source_ref : r.note }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5">{{ r.requested_by }}</td>
                            <td class="px-3 py-1.5">
                                <span v-if="r.status === 'open' && r.custom_kind" class="rounded-full bg-violet-100 px-2 py-0.5 text-xs text-violet-800">in RFQ list</span>
                                <span v-else-if="r.status === 'open' && r.approved_at" class="rounded-full bg-primary/15 px-2 py-0.5 text-xs text-primary" :title="`${r.approved_by} ${date(r.approved_at)}`">
                                    approved · {{ r.approved_by }}
                                </span>
                                <span v-else-if="r.status === 'open'" class="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-800">
                                    <TriangleAlert class="size-3" /> waiting for approval
                                </span>
                                <span v-else :class="['rounded-full px-2 py-0.5 text-xs', statusClass[r.status]]">{{ r.status }}</span>
                                <div v-if="r.closed_by" class="text-[11px] text-muted-foreground">{{ r.closed_by }} {{ date(r.closed_at) }}</div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">
                                <template v-if="r.status === 'open' && !r.custom_kind && can('purchase.request.approve')">
                                    <Button v-if="!r.approved_at" size="sm" title="Approve – the request goes to the Production Deficit" @click="approve(r, true)">
                                        Approve
                                    </Button>
                                    <Button v-else size="sm" variant="ghost" title="Withdraw the approval – out of the deficit list" @click="approve(r, false)">
                                        Withdraw
                                    </Button>
                                </template>
                                <template v-if="mayChange(r)">
                                    <template v-if="r.status === 'open'">
                                        <Button size="sm" variant="ghost" title="Close: done or not needed" @click="setStatus(r, 'closed')"><Check /></Button>
                                        <Button size="sm" variant="ghost" title="Cancel: entered by mistake" @click="setStatus(r, 'cancelled')"><X /></Button>
                                    </template>
                                    <Button v-else size="sm" variant="ghost" @click="setStatus(r, 'open')">Reopen</Button>
                                </template>
                            </td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td colspan="10" class="px-3 py-8 text-center text-muted-foreground">No requests.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
