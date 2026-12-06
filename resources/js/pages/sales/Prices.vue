<script setup lang="ts">
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { sendJson } from '@/lib/api';
import { Head, router, useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, Check, ImageOff, LoaderCircle, Plus, Save, Search, X } from 'lucide-vue-next';
import { reactive, ref, watch } from 'vue';

interface Row {
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    status: string;
    category: string | null;
    price: string | null;
    currency_code: string | null;
    updated_at: string | null;
    updated_by: string | null;
    thumb: string | null;
}

const props = defineProps<{
    rows: Row[];
    filters: { q: string; missing: boolean };
    categories: { id: number; name: string; price_percent: string; is_active: boolean; customers: number }[];
    currencies: string[];
    canEdit: boolean;
}>();

const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: 'Price list', href: '/sales/prices' },
];
const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('sales.prices.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});

// --- list prices edited in the row ---
const edit = reactive<Record<string, { price: string; currency: string }>>({});
watch(
    () => props.rows,
    (rows) => rows.forEach((r) => (edit[r.uuid] = { price: r.price ?? '', currency: r.currency_code ?? 'INR' })),
    { immediate: true },
);
const saving = ref<string | null>(null);
const saved = ref<string | null>(null);
const errors = reactive<Record<string, string>>({});
const changed = (r: Row) => edit[r.uuid].price !== (r.price ?? '') || (edit[r.uuid].price !== '' && edit[r.uuid].currency !== (r.currency_code ?? 'INR'));
async function save(r: Row) {
    if (!changed(r)) return;
    saving.value = r.uuid;
    delete errors[r.uuid];
    try {
        await sendJson('PUT', route('sales.prices.save', r.uuid), { price: edit[r.uuid].price === '' ? null : edit[r.uuid].price, currency_code: edit[r.uuid].currency });
        r.price = edit[r.uuid].price === '' ? null : edit[r.uuid].price;
        r.currency_code = edit[r.uuid].currency;
        saved.value = r.uuid;
        setTimeout(() => (saved.value === r.uuid ? (saved.value = null) : null), 1500);
    } catch (e) {
        errors[r.uuid] = (e as Error).message;
    } finally {
        saving.value = null;
    }
}

// --- customer categories ---
const catForm = useForm({
    categories: props.categories.map((c) => ({ id: c.id as number | null, name: c.name, price_percent: String(Number(c.price_percent)), is_active: c.is_active })),
});
function move(i: number, d: -1 | 1) {
    const j = i + d;
    if (j < 0 || j >= catForm.categories.length) return;
    [catForm.categories[i], catForm.categories[j]] = [catForm.categories[j], catForm.categories[i]];
}
const saveCategories = () => catForm.put(route('sales.categories.save'), { preserveScroll: true });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Price list" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>

            <div class="grid gap-4 xl:grid-cols-[1fr_380px]">
                <div class="space-y-3">
                    <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                        <div class="relative min-w-48 flex-1 basis-56">
                            <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                            <input v-model="filters.q" type="search" placeholder="Search product…" class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm" />
                        </div>
                        <label class="flex items-center gap-2 text-sm"><input v-model="filters.missing" type="checkbox" class="size-4" /> Without price only</label>
                    </div>
                    <div class="overflow-x-auto rounded-xl border">
                        <table class="w-full text-left text-sm">
                            <thead class="bg-muted">
                                <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                    <th class="w-12 px-2 py-2">Photo</th>
                                    <th class="px-3 py-2">Product</th>
                                    <th class="px-3 py-2">Category</th>
                                    <th class="w-64 px-3 py-2 text-right">List price</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="r in rows" :key="r.uuid" class="border-b">
                                    <td class="px-2 py-1">
                                        <img v-if="r.thumb" :src="r.thumb" alt="" loading="lazy" class="size-9 rounded border object-cover" />
                                        <div v-else class="flex size-9 items-center justify-center rounded border bg-muted"><ImageOff class="size-4 text-muted-foreground" /></div>
                                    </td>
                                    <td class="px-3 py-1.5">
                                        <div class="font-medium">{{ r.name }}</div>
                                        <div class="text-xs text-muted-foreground"><span class="font-mono">{{ r.code }}</span> · {{ r.part_number }}<CopyText :text="r.part_number" /></div>
                                    </td>
                                    <td class="px-3 py-1.5 text-muted-foreground">{{ r.category }}</td>
                                    <td class="px-3 py-1.5">
                                        <div class="flex items-center justify-end gap-1">
                                            <input
                                                v-model="edit[r.uuid].price"
                                                type="number"
                                                min="0"
                                                step="any"
                                                :disabled="!canEdit"
                                                placeholder="—"
                                                class="h-8 w-28 rounded border border-input bg-background px-2 text-right"
                                                @keydown.enter.prevent="save(r)"
                                            />
                                            <select v-model="edit[r.uuid].currency" :disabled="!canEdit" class="h-8 rounded border border-input bg-background px-1 text-sm">
                                                <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
                                            </select>
                                            <button
                                                v-if="canEdit"
                                                type="button"
                                                :disabled="!changed(r) || saving === r.uuid"
                                                :class="['rounded p-1', changed(r) ? 'bg-primary text-primary-foreground' : 'text-muted-foreground/40']"
                                                title="Save (Enter)"
                                                @click="save(r)"
                                            >
                                                <LoaderCircle v-if="saving === r.uuid" class="size-4 animate-spin" />
                                                <Check v-else-if="saved === r.uuid" class="size-4" />
                                                <Save v-else class="size-4" />
                                            </button>
                                        </div>
                                        <p v-if="errors[r.uuid]" class="text-right text-xs text-red-600">{{ errors[r.uuid] }}</p>
                                    </td>
                                </tr>
                                <tr v-if="!rows.length">
                                    <td colspan="4" class="px-3 py-8 text-center text-muted-foreground">No products with "Enable Assembly".</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <section class="h-fit space-y-3 rounded-xl border p-4">
                    <h3 class="font-semibold">Customer categories</h3>
                    <p class="text-sm text-muted-foreground">
                        Suggested price in a sales order = list price × % of the customer's category (the same % for all products). The price can be changed in
                        the order.
                    </p>
                    <div v-for="(c, i) in catForm.categories" :key="i" class="flex items-center gap-2">
                        <input v-model="c.name" :disabled="!canEdit" class="h-8 flex-1 rounded border border-input bg-background px-2 text-sm" required />
                        <input v-model="c.price_percent" :disabled="!canEdit" type="number" min="0" step="any" class="h-8 w-20 rounded border border-input bg-background px-2 text-right text-sm" />
                        <span class="text-sm">%</span>
                        <template v-if="canEdit">
                            <label class="flex items-center gap-1 text-xs"><input v-model="c.is_active" type="checkbox" class="size-3.5" /> active</label>
                            <button type="button" class="text-muted-foreground" @click="move(i, -1)"><ArrowUp class="size-4" /></button>
                            <button type="button" class="text-muted-foreground" @click="move(i, 1)"><ArrowDown class="size-4" /></button>
                            <button type="button" class="text-muted-foreground hover:text-red-600" title="Remove (used categories are only deactivated)" @click="catForm.categories.splice(i, 1)">
                                <X class="size-4" />
                            </button>
                        </template>
                    </div>
                    <InputError :message="Object.values(catForm.errors)[0]" />
                    <div v-if="canEdit" class="flex gap-2">
                        <Button variant="outline" size="sm" @click="catForm.categories.push({ id: null, name: '', price_percent: '100', is_active: true })"><Plus /> Category</Button>
                        <Button size="sm" :disabled="catForm.processing" @click="saveCategories">Save categories</Button>
                    </div>
                </section>
            </div>
        </div>
    </AppLayout>
</template>
