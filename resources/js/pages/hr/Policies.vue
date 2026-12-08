<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/AppLayout.vue';
import HrTabs from '@/layouts/hr/HrTabs.vue';
import { getJson } from '@/lib/api';
import { date, dateTime } from '@/lib/hr';
import { Head, router, useForm } from '@inertiajs/vue3';
import { FileText, Pencil, Plus, Trash2, Users } from 'lucide-vue-next';
import { ref } from 'vue';

type Dict = Record<string, any>;
const props = defineProps<{ rows: Dict[]; options: { departments: Dict[]; positions: Dict[]; groups: Dict[] } }>();

const breadcrumbs = [
    { title: 'HR', href: '/hr' },
    { title: 'Policies', href: '/hr/policies' },
];
const scopeLabel: Record<string, string> = { company: 'Company policy (everybody)', department: 'Department', position: 'Position', group: 'Employee group' };
const target = (r: Dict) => (r.scope === 'company' ? 'Everybody' : r.department ?? r.position ?? r.group ?? '–');

const editing = ref<Dict | null>(null);
const form = useForm({
    title: '',
    scope: 'company',
    department_id: null as number | null,
    position_id: null as number | null,
    group_id: null as number | null,
    body: '',
    effective_from: '',
    requires_ack: false,
    is_published: true,
    file: null as File | null,
    remove_file: false,
    version: 0,
});
const edit = (r: Dict | null) => {
    editing.value = r ?? {};
    form.clearErrors();
    Object.assign(form, {
        title: r?.title ?? '',
        scope: r?.scope ?? 'company',
        department_id: r?.department_id ?? null,
        position_id: r?.position_id ?? null,
        group_id: r?.group_id ?? null,
        body: r?.body ?? '',
        effective_from: r?.effective_from ?? '',
        requires_ack: r?.requires_ack ?? false,
        is_published: r?.is_published ?? true,
        file: null,
        remove_file: false,
        version: r?.version ?? 0,
    });
};
const save = () => {
    const opts = { forceFormData: true, preserveScroll: true, onSuccess: () => (editing.value = null) };
    if (editing.value?.uuid) form.post(route('hr.policies.update', editing.value.uuid), opts);
    else form.post(route('hr.policies.store'), opts);
};
const remove = (r: Dict) => confirm(`Remove the policy "${r.title}"?`) && router.delete(route('hr.policies.destroy', r.uuid), { preserveScroll: true });

const acks = ref<{ title: string; rows: { code: string; name: string; at: string | null }[] } | null>(null);
const showAcks = async (r: Dict) => (acks.value = { title: r.title, rows: await getJson(route('hr.policies.acks', r.uuid)) });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Policies" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><HrTabs /></div>
            <div class="flex items-center gap-2">
                <p class="flex-1 text-sm text-muted-foreground">
                    Company policy for everybody, and policies for a department, a position or an employee group. Published policies are in My HR of the employees they concern; "confirmation
                    required" asks each employee to confirm reading (again after every change).
                </p>
                <Button @click="edit(null)"><Plus /> New policy</Button>
            </div>

            <div class="grid gap-3 lg:grid-cols-2">
                <div v-for="r in rows" :key="r.uuid" :class="['rounded-xl border p-4', r.is_published ? '' : 'border-dashed opacity-70']">
                    <div class="flex items-start gap-2">
                        <div class="flex-1">
                            <div class="text-xs uppercase tracking-wide text-muted-foreground">{{ scopeLabel[r.scope] }} · {{ target(r) }}</div>
                            <h3 class="text-lg font-semibold">{{ r.title }}</h3>
                            <div class="text-xs text-muted-foreground">
                                {{ r.is_published ? 'Published' : 'Draft (not visible)' }}<template v-if="r.effective_from"> · effective {{ date(r.effective_from) }}</template> · changed {{ dateTime(r.updated_at) }} · v{{ r.version }}
                            </div>
                        </div>
                        <button type="button" class="text-muted-foreground hover:text-foreground" @click="edit(r)"><Pencil class="size-4" /></button>
                        <button type="button" class="text-muted-foreground hover:text-red-600" @click="remove(r)"><Trash2 class="size-4" /></button>
                    </div>
                    <p v-if="r.body" class="mt-2 line-clamp-4 whitespace-pre-wrap text-sm">{{ r.body }}</p>
                    <div class="mt-2 flex flex-wrap items-center gap-3 text-sm">
                        <a v-if="r.file" :href="route('hr.files.show', r.file)" target="_blank" class="inline-flex items-center gap-1 text-primary hover:underline"><FileText class="size-4" />{{ r.file_name }}</a>
                        <button v-if="r.requires_ack" type="button" class="inline-flex items-center gap-1 text-primary hover:underline" @click="showAcks(r)">
                            <Users class="size-4" /> Confirmed {{ r.acks }} / {{ r.audience }}
                        </button>
                        <span v-else class="text-xs text-muted-foreground">{{ r.audience }} employee(s)</span>
                    </div>
                </div>
                <p v-if="!rows.length" class="rounded-xl border p-6 text-center text-muted-foreground lg:col-span-2">No policies yet.</p>
            </div>
        </div>

        <Dialog :open="!!editing" @update:open="(v: boolean) => !v && (editing = null)">
            <DialogContent class="max-h-[92vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{{ editing?.uuid ? 'Edit policy' : 'New policy' }}</DialogTitle>
                    <DialogDescription>Write the text here, attach a PDF / Word file, or both.</DialogDescription>
                </DialogHeader>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="text-sm sm:col-span-2">Title<input v-model="form.title" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <label class="text-sm"
                        >For
                        <select v-model="form.scope" class="mt-1 h-9 w-full rounded border px-2">
                            <option v-for="(l, k) in scopeLabel" :key="k" :value="k">{{ l }}</option>
                        </select>
                    </label>
                    <label v-if="form.scope === 'department'" class="text-sm"
                        >Department
                        <select v-model="form.department_id" class="mt-1 h-9 w-full rounded border px-2"><option v-for="o in options.departments" :key="o.id" :value="o.id">{{ o.name }}</option></select>
                    </label>
                    <label v-else-if="form.scope === 'position'" class="text-sm"
                        >Position
                        <select v-model="form.position_id" class="mt-1 h-9 w-full rounded border px-2"><option v-for="o in options.positions" :key="o.id" :value="o.id">{{ o.name }}</option></select>
                    </label>
                    <label v-else-if="form.scope === 'group'" class="text-sm"
                        >Group
                        <select v-model="form.group_id" class="mt-1 h-9 w-full rounded border px-2"><option v-for="o in options.groups" :key="o.id" :value="o.id">{{ o.name }}</option></select>
                    </label>
                    <label v-else class="text-sm">Effective from<input v-model="form.effective_from" type="date" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <label class="text-sm sm:col-span-2">Text<textarea v-model="form.body" rows="12" class="mt-1 w-full rounded border p-2 text-sm" /></label>
                    <label class="text-sm sm:col-span-2"
                        >File (PDF, Word, image)
                        <input type="file" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png" class="mt-1 block text-sm" @change="form.file = ($event.target as HTMLInputElement).files?.[0] ?? null" />
                    </label>
                    <label v-if="editing?.file" class="flex items-center gap-2 text-sm sm:col-span-2"><input v-model="form.remove_file" type="checkbox" /> Remove the attached file ({{ editing.file_name }})</label>
                    <label class="flex items-center gap-2 text-sm"><input v-model="form.requires_ack" type="checkbox" /> Employees must confirm reading</label>
                    <label class="flex items-center gap-2 text-sm"><input v-model="form.is_published" type="checkbox" /> Published</label>
                    <InputError class="sm:col-span-2" :message="Object.values(form.errors)[0]" />
                </div>
                <DialogFooter><Button :disabled="form.processing || !form.title" @click="save">Save</Button></DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog :open="!!acks" @update:open="(v: boolean) => !v && (acks = null)">
            <DialogContent class="max-h-[85vh] overflow-y-auto sm:max-w-md">
                <DialogHeader><DialogTitle>{{ acks?.title }}</DialogTitle></DialogHeader>
                <div v-for="a in acks?.rows ?? []" :key="a.code" class="flex justify-between border-t py-1 text-sm">
                    <span>{{ a.name }} <span class="text-xs text-muted-foreground">{{ a.code }}</span></span>
                    <span :class="a.at ? 'text-green-700' : 'text-amber-700'">{{ a.at ? dateTime(a.at) : 'not yet' }}</span>
                </div>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
