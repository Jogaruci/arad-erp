<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/AppLayout.vue';
import HrTabs from '@/layouts/hr/HrTabs.vue';
import { getJson } from '@/lib/api';
import { date, num, statusClass } from '@/lib/hr';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Check, ChevronLeft, ChevronRight, FileText, Plus, X } from 'lucide-vue-next';
import { reactive, ref, watch } from 'vue';

type Dict = Record<string, any>;
const props = defineProps<{
    tab: 'requests' | 'balances';
    requests: Dict[];
    balances: { id: number; uuid: string; code: string; name: string; cells: Record<number, { balance: number; taken: number; pending: number }> }[];
    types: { id: number; code: string; name: string; color: string; encashable: boolean; is_paid: boolean }[];
    year: number;
    filters: { status: string; employee: number | null; type: number | null; department: number | null; from: string | null; to: string | null };
    options: { departments: { id: number; name: string }[]; employees: { id: number; code: string; name: string; status: string }[] };
    can: { all: boolean; manage: boolean; approveAll: boolean };
}>();

const breadcrumbs = [
    { title: 'HR', href: '/hr' },
    { title: 'Leave', href: '/hr/leave' },
];
const f = reactive({ ...props.filters });
watch(f, () => router.get(route('hr.leave.index'), { ...f, tab: props.tab }, { preserveState: true, preserveScroll: true, replace: true }));
const goTab = (t: string, year = props.year) => router.get(route('hr.leave.index'), { ...f, tab: t, year }, { preserveScroll: true });

const decide = (r: Dict, ok: boolean) => {
    const note = ok ? prompt(`Approve ${r.number} (${r.name}, ${num(r.days)} days)? Note (optional):`, '') : prompt(`Reason for rejecting ${r.number}:`, '');
    if (note === null || (!ok && !note.trim())) return;
    router.post(route(ok ? 'hr.leave.approve' : 'hr.leave.reject', r.uuid), { note }, { preserveScroll: true });
};
const cancel = (r: Dict) => confirm(`Cancel ${r.number}? The days return to the balance.`) && router.post(route('hr.leave.cancel', r.uuid), {}, { preserveScroll: true });
const closeYear = () =>
    confirm(`Close the leave year ${props.year}? Balances of carry-forward types go to ${props.year + 1} (up to their maximum), the rest lapses. Do this once, after the year ended.`) &&
    router.post(route('hr.leave.close-year'), { year: props.year }, { preserveScroll: true });

// HR enters leave for somebody
const addOpen = ref(false);
const form = useForm({ employee_id: null as number | null, leave_type_id: null as number | null, date_from: '', date_to: '', half_start: false, half_end: false, reason: '', approve: true });
const days = ref<{ days: number | null; error: string | null } | null>(null);
watch(
    () => [form.employee_id, form.leave_type_id, form.date_from, form.date_to, form.half_start, form.half_end],
    async () => {
        days.value = null;
        if (!form.employee_id || !form.leave_type_id || !form.date_from || !form.date_to) return;
        days.value = await getJson(route('hr.leave.preview'), { employee: form.employee_id, leave_type_id: form.leave_type_id, date_from: form.date_from, date_to: form.date_to, half_start: form.half_start, half_end: form.half_end });
    },
);
const add = () => form.post(route('hr.leave.store'), { preserveScroll: true, onSuccess: () => ((addOpen.value = false), form.reset()) });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Leave" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><HrTabs /></div>

            <div class="flex flex-wrap items-center gap-2">
                <div class="flex rounded-md border bg-background p-0.5 text-sm">
                    <button type="button" :class="['rounded px-3 py-1', tab === 'requests' ? 'bg-primary text-primary-foreground' : 'hover:bg-muted']" @click="goTab('requests')">Requests</button>
                    <button type="button" :class="['rounded px-3 py-1', tab === 'balances' ? 'bg-primary text-primary-foreground' : 'hover:bg-muted']" @click="goTab('balances')">Balances</button>
                </div>
                <template v-if="tab === 'requests'">
                    <select v-model="f.status" :class="[toolbarSelectClass, 'w-36']">
                        <option value="pending">Waiting</option>
                        <option value="approved">Approved</option>
                        <option value="rejected">Rejected</option>
                        <option value="cancelled">Cancelled</option>
                        <option value="all">All</option>
                    </select>
                    <select v-model="f.employee" :class="[toolbarSelectClass, 'w-48']">
                        <option :value="null">All employees</option>
                        <option v-for="e in options.employees" :key="e.id" :value="e.id">{{ e.name }}</option>
                    </select>
                    <select v-model="f.type" :class="[toolbarSelectClass, 'w-36']">
                        <option :value="null">All types</option>
                        <option v-for="t in types" :key="t.id" :value="t.id">{{ t.code }} – {{ t.name }}</option>
                    </select>
                    <select v-if="can.all" v-model="f.department" :class="[toolbarSelectClass, 'w-40']">
                        <option :value="null">All departments</option>
                        <option v-for="d in options.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                    <input v-model="f.from" type="date" :class="toolbarSelectClass" title="From" />
                    <input v-model="f.to" type="date" :class="toolbarSelectClass" title="To" />
                </template>
                <template v-else>
                    <Button size="sm" variant="outline" @click="goTab('balances', year - 1)"><ChevronLeft /></Button>
                    <b>{{ year }}</b>
                    <Button size="sm" variant="outline" @click="goTab('balances', year + 1)"><ChevronRight /></Button>
                    <select v-if="can.all" v-model="f.department" :class="[toolbarSelectClass, 'w-40']">
                        <option :value="null">All departments</option>
                        <option v-for="d in options.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                    </select>
                    <Button v-if="can.manage" variant="outline" class="ml-auto" @click="closeYear">Close leave year {{ year }}</Button>
                </template>
                <Button v-if="can.manage && tab === 'requests'" class="ml-auto" @click="addOpen = true"><Plus /> Enter leave</Button>
            </div>

            <div v-if="tab === 'requests'" class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted text-left text-xs uppercase text-muted-foreground">
                        <tr>
                            <th class="px-3 py-2">Employee</th>
                            <th class="px-2 py-2">Type</th>
                            <th class="px-2 py-2">Dates</th>
                            <th class="px-2 py-2 text-right">Days</th>
                            <th class="px-2 py-2">Reason</th>
                            <th class="px-2 py-2">Status</th>
                            <th class="px-2 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!requests.length">
                            <td colspan="7" class="px-3 py-8 text-center text-muted-foreground">No requests.</td>
                        </tr>
                        <tr v-for="r in requests" :key="r.uuid" :class="['border-t', r.status === 'pending' ? 'bg-amber-50/50 dark:bg-amber-950/20' : '']">
                            <td class="px-3 py-1.5">
                                <Link :href="route('hr.employees.show', r.employee_uuid) + '?tab=leave'" class="font-medium hover:underline">{{ r.name }}</Link>
                                <span class="block text-xs text-muted-foreground">{{ r.code }} · {{ r.number }}</span>
                            </td>
                            <td class="px-2 py-1.5">
                                <span class="rounded px-1.5 py-0.5 text-xs font-semibold text-white" :style="{ background: r.color }">{{ r.type_code }}</span>
                                <span v-if="!r.is_paid" class="ml-1 text-xs text-red-700">unpaid</span>
                            </td>
                            <td class="px-2 py-1.5 whitespace-nowrap">
                                {{ date(r.date_from) }}{{ r.half_start ? ' (½)' : '' }}<template v-if="r.date_to !== r.date_from"> – {{ date(r.date_to) }}{{ r.half_end ? ' (½)' : '' }}</template>
                            </td>
                            <td class="px-2 py-1.5 text-right font-medium">{{ num(r.days) }}</td>
                            <td class="max-w-xs px-2 py-1.5">
                                {{ r.reason }}
                                <a v-if="r.file" :href="route('hr.files.show', r.file)" target="_blank" class="ml-1 inline-flex items-center text-primary"><FileText class="size-3.5" />document</a>
                            </td>
                            <td class="px-2 py-1.5">
                                <span :class="['rounded px-1.5 py-0.5 text-xs', statusClass[r.status]]">{{ r.status === 'pending' ? 'waiting' : r.status }}</span>
                                <span v-if="r.decided_by" class="block text-xs text-muted-foreground">{{ r.decided_by }}{{ r.decision_note ? ': ' + r.decision_note : '' }}</span>
                            </td>
                            <td class="px-2 py-1.5 whitespace-nowrap text-right">
                                <template v-if="r.can_decide">
                                    <Button size="sm" class="bg-green-600 hover:bg-green-700" @click="decide(r, true)"><Check /> Approve</Button>
                                    <Button size="sm" variant="ghost" class="text-red-600" @click="decide(r, false)"><X /> Reject</Button>
                                </template>
                                <Button v-else-if="can.manage && ['pending', 'approved'].includes(r.status)" size="sm" variant="ghost" @click="cancel(r)">Cancel</Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-else class="overflow-x-auto rounded-xl border [contain:inline-size]">
                <table class="text-sm">
                    <thead class="bg-muted text-xs text-muted-foreground">
                        <tr>
                            <th class="sticky left-0 bg-muted px-3 py-2 text-left">Employee</th>
                            <th v-for="t in types" :key="t.id" class="px-3 py-2 text-center" :title="t.name">
                                <span class="mr-1 inline-block size-2 rounded-full" :style="{ background: t.color }" />{{ t.code }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!balances.length">
                            <td :colspan="types.length + 1" class="px-3 py-8 text-center text-muted-foreground">No employees.</td>
                        </tr>
                        <tr v-for="b in balances" :key="b.id" class="border-t">
                            <td class="sticky left-0 bg-background px-3 py-1.5 whitespace-nowrap">
                                <Link :href="route('hr.employees.show', b.uuid) + `?tab=leave&year=${year}`" class="hover:underline">{{ b.name }}</Link>
                                <span class="ml-1 text-xs text-muted-foreground">{{ b.code }}</span>
                            </td>
                            <td v-for="t in types" :key="t.id" class="px-3 py-1.5 text-center" :title="`taken ${num(b.cells[t.id]?.taken)}, waiting ${num(b.cells[t.id]?.pending)}`">
                                <b :class="(b.cells[t.id]?.balance ?? 0) < 0 ? 'text-red-700' : ''">{{ num(b.cells[t.id]?.balance) }}</b>
                                <span class="block text-[10px] text-muted-foreground">used {{ num(b.cells[t.id]?.taken) }}{{ b.cells[t.id]?.pending ? ` · ${num(b.cells[t.id].pending)} waiting` : '' }}</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-if="tab === 'balances'" class="text-xs text-muted-foreground">
                Balance = opening + credited + carried forward ± adjustments − taken − encashed. Opening balances, adjustments and encashment: on the employee page, tab Leave.
            </p>
        </div>

        <Dialog :open="addOpen" @update:open="(v: boolean) => (addOpen = v)">
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Enter leave</DialogTitle>
                    <DialogDescription>For leave reported to HR (phone, paper). Rules like notice days are not checked; the balance is.</DialogDescription>
                </DialogHeader>
                <form class="grid gap-3 sm:grid-cols-2" @submit.prevent="add">
                    <label class="text-sm sm:col-span-2"
                        >Employee
                        <select v-model="form.employee_id" required class="mt-1 h-9 w-full rounded border px-2">
                            <option v-for="e in options.employees.filter((x) => x.status === 'active')" :key="e.id" :value="e.id">{{ e.name }} ({{ e.code }})</option>
                        </select>
                    </label>
                    <label class="text-sm sm:col-span-2"
                        >Type
                        <select v-model="form.leave_type_id" required class="mt-1 h-9 w-full rounded border px-2">
                            <option v-for="t in types" :key="t.id" :value="t.id">{{ t.code }} – {{ t.name }}{{ t.is_paid ? '' : ' (unpaid)' }}</option>
                        </select>
                    </label>
                    <label class="text-sm">From<input v-model="form.date_from" type="date" required class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <label class="text-sm">To<input v-model="form.date_to" type="date" required :min="form.date_from" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <label class="flex items-center gap-2 text-sm"><input v-model="form.half_start" type="checkbox" /> First day half</label>
                    <label class="flex items-center gap-2 text-sm"><input v-model="form.half_end" type="checkbox" /> Last day half</label>
                    <p v-if="days" :class="['text-sm sm:col-span-2', days.error ? 'text-red-600' : '']">{{ days.error ?? `${num(days.days)} day(s)` }}</p>
                    <label class="text-sm sm:col-span-2">Reason<input v-model="form.reason" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <label class="flex items-center gap-2 text-sm sm:col-span-2"><input v-model="form.approve" type="checkbox" /> Approved at once</label>
                    <InputError class="sm:col-span-2" :message="Object.values(form.errors)[0]" />
                </form>
                <DialogFooter><Button :disabled="form.processing" @click="add">Save</Button></DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
