<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { fieldClass, selectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Eye, Plus, Search, Star, X } from 'lucide-vue-next';
import { nextTick, reactive, ref, watch } from 'vue';

interface Contact {
    name: string;
    role: string | null;
    email: string | null;
    phone: string | null;
    is_primary: boolean;
}
interface Address {
    id: number | null;
    label: string;
    address: string;
    city: string | null;
    state: string | null;
    postal_code: string | null;
    country: string | null;
    gstin: string | null;
    contact: string | null;
    phone: string | null;
    is_default: boolean;
}
interface Vendor {
    id: number;
    version: number;
    name: string;
    code: string | null;
    category_id: number | null;
    category: string | null;
    gstin: string | null;
    country: string;
    state: string | null;
    address: string | null;
    city: string | null;
    postal_code: string | null;
    email: string | null;
    phone: string | null;
    website: string | null;
    currency_code: string | null;
    payment_terms: string | null;
    notes: string | null;
    is_active: boolean;
    owner_id: number | null; // salesperson who handles the customer
    owner: string | null;
    orders: number;
    contacts: Contact[];
    addresses: Address[];
}

const props = defineProps<{
    customers: Vendor[];
    currencies: string[];
    categories: { id: number; name: string; price_percent: string }[];
    filters: { q: string; category: number | null; inactive: boolean; owner: string };
    salespeople: { id: number; name: string }[];
    canOwner: boolean;
}>();
const { can } = usePermissions();

const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: 'Customers', href: '/sales/customers' },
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
    timer = setTimeout(() => router.get(route('sales.customers.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});

const blank = () => ({
    name: '', code: '', category_id: null as number | null, gstin: '', country: 'IN', state: '', address: '', city: '', postal_code: '',
    email: '', phone: '', website: '', currency_code: 'INR', payment_terms: '', notes: '', is_active: true, owner_id: null as number | null,
    contacts: [] as Contact[], addresses: [] as Address[], version: 0,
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
        (data as any)[k] =
            k === 'contacts' ? v.contacts.map((c) => ({ ...c })) : k === 'addresses' ? v.addresses.map((a) => ({ ...a })) : ((v as any)[k] ?? (data as any)[k]);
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
    if (mode.value === 'new') form.post(route('sales.customers.store'), opts);
    else if (selectedId.value) form.put(route('sales.customers.update', selectedId.value), opts);
}
// keep the edited vendor in sync after saving (new version)
watch(
    () => props.customers,
    (list) => {
        const v = list.find((x) => x.id === selectedId.value);
        if (v && mode.value === 'edit' && v.version !== form.version) edit(v);
    },
);

function addContact() {
    form.contacts.push({ name: '', role: '', email: '', phone: '', is_primary: form.contacts.length === 0 });
}
function addAddress() {
    form.addresses.push({ id: null, label: '', address: '', city: '', state: '', postal_code: '', country: 'IN', gstin: '', contact: '', phone: '', is_default: form.addresses.length === 0 });
}
function setDefault(i: number) {
    form.addresses.forEach((a, j) => (a.is_default = i === j));
}
function setPrimary(i: number) {
    form.contacts.forEach((c, j) => (c.is_primary = i === j));
}
const err = (k: string) => (form.errors as Record<string, string>)[k];
const country = (code: string) => COUNTRIES.find((c) => c[0] === code)?.[1] ?? code;
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Customers" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input v-model="filters.q" type="search" placeholder="Search customer, code, GSTIN, city, email…" class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm" />
                </div>
                <label class="flex items-center gap-2 text-sm"><input v-model="filters.inactive" type="checkbox" class="size-4" /> Inactive too</label>
                <select v-model="filters.category" class="h-9 rounded-md border border-input bg-background px-2 text-sm">
                    <option :value="null">Category</option>
                    <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
                </select>
                <select v-model="filters.owner" class="h-9 rounded-md border border-input bg-background px-2 text-sm">
                    <option value="">Salesperson</option>
                    <option value="-1">— nobody —</option>
                    <option v-for="u in salespeople" :key="u.id" :value="String(u.id)">{{ u.name }}</option>
                </select>
                <Button v-if="can('sales.customer.manage')" size="sm" variant="secondary" @click="create(); showForm()"><Plus /> New customer</Button>
            </div>

            <div :class="['grid gap-4', mode !== 'none' ? '2xl:grid-cols-[minmax(0,1fr)_560px]' : '']">
                <div class="min-w-0 overflow-x-auto rounded-xl border">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-muted">
                            <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                <th class="px-3 py-2">Customer</th>
                                <th class="px-3 py-2">Category</th>
                                <th class="px-3 py-2">Salesperson</th>
                                <th class="px-3 py-2">City / state</th>
                                <th class="px-3 py-2">Contact</th>
                                <th class="px-3 py-2 text-right">Orders</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="v in customers"
                                :key="v.id"
                                :class="['cursor-pointer border-b hover:bg-muted/40', v.id === selectedId ? '!bg-accent' : '', v.is_active ? '' : 'text-muted-foreground']"
                                @click="edit(v); showForm()"
                            >
                                <td class="min-w-48 px-3 py-1.5 font-medium">
                                    <Link :href="route('sales.customers.show', v.id)" class="mr-1 inline-flex align-middle text-muted-foreground hover:text-primary" title="Overview (360°)" @click.stop><Eye class="size-4" /></Link>
                                    {{ v.name }} <span class="text-xs font-normal text-muted-foreground">{{ v.code }}</span>
                                </td>
                                <td class="px-3 py-1.5">{{ v.category }}</td>
                                <td class="px-3 py-1.5 text-xs">{{ v.owner ?? '' }}</td>
                                <td class="px-3 py-1.5">{{ v.city }}<span v-if="v.state">, {{ v.state }}</span> <span class="text-xs text-muted-foreground">{{ v.country }}</span></td>
                                <td class="px-3 py-1.5 text-xs">
                                    <template v-if="v.contacts[0]">{{ v.contacts[0].name }} · {{ v.contacts[0].email }}</template>
                                    <template v-else>{{ v.email }}</template>
                                </td>
                                <td class="px-3 py-1.5 text-right">{{ v.orders }}</td>
                            </tr>
                            <tr v-if="!customers.length">
                                <td colspan="6" class="px-3 py-8 text-center text-muted-foreground">No customers yet.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <form v-if="mode !== 'none'" ref="formEl" class="order-first min-w-0 space-y-4 rounded-xl border p-4 2xl:order-none" @submit.prevent="submit">
                    <div class="flex items-center justify-between">
                        <h3 class="font-semibold">{{ mode === 'new' ? 'New customer' : form.name }}</h3>
                        <button type="button" @click="mode = 'none'"><X class="size-4" /></button>
                    </div>
                    <fieldset :disabled="!can('sales.customer.manage')" class="space-y-4">
                        <div class="grid gap-3 sm:grid-cols-[2fr_1fr]">
                            <div class="grid gap-1"><Label>Name</Label><input v-model="form.name" :class="[fieldClass, 'h-9']" required /><InputError :message="err('name')" /></div>
                            <div class="grid gap-1"><Label>Code</Label><input v-model="form.code" :class="[fieldClass, 'h-9']" /></div>
                        </div>
                        <div class="grid gap-1">
                            <Label>Billing address</Label>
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
                            <div class="grid gap-1"><Label>GSTIN</Label><input v-model="form.gstin" :class="[fieldClass, 'h-9']" /></div>
                            <div class="grid gap-1">
                                <Label>Currency</Label>
                                <select v-model="form.currency_code" :class="[selectClass, 'h-9']">
                                    <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
                                </select>
                            </div>
                        </div>
                        <div class="grid gap-1">
                            <Label>Category (suggested price % of the list price)</Label>
                            <select v-model="form.category_id" :class="[selectClass, 'h-9']">
                                <option :value="null">—</option>
                                <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }} ({{ Number(c.price_percent) }} %)</option>
                            </select>
                        </div>
                        <div class="grid gap-1">
                            <Label>Salesperson (handles this customer)</Label>
                            <select v-model="form.owner_id" :class="[selectClass, 'h-9']" :disabled="!canOwner">
                                <option :value="null">— nobody —</option>
                                <option v-for="u in salespeople" :key="u.id" :value="u.id">{{ u.name }}</option>
                            </select>
                            <span class="text-xs text-muted-foreground">
                                New enquiries of this customer are offered to this person.<template v-if="!canOwner"> Only the sales manager can change it.</template>
                            </span>
                        </div>
                        <div class="grid gap-1"><Label>Payment terms</Label><textarea v-model="form.payment_terms" rows="2" :class="fieldClass"></textarea></div>
                        <div class="grid gap-3 sm:grid-cols-3">
                            <div class="grid gap-1"><Label>Email</Label><input v-model="form.email" type="email" :class="[fieldClass, 'h-9']" /><InputError :message="err('email')" /></div>
                            <div class="grid gap-1"><Label>Phone</Label><input v-model="form.phone" :class="[fieldClass, 'h-9']" /></div>
                            <div class="grid gap-1"><Label>Website</Label><input v-model="form.website" :class="[fieldClass, 'h-9']" /></div>
                        </div>

                        <div class="space-y-2">
                            <div class="flex items-center justify-between">
                                <Label>Delivery addresses</Label>
                                <Button type="button" size="sm" variant="outline" @click="addAddress"><Plus /> Address</Button>
                            </div>
                            <div v-for="(a, i) in form.addresses" :key="i" class="space-y-2 rounded-lg border p-2">
                                <div class="flex items-center gap-2">
                                    <button type="button" :title="a.is_default ? 'Default delivery address' : 'Make default'" @click="setDefault(i)">
                                        <Star :class="['size-4', a.is_default ? 'fill-amber-400 text-amber-500' : 'text-muted-foreground/40']" />
                                    </button>
                                    <input v-model="a.label" placeholder="Name, e.g. Main warehouse" class="h-8 flex-1 rounded border border-input bg-background px-2 text-sm" required />
                                    <button type="button" class="text-muted-foreground hover:text-red-600" @click="form.addresses.splice(i, 1)"><X class="size-4" /></button>
                                </div>
                                <textarea v-model="a.address" rows="2" placeholder="Address" class="w-full rounded border border-input bg-background px-2 py-1 text-sm" required></textarea>
                                <div class="grid gap-2 sm:grid-cols-3">
                                    <input v-model="a.city" placeholder="City" class="h-8 rounded border border-input bg-background px-2 text-sm" />
                                    <input v-model="a.state" placeholder="State" class="h-8 rounded border border-input bg-background px-2 text-sm" />
                                    <input v-model="a.postal_code" placeholder="PIN / postal code" class="h-8 rounded border border-input bg-background px-2 text-sm" />
                                    <input v-model="a.gstin" placeholder="GSTIN (if other)" class="h-8 rounded border border-input bg-background px-2 text-sm" />
                                    <input v-model="a.contact" placeholder="Contact person" class="h-8 rounded border border-input bg-background px-2 text-sm" />
                                    <input v-model="a.phone" placeholder="Phone" class="h-8 rounded border border-input bg-background px-2 text-sm" />
                                </div>
                                <InputError :message="err(`addresses.${i}.label`) || err(`addresses.${i}.address`)" />
                            </div>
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

                        <div class="grid gap-1"><Label>Notes</Label><textarea v-model="form.notes" rows="2" :class="fieldClass"></textarea></div>
                        <label class="flex items-center gap-2 text-sm"><input v-model="form.is_active" type="checkbox" class="size-4" /> Active</label>
                        <InputError :message="err('general')" />
                        <Button v-if="can('sales.customer.manage')" type="submit" :disabled="form.processing">Save</Button>
                    </fieldset>
                </form>
            </div>
        </div>
    </AppLayout>
</template>
