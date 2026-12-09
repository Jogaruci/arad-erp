<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { fieldClass, toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import DocumentPicker from '@/components/sales/crm/DocumentPicker.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { getJson } from '@/lib/api';
import { fileSize } from '@/lib/crm';
import { Head, router, useForm } from '@inertiajs/vue3';
import { ExternalLink, FileText, Link2, Pencil, Plus, Search, Trash2, Upload, X } from 'lucide-vue-next';
import { reactive, ref, watch } from 'vue';

interface Doc {
    uuid: string;
    title: string;
    category: string | null;
    language: string;
    version_label: string | null;
    tags: string | null;
    description: string | null;
    is_active: boolean;
    version: number;
    file_name: string;
    size: number;
    user: string | null;
    updated: string;
    shared: number;
    items: { uuid: string; code: string; name: string; part_number: string | null }[];
}

const props = defineProps<{
    filters: { q: string; category: string; inactive: boolean };
    rows: Doc[];
    categories: string[];
    canManage: boolean;
}>();
const { can } = usePermissions();

const breadcrumbs = [
    { title: 'Sales', href: '/sales' },
    { title: 'Documents', href: '/sales/crm/documents' },
];
const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('sales.crm.documents.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});

// --- add / edit ---
const editing = ref<Doc | null>(null);
const dialog = ref(false);
const blank = () => ({
    version: 0,
    title: '',
    category: '',
    language: 'EN',
    version_label: '',
    tags: '',
    description: '',
    is_active: true,
    items: [] as string[],
    file: null as File | null,
});
const form = useForm(blank());
const chosenItems = ref<Doc['items']>([]);
function openNew() {
    editing.value = null;
    form.defaults(blank());
    form.reset();
    form.clearErrors();
    chosenItems.value = [];
    dialog.value = true;
}
function openEdit(d: Doc) {
    editing.value = d;
    form.defaults({
        version: d.version,
        title: d.title,
        category: d.category ?? '',
        language: d.language,
        version_label: d.version_label ?? '',
        tags: d.tags ?? '',
        description: d.description ?? '',
        is_active: d.is_active,
        items: d.items.map((i) => i.uuid),
        file: null,
    });
    form.reset();
    form.clearErrors();
    chosenItems.value = [...d.items];
    dialog.value = true;
}
function pickFile(e: Event) {
    const f = (e.target as HTMLInputElement).files?.[0] ?? null;
    form.file = f;
    if (f && !form.title) form.title = f.name.replace(/\.[^.]+$/, '').replace(/[_-]+/g, ' ');
}
function save() {
    form.transform((d) => ({ ...d, items: chosenItems.value.map((i) => i.uuid), is_active: d.is_active ? 1 : 0 }));
    const url = editing.value ? route('sales.crm.documents.update', editing.value.uuid) : route('sales.crm.documents.store');
    form.post(url, { forceFormData: true, preserveScroll: true, onSuccess: () => (dialog.value = false) });
}
function remove(d: Doc) {
    if (confirm(`Delete "${d.title}"?`)) router.delete(route('sales.crm.documents.destroy', d.uuid), { preserveScroll: true });
}

// --- products linked to a document ---
const q = ref('');
const results = ref<Doc['items']>([]);
let qTimer: ReturnType<typeof setTimeout> | undefined;
watch(q, (v) => {
    clearTimeout(qTimer);
    qTimer = setTimeout(async () => {
        results.value = v.trim().length >= 2 && can('sales.order.manage') ? (await getJson<{ rows: Doc['items'] }>(route('sales.products.lookup'), { q: v })).rows : [];
    }, 250);
});
function addItem(i: Doc['items'][number]) {
    if (!chosenItems.value.some((x) => x.uuid === i.uuid)) chosenItems.value.push(i);
    q.value = '';
    results.value = [];
}

const sharing = ref(false);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Documents for customers" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input v-model="filters.q" type="search" placeholder="Search title, product, part number, tag, file name…" class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm" />
                </div>
                <select v-model="filters.category" :class="toolbarSelectClass">
                    <option value="">All categories</option>
                    <option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
                </select>
                <label class="flex items-center gap-2 text-sm"><input v-model="filters.inactive" type="checkbox" class="size-4" /> Inactive too</label>
                <Button size="sm" variant="outline" @click="sharing = true"><Link2 /> Link for a customer</Button>
                <Button v-if="canManage" size="sm" @click="openNew"><Plus /> Add document</Button>
            </div>
            <p class="text-sm text-muted-foreground">
                Datasheets, brochures, manuals and certificates for customers. In a lead, "Send documents" picks them from here and gives the customer a link.
            </p>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="px-3 py-2">Document</th>
                            <th class="px-3 py-2">Category</th>
                            <th class="px-3 py-2">Products</th>
                            <th class="px-3 py-2">File</th>
                            <th class="px-3 py-2 text-right">Sent</th>
                            <th class="w-24 px-3 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!rows.length">
                            <td colspan="6" class="px-3 py-6 text-center text-muted-foreground">No documents yet.</td>
                        </tr>
                        <tr v-for="d in rows" :key="d.uuid" :class="['border-b', d.is_active ? '' : 'text-muted-foreground']">
                            <td class="px-3 py-1.5">
                                <a :href="route('sales.crm.documents.file', d.uuid)" target="_blank" class="flex items-center gap-2 font-medium hover:underline">
                                    <FileText class="size-4 shrink-0 text-red-600" /> {{ d.title }}
                                </a>
                                <div class="text-xs text-muted-foreground">
                                    {{ d.language }}<span v-if="d.version_label"> · v {{ d.version_label }}</span><span v-if="d.tags"> · {{ d.tags }}</span>
                                    <span v-if="!d.is_active" class="ml-1 rounded bg-muted px-1">inactive</span>
                                </div>
                                <div v-if="d.description" class="max-w-xl truncate text-xs text-muted-foreground">{{ d.description }}</div>
                            </td>
                            <td class="px-3 py-1.5">{{ d.category }}</td>
                            <td class="px-3 py-1.5 text-xs">{{ d.items.map((i) => i.part_number || i.code).join(', ') }}</td>
                            <td class="px-3 py-1.5 text-xs text-muted-foreground">{{ fileSize(d.size) }} · {{ d.updated }}<div class="max-w-48 truncate">{{ d.file_name }}</div></td>
                            <td class="px-3 py-1.5 text-right tabular-nums">{{ d.shared || '' }}</td>
                            <td class="px-3 py-1.5 text-right">
                                <a :href="route('sales.crm.documents.file', d.uuid)" target="_blank" class="inline-flex rounded p-1 hover:bg-muted" title="Open"><ExternalLink class="size-4" /></a>
                                <template v-if="canManage">
                                    <button type="button" class="rounded p-1 hover:bg-muted" title="Edit" @click="openEdit(d)"><Pencil class="size-4" /></button>
                                    <button type="button" class="rounded p-1 hover:bg-muted hover:text-destructive" title="Delete" @click="remove(d)"><Trash2 class="size-4" /></button>
                                </template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Dialog :open="dialog" @update:open="(v: boolean) => (dialog = v)">
            <DialogContent class="max-h-[92vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{{ editing ? 'Edit document' : 'Add document' }}</DialogTitle>
                    <DialogDescription>PDF (or another file) for customers. A new file replaces the old one also in links already sent.</DialogDescription>
                </DialogHeader>
                <form class="grid gap-3 sm:grid-cols-2" @submit.prevent="save">
                    <label class="grid gap-1 text-sm sm:col-span-2">
                        File <span v-if="!editing" class="text-destructive">*</span>
                        <span class="flex items-center gap-2">
                            <label class="inline-flex cursor-pointer items-center gap-1 rounded-md border px-3 py-2 text-sm hover:bg-muted">
                                <Upload class="size-4" /> {{ editing ? 'Replace file' : 'Choose file' }}
                                <input type="file" class="hidden" accept=".pdf,.jpg,.jpeg,.png,.webp,.docx,.doc,.xlsx,.xls,.zip,.txt,.csv" @change="pickFile" />
                            </label>
                            <span class="truncate text-muted-foreground">{{ form.file?.name ?? editing?.file_name ?? '' }}</span>
                        </span>
                        <InputError :message="form.errors.file" />
                    </label>
                    <label class="grid gap-1 text-sm sm:col-span-2">
                        Title <span class="text-destructive">*</span>
                        <input v-model="form.title" :class="fieldClass" maxlength="200" required />
                        <InputError :message="form.errors.title" />
                    </label>
                    <label class="grid gap-1 text-sm">
                        Category
                        <input v-model="form.category" :class="fieldClass" list="doc-categories" maxlength="100" placeholder="Datasheet, Brochure, Manual, Certificate…" />
                        <datalist id="doc-categories">
                            <option v-for="c in ['Datasheet', 'Brochure', 'Manual', 'Certificate', 'Catalogue', 'Presentation', ...categories]" :key="c" :value="c" />
                        </datalist>
                    </label>
                    <div class="grid grid-cols-2 gap-2">
                        <label class="grid gap-1 text-sm">
                            Language
                            <input v-model="form.language" :class="fieldClass" maxlength="20" />
                        </label>
                        <label class="grid gap-1 text-sm">
                            Version
                            <input v-model="form.version_label" :class="fieldClass" maxlength="50" placeholder="e.g. 2.1" />
                        </label>
                    </div>
                    <label class="grid gap-1 text-sm sm:col-span-2">
                        Tags (words people search for)
                        <input v-model="form.tags" :class="fieldClass" maxlength="500" placeholder="e.g. BLDC, 48V, motor controller" />
                    </label>
                    <label class="grid gap-1 text-sm sm:col-span-2">
                        Description
                        <textarea v-model="form.description" rows="2" :class="fieldClass" maxlength="2000"></textarea>
                    </label>
                    <div class="space-y-1 sm:col-span-2">
                        <div class="text-sm">Products this document is about</div>
                        <div class="flex flex-wrap gap-1">
                            <span v-for="(i, n) in chosenItems" :key="i.uuid" class="inline-flex items-center gap-1 rounded bg-muted px-2 py-0.5 text-xs">
                                {{ i.part_number || i.code }} {{ i.name }} <button type="button" @click="chosenItems.splice(n, 1)"><X class="size-3" /></button>
                            </span>
                        </div>
                        <div v-if="can('sales.order.manage')" class="relative">
                            <input v-model="q" type="search" :class="fieldClass" placeholder="Add product…" />
                            <div v-if="results.length" class="absolute z-20 mt-1 max-h-56 w-full overflow-auto rounded-md border bg-background shadow-lg">
                                <button v-for="r in results" :key="r.uuid" type="button" class="block w-full px-3 py-1.5 text-left text-sm hover:bg-accent" @click="addItem(r)">
                                    <span class="font-mono text-xs">{{ r.code }}</span> {{ r.name }} <span class="text-xs text-muted-foreground">{{ r.part_number }}</span>
                                </button>
                            </div>
                        </div>
                    </div>
                    <label v-if="editing" class="flex items-center gap-2 text-sm sm:col-span-2"><input v-model="form.is_active" type="checkbox" class="size-4" /> Active (can be chosen)</label>
                    <InputError class="sm:col-span-2" :message="(form.errors as Record<string, string>).general" />
                    <div class="flex justify-end gap-2 sm:col-span-2">
                        <Button type="button" variant="outline" @click="dialog = false">Cancel</Button>
                        <Button type="submit" :disabled="form.processing || (!editing && !form.file)">Save</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>

        <DocumentPicker v-model:open="sharing" :share-url="route('sales.crm.documents.share')" title="Link with documents (without a lead)" />
    </AppLayout>
</template>
