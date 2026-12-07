<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { fieldClass } from '@/components/erp/ui';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps<{ company: Record<string, string>; labels: Record<string, string> }>();

const breadcrumbs = [{ title: 'Company', href: '/admin/company' }];
const MULTILINE = ['address', 'delivery_address', 'document_footer'];
const groups = [
    { title: 'Company (header of documents)', keys: ['name', 'address', 'phone', 'email', 'website', 'gstin', 'udyam', 'iec'] },
    { title: 'Delivery address ("Ship to")', keys: ['delivery_name', 'delivery_address', 'delivery_gstin', 'delivery_attn'] },
    { title: 'Documents', keys: ['document_footer'] },
];

const values: Record<string, string> = {};
for (const k of Object.keys(props.labels)) values[k] = props.company[k] ?? '';
const form = useForm({ ...values, logo: null as File | null, remove_logo: false });
const logoPreview = ref<string | null>(props.company.logo || null);

function pickLogo(e: Event) {
    const f = (e.target as HTMLInputElement).files?.[0] ?? null;
    form.logo = f;
    form.remove_logo = false;
    logoPreview.value = f ? URL.createObjectURL(f) : props.company.logo || null;
}
function removeLogo() {
    form.logo = null;
    form.remove_logo = true;
    logoPreview.value = null;
}
const submit = () => form.post(route('admin.company.update'), { forceFormData: true, preserveScroll: true });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Company" />
        <form class="max-w-4xl space-y-6 px-4 py-6" @submit.prevent="submit">
            <Heading title="Company" description="Printed on purchase orders, RFQs and later on other documents." />
            <FlashMessage />

            <section class="space-y-3 rounded-lg border p-4">
                <h3 class="font-medium">Logo</h3>
                <div class="flex items-center gap-4">
                    <div class="flex h-20 w-40 items-center justify-center overflow-hidden rounded border bg-white">
                        <img v-if="logoPreview" :src="logoPreview" alt="" class="max-h-full max-w-full object-contain" />
                        <span v-else class="text-xs text-muted-foreground">no logo</span>
                    </div>
                    <div class="space-y-2">
                        <input type="file" accept="image/png,image/jpeg,image/webp,image/svg+xml,.svg" class="text-sm" @change="pickLogo" />
                        <p class="text-xs text-muted-foreground">PNG / JPEG / WebP / SVG up to 512 KB.</p>
                        <Button v-if="logoPreview" type="button" size="sm" variant="outline" @click="removeLogo">Remove logo</Button>
                        <InputError :message="form.errors.logo" />
                    </div>
                </div>
            </section>

            <section v-for="g in groups" :key="g.title" class="space-y-3 rounded-lg border p-4">
                <h3 class="font-medium">{{ g.title }}</h3>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div v-for="k in g.keys" :key="k" :class="['grid content-start gap-1.5', MULTILINE.includes(k) ? 'sm:col-span-2' : '']">
                        <Label :for="k">{{ labels[k] }}</Label>
                        <textarea v-if="MULTILINE.includes(k)" :id="k" v-model="(form as any)[k]" rows="3" :class="fieldClass"></textarea>
                        <input v-else :id="k" v-model="(form as any)[k]" type="text" :class="[fieldClass, 'h-10']" />
                        <InputError :message="(form.errors as Record<string, string>)[k]" />
                    </div>
                </div>
            </section>

            <InputError :message="(form.errors as Record<string, string>).general" />
            <Button type="submit" :disabled="form.processing">Save</Button>
        </form>
    </AppLayout>
</template>
