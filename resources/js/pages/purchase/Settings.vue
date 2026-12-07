<script setup lang="ts">
import DecimalInput from '@/components/erp/DecimalInput.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import PurchaseTabs from '@/layouts/purchase/PurchaseTabs.vue';
import { Head, useForm } from '@inertiajs/vue3';

const props = defineProps<{ settings: { po_default_terms: string; po_default_tax_note: string; invoice_default_gst_rate: string } }>();

const breadcrumbs = [
    { title: 'Purchase', href: '/purchase' },
    { title: 'Settings', href: '/purchase/settings' },
];
const form = useForm({ ...props.settings });
const save = () => form.put(route('purchase.settings.update'), { preserveScroll: true });
const field = 'h-9 w-full rounded-md border border-input bg-background px-2 text-sm';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Purchase settings" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><PurchaseTabs /></div>

            <div class="max-w-2xl space-y-4 rounded-xl border p-4">
                <h2 class="font-semibold">Purchase orders</h2>
                <label class="grid gap-1 text-sm">
                    Default payment terms (when the vendor has none)
                    <textarea v-model="form.po_default_terms" rows="3" class="w-full rounded-md border border-input bg-background px-2 py-1 text-sm"></textarea>
                    <InputError :message="form.errors.po_default_terms" />
                </label>
                <label class="grid gap-1 text-sm">
                    Default tax note on new POs
                    <input v-model="form.po_default_tax_note" type="text" placeholder="Exclusive" :class="field" />
                </label>
                <h2 class="pt-2 font-semibold">Vendor invoices</h2>
                <label class="grid max-w-xs gap-1 text-sm">
                    Default GST rate % for new invoice lines
                    <DecimalInput v-model="form.invoice_default_gst_rate" :decimals="2" :class="[field, 'text-right']" />
                    <InputError :message="form.errors.invoice_default_gst_rate" />
                </label>
                <Button :disabled="form.processing || !form.isDirty" @click="save">Save</Button>
            </div>
        </div>
    </AppLayout>
</template>
