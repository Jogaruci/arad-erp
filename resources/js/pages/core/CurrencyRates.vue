<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { selectClass, tableClass, tdClass, thClass } from '@/components/erp/ui';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';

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
}>();

const breadcrumbs = [{ title: 'Currency rates', href: '/admin/currency-rates' }];
const today = new Date().toISOString().slice(0, 10);
const form = useForm({ currency_code: props.currencies[0]?.code ?? '', rate: '', valid_from: today });
const submit = () => form.post(route('admin.currency-rates.store'), { preserveScroll: true, onSuccess: () => form.reset('rate') });
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '–');
const num = (v: string | null) => (v === null ? '–' : String(Number(v)));
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Currency rates" />
        <div class="max-w-4xl space-y-6 px-4 py-6">
            <Heading
                title="Currency rates"
                description="Rates for internal calculations (cost price, comparing offers): how many INR is 1 unit of the currency. Documents keep their own currency."
            />
            <FlashMessage />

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
                    <Label>INR for 1 {{ form.currency_code }}</Label>
                    <Input v-model="form.rate" type="number" step="0.000001" min="0" required />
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
