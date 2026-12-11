<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { fieldClass, selectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import CategoryPicker from '@/components/purchase/CategoryPicker.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import PurchaseTabs from '@/layouts/purchase/PurchaseTabs.vue';
import type { CategoryOption } from '@/lib/categories';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Plus, Search, Star, X } from 'lucide-vue-next';
import { nextTick, onMounted, reactive, ref, watch } from 'vue';

interface Contact {
    name: string;
    role: string | null;
    email: string | null;
    phone: string | null;
    is_primary: boolean;
}
interface Vendor {
    id: number;
    version: number;
    name: string;
    code: string | null;
    country: string;
    address: string | null;
    city: string | null;
    state: string | null;
    postal_code: string | null;
    tax_id: string | null;
    currency_code: string | null;
    payment_terms: string | null;
    shipping_mode: string | null;
    freight_by: string | null;
    lead_time_days: number | null;
    website: string | null;
    email: string | null;
    phone: string | null;
    notes: string | null;
    is_active: boolean;
    items: number;
    orders: number;
    contacts: Contact[];
    categories: number[]; // categories of products this vendor supplies
}

const props = defineProps<{
    vendors: Vendor[];
    currencies: string[];
    filters: { q: string; inactive: boolean; category: number | null };
    categories: CategoryOption[];
    // "Create vendor" from a custom RFQ: after saving, back to that RFQ with the vendor chosen
    forRfq: { uuid: string; number: string } | null;
}>();
const { can } = usePermissions();

const breadcrumbs = [
    { title: 'Purchase', href: '/purchase' },
    { title: 'Vendors', href: '/purchase/vendors' },
];
const COUNTRIES: [string, string][] = [
    ['IN', 'India'], ['CN', 'China'], ['HK', 'Hong Kong'], ['TW', 'Taiwan'], ['US', 'USA'], ['DE', 'Germany'], ['PL', 'Poland'], ['GB', 'United Kingdom'],
    ['SG', 'Singapore'], ['JP', 'Japan'], ['KR', 'South Korea'], ['MY', 'Malaysia'], ['TH', 'Thailand'], ['VN', 'Vietnam'], ['AE', 'UAE'],
    ['NL', 'Netherlands'], ['FR', 'France'], ['IT', 'Italy'], ['CH', 'Switzerland'], ['CZ', 'Czechia'], ['IL', 'Israel'], ['CA', 'Canada'], ['AU', 'Australia'],
];

const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('purchase.vendors.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});

const blank = () => ({
    name: '', code: '', country: 'IN', address: '', city: '', state: '', postal_code: '', tax_id: '', currency_code: 'INR', payment_terms: '',
    shipping_mode: '', freight_by: '', lead_time_days: null as number | null, website: '', email: '', phone: '', notes: '', is_active: true,
    contacts: [] as Contact[], categories: [] as number[], version: 0,
});
const selectedId = ref<number | null>(null);
const mode = ref<'none' | 'new' | 'edit'>('none');
const form = useForm(blank());

function edit(v: Vendor) {
    selectedId.value = v.id;
    mode.value = 'edit';
    form.clearErrors();
    const data = blank();
    for (const k of Object.keys(data) as (keyof ReturnType<typeof blank>)[]) {
        // eslint-disable-next-line @typescript-eslint/no-explicit-any
        (data as any)[k] = k === 'contacts' ? v.contacts.map((c) => ({ ...c })) : k === 'categories' ? [...(v.categories ?? [])] : ((v as any)[k] ?? (data as any)[k]);
    }
    form.defaults(data);
    form.reset();
}
// below 2xl the form is above the list: bring it into view
const formEl = ref<HTMLFormElement | null>(null);
function showForm() {
    if (window.innerWidth >= 1536) return;
    nextTick(() => formEl.value?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
}
function create() {
    selectedId.value = null;
    mode.value = 'new';
    form.clearErrors();
    form.defaults(blank());
    form.reset();
}
function submit() {
    const opts = { preserveScroll: true, onSuccess: () => (mode.value === 'new' ? (mode.value = 'none') : undefined) };
    if (mode.value === 'new') {
        form.transform((d) => ({ ...d, for_rfq: props.forRfq?.uuid ?? null })).post(route('purchase.vendors.store'), opts);
        form.transform((d) => d);
    }
    else if (selectedId.value) form.put(route('purchase.vendors.update', selectedId.value), opts);
}
onMounted(() => {
    if (props.forRfq && can('purchase.vendor.manage')) {
        create();
        showForm();
    }
});
// keep the edited vendor in sync after saving (new version)
watch(
    () => props.vendors,
    (list) => {
        const v = list.find((x) => x.id === selectedId.value);
        if (v && mode.value === 'edit' && v.version !== form.version) edit(v);
    },
);

function addContact() {
    form.contacts.push({ name: '', role: '', email: '', phone: '', is_primary: form.contacts.length === 0 });
}
function setPrimary(i: number) {
    form.contacts.forEach((c, j) => (c.is_primary = i === j));
}
const err = (k: string) => (form.errors as Record<string, string>)[k];
const country = (code: string) => COUNTRIES.find((c) => c[0] === code)?.[1] ?? code;
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Vendors" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><PurchaseTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input v-model="filters.q" type="search" placeholder="Search vendor, code, email…" class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm" />
                </div>
                <select v-model="filters.category" :class="[selectClass, 'h-9 max-w-xs']" title="Vendors of a category">
                    <option :value="null">All categories</option>
                    <option v-for="c in categories" :key="c.id" :value="c.id">{{ '\u00a0\u00a0'.repeat(c.depth - 1) }}{{ c.depth === 1 ? `${c.name} (${c.section})` : c.name }}</option>
                </select>
                <label class="flex items-center gap-2 text-sm"><input v-model="filters.inactive" type="checkbox" class="size-4" /> Inactive too</label>
                <Button v-if="can('purchase.vendor.manage')" size="sm" variant="secondary" @click="create(); showForm()"><Plus /> New vendor</Button>
            </div>

            <div :class="['grid gap-4', mode !== 'none' ? '2xl:grid-cols-[minmax(0,1fr)_560px]' : '']">
                <div class="min-w-0 overflow-x-auto rounded-xl border">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-muted">
                            <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                <th class="px-3 py-2">Vendor</th>
                                <th class="px-3 py-2">Country</th>
                                <th class="px-3 py-2">Currency</th>
                                <th class="px-3 py-2">Contact</th>
                                <th class="px-3 py-2 text-right">Items</th>
                                <th class="px-3 py-2 text-right">POs</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="v in vendors"
                                :key="v.id"
                                :class="['cursor-pointer border-b hover:bg-muted/40', v.id === selectedId ? '!bg-accent' : '', v.is_active ? '' : 'text-muted-foreground']"
                                @click="edit(v); showForm()"
                            >
                                <td class="min-w-48 px-3 py-1.5 font-medium">{{ v.name }} <span class="text-xs font-normal text-muted-foreground">{{ v.code }}</span></td>
                                <td class="px-3 py-1.5">{{ country(v.country) }}</td>
                                <td class="px-3 py-1.5">{{ v.currency_code }}</td>
                                <td class="px-3 py-1.5 text-xs">
                                    <template v-if="v.contacts[0]">{{ v.contacts[0].name }} · {{ v.contacts[0].email }}</template>
                                    <template v-else>{{ v.email }}</template>
                                </td>
                                <td class="px-3 py-1.5 text-right">{{ v.items }}</td>
                                <td class="px-3 py-1.5 text-right">{{ v.orders }}</td>
                            </tr>
                            <tr v-if="!vendors.length">
                                <td colspan="6" class="px-3 py-8 text-center text-muted-foreground">No vendors yet.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <form v-if="mode !== 'none'" ref="formEl" class="order-first min-w-0 space-y-4 rounded-xl border p-4 2xl:order-none" @submit.prevent="submit">
                    <div class="flex items-center justify-between">
                        <h3 class="font-semibold">{{ mode === 'new' ? 'New vendor' : form.name }}</h3>
                        <span v-if="mode === 'new' && forRfq" class="rounded bg-violet-100 px-2 py-0.5 text-xs text-violet-800">
                            after saving: back to {{ forRfq.number }} with this vendor
                        </span>
                        <button type="button" @click="mode = 'none'"><X class="size-4" /></button>
                    </div>
                    <fieldset :disabled="!can('purchase.vendor.manage')" class="space-y-4">
                        <div class="grid gap-3 sm:grid-cols-[2fr_1fr]">
                            <div class="grid gap-1"><Label>Name</Label><input v-model="form.name" :class="[fieldClass, 'h-9']" required /><InputError :message="err('name')" /></div>
                            <div class="grid gap-1"><Label>Code</Label><input v-model="form.code" :class="[fieldClass, 'h-9']" /></div>
                        </div>
                        <div class="grid gap-1">
                            <Label>Address</Label>
                            <textarea v-model="form.address" rows="2" :class="fieldClass"></textarea>
                        </div>
                        <div class="grid gap-3 sm:grid-cols-3">
                            <div class="grid gap-1"><Label>City</Label><input v-model="form.city" :class="[fieldClass, 'h-9']" /></div>
                            <div class="grid gap-1"><Label>State / region</Label><input v-model="form.state" :class="[fieldClass, 'h-9']" /></div>
                            <div class="grid gap-1"><Label>Postal code</Label><input v-model="form.postal_code" :class="[fieldClass, 'h-9']" /></div>
                        </div>
                        <div class="grid gap-3 sm:grid-cols-3">
                            <div class="grid gap-1">
                                <Label>Country</Label>
                                <select v-model="form.country" :class="[selectClass, 'h-9']">
                                    <option v-for="c in COUNTRIES" :key="c[0]" :value="c[0]">{{ c[1] }}</option>
                                    <option v-if="!COUNTRIES.some((c) => c[0] === form.country)" :value="form.country">{{ form.country }}</option>
                                </select>
                                <InputError :message="err('country')" />
                            </div>
                            <div class="grid gap-1"><Label>GSTIN / VAT / Tax ID</Label><input v-model="form.tax_id" :class="[fieldClass, 'h-9']" /></div>
                            <div class="grid gap-1">
                                <Label>Currency</Label>
                                <select v-model="form.currency_code" :class="[selectClass, 'h-9']">
                                    <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
                                </select>
                            </div>
                        </div>
                        <div class="grid gap-3 sm:grid-cols-3">
                            <div class="grid gap-1"><Label>Shipping mode</Label><input v-model="form.shipping_mode" placeholder="FEDEX, DHL…" :class="[fieldClass, 'h-9']" /></div>
                            <div class="grid gap-1"><Label>Freight by</Label><input v-model="form.freight_by" placeholder="who pays" :class="[fieldClass, 'h-9']" /></div>
                            <div class="grid gap-1"><Label>Lead time (days)</Label><input v-model="form.lead_time_days" type="number" min="0" :class="[fieldClass, 'h-9']" /></div>
                        </div>
                        <div class="grid gap-1"><Label>Payment terms</Label><textarea v-model="form.payment_terms" rows="2" :class="fieldClass"></textarea></div>
                        <div class="grid gap-3 sm:grid-cols-3">
                            <div class="grid gap-1"><Label>Email</Label><input v-model="form.email" type="email" :class="[fieldClass, 'h-9']" /><InputError :message="err('email')" /></div>
                            <div class="grid gap-1"><Label>Phone</Label><input v-model="form.phone" :class="[fieldClass, 'h-9']" /></div>
                            <div class="grid gap-1"><Label>Website</Label><input v-model="form.website" :class="[fieldClass, 'h-9']" /></div>
                        </div>

                        <div class="space-y-2">
                            <div class="flex items-center justify-between">
                                <Label>Contacts</Label>
                                <Button type="button" size="sm" variant="outline" @click="addContact"><Plus /> Contact</Button>
                            </div>
                            <div v-for="(c, i) in form.contacts" :key="i" class="grid items-center gap-2 rounded-lg border p-2 sm:grid-cols-[auto_1fr_1fr_1fr_1fr_auto]">
                                <button type="button" :title="c.is_primary ? 'Main contact (ATTN on documents)' : 'Make main contact'" @click="setPrimary(i)">
                                    <Star :class="['size-4', c.is_primary ? 'fill-amber-400 text-amber-500' : 'text-muted-foreground/40']" />
                                </button>
                                <input v-model="c.name" placeholder="Name" class="h-8 rounded border border-input bg-background px-2 text-sm" required />
                                <input v-model="c.role" placeholder="Role" class="h-8 rounded border border-input bg-background px-2 text-sm" />
                                <input v-model="c.email" type="email" placeholder="Email" class="h-8 rounded border border-input bg-background px-2 text-sm" />
                                <input v-model="c.phone" placeholder="Phone" class="h-8 rounded border border-input bg-background px-2 text-sm" />
                                <button type="button" class="text-muted-foreground hover:text-red-600" @click="form.contacts.splice(i, 1)"><X class="size-4" /></button>
                                <InputError class="sm:col-span-6" :message="err(`contacts.${i}.name`) || err(`contacts.${i}.email`)" />
                            </div>
                        </div>

                        <div class="grid gap-1">
                            <Label>Categories of products supplied</Label>
                            <CategoryPicker v-model="form.categories" :categories="categories" />
                            <span class="text-xs text-muted-foreground">Used in Production deficit to show the vendors of an item's category.</span>
                        </div>

                        <div class="grid gap-1"><Label>Notes</Label><textarea v-model="form.notes" rows="2" :class="fieldClass"></textarea></div>
                        <label class="flex items-center gap-2 text-sm"><input v-model="form.is_active" type="checkbox" class="size-4" /> Active</label>
                        <InputError :message="err('general')" />
                        <Button v-if="can('purchase.vendor.manage')" type="submit" :disabled="form.processing">Save</Button>
                    </fieldset>
                </form>
            </div>
        </div>
    </AppLayout>
</template>
