<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { toolbarSelectClass } from '@/components/erp/ui';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/AppLayout.vue';
import HrTabs from '@/layouts/hr/HrTabs.vue';
import { getJson } from '@/lib/api';
import { date, dayClass, monthName, num, shiftMonth, WEEKDAYS } from '@/lib/hr';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, ListChecks } from 'lucide-vue-next';
import { computed, reactive, ref, watch } from 'vue';

interface Cell {
    c: string;
    t: string;
    u: number;
    col: string | null;
    m: boolean;
    in: string | null;
    out: string | null;
}
interface Row {
    uuid: string;
    code: string;
    name: string;
    days: Record<string, Cell>;
    sum: { present: number; absent: number; leave: number; unpaid: number; late: number };
}
const props = defineProps<{
    month: string;
    rows: Row[];
    filters: { department: number | null; group: number | null; q: string };
    options: { departments: { id: number; name: string }[]; groups: { id: number; name: string }[] };
    absentIsLop: boolean;
    today: string;
    can: { manage: boolean };
}>();

const breadcrumbs = [
    { title: 'HR', href: '/hr' },
    { title: 'Attendance', href: '/hr/attendance' },
];
const f = reactive({ ...props.filters });
let t: ReturnType<typeof setTimeout> | undefined;
watch(f, () => {
    clearTimeout(t);
    t = setTimeout(() => router.get(route('hr.attendance.index'), { ...f, month: props.month }, { preserveState: true, preserveScroll: true, replace: true }), 250);
});
const goMonth = (d: number) => router.get(route('hr.attendance.index'), { ...f, month: shiftMonth(props.month, d) }, { preserveScroll: true });
const readTimes = () => {
    try {
        return localStorage.getItem('hr.attendance.times') === '1';
    } catch {
        return false;
    }
};
const showTimes = ref(readTimes());
watch(showTimes, (v) => {
    try {
        localStorage.setItem('hr.attendance.times', v ? '1' : '0');
    } catch {
        /* storage not available */
    }
});
const dates = computed(() => Object.keys(props.rows[0]?.days ?? {}));
const dow = (d: string) => (new Date(d + 'T00:00:00').getDay() + 6) % 7;

// ---------------------------------------------------------------- correction dialog
const open = ref(false);
const sel = ref<{ row: Row; date: string } | null>(null);
const detail = ref<{ row: any; punches: any[] } | null>(null);
const form = useForm({ status: 'present' as string | null, in: '', out: '', note: '' });
const openCell = async (row: Row, d: string) => {
    sel.value = { row, date: d };
    detail.value = null;
    open.value = true;
    detail.value = await getJson(route('hr.attendance.day', [row.uuid, d]));
    const r = detail.value?.row;
    form.status = r?.status ?? 'present';
    form.in = r?.in ?? '';
    form.out = r?.out ?? '';
    form.note = r?.note ?? '';
};
const save = (auto = false) => {
    if (!sel.value) return;
    if (auto) form.status = null;
    form.put(route('hr.attendance.update', [sel.value.row.uuid, sel.value.date]), { preserveScroll: true, onSuccess: () => (open.value = false) });
};

// ---------------------------------------------------------------- bulk
const bulkOpen = ref(false);
const bulk = useForm({ employees: [] as string[], from: `${props.month}-01`, to: '', status: 'present' });
const startBulk = () => {
    bulk.employees = props.rows.map((r) => r.uuid);
    const end = new Date(Date.UTC(Number(props.month.slice(0, 4)), Number(props.month.slice(5, 7)), 0)).toISOString().slice(0, 10);
    bulk.to = end < props.today ? end : props.today;
    bulkOpen.value = true;
};
const saveBulk = () => bulk.post(route('hr.attendance.bulk'), { preserveScroll: true, onSuccess: () => (bulkOpen.value = false) });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Attendance" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><HrTabs /></div>

            <div class="flex flex-wrap items-center gap-2">
                <Button size="sm" variant="outline" @click="goMonth(-1)"><ChevronLeft /></Button>
                <b class="w-36 text-center">{{ monthName(month) }}</b>
                <Button size="sm" variant="outline" @click="goMonth(1)"><ChevronRight /></Button>
                <input v-model="f.q" type="search" placeholder="Name or code" :class="[toolbarSelectClass, 'w-44']" />
                <select v-model="f.department" :class="[toolbarSelectClass, 'w-40']">
                    <option :value="null">All departments</option>
                    <option v-for="d in options.departments" :key="d.id" :value="d.id">{{ d.name }}</option>
                </select>
                <select v-model="f.group" :class="[toolbarSelectClass, 'w-36']">
                    <option :value="null">All groups</option>
                    <option v-for="g in options.groups" :key="g.id" :value="g.id">{{ g.name }}</option>
                </select>
                <label class="ml-auto flex items-center gap-1.5 text-sm"
                    ><input v-model="showTimes" type="checkbox" class="size-4" /> Show times (in – out)</label
                >
                <Button v-if="can.manage" variant="outline" @click="startBulk"><ListChecks /> Fill days</Button>
            </div>
            <div class="flex flex-wrap gap-3 text-xs text-muted-foreground">
                <span><b class="rounded bg-green-100 px-1 text-green-800">P</b> present</span>
                <span><b class="rounded bg-yellow-100 px-1 text-yellow-800">L</b> late</span>
                <span><b class="rounded bg-orange-100 px-1 text-orange-800">HD</b> half day</span>
                <span><b class="rounded bg-red-100 px-1 text-red-800">A</b> absent</span>
                <span><b class="px-1">-</b> no record</span>
                <span><b class="rounded bg-sky-100 px-1 text-sky-800">CL</b> leave (paid)</span>
                <span><b class="rounded bg-rose-100 px-1 text-rose-800">LWP</b> unpaid</span>
                <span><b class="rounded bg-violet-100 px-1 text-violet-800">H</b> holiday</span>
                <span><b class="rounded bg-gray-100 px-1">WO</b> weekly off</span>
                <span>• = corrected by HR</span>
                <span v-if="!absentIsLop">Attendance does not reduce pay (HR settings) – only leave without pay does.</span>
            </div>

            <div class="overflow-x-auto rounded-xl border [contain:inline-size]">
                <table class="text-xs">
                    <thead>
                        <tr class="bg-muted">
                            <th class="sticky left-0 z-10 min-w-44 bg-muted px-2 py-1 text-left">Employee</th>
                            <th v-for="d in dates" :key="d" :class="['w-8 px-0.5 py-1 text-center font-normal', d === today ? 'bg-primary/20' : '', dow(d) > 4 ? 'text-muted-foreground' : '']">
                                {{ WEEKDAYS[dow(d)].slice(0, 2) }}<br /><b>{{ Number(d.slice(8)) }}</b>
                            </th>
                            <th class="px-1.5 py-1" title="Days present">P</th>
                            <th class="px-1.5 py-1" title="Days absent">A</th>
                            <th class="px-1.5 py-1" title="Days of leave">Lv</th>
                            <th class="px-1.5 py-1" title="Unpaid days (loss of pay)">LOP</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!rows.length">
                            <td :colspan="dates.length + 5" class="px-3 py-6 text-center text-muted-foreground">No employees.</td>
                        </tr>
                        <tr v-for="r in rows" :key="r.uuid" class="border-t">
                            <td class="sticky left-0 z-10 bg-background px-2 py-0.5 whitespace-nowrap">
                                <Link :href="route('hr.employees.show', r.uuid) + '?tab=attendance'" class="hover:underline">{{ r.name }}</Link>
                                <span class="ml-1 text-muted-foreground">{{ r.code }}</span>
                            </td>
                            <td v-for="(c, d) in r.days" :key="d" class="p-0.5">
                                <button
                                    type="button"
                                    :disabled="!can.manage || c.c === 'NE'"
                                    :class="[
                                        'relative w-full rounded-sm text-[10px] font-semibold',
                                        showTimes ? 'min-h-6 min-w-10 py-0.5 leading-tight' : 'h-6 min-w-7',
                                        dayClass(c.c, c.u),
                                        can.manage ? 'hover:ring-1 hover:ring-primary' : '',
                                    ]"
                                    :title="`${date(String(d))}: ${c.t}${c.in ? ` ${c.in}–${c.out ?? '…'}` : ''}${c.u ? ` · unpaid ${c.u}` : ''}`"
                                    @click="openCell(r, String(d))"
                                >
                                    {{ c.c === 'NE' ? '' : c.c }}
                                    <template v-if="showTimes && c.in">
                                        <span class="block text-[9px] font-normal">{{ c.in }}</span>
                                        <span class="block text-[9px] font-normal">{{ c.out ?? '…' }}</span>
                                    </template>
                                    <span v-if="c.m" class="absolute right-0 top-0 text-[8px]">•</span>
                                </button>
                            </td>
                            <td class="px-1.5 text-right">{{ num(r.sum.present) }}</td>
                            <td class="px-1.5 text-right">{{ r.sum.absent ? num(r.sum.absent) : '' }}</td>
                            <td class="px-1.5 text-right">{{ r.sum.leave ? num(r.sum.leave) : '' }}</td>
                            <td :class="['px-1.5 text-right', r.sum.unpaid ? 'font-semibold text-red-700' : '']">{{ r.sum.unpaid ? num(r.sum.unpaid) : '' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <Dialog :open="open" @update:open="(v: boolean) => (open = v)">
            <DialogContent class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{{ sel?.row.name }} – {{ date(sel?.date) }}</DialogTitle>
                    <DialogDescription>{{ sel ? sel.row.days[sel.date]?.t : '' }}</DialogDescription>
                </DialogHeader>
                <div v-if="!detail" class="py-4 text-sm text-muted-foreground">Loading…</div>
                <template v-else>
                    <div class="max-h-40 overflow-y-auto rounded border text-xs">
                        <div v-if="!detail.punches.length" class="p-2 text-muted-foreground">No punches this day.</div>
                        <div v-for="(p, i) in detail.punches" :key="i" class="flex gap-2 border-t px-2 py-1 first:border-0">
                            <b class="w-16">{{ p.at }}</b><span class="w-14">{{ p.method }}</span>
                            <span :class="p.accepted ? 'text-green-700' : 'text-red-700'">{{ p.accepted ? 'accepted' : 'not accepted' }}</span>
                            <span class="flex-1 text-muted-foreground">{{ p.reason }}{{ p.location ? ` · ${p.location} ${p.distance_m ?? ''} m` : '' }}{{ p.by ? ` · ${p.by}` : '' }}</span>
                        </div>
                    </div>
                    <form class="grid gap-3 sm:grid-cols-3" @submit.prevent="save()">
                        <label class="text-sm sm:col-span-3"
                            >Status
                            <select v-model="form.status" class="mt-1 h-9 w-full rounded border px-2">
                                <option value="present">Present</option>
                                <option value="late">Late (paid)</option>
                                <option value="half_day">Half day</option>
                                <option value="absent">Absent</option>
                                <option value="on_duty">On duty (outside)</option>
                                <option value="work_from_home">Work from home</option>
                            </select>
                        </label>
                        <label class="text-sm">In<input v-model="form.in" type="time" class="mt-1 h-9 w-full rounded border px-2" /></label>
                        <label class="text-sm">Out<input v-model="form.out" type="time" class="mt-1 h-9 w-full rounded border px-2" /></label>
                        <label class="text-sm">Note<input v-model="form.note" class="mt-1 h-9 w-full rounded border px-2" /></label>
                        <InputError class="sm:col-span-3" :message="Object.values(form.errors)[0]" />
                    </form>
                    <p class="text-xs text-muted-foreground">Leave is entered in Leave, not here. A corrected day is not changed by later punches.</p>
                </template>
                <DialogFooter>
                    <Button v-if="detail?.row?.is_manual" variant="ghost" @click="save(true)">Back to automatic</Button>
                    <Button :disabled="form.processing || !detail" @click="save()">Save</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog :open="bulkOpen" @update:open="(v: boolean) => (bulkOpen = v)">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Fill days</DialogTitle>
                    <DialogDescription>For the {{ bulk.employees.length }} employees in the list: every working day without attendance and without leave gets the status below.</DialogDescription>
                </DialogHeader>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="text-sm">From<input v-model="bulk.from" type="date" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <label class="text-sm">To<input v-model="bulk.to" type="date" class="mt-1 h-9 w-full rounded border px-2" /></label>
                    <label class="text-sm sm:col-span-2"
                        >Status
                        <select v-model="bulk.status" class="mt-1 h-9 w-full rounded border px-2">
                            <option value="present">Present</option>
                            <option value="on_duty">On duty</option>
                            <option value="work_from_home">Work from home</option>
                            <option value="absent">Absent</option>
                        </select>
                    </label>
                    <InputError class="sm:col-span-2" :message="Object.values(bulk.errors)[0]" />
                </div>
                <DialogFooter><Button :disabled="bulk.processing" @click="saveBulk">Fill</Button></DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
