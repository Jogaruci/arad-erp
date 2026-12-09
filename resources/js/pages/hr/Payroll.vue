<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import HrTabs from '@/layouts/hr/HrTabs.vue';
import { money, monthName, MONTHS, num, statusClass } from '@/lib/hr';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Calculator, Download, Mail, Star } from 'lucide-vue-next';
import { computed, reactive, watch } from 'vue';

type Dict = Record<string, any>;
const props = defineProps<{
    runs: Dict[];
    latest: string | null;
    slips: Dict[];
    filtered: boolean;
    filters: { year: number | null; month: number | null; employee: number | null; department: number | null };
    nextMonth: string;
    options: { departments: { id: number; name: string }[]; employees: { id: number; code: string; name: string }[] };
    can: { manage: boolean; approve: boolean };
}>();

const breadcrumbs = [
    { title: 'HR', href: '/hr' },
    { title: 'Payroll', href: '/hr/payroll' },
];
const f = reactive({ ...props.filters });
watch(f, () => router.get(route('hr.payroll.index'), { ...f }, { preserveState: true, preserveScroll: true, replace: true }));
const years = computed(() => [...new Set(props.runs.map((r) => Number(String(r.period).slice(0, 4))))]);
const form = useForm({ month: props.nextMonth });
const create = () => form.post(route('hr.payroll.store'));
const latestRun = computed(() => props.runs[0]);
const total = (k: string) => props.slips.reduce((s, r) => s + Number(r[k] || 0), 0);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Payroll" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><HrTabs /></div>

            <div class="grid gap-3 lg:grid-cols-[1fr_340px]">
                <!-- latest month -->
                <div v-if="latestRun" class="flex flex-wrap items-center gap-4 rounded-xl border-2 border-primary bg-primary/5 p-4">
                    <div>
                        <div class="flex items-center gap-1 text-xs font-semibold uppercase tracking-wide text-primary"><Star class="size-3.5 fill-current" /> Latest month</div>
                        <Link :href="route('hr.payroll.show', latestRun.uuid)" class="text-2xl font-semibold hover:underline">{{ monthName(latestRun.period) }}</Link>
                        <span :class="['ml-2 rounded px-1.5 py-0.5 align-middle text-xs', statusClass[latestRun.status]]">{{ latestRun.status }}</span>
                    </div>
                    <div class="ml-auto grid grid-cols-2 gap-x-6 gap-y-1 text-sm sm:grid-cols-4">
                        <div><span class="block text-xs text-muted-foreground">Employees</span><b>{{ latestRun.slips }}</b></div>
                        <div><span class="block text-xs text-muted-foreground">Gross</span><b>₹ {{ money(latestRun.gross, 0) }}</b></div>
                        <div><span class="block text-xs text-muted-foreground">Net pay</span><b>₹ {{ money(latestRun.net, 0) }}</b></div>
                        <div><span class="block text-xs text-muted-foreground">Cost to company</span><b>₹ {{ money(latestRun.cost, 0) }}</b></div>
                    </div>
                </div>
                <div v-else class="rounded-xl border p-4 text-sm text-muted-foreground">No payroll yet. Set the salary of the employees (employee page → Salary), then calculate the first month.</div>

                <form v-if="can.manage" class="space-y-2 rounded-xl border p-4" @submit.prevent="create">
                    <h3 class="font-semibold">Calculate a month</h3>
                    <div class="flex flex-wrap gap-2">
                        <input v-model="form.month" type="month" required class="h-9 min-w-0 flex-1 basis-36 rounded border px-2" />
                        <Button type="submit" class="shrink-0" :disabled="form.processing"><Calculator /> Calculate</Button>
                    </div>
                    <InputError :message="form.errors.month" />
                    <p class="text-xs text-muted-foreground">Uses salaries, leave, attendance, holidays, reimbursements and encashments of the month. A month can be recalculated until it is locked.</p>
                </form>
            </div>

            <!-- all months -->
            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted text-xs uppercase text-muted-foreground">
                        <tr>
                            <th class="px-3 py-2 text-left">Month</th>
                            <th class="px-2 py-2 text-left">Status</th>
                            <th class="px-2 py-2 text-right">Employees</th>
                            <th class="px-2 py-2 text-right">Gross</th>
                            <th class="px-2 py-2 text-right">Deductions</th>
                            <th class="px-2 py-2 text-right">Net pay</th>
                            <th class="px-2 py-2 text-right">Cost to company</th>
                            <th class="px-2 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!runs.length">
                            <td colspan="8" class="px-3 py-6 text-center text-muted-foreground">No months yet.</td>
                        </tr>
                        <tr v-for="(r, i) in runs" :key="r.uuid" :class="['border-t', i === 0 ? 'bg-primary/10 font-semibold' : '']">
                            <td class="px-3 py-1.5">
                                <Link :href="route('hr.payroll.show', r.uuid)" class="hover:underline">{{ monthName(r.period) }}</Link>
                                <span v-if="i === 0" class="ml-2 rounded bg-primary px-1.5 text-[10px] uppercase text-primary-foreground">latest</span>
                            </td>
                            <td class="px-2 py-1.5"><span :class="['rounded px-1.5 py-0.5 text-xs font-normal', statusClass[r.status]]">{{ r.status }}</span></td>
                            <td class="px-2 py-1.5 text-right">{{ r.slips }}</td>
                            <td class="px-2 py-1.5 text-right tabular-nums">{{ money(r.gross) }}</td>
                            <td class="px-2 py-1.5 text-right tabular-nums">{{ money(r.deductions) }}</td>
                            <td class="px-2 py-1.5 text-right tabular-nums">{{ money(r.net) }}</td>
                            <td class="px-2 py-1.5 text-right tabular-nums">{{ money(r.cost) }}</td>
                            <td class="px-2 py-1.5 text-right">
                                <a :href="route('hr.payroll.export', r.uuid)" class="inline-flex items-center gap-1 text-xs text-primary hover:underline"><Download class="size-3.5" /> Excel</a>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- payslip search -->
            <div class="flex flex-wrap items-center gap-2 pt-2">
                <h3 class="mr-2 font-semibold">Payslips</h3>
                <select v-model="f.year" :class="[toolbarSelectClass, 'w-28']">
                    <option :value="null">All years</option>
                    <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
                </select>
                <select v-model="f.month" :class="[toolbarSelectClass, 'w-36']">
                    <option :value="null">All months</option>
                    <option v-for="(m, i) in MONTHS" :key="m" :value="i + 1">{{ m }}</option>
                </select>
                <select v-model="f.employee" :class="[toolbarSelectClass, 'w-52']">
                    <option :value="null">All employees</option>
                    <option v-for="e in options.employees" :key="e.id" :value="e.id">{{ e.name }} ({{ e.code }})</option>
                </select>
                <select v-model="f.department" :class="[toolbarSelectClass, 'w-40']">
                    <option :value="null">All departments</option>
                    <option v-for="d in options.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                </select>
                <span class="text-xs text-muted-foreground">{{ filtered ? `${slips.length} payslip(s)` : `latest month (${monthName(latest)})` }}</span>
            </div>
            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted text-xs uppercase text-muted-foreground">
                        <tr>
                            <th class="px-3 py-2 text-left">Month</th>
                            <th class="px-2 py-2 text-left">Employee</th>
                            <th class="px-2 py-2 text-right">Paid days</th>
                            <th class="px-2 py-2 text-right">LOP</th>
                            <th class="px-2 py-2 text-right">Gross</th>
                            <th class="px-2 py-2 text-right">Deductions</th>
                            <th class="px-2 py-2 text-right">Net pay</th>
                            <th class="px-2 py-2 text-center" title="Sent by e-mail">Mail</th>
                            <th class="px-2 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!slips.length">
                            <td colspan="9" class="px-3 py-6 text-center text-muted-foreground">No payslips.</td>
                        </tr>
                        <tr v-for="s in slips" :key="s.uuid" :class="['border-t', s.period === latest ? 'bg-primary/5' : '']">
                            <td class="px-3 py-1.5 whitespace-nowrap">
                                <Link :href="route('hr.payroll.show', s.run)" class="hover:underline">{{ monthName(s.period) }}</Link>
                                <span v-if="s.period === latest" class="ml-1 rounded bg-primary px-1 text-[10px] uppercase text-primary-foreground">latest</span>
                            </td>
                            <td class="px-2 py-1.5"><Link :href="route('hr.employees.show', s.employee_uuid) + '?tab=payslips'" class="hover:underline">{{ s.name }}</Link> <span class="text-xs text-muted-foreground">{{ s.code }}</span></td>
                            <td class="px-2 py-1.5 text-right">{{ num(s.paid_days) }}</td>
                            <td class="px-2 py-1.5 text-right">{{ Number(s.lop_days) ? num(s.lop_days) : '' }}</td>
                            <td class="px-2 py-1.5 text-right tabular-nums">{{ money(s.gross) }}</td>
                            <td class="px-2 py-1.5 text-right tabular-nums">{{ money(s.total_deductions) }}</td>
                            <td class="px-2 py-1.5 text-right font-semibold tabular-nums">{{ money(s.net_pay) }}</td>
                            <td class="px-2 py-1.5 text-center"><Mail v-if="s.emailed_at" class="mx-auto size-4 text-green-600" /><span v-else-if="s.email_error" class="text-xs text-red-600" :title="s.email_error">!</span></td>
                            <td class="px-2 py-1.5 text-right"><a :href="route('hr.payslips.pdf', s.uuid)" target="_blank" class="inline-flex items-center gap-1 text-primary hover:underline"><Download class="size-4" />PDF</a></td>
                        </tr>
                    </tbody>
                    <tfoot v-if="slips.length > 1" class="border-t-2 font-semibold">
                        <tr>
                            <td class="px-3 py-1.5" colspan="4">Total</td>
                            <td class="px-2 py-1.5 text-right">{{ money(total('gross')) }}</td>
                            <td class="px-2 py-1.5 text-right">{{ money(total('total_deductions')) }}</td>
                            <td class="px-2 py-1.5 text-right">{{ money(total('net_pay')) }}</td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
