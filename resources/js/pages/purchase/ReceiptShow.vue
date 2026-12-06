<script setup lang="ts">
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import PurchaseTabs from '@/layouts/purchase/PurchaseTabs.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { ArrowLeft, Ban, CheckCheck, FileDown, Send, X } from 'lucide-vue-next';
import { computed, watch } from 'vue';

interface Line {
    id: number;
    expected_quantity: string;
    counted_quantity: string | null;
    rejected_quantity: string | null;
    note: string | null;
    ordered: string | null;
    received: string | null;
    item_uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    unit: string;
    manufacturer: string | null;
    thumb: string | null;
}

const props = defineProps<{
    receipt: {
        uuid: string;
        number: string;
        status: string;
        version: number;
        vendor_ref: string | null;
        notes: string | null;
        check_note: string | null;
        created_at: string;
        sent_at: string | null;
        confirmed_at: string | null;
        created_by: string | null;
        confirmed_by: string | null;
        warehouse: string | null;
        vendor: string;
        po: { uuid: string; number: string; status: string };
        returns: { uuid: string; number: string; status: string }[];
    };
    lines: Line[];
    statuses: Record<string, string>;
    can: { edit: boolean; send: boolean; draft: boolean; confirm: boolean; cancel: boolean };
}>();

const page = usePage();
const breadcrumbs = [
    { title: 'Purchase', href: '/purchase' },
    { title: 'Receipt Notes', href: '/purchase/receipts' },
    { title: props.receipt.number, href: `/purchase/receipts/${props.receipt.uuid}` },
];

// --- purchase: the draft ---
const fromProps = () => ({
    version: props.receipt.version,
    vendor_ref: props.receipt.vendor_ref ?? '',
    notes: props.receipt.notes ?? '',
    lines: props.lines.map((l) => ({ ...l, note: l.note ?? '' })),
});
const form = useForm(fromProps());

// --- production: counting ---
const countFromProps = () => ({
    version: props.receipt.version,
    check_note: '',
    lines: props.lines.map((l) => ({ id: l.id, counted: '', rejected: '', note: '' })),
});
const count = useForm(countFromProps());
watch(
    () => props.receipt.version,
    () => {
        form.defaults(fromProps());
        form.reset();
        count.defaults(countFromProps());
        count.reset();
    },
);
const fillExpected = () => count.lines.forEach((c, i) => (c.counted = props.lines[i].expected_quantity));
const good = (i: number) => Math.max(0, Number(count.lines[i].counted || 0) - Number(count.lines[i].rejected || 0));
const allCounted = computed(() => count.lines.every((c) => c.counted !== ''));
const rejectedTotal = computed(() => count.lines.reduce((s, c) => s + Number(c.rejected || 0), 0));

function save() {
    form.transform((d) => ({ ...d, lines: d.lines.map((l) => ({ id: l.id, expected_quantity: l.expected_quantity, note: l.note })) })).put(
        route('purchase.receipts.update', props.receipt.uuid),
        { preserveScroll: true },
    );
}
function action(name: string, question: string) {
    if (form.isDirty && !confirm('There are unsaved changes. Continue without saving them?')) return;
    if (confirm(question)) router.post(route(`purchase.receipts.${name}`, props.receipt.uuid), { version: props.receipt.version }, { preserveScroll: true });
}
function confirmReceipt() {
    const msg =
        `Confirm ${props.receipt.number}? Good pieces go into ${props.receipt.warehouse ?? 'the main warehouse'}.` +
        (rejectedTotal.value ? ` ${rejectedTotal.value} rejected piece(s) go on a return to the vendor.` : '');
    if (confirm(msg)) count.post(route('purchase.receipts.confirm', props.receipt.uuid), { preserveScroll: true });
}

const dt = (v: string | null) => (v ? new Date(v).toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '');
const statusClass: Record<string, string> = {
    draft: 'bg-muted text-foreground',
    checking: 'bg-amber-100 text-amber-800',
    confirmed: 'bg-green-100 text-green-800',
    cancelled: 'bg-muted text-muted-foreground',
};
const generalError = computed(
    () => (page.props.errors as Record<string, string>)?.general ?? (form.errors as Record<string, string>).general ?? (count.errors as Record<string, string>).general,
);
const countErrors = computed(() => [...new Set(Object.entries(count.errors).filter(([k]) => k.startsWith('lines.')).map(([, v]) => v))]);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="receipt.number" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><PurchaseTabs /></div>

            <div class="flex flex-wrap items-start justify-between gap-3 rounded-xl border p-4">
                <div>
                    <Link :href="route('purchase.receipts.index')" class="mb-1 inline-flex items-center gap-1 text-xs text-muted-foreground hover:underline">
                        <ArrowLeft class="size-3" /> Receipt notes
                    </Link>
                    <h2 class="flex items-center gap-2 text-xl font-semibold">
                        {{ receipt.number }}
                        <span :class="['rounded-full px-2 py-0.5 text-xs font-medium', statusClass[receipt.status]]">{{ statuses[receipt.status] }}</span>
                    </h2>
                    <div class="text-lg">
                        {{ receipt.vendor }} ·
                        <Link :href="route('purchase.pos.show', receipt.po.uuid)" class="font-mono text-base text-primary hover:underline">{{ receipt.po.number }}</Link>
                    </div>
                    <div class="text-xs text-muted-foreground">
                        Into {{ receipt.warehouse }} · created {{ dt(receipt.created_at) }} by {{ receipt.created_by }}
                        <template v-if="receipt.sent_at"> · handed to production {{ dt(receipt.sent_at) }}</template>
                        <template v-if="receipt.confirmed_at"> · checked {{ dt(receipt.confirmed_at) }} by {{ receipt.confirmed_by }}</template>
                    </div>
                    <div v-if="receipt.returns.length" class="mt-1 text-sm">
                        Return:
                        <Link v-for="r in receipt.returns" :key="r.uuid" :href="route('purchase.returns.show', r.uuid)" class="mr-2 text-destructive hover:underline">{{
                            r.number
                        }}</Link>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Button variant="outline" as-child>
                        <a :href="route('purchase.receipts.print', receipt.uuid)" target="_blank" rel="noopener"><FileDown /> PDF</a>
                    </Button>
                    <Button v-if="can.send" @click="action('send', 'Hand this receipt note to production for counting?')"><Send /> Hand to production</Button>
                    <Button v-if="can.draft" variant="ghost" @click="action('draft', 'Take it back to draft?')">Back to draft</Button>
                    <Button v-if="can.cancel" variant="ghost" @click="action('cancel', 'Cancel this receipt note?')"><Ban /> Cancel</Button>
                </div>
            </div>

            <div v-if="receipt.notes && !can.edit" class="rounded-lg border bg-muted/40 px-3 py-2 text-sm">
                <span class="font-medium">From purchase:</span> {{ receipt.notes }}
                <span v-if="receipt.vendor_ref" class="text-muted-foreground"> · vendor ref. {{ receipt.vendor_ref }}</span>
            </div>
            <div v-if="can.confirm" class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900">
                Count what really came. Enter bad pieces as <b>rejected</b> – they do not go into stock but on a return to the vendor.
            </div>
            <div v-if="receipt.check_note" class="rounded-lg border px-3 py-2 text-sm"><span class="font-medium">Production:</span> {{ receipt.check_note }}</div>

            <InputError :message="generalError" />

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-8 px-2 py-2">#</th>
                            <th class="w-12 px-1 py-2">Photo</th>
                            <th class="px-3 py-2">Product</th>
                            <th class="px-3 py-2 text-right">Ordered / received before</th>
                            <th class="w-32 px-3 py-2 text-right">Expected</th>
                            <template v-if="can.confirm">
                                <th class="w-32 px-3 py-2 text-right">Counted</th>
                                <th class="w-28 px-3 py-2 text-right">Rejected</th>
                                <th class="px-3 py-2 text-right">Good → stock</th>
                                <th class="px-3 py-2">Remark</th>
                            </template>
                            <template v-else-if="receipt.status === 'confirmed'">
                                <th class="px-3 py-2 text-right">Counted</th>
                                <th class="px-3 py-2 text-right">Rejected</th>
                                <th class="px-3 py-2">Remark</th>
                            </template>
                            <th v-if="can.edit" class="w-10"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(l, i) in form.lines" :key="l.id" class="border-b align-top">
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
                                <input
                                    v-if="can.edit"
                                    v-model="l.note"
                                    type="text"
                                    placeholder="note for production"
                                    class="mt-1 h-7 w-full max-w-sm rounded border border-input bg-background px-2 text-xs"
                                />
                                <div v-else-if="l.note && receipt.status !== 'confirmed'" class="text-xs">{{ l.note }}</div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right text-muted-foreground">{{ l.ordered ?? '–' }} / {{ l.received ?? 0 }} {{ l.unit }}</td>
                            <td class="px-3 py-1.5 text-right">
                                <input
                                    v-if="can.edit"
                                    v-model="l.expected_quantity"
                                    type="number"
                                    min="0"
                                    step="any"
                                    class="h-8 w-24 rounded border border-input bg-background px-2 text-right"
                                />
                                <span v-else class="whitespace-nowrap">{{ l.expected_quantity }} {{ l.unit }}</span>
                            </td>
                            <template v-if="can.confirm">
                                <td class="px-3 py-1.5 text-right">
                                    <input
                                        v-model="count.lines[i].counted"
                                        type="number"
                                        min="0"
                                        step="any"
                                        :class="[
                                            'h-8 w-24 rounded border bg-background px-2 text-right',
                                            count.lines[i].counted === '' ? 'border-amber-400' : 'border-input',
                                        ]"
                                    />
                                </td>
                                <td class="px-3 py-1.5 text-right">
                                    <input
                                        v-model="count.lines[i].rejected"
                                        type="number"
                                        min="0"
                                        step="any"
                                        placeholder="0"
                                        class="h-8 w-20 rounded border border-input bg-background px-2 text-right"
                                    />
                                </td>
                                <td
                                    :class="[
                                        'whitespace-nowrap px-3 py-1.5 text-right font-medium',
                                        count.lines[i].counted !== '' && Number(count.lines[i].counted) !== Number(l.expected_quantity) ? 'text-amber-700' : '',
                                    ]"
                                >
                                    {{ count.lines[i].counted === '' ? '' : good(i) }}
                                </td>
                                <td class="px-3 py-1.5">
                                    <input
                                        v-model="count.lines[i].note"
                                        type="text"
                                        :placeholder="Number(count.lines[i].rejected) > 0 ? 'what is wrong?' : ''"
                                        class="h-8 w-full min-w-40 rounded border border-input bg-background px-2 text-xs"
                                    />
                                </td>
                            </template>
                            <template v-else-if="receipt.status === 'confirmed'">
                                <td
                                    :class="[
                                        'whitespace-nowrap px-3 py-1.5 text-right',
                                        Number(l.counted_quantity) !== Number(l.expected_quantity) ? 'font-medium text-amber-700' : '',
                                    ]"
                                >
                                    {{ l.counted_quantity }}
                                </td>
                                <td :class="['px-3 py-1.5 text-right', Number(l.rejected_quantity) > 0 ? 'font-medium text-destructive' : 'text-muted-foreground']">
                                    {{ l.rejected_quantity }}
                                </td>
                                <td class="px-3 py-1.5 text-xs">{{ l.note }}</td>
                            </template>
                            <td v-if="can.edit" class="px-1 py-1.5">
                                <button
                                    v-if="form.lines.length > 1"
                                    type="button"
                                    class="text-muted-foreground hover:text-red-600"
                                    title="Not on this delivery"
                                    @click="form.lines.splice(i, 1)"
                                >
                                    <X class="size-4" />
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- purchase: draft -->
            <template v-if="can.edit">
                <div class="grid gap-3 rounded-xl border p-4 md:grid-cols-[260px_1fr]">
                    <label class="grid content-start gap-1 text-sm">
                        Vendor ref. (invoice / delivery note / AWB)
                        <input v-model="form.vendor_ref" type="text" class="h-9 rounded-md border border-input bg-background px-2" />
                    </label>
                    <label class="grid gap-1 text-sm">
                        Note for production
                        <textarea v-model="form.notes" rows="2" class="w-full rounded-md border border-input bg-background px-2 py-1 text-sm"></textarea>
                    </label>
                </div>
                <div class="flex items-center gap-3">
                    <Button :disabled="form.processing || !form.isDirty" @click="save">Save</Button>
                    <span v-if="form.isDirty" class="text-sm text-amber-700">Unsaved changes</span>
                    <span class="text-sm text-muted-foreground">Remove lines that did not come in this delivery; they stay open on the PO.</span>
                </div>
            </template>

            <!-- production: confirm -->
            <template v-if="can.confirm">
                <p v-for="(e, i) in countErrors" :key="i" class="text-sm text-destructive">{{ e }}</p>
                <textarea
                    v-model="count.check_note"
                    rows="2"
                    placeholder="Remark (optional)"
                    class="w-full max-w-3xl rounded-md border border-input bg-background px-2 py-1 text-sm"
                ></textarea>
                <div class="flex flex-wrap items-center gap-3">
                    <Button variant="outline" @click="fillExpected">Everything as expected</Button>
                    <Button :disabled="count.processing || !allCounted" @click="confirmReceipt"><CheckCheck /> Confirm receipt</Button>
                    <span v-if="!allCounted" class="text-sm text-muted-foreground">Enter the counted quantity of every line (0 if nothing came).</span>
                </div>
            </template>
        </div>
    </AppLayout>
</template>
