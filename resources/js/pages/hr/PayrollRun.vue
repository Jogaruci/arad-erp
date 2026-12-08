<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/AppLayout.vue';
import HrTabs from '@/layouts/hr/HrTabs.vue';
import { dateTime, money, monthName, num, statusClass } from '@/lib/hr';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Banknote, Calculator, ChevronDown, ChevronRight, Download, Lock, LockOpen, Mail, Pencil, Trash2, TriangleAlert } from 'lucide-vue-next';
import { computed, ref } from 'vue';

type Dict = Record<string, any>;
interface Line {
    code: string;
    name: string;
    kind: 'earning' | 'deduction' | 'employer';
    amount: number;
    full_amount: number | null;
    is_manual: boolean;
}
const props = defineProps<{
    run: Dict;
    slips: (Dict & { lines: Line[] })[];
    missing: { uuid: string; code: string; name: string; has_salary: boolean }[];
    heads: { code: string; name: string; kind: string; calc: string }[];
    mailReady: boolean;
    can: { manage: boolean; approve: boolean };
}>();

const title = computed(() => monthName(props.run.period));
const breadcrumbs = computed(() => [
    { title: 'HR', href: '/hr' },
    { title: 'Payroll', href: '/hr/payroll' },
    { title: title.value, href: '' },
]);
const draft = computed(() => props.run.status === 'draft');
const total = (k: string) => props.slips.reduce((s, r) => s + Number(r[k] || 0), 0);
const open = ref<Record<string, boolean>>({});
const post = (name: string, data: Dict = {}, msg?: string) => (!msg || confirm(msg)) && router.post(route(name, props.run.uuid), data, { preserveScroll: true });
const recalc = (uuids?: string[]) => post('hr.payroll.calculate', uuids ? { employees: uuids } : {});
const removeRun = () => confirm(`Remove the payroll of ${title.value}?`) && router.delete(route('hr.payroll.destroy', props.run.uuid));
const removeSlip = (s: Dict) => confirm(`Remove ${s.name} from ${title.value}? (recalculating adds them again)`) && router.delete(route('hr.payslips.destroy', s.uuid), { preserveScroll: true });

// ---------------------------------------------------------------- manual amounts
const editing = ref<(Dict & { lines: Line[] }) | null>(null);
const form = useForm({ lines: [] as { code: string; amount: number | null }[], note: '' });
const manualHeads = computed(() => props.heads.filter((h) => !['reimbursement', 'encashment'].includes(h.calc)));
const edit = (s: Dict & { lines: Line[] }) => {
    editing.value = s;
    form.note = s.note ?? '';
    form.lines = manualHeads.value.map((h) => {
        const l = s.lines.find((x) => x.code === h.code);
        return { code: h.code, amount: l?.is_manual ? l.amount : null };
    });
};
const current = (code: string) => editing.value?.lines.find((l) => l.code === code);
const saveLines = () =>
    form
        .transform((d) => ({ note: d.note, lines: d.lines.filter((l) => l.amount !== null || current(l.code)?.is_manual) }))
        .put(route('hr.payslips.lines', editing.value!.uuid), { preserveScroll: true, onSuccess: () => (editing.value = null) });
const kindLabel: Record<string, string> = { earning: 'Earnings', deduction: 'Deductions', employer: 'Employer (not deducted)' };
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="`Payroll ${title}`" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><HrTabs /></div>

            <div class="flex flex-wrap items-center gap-3 rounded-xl border p-4">
                <div>
                    <h2 class="text-2xl font-semibold">
                        Payroll {{ title }}
                        <span :class="['ml-1 rounded px-2 py-0.5 align-middle text-xs', statusClass[run.status]]">{{ run.status }}</span>
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        {{ slips.length }} payslips<template v-if="run.locked_at"> · locked {{ dateTime(run.locked_at) }}</template><template v-if="run.paid_at"> · paid {{ dateTime(run.paid_at) }}</template>
                    </p>
                </div>
                <div class="ml-auto flex flex-wrap gap-2">
                    <Button v-if="can.manage && draft" variant="outline" @click="recalc()"><Calculator /> Recalculate all</Button>
                    <Button v-if="can.approve && draft" @click="post('hr.payroll.lock', {}, 'Lock this month? Payslips become final, approved reimbursements are marked paid and employees with access can see their payslips.')">
                        <Lock /> Lock
                    </Button>
                    <Button v-if="can.approve && run.status === 'locked'" variant="outline" @click="post('hr.payroll.reopen', {}, 'Open the month for changes again?')"><LockOpen /> Reopen</Button>
                    <Button v-if="can.approve && run.status === 'locked'" @click="post('hr.payroll.paid', {}, 'Mark the salaries of this month as paid (transferred)?')"><Banknote /> Mark paid</Button>
                    <Button v-if="can.manage && !draft" variant="outline" :title="mailReady ? '' : 'E-mail is not set up (Administration → E-mail)'" @click="post('hr.payroll.email', {}, 'Send the payslips that were not sent yet by e-mail?')">
                        <Mail /> Send payslips
                    </Button>
                    <Button variant="outline" as-child><a :href="route('hr.payroll.export', run.uuid)"><Download /> Excel</a></Button>
                    <Button v-if="can.manage && draft" variant="ghost" @click="removeRun"><Trash2 /></Button>
                </div>
            </div>
            <p v-if="!mailReady && !draft" class="text-xs text-amber-700">E-mail is not set up yet (Administration → E-mail, Super Admin) – payslips cannot be sent yet; PDFs can be downloaded.</p>

            <div v-if="missing.length" class="rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm dark:bg-amber-950/30">
                <div class="mb-1 flex items-center gap-2 font-semibold text-amber-900 dark:text-amber-200"><TriangleAlert class="size-4" /> Not in this payroll ({{ missing.length }})</div>
                <span v-for="m in missing" :key="m.uuid" class="mr-3 inline-block">
                    <Link :href="route('hr.employees.show', m.uuid) + '?tab=salary'" class="hover:underline">{{ m.name }}</Link>
                    <span class="text-xs text-muted-foreground"> {{ m.has_salary ? '' : '– no salary set' }}</span>
                </span>
                <Button v-if="can.manage && draft && missing.some((m) => m.has_salary)" size="sm" variant="outline" class="ml-2" @click="recalc(missing.filter((m) => m.has_salary).map((m) => m.uuid))">Add them</Button>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted text-xs uppercase text-muted-foreground">
                        <tr>
                            <th class="w-6"></th>
                            <th class="px-2 py-2 text-left">Employee</th>
                            <th class="px-2 py-2 text-right">Paid days</th>
                            <th class="px-2 py-2 text-right">LOP</th>
                            <th class="px-2 py-2 text-right">Gross</th>
                            <th class="px-2 py-2 text-right">Deductions</th>
                            <th class="px-2 py-2 text-right">Net pay</th>
                            <th class="px-2 py-2 text-right">Cost</th>
                            <th class="px-2 py-2 text-center">Mail</th>
                            <th class="px-2 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!slips.length">
                            <td colspan="10" class="px-3 py-6 text-center text-muted-foreground">No payslips – recalculate.</td>
                        </tr>
                        <template v-for="s in slips" :key="s.uuid">
                            <tr class="border-t hover:bg-muted/30">
                                <td class="pl-2">
                                    <button type="button" class="text-muted-foreground" @click="open[s.uuid] = !open[s.uuid]">
                                        <ChevronDown v-if="open[s.uuid]" class="size-4" /><ChevronRight v-else class="size-4" />
                                    </button>
                                </td>
                                <td class="px-2 py-1.5">
                                    <Link :href="route('hr.employees.show', s.employee_uuid)" class="font-medium hover:underline">{{ s.name }}</Link>
                                    <span class="ml-1 text-xs text-muted-foreground">{{ s.code }}{{ s.department ? ` · ${s.department}` : '' }}</span>
                                    <span v-if="s.lines.some((l: Line) => l.is_manual)" class="ml-1 rounded bg-amber-100 px-1 text-[10px] text-amber-800">manual</span>
                                </td>
                                <td class="px-2 py-1.5 text-right">{{ num(s.paid_days) }} / {{ s.days_in_month }}</td>
                                <td :class="['px-2 py-1.5 text-right', Number(s.lop_days) ? 'font-semibold text-red-700' : '']">{{ Number(s.lop_days) ? num(s.lop_days) : '' }}</td>
                                <td class="px-2 py-1.5 text-right tabular-nums">{{ money(s.gross) }}</td>
                                <td class="px-2 py-1.5 text-right tabular-nums">{{ money(s.total_deductions) }}</td>
                                <td class="px-2 py-1.5 text-right font-semibold tabular-nums">{{ money(s.net_pay) }}</td>
                                <td class="px-2 py-1.5 text-right tabular-nums text-muted-foreground">{{ money(s.employer_cost) }}</td>
                                <td class="px-2 py-1.5 text-center">
                                    <Mail v-if="s.emailed_at" class="mx-auto size-4 text-green-600" />
                                    <span v-else-if="s.email_error" class="text-xs text-red-600" :title="s.email_error">{{ s.email_error.slice(0, 20) }}</span>
                                </td>
                                <td class="px-2 py-1.5 whitespace-nowrap text-right">
                                    <a :href="route('hr.payslips.pdf', s.uuid)" target="_blank" class="mr-2 inline-flex items-center gap-1 text-primary hover:underline"><Download class="size-4" />PDF</a>
                                    <template v-if="can.manage && draft">
                                        <button type="button" class="mr-2 text-muted-foreground hover:text-foreground" title="Manual amounts" @click="edit(s)"><Pencil class="size-4" /></button>
                                        <button type="button" class="text-muted-foreground hover:text-red-600" title="Remove from this month" @click="removeSlip(s)"><Trash2 class="size-4" /></button>
                                    </template>
                                    <button v-if="can.manage && !draft" type="button" class="text-muted-foreground hover:text-foreground" title="Send this payslip" @click="post('hr.payroll.email', { slips: [s.uuid], resend: true })">
                                        <Mail class="size-4" />
                                    </button>
                                </td>
                            </tr>
                            <tr v-if="open[s.uuid]" class="bg-muted/20">
                                <td></td>
                                <td colspan="9" class="px-2 py-2">
                                    <div class="grid gap-4 text-xs md:grid-cols-3">
                                        <div v-for="k in ['earning', 'deduction', 'employer']" :key="k">
                                            <div class="mb-1 font-semibold">{{ kindLabel[k] }}</div>
                                            <div v-for="l in s.lines.filter((x: Line) => x.kind === k)" :key="l.code" class="flex justify-between gap-2 border-b py-0.5">
                                                <span>{{ l.name }}<span v-if="l.is_manual" class="ml-1 text-amber-700">(manual)</span></span>
                                                <span class="tabular-nums"><span v-if="l.full_amount !== null && l.full_amount !== l.amount" class="mr-1 text-muted-foreground line-through">{{ money(l.full_amount) }}</span>{{ money(l.amount) }}</span>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="mt-2 text-xs text-muted-foreground">
                                        Present {{ num(s.attendance?.present) }} · absent {{ num(s.attendance?.absent) }} · no record {{ num(s.attendance?.no_record) }} · holidays {{ s.attendance?.holidays }} · weekly offs {{ s.attendance?.weekly_offs }}
                                        <template v-for="(d, c) in s.attendance?.leave ?? {}" :key="c"> · {{ c }} {{ num(d) }}</template>
                                        <template v-if="s.attendance?.not_employed"> · not employed {{ s.attendance.not_employed }}</template>
                                        <template v-if="s.note"> · Note: {{ s.note }}</template>
                                    </div>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                    <tfoot v-if="slips.length" class="border-t-2 font-semibold">
                        <tr>
                            <td></td>
                            <td class="px-2 py-2">Total</td>
                            <td colspan="2"></td>
                            <td class="px-2 py-2 text-right">{{ money(total('gross')) }}</td>
                            <td class="px-2 py-2 text-right">{{ money(total('total_deductions')) }}</td>
                            <td class="px-2 py-2 text-right">{{ money(total('net_pay')) }}</td>
                            <td class="px-2 py-2 text-right">{{ money(total('employer_cost')) }}</td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

        <Dialog :open="!!editing" @update:open="(v: boolean) => !v && (editing = null)">
            <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>{{ editing?.name }} – {{ title }}</DialogTitle>
                    <DialogDescription>Enter an amount to set or change a pay head for this month (bonus, overtime, advance recovery, TDS …). Empty = calculated value.</DialogDescription>
                </DialogHeader>
                <table class="w-full text-sm">
                    <tbody>
                        <tr v-for="l in form.lines" :key="l.code" class="border-t">
                            <td class="py-1 pr-2">
                                {{ heads.find((h) => h.code === l.code)?.name }}
                                <span class="text-xs text-muted-foreground">{{ heads.find((h) => h.code === l.code)?.kind }}</span>
                            </td>
                            <td class="py-1 pr-2 text-right text-xs text-muted-foreground tabular-nums">{{ current(l.code) && !current(l.code)?.is_manual ? money(current(l.code)?.amount) : '' }}</td>
                            <td class="w-36 py-1"><input v-model.number="l.amount" type="number" step="0.01" min="0" class="h-8 w-full rounded border px-2 text-right" @change="l.amount = ($event.target as HTMLInputElement).value === '' ? null : l.amount" /></td>
                        </tr>
                    </tbody>
                </table>
                <label class="block text-sm">Note on the payslip<input v-model="form.note" class="mt-1 h-9 w-full rounded border px-2" /></label>
                <InputError :message="Object.values(form.errors)[0]" />
                <DialogFooter><Button :disabled="form.processing" @click="saveLines">Save and recalculate</Button></DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
