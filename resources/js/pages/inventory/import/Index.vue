<script setup lang="ts">
import { tableClass, tdClass, thClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import SettingsLayout from '@/layouts/inventory/SettingsLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { FileUp } from 'lucide-vue-next';

interface Batch {
    id: number;
    kind: 'initial' | 'correction';
    status: string;
    files: Record<string, { name: string }>;
    stats: Record<string, unknown>;
    created_at: string;
    finished_at: string | null;
    user: string | null;
}

defineProps<{ batches: Batch[]; isLive: boolean; itemsCount: number }>();

const breadcrumbs = [
    { title: 'Inventory Settings', href: '/inventory/settings' },
    { title: 'Import', href: '/inventory/import' },
];

const form = useForm({ kind: 'initial' as 'initial' | 'correction', products: null as File | null, stock: null as File | null });
const pick = (key: 'products' | 'stock', e: Event) => (form[key] = (e.target as HTMLInputElement).files?.[0] ?? null);
const submit = () => form.post(route('inventory.import.store'), { forceFormData: true });

const namesForm = useForm({ names: null as File | null });
const submitNames = () =>
    namesForm.post(route('inventory.import.manufacturers'), { forceFormData: true, preserveScroll: true, onSuccess: () => namesForm.reset() });

const statusClass = (s: string) =>
    ({ done: 'bg-green-100 text-green-800', failed: 'bg-red-100 text-red-800', running: 'bg-amber-100 text-amber-800' })[s] ?? 'bg-muted';
const date = (v: string | null) => (v ? new Date(v).toLocaleString('en-GB') : '');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Import" />
        <SettingsLayout>
            <div>
                <h3 class="text-lg font-medium">Import from the old system</h3>
                <p class="text-sm text-muted-foreground">
                    {{ itemsCount }} items in the system.
                    <span v-if="isLive" class="font-medium text-amber-700">The system is live: the item import only adds new items, it cannot replace.</span>
                </p>
            </div>

            <form class="space-y-4 rounded-lg border p-4" @submit.prevent="submit">
                <div class="grid gap-3 sm:grid-cols-2">
                    <label :class="['flex cursor-pointer gap-3 rounded-lg border p-3', form.kind === 'initial' ? 'border-primary bg-accent/50' : '']">
                        <input v-model="form.kind" type="radio" value="initial" class="mt-1" />
                        <span>
                            <span class="block font-medium">Item import</span>
                            <span class="block text-xs text-muted-foreground">
                                Products (CSV) + Stock Summary (XLSX): items, categories, attributes from names, stock, cost price. Adds only items that are not
                                in Inventory yet (same part number) – existing items stay untouched. Until go-live it can also replace everything.
                            </span>
                        </span>
                    </label>
                    <label :class="['flex cursor-pointer gap-3 rounded-lg border p-3', form.kind === 'correction' ? 'border-primary bg-accent/50' : '']">
                        <input v-model="form.kind" type="radio" value="correction" class="mt-1" />
                        <span>
                            <span class="block font-medium">Correction import</span>
                            <span class="block text-xs text-muted-foreground">
                                Stock Summary only: updates <b>quantities only</b>, matched by part number (then by name). Nothing else is changed.
                            </span>
                        </span>
                    </label>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div v-if="form.kind === 'initial'" class="grid gap-2">
                        <Label>Products file (CSV)</Label>
                        <input type="file" accept=".csv,text/csv" class="text-sm" @change="pick('products', $event)" />
                        <InputError :message="form.errors.products" />
                    </div>
                    <div class="grid gap-2">
                        <Label>Stock Summary (XLSX or CSV){{ form.kind === 'initial' ? ' – recommended' : '' }}</Label>
                        <input type="file" accept=".xlsx,.csv" class="text-sm" @change="pick('stock', $event)" />
                        <InputError :message="form.errors.stock" />
                    </div>
                </div>
                <InputError :message="form.errors.general" />
                <Button type="submit" :disabled="form.processing"><FileUp /> Upload and check</Button>
                <p class="text-xs text-muted-foreground">Nothing is imported yet: the next screen shows what was found and lets you set the categories.</p>
            </form>

            <form class="space-y-3 rounded-lg border p-4" @submit.prevent="submitNames">
                <div>
                    <div class="font-medium">Manufacturer names</div>
                    <p class="text-xs text-muted-foreground">
                        The old system exports manufacturer numbers only ("Manufacturer 76"). Load the manufacturers list (the .xls export, or CSV / XLSX
                        with the columns ID and Name) to give them their real names. Duplicate names are merged. Can be loaded again any time, also
                        after a new initial import.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <input type="file" accept=".xls,.csv,.xlsx,.html" class="text-sm" required @change="namesForm.names = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                    <Button type="submit" :disabled="namesForm.processing || !namesForm.names"><FileUp /> Load names</Button>
                </div>
                <InputError :message="namesForm.errors.names" />
                <InputError :message="namesForm.errors.general" />
            </form>

            <div v-if="batches.length" class="overflow-x-auto rounded-lg border">
                <table :class="tableClass">
                    <thead>
                        <tr>
                            <th :class="thClass">#</th>
                            <th :class="thClass">Type</th>
                            <th :class="thClass">Files</th>
                            <th :class="thClass">Status</th>
                            <th :class="thClass">Uploaded</th>
                            <th :class="thClass">By</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="b in batches" :key="b.id" class="hover:bg-muted/40">
                            <td :class="tdClass"><Link :href="route('inventory.import.show', b.id)" class="underline">{{ b.id }}</Link></td>
                            <td :class="tdClass">{{ b.kind === 'initial' ? 'Initial' : 'Correction' }}</td>
                            <td :class="[tdClass, 'text-xs']">{{ Object.values(b.files ?? {}).map((f) => f.name).join(', ') }}</td>
                            <td :class="tdClass"><span :class="['rounded px-2 py-0.5 text-xs', statusClass(b.status)]">{{ b.status }}</span></td>
                            <td :class="[tdClass, 'text-xs']">{{ date(b.created_at) }}</td>
                            <td :class="tdClass">{{ b.user }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </SettingsLayout>
    </AppLayout>
</template>
