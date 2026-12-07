<script setup lang="ts">
import DecimalInput from '@/components/erp/DecimalInput.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { selectClass, tableClass, tdClass, thClass } from '@/components/erp/ui';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import FinanceTabs from '@/layouts/finance/FinanceTabs.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

interface Currency {
    code: string;
    name: string;
    symbol: string;
    rate: string | null;
    valid_from: string | null;
}
const props = defineProps<{
    currencies: Currency[];
    history: { currency_code: string; rate: string; valid_from: string; created_at: string; user: string | null }[];
    finance?: boolean;
    storeUrl?: string;
}>();

const breadcrumbs = props.finance
    ? [
          { title: 'Finance', href: '/finance' },
          { title: 'Currency rates', href: '/finance/currency-rates' },
      ]
    : [{ title: 'Currency rates', href: '/admin/currency-rates' }];
const today = new Date().toISOString().slice(0, 10);
const form = useForm({ currency_code: props.currencies[0]?.code ?? '', rate: '', valid_from: today });
// the rate can be entered either way: "INR for 1 USD" or "USD for 1 INR" – it is stored as INR per 1 unit
const reverse = ref(false);
const storedRate = computed(() => {
    const v = Number(form.rate);
    if (!v || v <= 0) return null;
    return reverse.value ? 1 / v : v;
});
const submit = () =>
    form
        .transform((d) => ({ ...d, rate: storedRate.value === null ? d.rate : Number(storedRate.value.toFixed(6)) }))
        .post(props.storeUrl ?? route('admin.currency-rates.store'), { preserveScroll: true, onSuccess: () => form.reset('rate') });

// cross rates: 1 unit of the row currency = x of the column currency (through INR)
const inr = computed<Record<string, number | null>>(() => {
    const m: Record<string, number | null> = { INR: 1 };
    props.currencies.forEach((c) => (m[c.code] = c.rate === null ? null : Number(c.rate)));
    return m;
});
const codes = computed(() => ['INR', ...props.currencies.map((c) => c.code)]);
const cross = (from: string, to: string) => {
    const a = inr.value[from];
    const b = inr.value[to];
    if (!a || !b) return '–';
    const v = a / b;
    return v >= 100 ? v.toFixed(2) : v >= 1 ? v.toFixed(4) : v.toPrecision(4);
};
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '–');
const num = (v: string | null) => (v === null ? '–' : String(Number(v)));
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Currency rates" />
        <!-- in Finance: the tab bar stays at the top, full width, as on the other Finance pages -->
        <div v-if="finance" class="space-y-3 px-4 pt-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><FinanceTabs /></div>
        </div>
        <div :class="['max-w-4xl space-y-6 px-4', finance ? 'py-4' : 'py-6']">
            <Heading
                title="Currency rates"
                description="Rates for internal calculations (cost price, comparing offers): how many INR is 1 unit of the currency. Documents keep their own currency."
            />
            <FlashMessage v-if="!finance" />

            <div class="grid gap-3 sm:grid-cols-3">
                <div v-for="c in currencies" :key="c.code" class="rounded-lg border p-4">
                    <div class="text-sm text-muted-foreground">{{ c.name }}</div>
                    <div class="text-2xl font-semibold">1 {{ c.code }} = {{ num(c.rate) }} INR</div>
                    <div class="text-xs text-muted-foreground">valid from {{ date(c.valid_from) }}</div>
                </div>
            </div>

            <form class="grid gap-3 rounded-lg border p-4 sm:grid-cols-[1fr_1fr_1fr_auto]" @submit.prevent="submit">
                <div class="grid gap-1.5">
                    <Label>Currency</Label>
                    <select v-model="form.currency_code" :class="selectClass">
                        <option v-for="c in currencies" :key="c.code" :value="c.code">{{ c.code }} – {{ c.name }}</option>
                    </select>
                    <InputError :message="form.errors.currency_code" />
                </div>
                <div class="grid gap-1.5">
                    <Label class="flex items-center justify-between gap-2">
                        <span>{{ reverse ? `${form.currency_code} for 1 INR` : `INR for 1 ${form.currency_code}` }}</span>
                        <button type="button" class="text-xs font-normal text-primary hover:underline" @click="reverse = !reverse">⇄ other way</button>
                    </Label>
                    <DecimalInput number :decimals="6" class="flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm" v-model="form.rate" required />
                    <p v-if="reverse && storedRate" class="text-xs text-muted-foreground">= {{ storedRate.toFixed(4) }} INR for 1 {{ form.currency_code }}</p>
                    <InputError :message="form.errors.rate" />
                </div>
                <div class="grid gap-1.5">
                    <Label>Valid from</Label>
                    <Input v-model="form.valid_from" type="date" required />
                    <InputError :message="form.errors.valid_from" />
                </div>
                <div class="flex items-end"><Button type="submit" :disabled="form.processing">Add rate</Button></div>
            </form>

            <div class="overflow-x-auto rounded-lg border">
                <div class="border-b bg-muted/50 px-3 py-2 text-sm font-medium">Conversion both ways (1 unit of the row = … of the column)</div>
                <table :class="tableClass">
                    <thead>
                        <tr>
                            <th :class="thClass"></th>
                            <th v-for="c in codes" :key="c" :class="[thClass, 'text-right']">{{ c }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in codes" :key="r">
                            <td :class="[tdClass, 'font-medium']">1 {{ r }}</td>
                            <td v-for="c in codes" :key="c" :class="[tdClass, 'text-right tabular-nums', r === c ? 'text-muted-foreground' : '']">{{ r === c ? '1' : cross(r, c) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="overflow-x-auto rounded-lg border">
                <table :class="tableClass">
                    <thead>
                        <tr>
                            <th :class="thClass">Currency</th>
                            <th :class="[thClass, 'text-right']">INR</th>
                            <th :class="thClass">Valid from</th>
                            <th :class="thClass">Entered</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(h, i) in history" :key="i">
                            <td :class="tdClass">{{ h.currency_code }}</td>
                            <td :class="[tdClass, 'text-right']">{{ num(h.rate) }}</td>
                            <td :class="tdClass">{{ date(h.valid_from) }}</td>
                            <td :class="[tdClass, 'text-muted-foreground']">{{ date(h.created_at) }} · {{ h.user }}</td>
                        </tr>
                        <tr v-if="!history.length">
                            <td :class="[tdClass, 'text-muted-foreground']" colspan="4">No rates yet.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
