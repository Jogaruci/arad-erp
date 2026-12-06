<script setup lang="ts">
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import PurchaseTabs from '@/layouts/purchase/PurchaseTabs.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { ArrowLeft, Ban, CheckCheck, FileDown, Send, X } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';

interface Line {
    id: number;
    quantity: string;
    reason: string | null;
    item_uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    unit: string;
    manufacturer: string | null;
    thumb: string | null;
}

const props = defineProps<{
    ret: {
        uuid: string;
        number: string;
        status: string;
        version: number;
        resolution: string | null;
        notes: string | null;
        created_at: string;
        sent_at: string | null;
        closed_at: string | null;
        created_by: string | null;
        vendor: string;
        receipt: { uuid: string; number: string } | null;
        po: { uuid: string; number: string } | null;
    };
    lines: Line[];
    statuses: Record<string, string>;
    resolutions: Record<string, string>;
    can: { edit: boolean; send: boolean; close: boolean; cancel: boolean };
}>();

const page = usePage();
const breadcrumbs = [
    { title: 'Purchase', href: '/purchase' },
    { title: 'Returns', href: '/purchase/returns' },
    { title: props.ret.number, href: `/purchase/returns/${props.ret.uuid}` },
];
const fromProps = () => ({
    version: props.ret.version,
    notes: props.ret.notes ?? '',
    lines: props.lines.map((l) => ({ ...l, reason: l.reason ?? '' })),
});
const form = useForm(fromProps());
watch(
    () => props.ret.version,
    () => {
        form.defaults(fromProps());
        form.reset();
    },
);
const save = () =>
    form
        .transform((d) => ({ ...d, lines: d.lines.map((l) => ({ id: l.id, quantity: l.quantity, reason: l.reason })) }))
        .put(route('purchase.returns.update', props.ret.uuid), { preserveScroll: true });

function action(name: string, question: string, extra: Record<string, unknown> = {}) {
    if (form.isDirty && !confirm('There are unsaved changes. Continue without saving them?')) return;
    if (confirm(question)) router.post(route(`purchase.returns.${name}`, props.ret.uuid), { version: props.ret.version, ...extra }, { preserveScroll: true });
}
const resolution = ref('replacement');
const closeReturn = () => action('close', `Close this return as “${props.resolutions[resolution.value]}”?`, { resolution: resolution.value });

const dt = (v: string | null) => (v ? new Date(v).toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '');
const statusClass: Record<string, string> = {
    draft: 'bg-muted text-foreground',
    sent: 'bg-amber-100 text-amber-800',
    closed: 'bg-green-100 text-green-800',
    cancelled: 'bg-muted text-muted-foreground',
};
const generalError = computed(() => (page.props.errors as Record<string, string>)?.general ?? (form.errors as Record<string, string>).general);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="ret.number" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><PurchaseTabs /></div>

            <div class="flex flex-wrap items-start justify-between gap-3 rounded-xl border p-4">
                <div>
                    <Link :href="route('purchase.returns.index')" class="mb-1 inline-flex items-center gap-1 text-xs text-muted-foreground hover:underline">
                        <ArrowLeft class="size-3" /> Returns
                    </Link>
                    <h2 class="flex items-center gap-2 text-xl font-semibold">
                        {{ ret.number }}
                        <span :class="['rounded-full px-2 py-0.5 text-xs font-medium', statusClass[ret.status]]">{{ statuses[ret.status] }}</span>
                        <span v-if="ret.resolution" class="text-sm font-normal text-muted-foreground">{{ resolutions[ret.resolution] }}</span>
                    </h2>
                    <div class="text-lg">{{ ret.vendor }}</div>
                    <div class="text-sm">
                        <Link v-if="ret.receipt" :href="route('purchase.receipts.show', ret.receipt.uuid)" class="mr-3 font-mono text-primary hover:underline">{{
                            ret.receipt.number
                        }}</Link>
                        <Link v-if="ret.po" :href="route('purchase.pos.show', ret.po.uuid)" class="font-mono text-primary hover:underline">{{ ret.po.number }}</Link>
                    </div>
                    <div class="text-xs text-muted-foreground">
                        Created {{ dt(ret.created_at) }} by {{ ret.created_by }}<template v-if="ret.sent_at"> · sent {{ dt(ret.sent_at) }}</template
                        ><template v-if="ret.closed_at"> · closed {{ dt(ret.closed_at) }}</template>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Button variant="outline" as-child>
                        <a :href="route('purchase.returns.print', ret.uuid)" target="_blank" rel="noopener"><FileDown /> PDF</a>
                    </Button>
                    <Button v-if="can.send" @click="action('send', 'Mark the goods as sent back to the vendor?')"><Send /> Mark as sent</Button>
                    <template v-if="can.close">
                        <select v-model="resolution" class="h-9 rounded-md border border-input bg-background px-2 text-sm">
                            <option v-for="(label, key) in resolutions" :key="key" :value="key">{{ label }}</option>
                        </select>
                        <Button variant="secondary" @click="closeReturn"><CheckCheck /> Close</Button>
                    </template>
                    <Button v-if="can.cancel" variant="ghost" @click="action('cancel', 'Cancel this return? (e.g. the pieces are kept after all)')">
                        <Ban /> Cancel
                    </Button>
                </div>
            </div>

            <p class="text-sm text-muted-foreground">
                Rejected pieces did not go into stock and stay open on the PO – a replacement is received with a new receipt note from the PO.
            </p>
            <InputError :message="generalError" />

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-8 px-2 py-2">#</th>
                            <th class="w-12 px-1 py-2">Photo</th>
                            <th class="px-3 py-2">Product</th>
                            <th class="w-32 px-3 py-2 text-right">Quantity</th>
                            <th class="px-3 py-2">Reason</th>
                            <th v-if="can.edit" class="w-10"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(l, i) in form.lines" :key="l.id" class="border-b">
                            <td class="px-2 py-1.5 text-muted-foreground">{{ i + 1 }}</td>
                            <td class="px-1 py-1">
                                <img v-if="l.thumb" :src="l.thumb" alt="" loading="lazy" class="size-9 rounded border object-cover" />
                                <div v-else class="size-9 rounded border bg-muted"></div>
                            </td>
                            <td class="px-3 py-1.5">
                                <div class="font-medium">{{ l.part_number || l.name }}<CopyText :text="l.part_number" /></div>
                                <div class="text-xs text-muted-foreground">
                                    {{ l.part_number ? l.name : '' }} · <span class="font-mono">{{ l.code }}</span
                                    ><template v-if="l.manufacturer"> · {{ l.manufacturer }}</template>
                                </div>
                            </td>
                            <td class="px-3 py-1.5 text-right">
                                <input
                                    v-if="can.edit"
                                    v-model="l.quantity"
                                    type="number"
                                    min="0"
                                    step="any"
                                    class="h-8 w-24 rounded border border-input bg-background px-2 text-right"
                                />
                                <span v-else>{{ l.quantity }} {{ l.unit }}</span>
                            </td>
                            <td class="px-3 py-1.5">
                                <input v-if="can.edit" v-model="l.reason" type="text" class="h-8 w-full rounded border border-input bg-background px-2 text-sm" />
                                <span v-else>{{ l.reason }}</span>
                            </td>
                            <td v-if="can.edit" class="px-1 py-1.5">
                                <button v-if="form.lines.length > 1" type="button" class="text-muted-foreground hover:text-red-600" @click="form.lines.splice(i, 1)">
                                    <X class="size-4" />
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <template v-if="can.edit">
                <label class="grid max-w-3xl gap-1 text-sm">
                    Notes (printed)
                    <textarea v-model="form.notes" rows="2" class="w-full rounded-md border border-input bg-background px-2 py-1 text-sm"></textarea>
                </label>
                <div class="flex items-center gap-3">
                    <Button :disabled="form.processing || !form.isDirty" @click="save">Save</Button>
                    <span v-if="form.isDirty" class="text-sm text-amber-700">Unsaved changes</span>
                </div>
            </template>
            <div v-else-if="ret.notes" class="rounded-lg border px-3 py-2 text-sm">{{ ret.notes }}</div>
        </div>
    </AppLayout>
</template>
