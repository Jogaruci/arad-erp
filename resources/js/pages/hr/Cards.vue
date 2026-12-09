<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/AppLayout.vue';
import HrTabs from '@/layouts/hr/HrTabs.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Contact, Copy, CreditCard, Download, ImageOff, Loader2, Pencil, Plus, Search, Star, Trash2 } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface Design {
    uuid: string;
    kind: 'id_card' | 'business_card';
    name: string;
    is_default: boolean;
    width_mm: number;
    height_mm: number;
    updated_at: string;
    front_bg: boolean;
    back_bg: boolean;
}
interface Emp {
    uuid: string;
    code: string | null;
    name: string;
    status: string;
    department_id: number | null;
    department: string | null;
    position: string | null;
    phone: string | null;
    email: string | null;
    has_photo: boolean;
}

const props = defineProps<{
    designs: Design[];
    employees: Emp[];
    departments: { id: number; name: string }[];
    kinds: Record<string, string>;
}>();

const breadcrumbs = [
    { title: 'HR', href: '/hr' },
    { title: 'ID & business cards', href: '/hr/cards' },
];
const kindIcon = { id_card: CreditCard, business_card: Contact } as const;

// ---------------------------------------------------------------- designs
const newOpen = ref(false);
const newForm = useForm({ kind: 'id_card' as string, name: '', copy: null as string | null });
const openNew = (kind: string, copy: Design | null = null) => {
    newForm.reset();
    newForm.clearErrors();
    newForm.kind = kind;
    newForm.copy = copy?.uuid ?? null;
    newForm.name = copy ? `${copy.name} (copy)` : '';
    newOpen.value = true;
};
const createDesign = () => newForm.post(route('hr.cards.store'), { onSuccess: () => (newOpen.value = false) });
const removeDesign = (d: Design) => {
    if (confirm(`Delete the design "${d.name}" with its backgrounds?`)) router.delete(route('hr.cards.destroy', d.uuid), { preserveScroll: true });
};

// ---------------------------------------------------------------- printing
const design = ref<string>(props.designs.find((d) => d.kind === 'id_card' && d.is_default)?.uuid ?? props.designs[0]?.uuid ?? '');
const current = computed(() => props.designs.find((d) => d.uuid === design.value) ?? null);
const q = ref('');
const dept = ref<number | null>(null);
const status = ref<'active' | 'all'>('active');
const list = computed(() => {
    const s = q.value.trim().toLowerCase();
    return props.employees.filter(
        (e) =>
            (status.value === 'all' || e.status === 'active') &&
            (dept.value === null || e.department_id === dept.value) &&
            (!s || e.name.toLowerCase().includes(s) || (e.code ?? '').toLowerCase().includes(s)),
    );
});
const selected = ref<string[]>([]);
const allShown = computed(() => list.value.length > 0 && list.value.every((e) => selected.value.includes(e.uuid)));
const toggleAll = () => {
    const ids = list.value.map((e) => e.uuid);
    selected.value = allShown.value ? selected.value.filter((u) => !ids.includes(u)) : Array.from(new Set([...selected.value, ...ids]));
};

const busy = ref(false);
const error = ref('');
const xsrf = () => decodeURIComponent(document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
const download = async (ids: string[]) => {
    if (!current.value || !ids.length) return;
    busy.value = true;
    error.value = '';
    try {
        const res = await fetch(route('hr.cards.print'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ design: current.value.uuid, ids }),
        });
        if (res.status === 419) return window.location.reload();
        if (!res.ok) {
            let msg = `Printing failed (${res.status}).`;
            try {
                msg = (await res.json()).message || msg;
            } catch {
                /* not JSON */
            }
            throw new Error(msg);
        }
        const blob = await res.blob();
        const cd = res.headers.get('Content-Disposition') ?? '';
        const star = cd.match(/filename\*=UTF-8''([^;]+)/i);
        const plain = cd.match(/filename="?([^";]+)"?/i);
        const name = star ? decodeURIComponent(star[1]) : plain ? plain[1] : 'cards.pdf';
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = name;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 10000);
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        busy.value = false;
    }
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="ID & business cards" />
        <div class="space-y-4 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><HrTabs /></div>

            <!-- designs -->
            <div class="grid gap-4 lg:grid-cols-2">
                <section v-for="(label, kind) in kinds" :key="kind" class="rounded-xl border p-4">
                    <div class="mb-3 flex items-center gap-2">
                        <component :is="kindIcon[kind as keyof typeof kindIcon]" class="size-5 text-primary" />
                        <h2 class="font-semibold">{{ label }} designs</h2>
                        <Button size="sm" variant="outline" class="ml-auto" @click="openNew(kind as string)"><Plus /> New design</Button>
                    </div>
                    <ul class="divide-y rounded-lg border">
                        <li v-for="d in designs.filter((x) => x.kind === kind)" :key="d.uuid" class="flex items-center gap-3 px-3 py-2">
                            <div class="min-w-0 flex-1">
                                <Link :href="route('hr.cards.edit', d.uuid)" class="font-medium hover:underline">{{ d.name }}</Link>
                                <span v-if="d.is_default" class="ml-2 inline-flex items-center gap-1 rounded bg-primary/10 px-1.5 py-0.5 text-xs text-primary"
                                    ><Star class="size-3" /> default</span
                                >
                                <div class="text-xs text-muted-foreground">
                                    {{ d.width_mm }} × {{ d.height_mm }} mm · background: {{ d.front_bg ? 'front' : '' }}{{ d.front_bg && d.back_bg ? ' + ' : ''
                                    }}{{ d.back_bg ? 'back' : '' }}{{ !d.front_bg && !d.back_bg ? 'none' : '' }}
                                </div>
                            </div>
                            <Button size="sm" variant="ghost" as-child title="Edit the design">
                                <Link :href="route('hr.cards.edit', d.uuid)"><Pencil /></Link>
                            </Button>
                            <Button size="sm" variant="ghost" title="Copy as a new design" @click="openNew(d.kind, d)"><Copy /></Button>
                            <Button size="sm" variant="ghost" class="text-destructive" title="Delete" @click="removeDesign(d)"><Trash2 /></Button>
                        </li>
                    </ul>
                    <p class="mt-2 text-xs text-muted-foreground">
                        The default design is used by the card icons in the employee list and by "My business card" in My HR.
                    </p>
                </section>
            </div>

            <!-- print -->
            <section class="rounded-xl border p-4">
                <div class="mb-3 flex flex-wrap items-center gap-2">
                    <h2 class="mr-2 font-semibold">Print</h2>
                    <select v-model="design" :class="[toolbarSelectClass, 'w-64']">
                        <optgroup v-for="(label, kind) in kinds" :key="kind" :label="label">
                            <option v-for="d in designs.filter((x) => x.kind === kind)" :key="d.uuid" :value="d.uuid">{{ d.name }}{{ d.is_default ? ' (default)' : '' }}</option>
                        </optgroup>
                    </select>
                    <div class="relative">
                        <Search class="absolute left-2 top-2.5 size-4 text-muted-foreground" />
                        <input v-model="q" type="search" placeholder="Name or code" :class="[toolbarSelectClass, 'w-48 pl-8']" />
                    </div>
                    <select v-model="dept" :class="[toolbarSelectClass, 'w-44']">
                        <option :value="null">All departments</option>
                        <option v-for="o in departments" :key="o.id" :value="o.id">{{ o.name }}</option>
                    </select>
                    <select v-model="status" :class="[toolbarSelectClass, 'w-32']">
                        <option value="active">Active</option>
                        <option value="all">All</option>
                    </select>
                    <Button class="ml-auto" :disabled="busy || !selected.length || !current" @click="download(selected)">
                        <Loader2 v-if="busy" class="animate-spin" /><Download v-else />
                        {{ selected.length > 1 ? `Download ZIP (${selected.length} PDF files)` : 'Download PDF' }}
                    </Button>
                </div>
                <p v-if="error" class="mb-2 rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{{ error }}</p>
                <p class="mb-2 text-xs text-muted-foreground">
                    Every employee gets a separate PDF file in the card size: page 1 is the front, page 2 the back. Several employees are downloaded together as a
                    ZIP.
                </p>
                <div class="max-h-[60vh] overflow-auto rounded-lg border">
                    <table class="w-full text-sm">
                        <thead class="sticky top-0 bg-muted text-left text-xs uppercase tracking-wide text-muted-foreground">
                            <tr>
                                <th class="w-8 px-3 py-2"><input type="checkbox" class="size-4" :checked="allShown" @change="toggleAll" /></th>
                                <th class="px-2 py-2">Employee</th>
                                <th class="px-2 py-2">Position</th>
                                <th class="px-2 py-2">Department</th>
                                <th class="px-2 py-2">Mobile / e-mail</th>
                                <th class="px-2 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!list.length">
                                <td colspan="6" class="px-3 py-6 text-center text-muted-foreground">No employees.</td>
                            </tr>
                            <tr v-for="e in list" :key="e.uuid" class="border-t hover:bg-muted/40">
                                <td class="px-3 py-1.5"><input v-model="selected" type="checkbox" :value="e.uuid" class="size-4" /></td>
                                <td class="px-2 py-1.5">
                                    <span class="font-medium">{{ e.name }}</span>
                                    <span class="ml-2 font-mono text-xs text-muted-foreground">{{ e.code }}</span>
                                    <span v-if="e.status !== 'active'" class="ml-2 text-xs text-muted-foreground">(former)</span>
                                </td>
                                <td class="px-2 py-1.5">{{ e.position ?? '–' }}</td>
                                <td class="px-2 py-1.5">{{ e.department ?? '–' }}</td>
                                <td class="px-2 py-1.5 text-xs">
                                    {{ e.phone ?? '–' }}<span class="block text-muted-foreground">{{ e.email ?? '' }}</span>
                                </td>
                                <td class="px-2 py-1.5 whitespace-nowrap text-right">
                                    <span v-if="!e.has_photo" class="mr-2 inline-flex items-center gap-1 text-xs text-amber-600" title="No official photo – the photo area stays empty"
                                        ><ImageOff class="size-3.5" /> no photo</span
                                    >
                                    <button type="button" class="rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground" title="Download this card" :disabled="busy" @click="download([e.uuid])">
                                        <Download class="size-4" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-xs text-muted-foreground">{{ selected.length }} selected · {{ list.length }} shown</p>
            </section>
        </div>

        <Dialog :open="newOpen" @update:open="(v: boolean) => (newOpen = v)">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{{ newForm.copy ? 'Copy design' : `New ${kinds[newForm.kind]?.toLowerCase()} design` }}</DialogTitle>
                    <DialogDescription>{{ newForm.copy ? 'A copy with the same layout and backgrounds.' : 'Starts from the standard layout – change it in the editor.' }}</DialogDescription>
                </DialogHeader>
                <form class="space-y-2" @submit.prevent="createDesign">
                    <label class="block text-sm">Name<input v-model="newForm.name" required maxlength="100" class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <p v-for="(e, k) in newForm.errors" :key="k" class="text-sm text-destructive">{{ e }}</p>
                </form>
                <DialogFooter>
                    <Button variant="ghost" @click="newOpen = false">Cancel</Button>
                    <Button :disabled="newForm.processing || !newForm.name.trim()" @click="createDesign">Create</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
