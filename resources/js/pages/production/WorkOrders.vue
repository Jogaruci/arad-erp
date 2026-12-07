<script setup lang="ts">
import DecimalInput from '@/components/erp/DecimalInput.vue';
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import ItemPicker, { type PickedItem } from '@/components/production/ItemPicker.vue';
import { Button } from '@/components/ui/button';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import ProductionTabs from '@/layouts/production/ProductionTabs.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { ImageOff, Plus, RotateCcw, Search, TriangleAlert, X } from 'lucide-vue-next';
import { reactive, ref, watch } from 'vue';

interface Row {
    uuid: string;
    number: string;
    status: string;
    priority: number;
    quantity: string;
    started_quantity: string;
    completed_quantity: string;
    due_date: string | null;
    created_at: string;
    revision: string;
    stage: string | null;
    created_by: string | null;
    code: string;
    name: string;
    part_number: string | null;
    thumb: string | null;
    short_lines: number;
    set_id: number | null;
    set_pos?: 'single' | 'first' | 'middle' | 'last';
    parent_number: string | null;
    source_ref: string | null;
    rnd_status: 'pending' | 'approved' | 'returned' | null;
}

const props = defineProps<{
    rows: Row[];
    filters: { status: string; q: string; priority: string; from: string; to: string };
    statuses: Record<string, string>;
    priorities: Record<number, string>;
}>();
const { can } = usePermissions();
const breadcrumbs = [
    { title: 'Production', href: '/production' },
    { title: 'Work Orders', href: '/production/work-orders' },
];

const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('production.wos.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const reset = () => Object.assign(filters, { status: 'active', q: '', priority: '', from: '', to: '' });

// --- create WO ---
const showForm = ref(false);
const product = ref<PickedItem | null>(null);
const form = useForm({ item_uuid: '', quantity: '', due_date: '', priority: 0, instructions: '' });
function pick(i: PickedItem) {
    product.value = i;
    form.item_uuid = i.uuid;
}
const submit = () => form.post(route('production.wos.store'));

const BRACKETS = ['border-sky-500', 'border-violet-500', 'border-emerald-500', 'border-orange-500', 'border-pink-500', 'border-teal-500'];
const bracket = (setId: number) => BRACKETS[setId % BRACKETS.length];
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const statusClass: Record<string, string> = {
    draft: 'bg-muted text-foreground',
    parts_ordered: 'bg-amber-100 text-amber-800',
    in_production: 'bg-blue-100 text-blue-800',
    done: 'bg-green-100 text-green-800',
    cancelled: 'bg-muted text-muted-foreground line-through',
};
const overdue = (r: Row) => r.due_date && ['draft', 'parts_ordered', 'in_production'].includes(r.status) && r.due_date < new Date().toISOString().slice(0, 10);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Work Orders" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><ProductionTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input v-model="filters.q" type="search" placeholder="Search WO number, product, part no.…" class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm" />
                </div>
                <select v-model="filters.status" :class="[toolbarSelectClass, 'w-36']">
                    <option value="active">Active</option>
                    <option value="closed">Closed (done)</option>
                    <option value="cancelled">Cancelled</option>
                    <option value="draft">Draft</option>
                    <option value="parts_ordered">Parts ordered</option>
                    <option value="in_production">In production</option>
                    <option value="all">All</option>
                </select>
                <select v-model="filters.priority" :class="[toolbarSelectClass, 'w-36']">
                    <option value="">Any priority</option>
                    <option v-for="(label, key) in priorities" :key="key" :value="String(key)">{{ label }}</option>
                </select>
                <label class="flex items-center gap-1 text-sm">From <input v-model="filters.from" type="date" :class="toolbarSelectClass" /></label>
                <label class="flex items-center gap-1 text-sm">To <input v-model="filters.to" type="date" :class="toolbarSelectClass" /></label>
                <Button variant="outline" size="sm" @click="reset"><RotateCcw /> Reset</Button>
                <Button v-if="can('production.wo.create')" size="sm" variant="secondary" @click="showForm = !showForm"><Plus /> Create WO</Button>
            </div>

            <form v-if="showForm" class="space-y-3 rounded-xl border border-primary/40 bg-accent/30 p-4" @submit.prevent="submit">
                <div class="grid gap-3 md:grid-cols-[2fr_1fr_1fr_1fr]">
                    <div class="space-y-1">
                        <label class="text-sm font-medium">Product</label>
                        <div v-if="product" class="flex items-center gap-2 rounded-md border bg-background px-2 py-1.5 text-sm">
                            <span class="font-mono text-xs">{{ product.code }}</span>
                            <span class="flex-1 truncate">{{ product.name }} <span class="text-muted-foreground">{{ product.part_number }}</span></span>
                            <button type="button" @click="(product = null), (form.item_uuid = '')"><X class="size-4" /></button>
                        </div>
                        <ItemPicker v-else assembly placeholder="Search product with a BOM…" @pick="pick" />
                        <InputError :message="form.errors.item_uuid" />
                    </div>
                    <div class="space-y-1">
                        <label class="text-sm font-medium">Quantity</label>
                        <DecimalInput number :decimals="4" v-model="form.quantity" required class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm" />
                        <InputError :message="form.errors.quantity" />
                    </div>
                    <div class="space-y-1">
                        <label class="text-sm font-medium">Due date (optional)</label>
                        <input v-model="form.due_date" type="date" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm" />
                    </div>
                    <div class="space-y-1">
                        <label class="text-sm font-medium">Priority</label>
                        <select v-model="form.priority" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm">
                            <option v-for="(label, key) in priorities" :key="key" :value="Number(key)">{{ label }}</option>
                        </select>
                    </div>
                </div>
                <Button type="submit" :disabled="form.processing || !form.item_uuid">Create work order</Button>
                <span class="ml-3 text-xs text-muted-foreground">The BOM is loaded automatically; substitutes are chosen on the next screen.</span>
            </form>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-12 px-2 py-2"></th>
                            <th class="px-3 py-2">WO</th>
                            <th class="px-3 py-2">Product</th>
                            <th class="px-3 py-2 text-right">Quantity</th>
                            <th class="px-3 py-2">Due</th>
                            <th class="px-3 py-2">Status / stage</th>
                            <th class="px-3 py-2">Parts</th>
                            <th class="px-3 py-2">Created</th>
                            <th class="w-3 p-0"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="r in rows"
                            :key="r.uuid"
                            :class="['cursor-pointer hover:bg-muted/40', r.set_id && r.set_pos !== 'last' && r.set_pos !== 'single' ? '' : 'border-b']"
                            @click="router.visit(route('production.wos.show', r.uuid))"
                        >
                            <td class="px-2 py-1">
                                <img v-if="r.thumb" :src="r.thumb" alt="" loading="lazy" class="size-9 rounded border object-cover" />
                                <div v-else class="flex size-9 items-center justify-center rounded border bg-muted"><ImageOff class="size-4 text-muted-foreground" /></div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5">
                                <span v-if="r.parent_number" class="mr-1 text-muted-foreground">↳</span>
                                <span class="font-mono text-xs">{{ r.number }}</span>
                                <span v-if="r.priority === 2" class="ml-1 rounded bg-red-600 px-1 text-[10px] font-semibold text-white">SUPER URGENT</span>
                                <span v-else-if="r.priority === 1" class="ml-1 rounded bg-amber-500 px-1 text-[10px] font-semibold text-white">URGENT</span>
                                <div v-if="r.parent_number" class="text-[11px] text-muted-foreground">sub-assembly for {{ r.parent_number }}</div>
                                <div v-else-if="r.source_ref" class="text-[11px] text-muted-foreground">{{ r.source_ref }}</div>
                            </td>
                            <td class="px-3 py-1.5">
                                <div class="font-medium">{{ r.name }}</div>
                                <div class="text-xs text-muted-foreground">{{ r.part_number }}<CopyText :text="r.part_number" /> · rev {{ r.revision }}</div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">
                                {{ r.quantity }}
                                <div v-if="Number(r.started_quantity) > 0" class="text-xs text-muted-foreground">started {{ r.started_quantity }} · done {{ r.completed_quantity }}</div>
                            </td>
                            <td :class="['whitespace-nowrap px-3 py-1.5', overdue(r) ? 'font-semibold text-red-600' : '']">{{ date(r.due_date) }}</td>
                            <td class="px-3 py-1.5">
                                <span :class="['rounded-full px-2 py-0.5 text-xs', statusClass[r.status]]">{{ statuses[r.status] }}</span>
                                <div v-if="r.stage" class="text-xs text-muted-foreground">{{ r.stage }}</div>
                                <div v-if="r.rnd_status === 'pending'" class="mt-0.5 text-[11px] font-medium text-[#2b7cb5]">waiting for R &amp; D</div>
                                <div v-else-if="r.rnd_status === 'returned'" class="mt-0.5 text-[11px] font-medium text-red-600">returned by R &amp; D</div>
                            </td>
                            <td class="px-3 py-1.5">
                                <span v-if="['draft', 'parts_ordered'].includes(r.status) && r.short_lines" class="inline-flex items-center gap-1 text-xs text-red-600">
                                    <TriangleAlert class="size-3.5" /> {{ r.short_lines }} missing
                                </span>
                                <span v-else-if="['draft', 'parts_ordered'].includes(r.status)" class="text-xs text-primary">all in stock</span>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-muted-foreground">{{ date(r.created_at) }} · {{ r.created_by }}</td>
                            <!-- bracket joining linked WOs (product + sub-assemblies) -->
                            <td class="relative w-3 p-0">
                                <div
                                    v-if="r.set_id"
                                    :class="[
                                        'absolute right-1 w-2 border-r-4',
                                        bracket(r.set_id),
                                        r.set_pos === 'first' || r.set_pos === 'single' ? 'top-2 rounded-tr-md border-t-4' : 'top-0',
                                        r.set_pos === 'last' || r.set_pos === 'single' ? 'bottom-2 rounded-br-md border-b-4' : 'bottom-0',
                                    ]"
                                    :title="r.parent_number ? `Linked with ${r.parent_number}` : 'Product WO with linked sub-assembly WOs'"
                                ></div>
                            </td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td colspan="9" class="px-3 py-8 text-center text-muted-foreground">No work orders.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
