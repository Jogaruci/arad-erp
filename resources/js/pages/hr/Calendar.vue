<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import HrTabs from '@/layouts/hr/HrTabs.vue';
import { date, MONTHS, WEEKDAYS } from '@/lib/hr';
import { Head, router, useForm } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, Copy, Plus, Trash2 } from 'lucide-vue-next';
import { computed, ref } from 'vue';

interface Holiday {
    id: number;
    date: string;
    name: string;
    kind: 'public' | 'company' | 'optional';
    version: number;
}
const props = defineProps<{
    year: number;
    holidays: Holiday[];
    weeklyOffs: string[];
    shift: { id: number; name: string } | null;
    shifts: { id: number; name: string }[];
    leaves: Record<string, number>;
    can: { manage: boolean; leaves: boolean };
}>();

const breadcrumbs = [
    { title: 'HR', href: '/hr' },
    { title: 'Calendar', href: '/hr/calendar' },
];
const go = (year: number, shift?: number) => router.get(route('hr.calendar'), { year, shift: shift ?? props.shift?.id }, { preserveScroll: true });
const byDate = computed(() => {
    const m: Record<string, Holiday[]> = {};
    props.holidays.forEach((h) => (m[h.date] ??= []).push(h));
    return m;
});
const offs = computed(() => new Set(props.weeklyOffs));
const months = computed(() =>
    MONTHS.map((name, mi) => {
        const first = new Date(Date.UTC(props.year, mi, 1));
        const days = new Date(Date.UTC(props.year, mi + 1, 0)).getUTCDate();
        const pad = (first.getUTCDay() + 6) % 7;
        const cells: (string | null)[] = Array(pad).fill(null);
        for (let d = 1; d <= days; d++) cells.push(`${props.year}-${String(mi + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`);
        return { name, cells };
    }),
);
const today = new Date().toISOString().slice(0, 10);
const kindClass: Record<string, string> = { public: 'bg-violet-500 text-white', company: 'bg-sky-500 text-white', optional: 'bg-amber-200 text-amber-900' };
const workingDays = computed(() => {
    let n = 0;
    months.value.forEach((m) => m.cells.forEach((c) => c && !offs.value.has(c) && !(byDate.value[c] ?? []).some((h) => h.kind !== 'optional') && n++));
    return n;
});

const form = useForm({ rows: [{ date: '', name: '', kind: 'public' as Holiday['kind'] }] });
const add = () => form.post(route('hr.calendar.store'), { preserveScroll: true, onSuccess: () => form.reset() });
const pasteOpen = ref(false);
const paste = useForm({ text: '', kind: 'public' });
const savePaste = () => paste.post(route('hr.calendar.paste'), { preserveScroll: true, onSuccess: () => ((pasteOpen.value = false), paste.reset()) });
const edit = (h: Holiday, field: 'name' | 'kind' | 'date', value: string) => router.put(route('hr.calendar.update', h.id), { ...h, [field]: value }, { preserveScroll: true });
const remove = (h: Holiday) => confirm(`Remove ${h.name}?`) && router.delete(route('hr.calendar.destroy', h.id), { preserveScroll: true });
const copyPrev = () => router.post(route('hr.calendar.copy'), { year: props.year }, { preserveScroll: true });
const clickDay = (d: string) => {
    if (!props.can.manage) return;
    form.rows[0].date = d;
    document.getElementById('hname')?.focus();
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="`Calendar ${year}`" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><HrTabs /></div>

            <div class="flex flex-wrap items-center gap-2">
                <Button size="sm" variant="outline" @click="go(year - 1)"><ChevronLeft /></Button>
                <h2 class="w-20 text-center text-xl font-semibold">{{ year }}</h2>
                <Button size="sm" variant="outline" @click="go(year + 1)"><ChevronRight /></Button>
                <label class="ml-4 text-sm"
                    >Weekly offs of the shift
                    <select class="ml-1 h-8 rounded border px-2" :value="shift?.id" @change="go(year, Number(($event.target as HTMLSelectElement).value))">
                        <option v-for="s in shifts" :key="s.id" :value="s.id">{{ s.name }}</option>
                    </select>
                </label>
                <span class="text-sm text-muted-foreground">{{ holidays.filter((h) => h.kind !== 'optional').length }} holidays · {{ workingDays }} working days</span>
                <div class="ml-auto flex gap-3 text-xs">
                    <span class="flex items-center gap-1"><span class="size-3 rounded bg-violet-500" /> public</span>
                    <span class="flex items-center gap-1"><span class="size-3 rounded bg-sky-500" /> company</span>
                    <span class="flex items-center gap-1"><span class="size-3 rounded bg-amber-200" /> optional</span>
                    <span class="flex items-center gap-1"><span class="size-3 rounded bg-gray-200" /> weekly off</span>
                </div>
            </div>

            <div class="grid gap-4 xl:grid-cols-[1fr_380px]">
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4">
                    <div v-for="m in months" :key="m.name" class="rounded-xl border p-2">
                        <div class="mb-1 text-center text-sm font-semibold">{{ m.name }}</div>
                        <div class="grid grid-cols-7 gap-0.5 text-center text-xs">
                            <div v-for="w in WEEKDAYS" :key="w" class="text-[10px] text-muted-foreground">{{ w.slice(0, 2) }}</div>
                            <template v-for="(c, i) in m.cells" :key="i">
                                <div v-if="!c" />
                                <button
                                    v-else
                                    type="button"
                                    :title="(byDate[c] ?? []).map((h) => h.name).join(', ') + (leaves[c] ? ` · ${leaves[c]} on leave` : '')"
                                    :class="[
                                        'relative rounded py-1',
                                        byDate[c] ? kindClass[byDate[c][0].kind] : offs.has(c) ? 'bg-gray-200 text-gray-500' : 'hover:bg-muted',
                                        c === today ? 'ring-2 ring-primary' : '',
                                    ]"
                                    @click="clickDay(c)"
                                >
                                    {{ Number(c.slice(8)) }}
                                    <span v-if="can.leaves && leaves[c]" class="absolute right-0 top-0 size-1.5 rounded-full bg-rose-500" />
                                </button>
                            </template>
                        </div>
                    </div>
                </div>

                <div class="space-y-3">
                    <form v-if="can.manage" class="space-y-2 rounded-xl border p-3" @submit.prevent="add">
                        <h3 class="font-semibold">Add a holiday</h3>
                        <div class="flex gap-2">
                            <input v-model="form.rows[0].date" type="date" required class="h-9 rounded border px-2 text-sm" />
                            <select v-model="form.rows[0].kind" class="h-9 rounded border px-2 text-sm">
                                <option value="public">public</option>
                                <option value="company">company</option>
                                <option value="optional">optional</option>
                            </select>
                        </div>
                        <input id="hname" v-model="form.rows[0].name" required placeholder="Name (e.g. Diwali)" class="h-9 w-full rounded border px-2 text-sm" />
                        <InputError :message="Object.values(form.errors)[0]" />
                        <div class="flex flex-wrap gap-2">
                            <Button type="submit" size="sm" :disabled="form.processing"><Plus /> Add</Button>
                            <Button type="button" size="sm" variant="outline" @click="pasteOpen = !pasteOpen">Paste a list</Button>
                            <Button type="button" size="sm" variant="outline" @click="copyPrev"><Copy /> Copy {{ year - 1 }}</Button>
                        </div>
                        <div v-if="pasteOpen" class="space-y-2 border-t pt-2">
                            <textarea v-model="paste.text" rows="8" class="w-full rounded border p-2 font-mono text-xs" placeholder="26/01/2026; Republic Day&#10;15/08/2026; Independence Day&#10;02/10/2026; Gandhi Jayanti" />
                            <div class="flex gap-2">
                                <select v-model="paste.kind" class="h-8 rounded border px-2 text-sm">
                                    <option value="public">public</option>
                                    <option value="company">company</option>
                                    <option value="optional">optional</option>
                                </select>
                                <Button type="button" size="sm" :disabled="paste.processing" @click="savePaste">Add all</Button>
                            </div>
                            <InputError :message="paste.errors.text" />
                        </div>
                        <p class="text-xs text-muted-foreground">Optional holidays are working days unless the employee takes leave. Click a day in the calendar to fill the date.</p>
                    </form>

                    <div class="rounded-xl border">
                        <div class="border-b bg-muted px-3 py-2 text-sm font-semibold">Holidays {{ year }}</div>
                        <div v-if="!holidays.length" class="p-4 text-sm text-muted-foreground">No holidays entered for {{ year }}.</div>
                        <div v-for="h in holidays" :key="h.id" class="flex items-center gap-2 border-t px-3 py-1.5 text-sm">
                            <span :class="['size-2.5 shrink-0 rounded-full', kindClass[h.kind].split(' ')[0]]" />
                            <span class="w-20 shrink-0 tabular-nums">{{ date(h.date) }}</span>
                            <span class="w-9 shrink-0 text-xs text-muted-foreground">{{ WEEKDAYS[(new Date(h.date + 'T00:00:00').getDay() + 6) % 7] }}</span>
                            <input v-if="can.manage" :value="h.name" class="h-7 min-w-0 flex-1 rounded border-transparent px-1 hover:border-input" @change="edit(h, 'name', ($event.target as HTMLInputElement).value)" />
                            <span v-else class="flex-1">{{ h.name }}</span>
                            <select v-if="can.manage" :value="h.kind" class="h-7 rounded border px-1 text-xs" @change="edit(h, 'kind', ($event.target as HTMLSelectElement).value)">
                                <option value="public">public</option>
                                <option value="company">company</option>
                                <option value="optional">optional</option>
                            </select>
                            <span v-else class="text-xs text-muted-foreground">{{ h.kind }}</span>
                            <button v-if="can.manage" type="button" class="text-muted-foreground hover:text-red-600" @click="remove(h)"><Trash2 class="size-4" /></button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
