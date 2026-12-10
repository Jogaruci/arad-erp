<script setup lang="ts">
import DecimalInput from '@/components/erp/DecimalInput.vue';
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import Attachments from '@/components/production/Attachments.vue';
import WoPlanner from '@/components/production/WoPlanner.vue';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import ProductionTabs from '@/layouts/production/ProductionTabs.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ArrowRightLeft, CheckCircle2, ImageOff, Search, TriangleAlert } from 'lucide-vue-next';
import { computed, reactive, ref, watch } from 'vue';

interface Row {
    uuid: string;
    number: string;
    status: string;
    quantity: string;
    production_quantity: string | null;
    due_date: string | null;
    priority: number;
    production_note: string | null;
    files: { uuid: string; name: string; mime: string; size: number; added: string; late: boolean; by: string | null }[];
    sent_at: string | null;
    approved_at: string | null;
    approved_by: string | null;
    version: number;
    customer: string;
    item_uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    unit_code: string;
    wo_uuid: string | null;
    wo_number: string | null;
    wo_status: string | null;
    stock: string;
    has_bom: boolean;
    bom_revision: string | null;
    thumb: string | null;
}

const props = defineProps<{ rows: Row[]; filters: { q: string; past: boolean }; can: { approve: boolean; convert: boolean } }>();
const breadcrumbs = [
    { title: 'Production', href: '/production' },
    { title: 'Sales Orders', href: '/production/sales-orders' },
];

const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('production.sos.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});

const qty = reactive<Record<string, string>>({});
watch(
    () => props.rows,
    (rows) => rows.forEach((r) => (qty[r.uuid] = r.production_quantity ?? r.quantity)),
    { immediate: true },
);
const errors = computed(() => (usePage().props.errors ?? {}) as Record<string, string>);

function approve(r: Row) {
    if (confirm(`Approve ${r.number} for ${qty[r.uuid]} ${r.unit_code}? Sales cannot cancel it any more.`)) {
        router.post(route('production.sos.approve', r.uuid), { version: r.version, production_quantity: qty[r.uuid] }, { preserveScroll: true });
    }
}
// "Change to WO": product WO + optional linked WOs for sub-assemblies (e.g. the board)
const converting = ref<Row | null>(null);
const plan = reactive({ quantity: '', subs: {} as Record<number, string>, processing: false });
function convert(r: Row) {
    plan.quantity = r.production_quantity ?? r.quantity;
    plan.subs = {};
    converting.value = r;
}
function doConvert() {
    const r = converting.value;
    if (!r) return;
    plan.processing = true;
    router.post(
        route('production.sos.convert', r.uuid),
        { version: r.version, quantity: plan.quantity, subs: plan.subs },
        { preserveScroll: true, onSuccess: () => (converting.value = null), onFinish: () => (plan.processing = false) },
    );
}
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const statusText: Record<string, string> = { sent: 'To approve', approved: 'Approved', converted: 'Work order', cancelled: 'Cancelled' };
const statusClass: Record<string, string> = {
    sent: 'bg-amber-100 text-amber-800',
    approved: 'bg-blue-100 text-blue-800',
    converted: 'bg-green-100 text-green-800',
    cancelled: 'bg-muted text-muted-foreground line-through',
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Sales Orders – Production" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><ProductionTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input v-model="filters.q" type="search" placeholder="Search SO number, customer, product…" class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm" />
                </div>
                <label class="flex cursor-pointer items-center gap-2 text-sm">
                    <span class="relative inline-flex h-5 w-9 items-center rounded-full transition-colors" :class="filters.past ? 'bg-primary' : 'bg-input'">
                        <input v-model="filters.past" type="checkbox" class="peer sr-only" />
                        <span class="inline-block size-4 rounded-full bg-white shadow transition-transform" :class="filters.past ? 'translate-x-4' : 'translate-x-0.5'"></span>
                    </span>
                    Show past SO
                </label>
            </div>
            <InputError :message="errors.general || errors.production_quantity" />

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-12 px-2 py-2">Photo</th>
                            <th class="px-3 py-2">SO</th>
                            <th class="px-3 py-2">Product</th>
                            <th class="px-3 py-2">Customer</th>
                            <th class="px-3 py-2 text-right">Ordered</th>
                            <th class="px-3 py-2 text-right">In stock</th>
                            <th class="px-3 py-2">Due</th>
                            <th class="w-56 px-3 py-2 text-right">To produce</th>
                            <th class="px-3 py-2">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.uuid" class="border-b align-top">
                            <td class="px-2 py-1">
                                <img v-if="r.thumb" :src="r.thumb" alt="" loading="lazy" class="size-10 rounded border object-cover" />
                                <div v-else class="flex size-10 items-center justify-center rounded border bg-muted"><ImageOff class="size-4 text-muted-foreground" /></div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5">
                                <span class="font-mono text-xs">{{ r.number }}</span>
                                <span v-if="r.priority === 2" class="ml-1 rounded bg-red-600 px-1 text-[10px] font-semibold text-white">SUPER URGENT</span>
                                <span v-else-if="r.priority === 1" class="ml-1 rounded bg-amber-500 px-1 text-[10px] font-semibold text-white">URGENT</span>
                                <div class="text-[11px] text-muted-foreground">sent {{ date(r.sent_at) }}</div>
                            </td>
                            <td class="px-3 py-1.5">
                                <Link :href="route('production.boms.show', r.item_uuid)" class="font-medium hover:underline">{{ r.name }}</Link>
                                <div class="text-xs text-muted-foreground">{{ r.part_number }}<CopyText :text="r.part_number" /></div>
                                <div v-if="!r.has_bom" class="inline-flex items-center gap-1 text-xs text-red-600">
                                    <TriangleAlert class="size-3" />
                                    {{ r.bom_revision ? `BOM rev ${r.bom_revision} has no parts yet` : 'no BOM yet' }}
                                </div>
                                <p v-if="r.production_note" class="mt-1 whitespace-pre-line rounded bg-muted/60 px-2 py-1 text-xs">{{ r.production_note }}</p>
                                <div v-if="r.files.length" class="mt-1 max-w-md">
                                    <Attachments title="Files from Sales" :files="r.files" :file-url="(f: string) => route('sales.orders.files.show', f)" late-label="added later" />
                                </div>
                            </td>
                            <td class="px-3 py-1.5">{{ r.customer }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">{{ r.quantity }} <span class="text-xs text-muted-foreground">{{ r.unit_code }}</span></td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">{{ r.stock }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5">{{ date(r.due_date) }}</td>
                            <td class="px-3 py-1.5 text-right">
                                <template v-if="['sent', 'approved'].includes(r.status) && can.approve">
                                    <div class="flex items-center justify-end gap-1">
                                        <DecimalInput number :decimals="4" v-model="qty[r.uuid]" class="h-8 w-24 rounded border border-input bg-background px-2 text-right" />
                                        <Button size="sm" variant="outline" :disabled="!(Number(qty[r.uuid]) > 0)" @click="approve(r)">
                                            {{ r.status === 'approved' ? 'Change' : 'Approve' }}
                                        </Button>
                                    </div>
                                </template>
                                <template v-else>{{ r.production_quantity ?? '—' }}</template>
                                <div v-if="r.approved_at" class="text-[11px] text-muted-foreground">approved {{ date(r.approved_at) }} · {{ r.approved_by }}</div>
                                <Button v-if="r.status === 'approved' && can.convert" size="sm" class="mt-1" :disabled="!r.has_bom" @click="convert(r)">
                                    <ArrowRightLeft /> Change to WO
                                </Button>
                            </td>
                            <td class="px-3 py-1.5">
                                <span :class="['rounded-full px-2 py-0.5 text-xs', statusClass[r.status]]">{{ statusText[r.status] }}</span>
                                <div v-if="r.wo_uuid" class="mt-1 text-xs">
                                    <Link :href="route('production.wos.show', r.wo_uuid)" class="text-primary hover:underline">{{ r.wo_number }}</Link>
                                    <CheckCircle2 v-if="r.wo_status === 'done'" class="ml-1 inline size-3.5 text-green-600" />
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td colspan="9" class="px-3 py-8 text-center text-muted-foreground">No sales orders waiting for production.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
        <Dialog :open="!!converting" @update:open="(v: boolean) => !v && (converting = null)">
            <DialogContent v-if="converting" class="sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>Change {{ converting.number }} to work orders</DialogTitle>
                    <DialogDescription>
                        {{ converting.customer }} · {{ converting.part_number || converting.name }}. Sub-assemblies (parts with their own BOM) can get their own
                        work order, linked to the product WO with the same SO reference.
                    </DialogDescription>
                </DialogHeader>
                <WoPlanner
                    v-model:quantity="plan.quantity"
                    v-model:subs="plan.subs"
                    :item-uuid="converting.item_uuid"
                    :product-name="converting.part_number || converting.name"
                    :unit="converting.unit_code"
                    :quantity-editable="can.approve"
                />
                <InputError :message="errors.general || errors.subs || errors.quantity" />
                <DialogFooter>
                    <Button variant="ghost" @click="converting = null">Cancel</Button>
                    <Button :disabled="plan.processing || !Number(plan.quantity)" @click="doConvert">
                        <ArrowRightLeft /> {{ Object.keys(plan.subs).length ? `Create ${Object.keys(plan.subs).length + 1} work orders` : 'Create work order' }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
