<script setup lang="ts">
// "New custom request / RFQ / PO": goods or a service described in text (not an Inventory item).
// A request goes at once to the RFQ list as a custom RFQ; the vendor can be chosen there later.
import DecimalInput from '@/components/erp/DecimalInput.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { useForm } from '@inertiajs/vue3';
import { Plus, Trash2, X } from 'lucide-vue-next';
import { computed, watch } from 'vue';

const props = defineProps<{
    target: 'request' | 'rfq' | 'po';
    vendors: { id: number; name: string }[];
    currencies?: string[];
    vendorCurrencies?: Record<number, string>;
}>();
const emit = defineEmits<{ close: [] }>();

const isPo = props.target === 'po';
const title = { request: 'New custom request', rfq: 'New custom RFQ', po: 'New custom PO' }[props.target];
const blankLine = () => ({ description: '', quantity: '1', unit: '', unit_price: '', hsn_code: '' });
const form = useForm({
    kind: '' as '' | 'goods' | 'service',
    lines: [blankLine()],
    supplier_id: null as number | null,
    needed_by: '',
    note: '',
    currency_code: '',
});
watch(
    () => form.supplier_id,
    (id) => {
        if (isPo && id && props.vendorCurrencies?.[id]) form.currency_code = props.vendorCurrencies[id];
    },
);
const lineError = (i: number, f: string) => (form.errors as Record<string, string>)[`lines.${i}.${f}`];
const ready = computed(() => form.kind !== '' && form.lines.some((l) => l.description.trim() !== '') && (!isPo || form.supplier_id));

function submit() {
    form.transform((d) => ({
        ...d,
        lines: d.lines
            .filter((l) => l.description.trim() !== '')
            .map((l) => ({
                description: l.description,
                quantity: l.quantity || null,
                ...(isPo ? { unit_price: l.unit_price, hsn_code: l.hsn_code || null } : { unit: l.unit || null }),
            })),
    })).post(route('purchase.custom.store', props.target), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            emit('close');
        },
    });
}
</script>

<template>
    <form class="space-y-3 rounded-xl border-2 border-violet-300 bg-violet-50/60 p-4 dark:border-violet-800 dark:bg-violet-950/20" @submit.prevent="submit">
        <div class="flex items-center justify-between gap-2">
            <h3 class="font-semibold">{{ title }}</h3>
            <button type="button" title="Close" @click="emit('close')"><X class="size-4" /></button>
        </div>
        <p class="text-xs text-muted-foreground">
            For anything that is not an Inventory item: a service, tooling, equipment, … It does not go to the Production Deficit
            <template v-if="target === 'request'"> – it goes straight to the RFQ list as a custom RFQ.</template>
            <template v-else-if="target === 'rfq'">.</template>
            <template v-else>; goods are received without stock, a service is marked as done.</template>
        </p>

        <div class="flex flex-wrap items-center gap-4 text-sm">
            <span class="font-medium">What is it?</span>
            <label class="flex items-center gap-1.5"><input v-model="form.kind" type="radio" value="service" class="size-4" /> Service</label>
            <label class="flex items-center gap-1.5"><input v-model="form.kind" type="radio" value="goods" class="size-4" /> Goods</label>
            <InputError :message="form.errors.kind" />
        </div>

        <div class="space-y-2">
            <div
                v-for="(l, i) in form.lines"
                :key="i"
                :class="['grid items-end gap-2 rounded-lg border bg-background p-2', isPo ? 'md:grid-cols-[1fr_7rem_8rem_8rem_auto]' : 'md:grid-cols-[1fr_7rem_7rem_auto]']"
            >
                <label class="grid gap-0.5 text-xs text-muted-foreground">
                    Description
                    <textarea
                        v-model="l.description"
                        rows="2"
                        maxlength="1000"
                        :placeholder="form.kind === 'service' ? 'Describe the service: what, where, what is included…' : 'Describe what is to be bought: type, size, model…'"
                        class="w-full rounded-md border border-input bg-background px-2 py-1.5 text-sm text-foreground"
                    />
                    <InputError :message="lineError(i, 'description')" />
                </label>
                <label class="grid gap-0.5 text-xs text-muted-foreground">
                    Quantity
                    <DecimalInput number :decimals="4" v-model="l.quantity" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm text-foreground" />
                    <InputError :message="lineError(i, 'quantity')" />
                </label>
                <label v-if="!isPo" class="grid gap-0.5 text-xs text-muted-foreground">
                    Unit (optional)
                    <input v-model="l.unit" type="text" maxlength="20" placeholder="pcs, hours…" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm text-foreground" />
                </label>
                <label v-if="isPo" class="grid gap-0.5 text-xs text-muted-foreground">
                    HSN code
                    <input v-model="l.hsn_code" type="text" maxlength="20" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm text-foreground" />
                </label>
                <label v-if="isPo" class="grid gap-0.5 text-xs text-muted-foreground">
                    Unit price
                    <DecimalInput number :decimals="6" v-model="l.unit_price" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm text-foreground" />
                    <InputError :message="lineError(i, 'unit_price')" />
                </label>
                <Button type="button" size="sm" variant="ghost" title="Remove the line" :disabled="form.lines.length === 1" @click="form.lines.splice(i, 1)"><Trash2 /></Button>
            </div>
            <Button type="button" size="sm" variant="outline" @click="form.lines.push(blankLine())"><Plus /> Add line</Button>
            <InputError :message="form.errors.lines" />
        </div>

        <div class="grid gap-3 md:grid-cols-3">
            <div class="space-y-1">
                <label class="text-sm font-medium">Vendor {{ isPo ? '' : '(optional)' }}</label>
                <select v-model="form.supplier_id" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm">
                    <option :value="null">{{ isPo ? '— choose —' : '— choose later in the RFQ —' }}</option>
                    <option v-for="v in vendors" :key="v.id" :value="v.id">{{ v.name }}</option>
                </select>
                <InputError :message="form.errors.supplier_id" />
            </div>
            <div v-if="target !== 'rfq'" class="space-y-1">
                <label class="text-sm font-medium">{{ isPo ? 'Delivery by' : 'Needed by' }}</label>
                <input v-model="form.needed_by" type="date" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm" />
            </div>
            <div v-if="isPo" class="space-y-1">
                <label class="text-sm font-medium">Currency</label>
                <select v-model="form.currency_code" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm">
                    <option value="">vendor's currency</option>
                    <option v-for="c in currencies ?? []" :key="c" :value="c">{{ c }}</option>
                </select>
            </div>
        </div>
        <div class="space-y-1">
            <label class="text-sm font-medium">Note {{ target === 'request' ? '(what for, who needs it)' : '' }}</label>
            <input v-model="form.note" type="text" maxlength="2000" class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm" />
            <InputError :message="form.errors.note" />
        </div>
        <InputError :message="(form.errors as Record<string, string>).general" />
        <div class="flex flex-wrap gap-2">
            <Button type="submit" variant="secondary" :disabled="form.processing || !ready">
                {{ target === 'request' ? 'Save – send to the RFQ list' : target === 'rfq' ? 'Create custom RFQ' : 'Create custom PO (draft)' }}
            </Button>
            <Button type="button" variant="ghost" @click="emit('close')">Cancel</Button>
        </div>
    </form>
</template>
