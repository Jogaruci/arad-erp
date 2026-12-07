<script setup lang="ts">
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { CheckCircle2, FlaskConical, ImageOff, ListTree, Search, Undo2 } from 'lucide-vue-next';
import { computed, reactive, watch } from 'vue';

interface Sub {
    uuid: string;
    number: string;
    quantity: string;
    item_uuid: string;
    name: string;
    part_number: string | null;
    revision: string;
}
interface Row {
    uuid: string;
    number: string;
    status: string;
    priority: number;
    quantity: string;
    due_date: string | null;
    source_ref: string | null;
    rnd_status: 'pending' | 'approved' | 'returned';
    rnd_requested_at: string | null;
    rnd_approved_at: string | null;
    rnd_note: string | null;
    requested_by: string | null;
    approved_by: string | null;
    item_uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    unit_code: string;
    revision: string;
    thumb: string | null;
    subs: Sub[];
}

const props = defineProps<{
    filters: { status: 'pending' | 'approved' | 'returned'; q: string };
    rows: Row[];
    counts: Record<string, number>;
    priorities: Record<number, string>;
    can: { approve: boolean };
}>();
const breadcrumbs = [{ title: 'R & D', href: '/rnd' }];

const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('rnd.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 300);
});
const tabs = [
    { key: 'pending', title: 'Waiting for approval' },
    { key: 'approved', title: 'Approved' },
    { key: 'returned', title: 'Returned' },
] as const;
const errors = computed(() => (usePage().props.errors ?? {}) as Record<string, string>);

function approve(r: Row) {
    const subs = r.subs.length ? ` and ${r.subs.length} linked work order(s)` : '';
    if (confirm(`Approve ${r.number} (${r.part_number || r.name} × ${r.quantity})${subs} for production?`)) {
        router.post(route('rnd.approve', r.uuid), {}, { preserveScroll: true });
    }
}
function giveBack(r: Row) {
    const note = prompt(`Return ${r.number} to production. Reason (required):`);
    if (note && note.trim()) router.post(route('rnd.return', r.uuid), { note }, { preserveScroll: true });
}
const date = (v: string | null) => (v ? v.slice(0, 10).split('-').reverse().join('/') : '');
const time = (v: string | null) => (v ? `${date(v)} ${v.slice(11, 16)}` : '');
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="R & D approvals" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <nav class="flex shrink-0 flex-wrap gap-1 rounded-lg bg-background p-1 shadow-sm">
                    <button
                        v-for="t in tabs"
                        :key="t.key"
                        type="button"
                        :class="[
                            'flex items-center gap-1.5 whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-medium transition-colors',
                            filters.status === t.key ? 'bg-primary text-primary-foreground shadow' : 'text-muted-foreground hover:bg-accent hover:text-accent-foreground',
                        ]"
                        @click="filters.status = t.key"
                    >
                        <FlaskConical v-if="t.key === 'pending'" class="size-4" />
                        {{ t.title }}
                        <span v-if="counts[t.key]" class="rounded-full bg-background/30 px-1.5 text-xs">{{ counts[t.key] }}</span>
                    </button>
                </nav>
                <div class="relative min-w-48 flex-1">
                    <Search class="absolute left-2.5 top-2.5 size-4 text-muted-foreground" />
                    <input
                        v-model="filters.q"
                        type="search"
                        placeholder="WO, product, part number, SO…"
                        class="h-9 w-full rounded-md border border-input bg-background pl-8 pr-2 text-sm"
                    />
                </div>
            </div>
            <InputError :message="errors.general" />

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-12 px-2 py-2"></th>
                            <th class="px-3 py-2">WO</th>
                            <th class="px-3 py-2">Product</th>
                            <th class="px-3 py-2">BOM</th>
                            <th class="px-3 py-2 text-right">Quantity</th>
                            <th class="px-3 py-2">Due</th>
                            <th class="px-3 py-2">Sent</th>
                            <th v-if="filters.status !== 'pending'" class="px-3 py-2">{{ filters.status === 'approved' ? 'Approved' : 'Reason' }}</th>
                            <th v-if="filters.status === 'pending' && can.approve" class="px-3 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="r in rows" :key="r.uuid" class="border-b align-top hover:bg-muted/40">
                            <td class="px-2 py-1">
                                <img v-if="r.thumb" :src="r.thumb" alt="" loading="lazy" class="size-9 rounded border object-cover" />
                                <div v-else class="flex size-9 items-center justify-center rounded border bg-muted"><ImageOff class="size-4 text-muted-foreground" /></div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5">
                                <Link :href="route('production.wos.show', r.uuid)" class="font-mono text-xs text-primary hover:underline">{{ r.number }}</Link>
                                <span v-if="r.priority === 2" class="ml-1 rounded bg-red-600 px-1 text-[10px] font-semibold text-white">SUPER URGENT</span>
                                <span v-else-if="r.priority === 1" class="ml-1 rounded bg-amber-500 px-1 text-[10px] font-semibold text-white">URGENT</span>
                                <div v-if="r.source_ref" class="text-[11px] text-muted-foreground">{{ r.source_ref }}</div>
                                <div v-for="s in r.subs" :key="s.uuid" class="text-[11px]">
                                    ↳ <Link :href="route('production.wos.show', s.uuid)" class="font-mono text-primary hover:underline">{{ s.number }}</Link>
                                </div>
                            </td>
                            <td class="px-3 py-1.5">
                                <div class="font-medium">{{ r.name }}</div>
                                <div class="text-xs text-muted-foreground">{{ r.part_number }}<CopyText :text="r.part_number" /> · {{ r.code }}</div>
                                <div v-for="s in r.subs" :key="s.uuid" class="text-[11px] text-muted-foreground">↳ {{ s.part_number || s.name }} × {{ s.quantity }}</div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5">
                                <Link :href="route('production.boms.show', r.item_uuid)" class="inline-flex items-center gap-1 text-primary hover:underline">
                                    <ListTree class="size-3.5" /> BOM rev {{ r.revision }}
                                </Link>
                                <div v-for="s in r.subs" :key="s.uuid" class="text-[11px]">
                                    ↳
                                    <Link :href="route('production.boms.show', s.item_uuid)" class="text-primary hover:underline">BOM rev {{ s.revision }}</Link>
                                </div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-right">{{ r.quantity }} {{ r.unit_code }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5">{{ date(r.due_date) }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5 text-muted-foreground">
                                {{ time(r.rnd_requested_at) }}
                                <div class="text-xs">{{ r.requested_by }}</div>
                            </td>
                            <td v-if="filters.status === 'approved'" class="whitespace-nowrap px-3 py-1.5">
                                <span class="inline-flex items-center gap-1 text-green-700"><CheckCircle2 class="size-4" /> {{ r.approved_by }}</span>
                                <div class="text-xs text-muted-foreground">{{ time(r.rnd_approved_at) }}</div>
                            </td>
                            <td v-else-if="filters.status === 'returned'" class="px-3 py-1.5 text-sm">{{ r.rnd_note }}</td>
                            <td v-if="filters.status === 'pending' && can.approve" class="whitespace-nowrap px-3 py-1.5 text-right">
                                <Button size="sm" class="bg-green-600 text-white hover:bg-green-700" @click="approve(r)">
                                    <CheckCircle2 /> Approve for production
                                </Button>
                                <Button size="sm" variant="ghost" class="ml-1" title="Return to production with a reason" @click="giveBack(r)"><Undo2 /></Button>
                            </td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td colspan="9" class="px-3 py-8 text-center text-muted-foreground">
                                {{ filters.status === 'pending' ? 'Nothing waiting for R & D approval.' : 'No work orders.' }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
