<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import HrTabs from '@/layouts/hr/HrTabs.vue';
import { sendForm } from '@/lib/api';
import { Head, useForm } from '@inertiajs/vue3';
import { Download, FileUp } from 'lucide-vue-next';
import { computed, ref } from 'vue';

const props = defineProps<{ fields: Record<string, string>; multi: string[]; logins: string | null }>();
const breadcrumbs = [
    { title: 'HR', href: '/hr' },
    { title: 'Employees', href: '/hr/employees' },
    { title: 'Import', href: '/hr/import' },
];

interface Preview {
    token: string;
    header: string[];
    rows: string[][];
    count: number;
    map: (string | null)[];
    split: boolean;
    fileName: string;
}
const preview = ref<Preview | null>(null);
const loading = ref(false);
const error = ref<string | null>(null);
const form = useForm({ token: '', map: [] as (string | null)[], split_name: true, create_lists: true, update_existing: true, salary_from: '', create_accounts: false });

const upload = async (e: Event) => {
    const file = (e.target as HTMLInputElement).files?.[0];
    if (!file) return;
    loading.value = true;
    error.value = null;
    try {
        const fd = new FormData();
        fd.append('file', file);
        const p = await sendForm<Preview>(route('hr.import.preview'), fd);
        preview.value = p;
        form.token = p.token;
        form.map = [...p.map];
        form.split_name = p.split;
    } catch (err) {
        error.value = (err as Error).message;
    } finally {
        loading.value = false;
        (e.target as HTMLInputElement).value = '';
    }
};
const used = computed(() => form.map.filter(Boolean));
const hasSalary = computed(() => used.value.some((m) => String(m).startsWith('salary:')));
const submit = () => form.post(route('hr.import.store'));
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Import employees" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><HrTabs /></div>

            <section class="space-y-2 rounded-xl border p-4">
                <h2 class="text-lg font-semibold">Import the employee list</h2>
                <p class="text-sm text-muted-foreground">
                    Excel (.xlsx) or CSV, first row = column names. The columns are matched automatically; check and change the matching below. Employees with an existing code are updated,
                    the rest are added (codes are given automatically when the file has none). Departments / positions that do not exist yet can be created. Monthly salary columns (Basic,
                    HRA …) set the salary structure. Several address columns (line 1, city, state, PIN …) are joined into one address. Columns without a matching field can
                    become extra employee fields ("+ New extra field"). The username is kept and works for logging in instead of the e-mail.
                </p>
                <div class="flex flex-wrap items-center gap-3">
                    <label class="inline-flex cursor-pointer items-center gap-2 rounded-md bg-primary px-4 py-2 text-sm text-primary-foreground hover:bg-primary/90">
                        <FileUp class="size-4" /> {{ loading ? 'Reading…' : 'Choose file' }}
                        <input type="file" accept=".xlsx,.csv,.txt" class="hidden" :disabled="loading" @change="upload" />
                    </label>
                    <a :href="route('hr.import.template')" class="inline-flex items-center gap-1 text-sm text-primary hover:underline"><Download class="size-4" /> Empty template with all columns</a>
                </div>
                <p v-if="error" class="text-sm text-red-600">{{ error }}</p>
            </section>

            <section v-if="props.logins" class="space-y-2 rounded-xl border-2 border-amber-400 bg-amber-50 p-4 text-sm dark:bg-amber-950/30">
                <b>Logins and passwords of the new ERP accounts</b>
                <p>Download once – the file is deleted after the download. Give every employee only his own login; they can change the password in their profile.</p>
                <a :href="props.logins" class="inline-flex items-center gap-1 font-semibold text-primary hover:underline"><Download class="size-4" /> ERP_logins.xlsx</a>
            </section>

            <section v-if="preview" class="space-y-3 rounded-xl border p-4">
                <h3 class="font-semibold">{{ preview.fileName }} – {{ preview.count }} row(s)</h3>
                <div class="overflow-x-auto [contain:inline-size]">
                    <table class="text-xs">
                        <thead>
                            <tr>
                                <th v-for="(h, i) in preview.header" :key="i" class="min-w-36 border bg-muted p-1 text-left align-top">
                                    <div class="mb-1 font-semibold">{{ h || `(column ${i + 1})` }}</div>
                                    <select v-model="form.map[i]" :class="['h-7 w-full rounded border px-1 font-normal', form.map[i] ? 'border-green-500 bg-green-50' : '']">
                                        <option :value="null">– skip –</option>
                                        <option v-for="(label, key) in props.fields" :key="key" :value="key" :disabled="form.map[i] !== key && used.includes(String(key)) && !multi.includes(String(key))">{{ label }}</option>
                                    </select>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(r, ri) in preview.rows" :key="ri">
                                <td v-for="(c, ci) in r" :key="ci" :class="['max-w-48 truncate border p-1', form.map[ci] ? '' : 'text-muted-foreground']">{{ c }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="grid gap-2 text-sm sm:grid-cols-2">
                    <label class="flex items-center gap-2"><input v-model="form.split_name" type="checkbox" /> Split a full name: last word = last name</label>
                    <label class="flex items-center gap-2"><input v-model="form.create_lists" type="checkbox" /> Create missing departments, positions, groups …</label>
                    <label class="flex items-center gap-2"><input v-model="form.update_existing" type="checkbox" /> Update employees whose code already exists</label>
                    <label class="flex items-center gap-2"
                        ><input v-model="form.create_accounts" type="checkbox" /> Create ERP accounts (My HR) for active employees without one – login with the username or e-mail, passwords
                        in a file to download once</label
                    >
                    <label v-if="hasSalary" class="flex items-center gap-2">Salary valid from <input v-model="form.salary_from" type="date" class="h-8 rounded border px-2" /> (empty = date of joining)</label>
                </div>
                <InputError :message="Object.values(form.errors)[0]" />
                <Button :disabled="form.processing || !used.includes('first_name')" @click="submit">Import {{ preview.count }} row(s)</Button>
                <span v-if="!used.includes('first_name')" class="ml-2 text-sm text-red-600">Choose the column with the name.</span>
            </section>
        </div>
    </AppLayout>
</template>
