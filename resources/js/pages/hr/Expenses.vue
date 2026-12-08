<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/AppLayout.vue';
import HrTabs from '@/layouts/hr/HrTabs.vue';
import { date, money, monthName, statusClass } from '@/lib/hr';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Banknote, Check, Paperclip, X } from 'lucide-vue-next';
import { reactive, ref, watch } from 'vue';

type Dict = Record<string, any>;
const props = defineProps<{
    rows: Dict[];
    totals: { status: string; n: number; amount: number }[];
    filters: { status: string; employee: number | null; category: number | null; month: string | null; q: string };
    categories: { id: number; name: string }[];
    options: { employees: { id: number; code: string; name: string }[] };
    thisMonth: string;
    can: { manage: boolean };
}>();

const breadcrumbs = [
    { title: 'HR', href: '/hr' },
    { title: 'Expenses', href: '/hr/expenses' },
];
const f = reactive({ ...props.filters });
let t: ReturnType<typeof setTimeout> | undefined;
watch(f, () => {
    clearTimeout(t);
    t = setTimeout(() => router.get(route('hr.expenses.index'), { ...f }, { preserveState: true, preserveScroll: true, replace: true }), 250);
});
const sum = (s: string) => props.totals.find((x) => x.status === s);

const approving = ref<Dict | null>(null);
const form = useForm({ approved_amount: 0, pay_via: 'payroll', payroll_month: props.thisMonth, note: '' });
const approve = (r: Dict) => {
    approving.value = r;
    form.approved_amount = Number(r.amount);
    form.pay_via = 'payroll';
    form.payroll_month = props.thisMonth;
    form.note = '';
};
const saveApprove = () => form.post(route('hr.expenses.approve', approving.value!.uuid), { preserveScroll: true, onSuccess: () => (approving.value = null) });
const reject = (r: Dict) => {
    const note = prompt(`Reason for rejecting ${r.number}:`, '');
    if (note && note.trim()) router.post(route('hr.expenses.reject', r.uuid), { note }, { preserveScroll: true });
};
const paid = (r: Dict) => {
    const note = prompt(`Paid ${r.number} outside the salary (cash / bank)? Note:`, '');
    if (note !== null) router.post(route('hr.expenses.paid', r.uuid), { note }, { preserveScroll: true });
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Expenses" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><HrTabs /></div>

            <div class="grid gap-2 sm:grid-cols-4">
                <button
                    v-for="s in ['submitted', 'approved', 'paid', 'rejected']"
                    :key="s"
                    type="button"
                    :class="['rounded-xl border p-3 text-left', f.status === s ? 'border-primary ring-1 ring-primary' : '']"
                    @click="f.status = s"
                >
                    <div class="text-xs uppercase text-muted-foreground">{{ s === 'submitted' ? 'Waiting for approval' : s === 'approved' ? 'Approved, to be paid' : s }}</div>
                    <div class="text-lg font-semibold">₹ {{ money(sum(s)?.amount ?? 0) }}</div>
                    <div class="text-xs text-muted-foreground">{{ sum(s)?.n ?? 0 }} claim(s){{ f.month ? ` · ${monthName(f.month)}` : '' }}</div>
                </button>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <input v-model="f.q" type="search" placeholder="Search description / number" :class="[toolbarSelectClass, 'w-56']" />
                <select v-model="f.status" :class="[toolbarSelectClass, 'w-36']">
                    <option value="submitted">Waiting</option>
                    <option value="approved">Approved</option>
                    <option value="paid">Paid</option>
                    <option value="rejected">Rejected</option>
                    <option value="cancelled">Cancelled</option>
                    <option value="all">All</option>
                </select>
                <select v-model="f.employee" :class="[toolbarSelectClass, 'w-48']">
                    <option :value="null">All employees</option>
                    <option v-for="e in options.employees" :key="e.id" :value="e.id">{{ e.name }}</option>
                </select>
                <select v-model="f.category" :class="[toolbarSelectClass, 'w-40']">
                    <option :value="null">All categories</option>
                    <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
                </select>
                <input v-model="f.month" type="month" :class="toolbarSelectClass" title="Month of the expense" />
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted text-left text-xs uppercase text-muted-foreground">
                        <tr>
                            <th class="px-3 py-2">Claim</th>
                            <th class="px-2 py-2">Employee</th>
                            <th class="px-2 py-2">Category</th>
                            <th class="px-2 py-2">Description</th>
                            <th class="px-2 py-2 text-right">Amount</th>
                            <th class="px-2 py-2">Status</th>
                            <th class="px-2 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!rows.length">
                            <td colspan="7" class="px-3 py-8 text-center text-muted-foreground">No claims.</td>
                        </tr>
                        <tr v-for="r in rows" :key="r.uuid" class="border-t align-top">
                            <td class="px-3 py-1.5 whitespace-nowrap"><span class="font-mono text-xs">{{ r.number }}</span><br />{{ date(r.expense_date) }}</td>
                            <td class="px-2 py-1.5"><Link :href="route('hr.employees.show', r.employee_uuid)" class="hover:underline">{{ r.name }}</Link><br /><span class="text-xs text-muted-foreground">{{ r.code }}</span></td>
                            <td class="px-2 py-1.5">{{ r.category }}</td>
                            <td class="max-w-sm px-2 py-1.5">
                                {{ r.description }}
                                <div class="flex flex-wrap gap-2">
                                    <a v-for="file in r.files" :key="file.uuid" :href="route('hr.files.show', file.uuid)" target="_blank" class="inline-flex items-center gap-0.5 text-xs text-primary hover:underline">
                                        <Paperclip class="size-3" />{{ file.name }}
                                    </a>
                                </div>
                            </td>
                            <td class="px-2 py-1.5 text-right tabular-nums whitespace-nowrap">
                                ₹ {{ money(r.amount) }}
                                <span v-if="r.approved_amount !== null && Number(r.approved_amount) !== Number(r.amount)" class="block text-xs text-green-700">approved {{ money(r.approved_amount) }}</span>
                            </td>
                            <td class="px-2 py-1.5">
                                <span :class="['rounded px-1.5 py-0.5 text-xs', statusClass[r.status]]">{{ r.status === 'submitted' ? 'waiting' : r.status }}</span>
                                <span v-if="r.status === 'approved' && r.pay_via === 'payroll'" class="block text-xs text-muted-foreground">with salary {{ monthName(r.payroll_month) }}</span>
                                <span v-if="r.paid_note" class="block text-xs text-muted-foreground">{{ r.paid_note }}</span>
                                <span v-if="r.decision_note" class="block text-xs text-muted-foreground">{{ r.decided_by }}: {{ r.decision_note }}</span>
                            </td>
                            <td class="px-2 py-1.5 whitespace-nowrap text-right">
                                <template v-if="r.can_decide">
                                    <Button size="sm" class="bg-green-600 hover:bg-green-700" @click="approve(r)"><Check /> Approve</Button>
                                    <Button size="sm" variant="ghost" class="text-red-600" @click="reject(r)"><X /></Button>
                                </template>
                                <Button v-if="can.manage && r.status === 'approved'" size="sm" variant="outline" @click="paid(r)"><Banknote /> Paid</Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Dialog :open="!!approving" @update:open="(v: boolean) => !v && (approving = null)">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Approve {{ approving?.number }}</DialogTitle>
                    <DialogDescription>{{ approving?.name }} · {{ approving?.category }} · ₹ {{ money(approving?.amount) }}</DialogDescription>
                </DialogHeader>
                <div class="grid gap-3">
                    <label class="text-sm">Approved amount ₹<input v-model.number="form.approved_amount" type="number" step="0.01" min="0" :max="approving?.amount" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <div class="flex gap-4 text-sm">
                        <label class="flex items-center gap-1"><input v-model="form.pay_via" type="radio" value="payroll" /> Pay with the salary</label>
                        <label class="flex items-center gap-1"><input v-model="form.pay_via" type="radio" value="direct" /> Pay directly</label>
                    </div>
                    <label v-if="form.pay_via === 'payroll'" class="text-sm">Salary of the month<input v-model="form.payroll_month" type="month" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <label class="text-sm">Note<input v-model="form.note" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <InputError :message="Object.values(form.errors)[0]" />
                </div>
                <DialogFooter><Button :disabled="form.processing" @click="saveApprove">Approve</Button></DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
