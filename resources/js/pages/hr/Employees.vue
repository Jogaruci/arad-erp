<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/AppLayout.vue';
import HrTabs from '@/layouts/hr/HrTabs.vue';
import { date, statusClass } from '@/lib/hr';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Contact, CreditCard, FileUp, KeyRound, Plus, Printer, Search, UserRound } from 'lucide-vue-next';
import { computed, reactive, ref, watch } from 'vue';

interface Row {
    uuid: string;
    code: string;
    name: string;
    status: 'active' | 'inactive';
    phone: string | null;
    email: string | null;
    join_date: string | null;
    exit_date: string | null;
    department: string | null;
    position: string | null;
    group: string | null;
    manager: string | null;
    user_id: number | null;
    login: string | null;
    photo: string | null;
}
interface Opt {
    id: number;
    name: string;
    is_active: boolean;
}

const props = defineProps<{
    rows: Row[];
    filters: { q: string; status: string; department: number | null; position: number | null; group: number | null };
    counts: Record<string, number>;
    options: { departments: Opt[]; positions: Opt[]; groups: Opt[] };
    can: { manage: boolean; cards: boolean };
}>();

const breadcrumbs = [
    { title: 'HR', href: '/hr' },
    { title: 'Employees', href: '/hr/employees' },
];
const f = reactive({ ...props.filters });
let t: ReturnType<typeof setTimeout> | undefined;
watch(f, () => {
    clearTimeout(t);
    t = setTimeout(() => router.get(route('hr.employees.index'), { ...f }, { preserveState: true, preserveScroll: true, replace: true }), 250);
});

const selected = ref<string[]>([]);
const allSelected = computed(() => props.rows.length > 0 && selected.value.length === props.rows.length);
const toggleAll = () => (selected.value = allSelected.value ? [] : props.rows.map((r) => r.uuid));
const idCards = () => {
    const q = new URLSearchParams();
    selected.value.forEach((u) => q.append('ids[]', u));
    window.open(route('hr.idcards') + (selected.value.length ? `?${q.toString()}` : ''), '_blank');
};

const cardUrl = (kind: 'id_card' | 'business_card', uuid: string) => route('hr.cards.print', { kind, 'ids[]': uuid });

const addOpen = ref(false);
const form = useForm({ first_name: '', last_name: '', code: '', department: null as number | null, position: null as number | null, join_date: '', phone: '', email: '' });
const add = () => form.post(route('hr.employees.store'), { onSuccess: () => (addOpen.value = false) });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Employees" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><HrTabs /></div>

            <div class="flex flex-wrap items-center gap-2">
                <div class="relative">
                    <Search class="absolute left-2 top-2.5 size-4 text-muted-foreground" />
                    <input v-model="f.q" type="search" placeholder="Name, code, phone, e-mail" :class="[toolbarSelectClass, 'w-64 pl-8']" />
                </div>
                <div class="flex rounded-md border bg-background p-0.5 text-sm">
                    <button
                        v-for="s in ['active', 'inactive', 'all']"
                        :key="s"
                        type="button"
                        :class="['rounded px-3 py-1 capitalize', f.status === s ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted']"
                        @click="f.status = s"
                    >
                        {{ s === 'inactive' ? 'Former' : s }}
                        <span v-if="s !== 'all'" class="ml-1 text-xs opacity-70">{{ counts[s] ?? 0 }}</span>
                    </button>
                </div>
                <select v-model="f.department" :class="[toolbarSelectClass, 'w-40']">
                    <option :value="null">All departments</option>
                    <option v-for="o in options.departments" :key="o.id" :value="o.id">{{ o.name }}</option>
                </select>
                <select v-model="f.position" :class="[toolbarSelectClass, 'w-40']">
                    <option :value="null">All positions</option>
                    <option v-for="o in options.positions" :key="o.id" :value="o.id">{{ o.name }}</option>
                </select>
                <select v-if="options.groups.length" v-model="f.group" :class="[toolbarSelectClass, 'w-36']">
                    <option :value="null">All groups</option>
                    <option v-for="o in options.groups" :key="o.id" :value="o.id">{{ o.name }}</option>
                </select>
                <div class="ml-auto flex flex-wrap gap-2">
                    <Button
                        variant="outline"
                        :title="selected.length ? 'ID cards of the ticked employees on A4 sheets' : 'ID cards of all active employees on A4 sheets'"
                        @click="idCards"
                    >
                        <CreditCard /> ID cards (A4){{ selected.length ? ` (${selected.length})` : '' }}
                    </Button>
                    <Button v-if="can.cards" variant="outline" as-child>
                        <Link :href="route('hr.cards.index')"><Printer /> Print ID / cards</Link>
                    </Button>
                    <Button v-if="can.manage" variant="outline" as-child>
                        <Link :href="route('hr.import')"><FileUp /> Import</Link>
                    </Button>
                    <Button v-if="can.manage" @click="addOpen = true"><Plus /> Add employee</Button>
                </div>
            </div>

            <div class="overflow-x-auto rounded-xl border [contain:inline-size]">
                <table class="w-full text-sm">
                    <thead class="bg-muted text-left text-xs uppercase tracking-wide text-muted-foreground">
                        <tr>
                            <th class="w-8 px-3 py-2"><input type="checkbox" class="size-4" :checked="allSelected" @change="toggleAll" /></th>
                            <th class="px-2 py-2">Employee</th>
                            <th class="px-2 py-2">Position</th>
                            <th class="px-2 py-2">Department</th>
                            <th class="px-2 py-2">Reports to</th>
                            <th class="px-2 py-2">Mobile</th>
                            <th class="px-2 py-2">Joined</th>
                            <th class="px-2 py-2">Status</th>
                            <th class="px-2 py-2" title="ERP account (My HR)">Login</th>
                            <th v-if="can.cards" class="px-2 py-2" title="ID card and business card as PDF">Cards</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!rows.length">
                            <td :colspan="can.cards ? 10 : 9" class="px-3 py-8 text-center text-muted-foreground">No employees. {{ can.manage ? 'Add one or import your list.' : '' }}</td>
                        </tr>
                        <tr v-for="r in rows" :key="r.uuid" class="border-t hover:bg-muted/40">
                            <td class="px-3 py-1.5"><input v-model="selected" type="checkbox" :value="r.uuid" class="size-4" /></td>
                            <td class="px-2 py-1.5">
                                <Link :href="route('hr.employees.show', r.uuid)" class="flex items-center gap-2.5 hover:underline">
                                    <img v-if="r.photo" :src="route('hr.employees.photo', r.uuid) + `?t=${r.photo}`" class="size-8 rounded-full object-cover" alt="" loading="lazy" />
                                    <span v-else class="flex size-8 items-center justify-center rounded-full bg-muted text-muted-foreground"><UserRound class="size-4" /></span>
                                    <span>
                                        <span class="font-medium">{{ r.name }}</span>
                                        <span class="block font-mono text-xs text-muted-foreground">{{ r.code }}</span>
                                    </span>
                                </Link>
                            </td>
                            <td class="px-2 py-1.5">{{ r.position ?? '–' }}<span v-if="r.group" class="block text-xs text-muted-foreground">{{ r.group }}</span></td>
                            <td class="px-2 py-1.5">{{ r.department ?? '–' }}</td>
                            <td class="px-2 py-1.5">{{ r.manager ?? '–' }}</td>
                            <td class="px-2 py-1.5 whitespace-nowrap">{{ r.phone ?? '–' }}</td>
                            <td class="px-2 py-1.5 whitespace-nowrap">
                                {{ date(r.join_date) }}<span v-if="r.exit_date" class="block text-xs text-muted-foreground">left {{ date(r.exit_date) }}</span>
                            </td>
                            <td class="px-2 py-1.5">
                                <span :class="['rounded px-1.5 py-0.5 text-xs font-medium', statusClass[r.status]]">{{ r.status === 'active' ? 'Active' : 'Former' }}</span>
                            </td>
                            <td class="px-2 py-1.5">
                                <KeyRound v-if="r.user_id" class="size-4 text-green-600" :title="r.login ?? ''" />
                                <span v-else class="text-xs text-muted-foreground">–</span>
                            </td>
                            <td v-if="can.cards" class="px-2 py-1.5 whitespace-nowrap">
                                <a :href="cardUrl('id_card', r.uuid)" class="inline-flex rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground" title="ID card (PDF)">
                                    <CreditCard class="size-4" />
                                </a>
                                <a
                                    :href="cardUrl('business_card', r.uuid)"
                                    class="inline-flex rounded p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                                    title="Business card (PDF)"
                                >
                                    <Contact class="size-4" />
                                </a>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="text-xs text-muted-foreground">{{ rows.length }} employee(s)</p>
        </div>

        <Dialog :open="addOpen" @update:open="(v: boolean) => (addOpen = v)">
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Add employee</DialogTitle>
                    <DialogDescription>The basics now – the rest (documents, salary, account) on the employee page.</DialogDescription>
                </DialogHeader>
                <form class="grid gap-3 sm:grid-cols-2" @submit.prevent="add">
                    <label class="text-sm">First name *<input v-model="form.first_name" required class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <label class="text-sm">Last name<input v-model="form.last_name" class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <label class="text-sm">Employee code<input v-model="form.code" placeholder="automatic" class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <label class="text-sm">Date of joining<input v-model="form.join_date" type="date" class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <label class="text-sm"
                        >Department
                        <select v-model="form.department" class="mt-1 h-9 w-full rounded-md border px-2">
                            <option :value="null">–</option>
                            <option v-for="o in options.departments.filter((x) => x.is_active)" :key="o.id" :value="o.id">{{ o.name }}</option>
                        </select>
                    </label>
                    <label class="text-sm"
                        >Position
                        <select v-model="form.position" class="mt-1 h-9 w-full rounded-md border px-2">
                            <option :value="null">–</option>
                            <option v-for="o in options.positions.filter((x) => x.is_active)" :key="o.id" :value="o.id">{{ o.name }}</option>
                        </select>
                    </label>
                    <label class="text-sm">Mobile<input v-model="form.phone" class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <label class="text-sm">Work e-mail<input v-model="form.email" type="email" class="mt-1 h-9 w-full rounded-md border px-2" /></label>
                    <div class="sm:col-span-2">
                        <InputError v-for="(e, k) in form.errors" :key="k" :message="e" />
                    </div>
                </form>
                <DialogFooter>
                    <Button variant="ghost" @click="addOpen = false">Cancel</Button>
                    <Button :disabled="form.processing || !form.first_name" @click="add">Add</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
