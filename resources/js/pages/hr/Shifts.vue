<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import HrTabs from '@/layouts/hr/HrTabs.vue';
import { date, monthName, shiftMonth, WEEKDAYS } from '@/lib/hr';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, Plus, Trash2 } from 'lucide-vue-next';
import { computed, reactive, ref, watch } from 'vue';

interface Shift {
    id: number;
    name: string;
    is_active: boolean;
    start_time: string;
    end_time: string;
    color: string;
    is_default: boolean;
}
const props = defineProps<{
    month: string;
    roster: { uuid: string; code: string; name: string; days: Record<string, { shift: number | null; off: boolean; holiday: string | null }> }[];
    assignments: { id: number; date_from: string; date_to: string | null; note: string | null; shift: string; color: string; employee: string | null; code: string | null; group: string | null }[];
    filters: { group: number | null; department: number | null };
    options: { shifts: Shift[]; groups: { id: number; name: string }[]; departments: { id: number; name: string }[]; employees: { id: number; code: string; name: string; status: string }[] };
    can: { manage: boolean };
}>();

const breadcrumbs = [
    { title: 'HR', href: '/hr' },
    { title: 'Work shifts', href: '/hr/shifts' },
];
const f = reactive({ ...props.filters });
watch(f, () => router.get(route('hr.shifts.index'), { ...f, month: props.month }, { preserveState: true, preserveScroll: true }));
const goMonth = (d: number) => router.get(route('hr.shifts.index'), { ...f, month: shiftMonth(props.month, d) }, { preserveScroll: true });
const shiftById = computed(() => Object.fromEntries(props.options.shifts.map((s) => [s.id, s])));
const dates = computed(() => Object.keys(props.roster[0]?.days ?? {}));
const dow = (d: string) => (new Date(d + 'T00:00:00').getDay() + 6) % 7;

const form = useForm({
    shift_id: props.options.shifts.find((s) => s.is_active && !s.is_default)?.id ?? props.options.shifts[0]?.id ?? null,
    target: 'employees' as 'employees' | 'groups',
    employee_ids: [] as number[],
    group_ids: [] as number[],
    date_from: new Date().toISOString().slice(0, 10),
    date_to: '',
    note: '',
});
const search = ref('');
const pickable = computed(() => props.options.employees.filter((e) => e.status === 'active' && (!search.value || `${e.name} ${e.code}`.toLowerCase().includes(search.value.toLowerCase()))));
const assign = () => form.post(route('hr.shifts.store'), { preserveScroll: true, onSuccess: () => form.reset('employee_ids', 'group_ids', 'note') });
const endAssignment = (id: number, value: string) => router.put(route('hr.shifts.update', id), { date_to: value || null }, { preserveScroll: true });
const remove = (id: number) => confirm('Remove this assignment?') && router.delete(route('hr.shifts.destroy', id), { preserveScroll: true });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Work shifts" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><HrTabs /></div>

            <div class="flex flex-wrap items-center gap-2">
                <Button size="sm" variant="outline" @click="goMonth(-1)"><ChevronLeft /></Button>
                <b class="w-36 text-center">{{ monthName(month) }}</b>
                <Button size="sm" variant="outline" @click="goMonth(1)"><ChevronRight /></Button>
                <select v-model="f.group" :class="[toolbarSelectClass, 'w-40']">
                    <option :value="null">All groups</option>
                    <option v-for="g in options.groups" :key="g.id" :value="g.id">{{ g.name }}</option>
                </select>
                <select v-model="f.department" :class="[toolbarSelectClass, 'w-40']">
                    <option :value="null">All departments</option>
                    <option v-for="d in options.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                </select>
                <div class="ml-auto flex flex-wrap gap-2 text-xs">
                    <span v-for="s in options.shifts.filter((x) => x.is_active)" :key="s.id" class="flex items-center gap-1">
                        <span class="size-3 rounded" :style="{ background: s.color }" /> {{ s.name }} {{ s.start_time?.slice(0, 5) }}–{{ s.end_time?.slice(0, 5) }}{{ s.is_default ? ' (default)' : '' }}
                    </span>
                    <Link v-if="can.manage" :href="route('hr.settings.index', { section: 'shifts' })" class="text-primary hover:underline">Edit shifts</Link>
                </div>
            </div>

            <div class="overflow-x-auto rounded-xl border [contain:inline-size]">
                <table class="text-xs">
                    <thead>
                        <tr class="bg-muted">
                            <th class="sticky left-0 z-10 min-w-44 bg-muted px-2 py-1 text-left">Employee</th>
                            <th v-for="d in dates" :key="d" :class="['w-7 px-0.5 py-1 text-center font-normal', dow(d) > 4 ? 'text-muted-foreground' : '']">
                                {{ WEEKDAYS[dow(d)].slice(0, 2) }}<br /><b>{{ Number(d.slice(8)) }}</b>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!roster.length">
                            <td :colspan="dates.length + 1" class="px-3 py-6 text-center text-muted-foreground">No active employees.</td>
                        </tr>
                        <tr v-for="r in roster" :key="r.uuid" class="border-t">
                            <td class="sticky left-0 z-10 bg-background px-2 py-0.5 whitespace-nowrap">
                                <Link :href="route('hr.employees.show', r.uuid)" class="hover:underline">{{ r.name }}</Link>
                            </td>
                            <td v-for="(d, k) in r.days" :key="k" class="p-0.5" :title="d.holiday ?? (d.off ? 'Weekly off' : (d.shift && shiftById[d.shift]?.name) || '')">
                                <div
                                    :class="['h-5 rounded-sm text-center text-[10px] leading-5', d.holiday ? 'bg-violet-200 text-violet-800' : d.off ? 'bg-gray-100 text-gray-400' : 'text-white']"
                                    :style="!d.off && !d.holiday && d.shift ? { background: shiftById[d.shift]?.color } : {}"
                                >
                                    {{ d.holiday ? 'H' : d.off ? 'WO' : (d.shift && shiftById[d.shift]?.name.slice(0, 2)) || '' }}
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="grid gap-4 xl:grid-cols-[420px_1fr]">
                <form v-if="can.manage" class="space-y-2 rounded-xl border p-3" @submit.prevent="assign">
                    <h3 class="font-semibold">Assign a shift</h3>
                    <label class="block text-sm"
                        >Shift
                        <select v-model="form.shift_id" class="mt-1 h-9 w-full rounded border px-2">
                            <option v-for="s in options.shifts.filter((x) => x.is_active)" :key="s.id" :value="s.id">{{ s.name }} ({{ s.start_time?.slice(0, 5) }}–{{ s.end_time?.slice(0, 5) }})</option>
                        </select>
                    </label>
                    <div class="flex gap-4 text-sm">
                        <label class="flex items-center gap-1"><input v-model="form.target" type="radio" value="employees" /> Employees</label>
                        <label class="flex items-center gap-1"><input v-model="form.target" type="radio" value="groups" /> Whole groups</label>
                    </div>
                    <div v-if="form.target === 'employees'">
                        <input v-model="search" type="search" placeholder="Search" class="mb-1 h-8 w-full rounded border px-2 text-sm" />
                        <div class="max-h-48 overflow-y-auto rounded border p-1 text-sm">
                            <label v-for="e in pickable" :key="e.id" class="flex items-center gap-2 px-1"><input v-model="form.employee_ids" type="checkbox" :value="e.id" /> {{ e.name }} <span class="text-xs text-muted-foreground">{{ e.code }}</span></label>
                        </div>
                        <span class="text-xs text-muted-foreground">{{ form.employee_ids.length }} chosen</span>
                    </div>
                    <div v-else class="max-h-48 overflow-y-auto rounded border p-1 text-sm">
                        <label v-for="g in options.groups" :key="g.id" class="flex items-center gap-2 px-1"><input v-model="form.group_ids" type="checkbox" :value="g.id" /> {{ g.name }}</label>
                        <p v-if="!options.groups.length" class="p-2 text-xs text-muted-foreground">No groups – add them in Settings.</p>
                    </div>
                    <div class="flex gap-2">
                        <label class="text-sm">From<input v-model="form.date_from" type="date" required class="mt-1 block h-9 rounded border px-2" /></label>
                        <label class="text-sm">To (empty = until changed)<input v-model="form.date_to" type="date" class="mt-1 block h-9 rounded border px-2" /></label>
                    </div>
                    <input v-model="form.note" placeholder="Note (optional)" class="h-9 w-full rounded border px-2 text-sm" />
                    <InputError :message="Object.values(form.errors)[0]" />
                    <Button type="submit" :disabled="form.processing"><Plus /> Assign</Button>
                    <p class="text-xs text-muted-foreground">A later assignment wins over an earlier one; an employee's own assignment wins over the group's. Without any: the default shift.</p>
                </form>

                <div class="overflow-x-auto rounded-xl border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted text-left text-xs uppercase text-muted-foreground">
                            <tr>
                                <th class="px-3 py-2">Shift</th>
                                <th class="px-2 py-2">For</th>
                                <th class="px-2 py-2">From</th>
                                <th class="px-2 py-2">To</th>
                                <th class="px-2 py-2">Note</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!assignments.length">
                                <td colspan="6" class="px-3 py-6 text-center text-muted-foreground">Everybody works the default shift.</td>
                            </tr>
                            <tr v-for="a in assignments" :key="a.id" class="border-t">
                                <td class="px-3 py-1.5"><span class="mr-1.5 inline-block size-2.5 rounded" :style="{ background: a.color }" />{{ a.shift }}</td>
                                <td class="px-2 py-1.5">{{ a.employee ? `${a.employee} (${a.code})` : `Group: ${a.group}` }}</td>
                                <td class="px-2 py-1.5">{{ date(a.date_from) }}</td>
                                <td class="px-2 py-1.5">
                                    <input v-if="can.manage" type="date" :value="a.date_to ?? ''" class="h-7 rounded border px-1 text-xs" @change="endAssignment(a.id, ($event.target as HTMLInputElement).value)" />
                                    <span v-else>{{ a.date_to ? date(a.date_to) : '–' }}</span>
                                </td>
                                <td class="px-2 py-1.5 text-xs">{{ a.note }}</td>
                                <td class="px-2 py-1.5"><button v-if="can.manage" type="button" class="text-muted-foreground hover:text-red-600" @click="remove(a.id)"><Trash2 class="size-4" /></button></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
