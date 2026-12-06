<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import PurchaseTabs from '@/layouts/purchase/PurchaseTabs.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Plus, RotateCcw, Search, X } from 'lucide-vue-next';
import { reactive, ref, watch } from 'vue';

interface Row {
    uuid: string;
    number: string;
    vendor_invoice_no: string;
    invoice_date: string;
    due_date: string | null;
    currency_code: string;
    total: string;
    balance: string;
    paid_amount: string;
    status: string;
    overdue: boolean;
    vendor: string;
    po_number: string | null;
    po_uuid: string | null;
}

const props = defineProps<{
    rows: Row[];
    filters: { status: string; vendor: number | null; q: string; from: string; to: string };
    statuses: Record<string, string>;
    vendors: { id: number; name: string }[];
    pos: { uuid: string; number: string; vendor: string }[];
    canManage: boolean;
}>();

const breadcrumbs = [
    { title: 'Purchase', href: '/purchase' },
    { title: 'Invoices', href: '/purchase/invoices' },
];
const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('purchase.invoices.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const reset = () => Object.assign(filters, { status: 'open', vendor: null, q: '', from: '', to: '' });

const showNew = ref(false);
const form = useForm({ po_uuid: null as string | null, supplier_id: null as number | null, vendor_invoice_no: '', invoice_date: new Date().toISOString().slice(0, 10) });
const create = () => form.post(route('purchase.invoices.store'));

const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const statusClass: Record<string, string> = {
    draft: 'bg-muted text-foreground',
    verified: 'bg-amber-100 text-amber-800',
    paid: 'bg-green-100 text-green-800',
    cancelled: 'bg-muted text-muted-foreground line-through',
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Vendor invoices" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><PurchaseTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input
                        v-model="filters.q"
                        type="search"
                        placeholder="Search invoice no., vendor, PO…"
                        class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                    />
                </div>
                <select v-model="filters.status" :class="[toolbarSelectClass, 'w-44']">
                    <option value="open">Open (draft + to pay)</option>
                    <option value="due">Due in 7 days / overdue</option>
                    <option v-for="(label, key) in statuses" :key="key" :value="key">{{ label }}</option>
                    <option value="all">All</option>
                </select>
                <select v-model="filters.vendor" :class="[toolbarSelectClass, 'w-44']">
                    <option :value="null">Vendor</option>
                    <option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option>
                </select>
                <label class="flex items-center gap-1 text-sm">From <input v-model="filters.from" type="date" :class="toolbarSelectClass" /></label>
                <label class="flex items-center gap-1 text-sm">To <input v-model="filters.to" type="date" :class="toolbarSelectClass" /></label>
                <Button variant="outline" size="sm" @click="reset"><RotateCcw /> Reset</Button>
                <Button v-if="canManage" size="sm" @click="showNew = !showNew"><Plus /> Enter invoice</Button>
            </div>

            <div v-if="showNew" class="space-y-3 rounded-xl border p-4">
                <div class="flex items-center justify-between">
                    <h3 class="font-semibold">Enter a vendor invoice</h3>
                    <button type="button" class="rounded p-1 text-muted-foreground hover:bg-accent" @click="showNew = false"><X class="size-4" /></button>
                </div>
                <div class="grid gap-3 md:grid-cols-4">
                    <label class="grid gap-1 text-sm">
                        For PO (lines are filled in)
                        <select v-model="form.po_uuid" :class="[toolbarSelectClass, 'w-full']" @change="form.supplier_id = null">
                            <option :value="null">— without PO —</option>
                            <option v-for="p in pos" :key="p.uuid" :value="p.uuid">{{ p.number }} · {{ p.vendor }}</option>
                        </select>
                    </label>
                    <label v-if="!form.po_uuid" class="grid gap-1 text-sm">
                        Vendor
                        <select v-model="form.supplier_id" :class="[toolbarSelectClass, 'w-full']">
                            <option :value="null">Choose…</option>
                            <option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option>
                        </select>
                    </label>
                    <label class="grid gap-1 text-sm">
                        Vendor's invoice number
                        <input v-model="form.vendor_invoice_no" type="text" :class="[toolbarSelectClass, 'w-full']" />
                    </label>
                    <label class="grid gap-1 text-sm">
                        Invoice date
                        <input v-model="form.invoice_date" type="date" :class="[toolbarSelectClass, 'w-full']" />
                    </label>
                </div>
                <InputError :message="form.errors.vendor_invoice_no || (form.errors as Record<string, string>).general || form.errors.supplier_id" />
                <Button :disabled="form.processing || !form.vendor_invoice_no || (!form.po_uuid && !form.supplier_id)" @click="create">Create draft</Button>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="px-3 py-2">Invoice</th>
                            <th class="px-3 py-2">Vendor / PO</th>
                            <th class="px-3 py-2">Status</th>
                            <th class="px-3 py-2">Date / due</th>
                            <th class="px-3 py-2 text-right">Total</th>
                            <th class="px-3 py-2 text-right">To pay</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.uuid" class="cursor-pointer border-b hover:bg-muted/40" @click="router.visit(route('purchase.invoices.show', r.uuid))">
                            <td class="px-3 py-2">
                                <div class="font-medium">{{ r.vendor_invoice_no }}</div>
                                <div class="font-mono text-xs text-muted-foreground">{{ r.number }}</div>
                            </td>
                            <td class="px-3 py-2">
                                {{ r.vendor }}
                                <Link v-if="r.po_uuid" :href="route('purchase.pos.show', r.po_uuid)" class="ml-1 font-mono text-xs text-primary hover:underline" @click.stop>{{
                                    r.po_number
                                }}</Link>
                            </td>
                            <td class="px-3 py-2">
                                <span :class="['whitespace-nowrap rounded-full px-2 py-0.5 text-xs', statusClass[r.status]]">{{ statuses[r.status] }}</span>
                            </td>
                            <td :class="['whitespace-nowrap px-3 py-2', r.overdue ? 'font-medium text-destructive' : 'text-muted-foreground']">
                                {{ date(r.invoice_date) }}<span v-if="r.due_date"> → {{ date(r.due_date) }}</span>
                                <span v-if="r.overdue"> · overdue</span>
                            </td>
                            <td class="whitespace-nowrap px-3 py-2 text-right">{{ r.currency_code }} {{ r.total }}</td>
                            <td class="whitespace-nowrap px-3 py-2 text-right font-medium">{{ r.status === 'cancelled' ? '' : `${r.currency_code} ${r.balance}` }}</td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td colspan="6" class="px-3 py-8 text-center text-muted-foreground">No invoices.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
