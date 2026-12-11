<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import CustomOrderForm from '@/components/purchase/CustomOrderForm.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import PurchaseTabs from '@/layouts/purchase/PurchaseTabs.vue';
import { Head, router } from '@inertiajs/vue3';
import { usePermissions } from '@/composables/usePermissions';
import { Mail, Plus, RotateCcw, Search } from 'lucide-vue-next';
import { computed, reactive, ref, watch } from 'vue';

interface Row {
    uuid: string;
    number: string;
    status: string;
    currency_code: string;
    created_at: string;
    sent_at: string | null;
    vendor: string | null;
    country: string | null;
    custom_kind: 'goods' | 'service' | null;
    custom_text: string | null;
    created_by: string | null;
    lines: number;
    mail_new: number;
    mail_count: number;
    priced: number;
    outdated: number;
    total: string | null;
}

const props = defineProps<{
    rows: Row[];
    filters: { status: string; vendor: number | null; q: string; from: string; to: string };
    statuses: Record<string, string>;
    vendors: { id: number; name: string }[];
}>();

const { can } = usePermissions();
const showCustom = ref(false);
const NO_VENDOR = 'Custom RFQs without a vendor – open one and choose the vendor';

const breadcrumbs = [
    { title: 'Purchase', href: '/purchase' },
    { title: 'RFQ List', href: '/purchase/rfqs' },
];

const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('purchase.rfqs.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const reset = () => Object.assign(filters, { status: 'open', vendor: null, q: '', from: '', to: '' });

const groups = computed(() => {
    const map = new Map<string, Row[]>();
    for (const r of props.rows) map.set(r.vendor ?? NO_VENDOR, [...(map.get(r.vendor ?? NO_VENDOR) ?? []), r]);
    return [...map.entries()];
});
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const statusClass: Record<string, string> = {
    draft: 'bg-muted text-foreground',
    sent: 'bg-amber-100 text-amber-800',
    quoted: 'bg-blue-100 text-blue-800',
    converted: 'bg-green-100 text-green-800',
    cancelled: 'bg-muted text-muted-foreground line-through',
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="RFQ List" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><PurchaseTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input
                        v-model="filters.q"
                        type="search"
                        placeholder="Search RFQ number, vendor, item, part no.…"
                        class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm"
                    />
                </div>
                <select v-model="filters.status" :class="[toolbarSelectClass, 'w-36']">
                    <option value="open">Open</option>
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
                <Button v-if="can('purchase.request.custom')" size="sm" variant="secondary" @click="showCustom = !showCustom"><Plus /> New custom RFQ</Button>
            </div>

            <CustomOrderForm v-if="showCustom" target="rfq" :vendors="vendors" @close="showCustom = false" />

            <div v-for="[vendor, list] in groups" :key="vendor" class="overflow-hidden rounded-xl border">
                <div :class="['border-b px-3 py-2 font-semibold', vendor === NO_VENDOR ? 'bg-violet-100 text-violet-900 dark:bg-violet-950/40 dark:text-violet-200' : 'bg-muted']">
                    {{ vendor }} <span class="text-xs font-normal text-muted-foreground">{{ list[0].country }}</span>
                </div>
                <table class="w-full text-left text-sm">
                    <tbody>
                        <tr
                            v-for="r in list"
                            :key="r.uuid"
                            :class="[
                                'cursor-pointer border-b last:border-0',
                                r.outdated > 0
                                    ? 'bg-red-50 hover:bg-red-100 dark:bg-red-950/30'
                                    : r.custom_kind
                                      ? 'bg-violet-50 hover:bg-violet-100 dark:bg-violet-950/20'
                                      : 'hover:bg-muted/40',
                            ]"
                            @click="router.visit(route('purchase.rfqs.show', r.uuid))"
                        >
                            <td class="w-40 whitespace-nowrap px-3 py-2 font-mono text-xs">{{ r.number }}
                                <span
                                    v-if="r.mail_new > 0"
                                    class="ml-1 inline-flex items-center gap-0.5 rounded bg-green-100 px-1 py-0.5 font-sans text-[10px] font-semibold text-green-800"
                                    :title="`${r.mail_new} new e-mail(s) from the vendor`"
                                    ><Mail class="size-3" />{{ r.mail_new }}</span
                                >
                                <Mail v-else-if="r.mail_count > 0" class="ml-1 inline size-3 text-muted-foreground" title="E-mailed" />
                            </td>
                            <td class="w-28 px-3 py-2"><span :class="['rounded-full px-2 py-0.5 text-xs', statusClass[r.status]]">{{ statuses[r.status] }}</span></td>
                            <td class="px-3 py-2">
                                <template v-if="r.custom_kind">
                                    <span class="mr-1 rounded bg-violet-600 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-white">custom · {{ r.custom_kind }}</span>
                                    <span class="line-clamp-2">{{ r.custom_text }}</span>
                                </template>
                                <template v-else>{{ r.lines }} item{{ r.lines === 1 ? '' : 's' }}</template>
                                <span class="text-muted-foreground">· {{ r.priced }} priced</span>
                                <span v-if="r.outdated > 0" class="ml-2 rounded-full bg-red-600 px-2 py-0.5 text-xs font-semibold text-white" title="The quantity needed grew after the RFQ">
                                    ! RE-RFQ {{ r.outdated }}
                                </span>
                            </td>
                            <td class="whitespace-nowrap px-3 py-2 text-right">{{ r.total ? `${r.currency_code} ${r.total}` : '' }}</td>
                            <td class="whitespace-nowrap px-3 py-2 text-right text-muted-foreground">
                                {{ date(r.created_at) }}<span v-if="r.sent_at"> · sent {{ date(r.sent_at) }}</span> · {{ r.created_by }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-if="!rows.length" class="rounded-xl border px-3 py-8 text-center text-muted-foreground">
                No RFQs. Tick vendors in the Production Deficit list to create them.
            </p>
        </div>
    </AppLayout>
</template>
