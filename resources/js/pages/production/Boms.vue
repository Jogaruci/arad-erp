<script setup lang="ts">
import CopyText from '@/components/erp/CopyText.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import ProductionTabs from '@/layouts/production/ProductionTabs.vue';
import { Head, router } from '@inertiajs/vue3';
import { ImageOff, Search } from 'lucide-vue-next';
import { reactive, watch } from 'vue';

interface Row {
    uuid: string;
    code: string;
    name: string;
    part_number: string | null;
    status: string;
    category: string | null;
    is_eol: boolean | null;
    revision: string | null;
    lines: number;
    open_wos: number;
    thumb: string | null;
}

const props = defineProps<{ tabs: { key: string; name: string }[]; filters: { tab: string; q: string; eol: boolean; has_bom: '' | 'yes' | 'no' }; rows: Row[] }>();
const breadcrumbs = [{ title: 'Production', href: '/production' }];

const filters = reactive({ ...props.filters });
let timer: ReturnType<typeof setTimeout> | undefined;
watch(filters, () => {
    clearTimeout(timer);
    timer = setTimeout(() => router.get(route('production.boms.index'), { ...filters }, { preserveState: true, preserveScroll: true, replace: true }), 250);
});
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="BOM" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><ProductionTabs /></div>

            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <nav class="flex shrink-0 gap-1 rounded-lg bg-background p-1 shadow-sm">
                    <button
                        v-for="t in tabs"
                        :key="t.key"
                        type="button"
                        :class="[
                            'whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-medium',
                            filters.tab === t.key ? 'bg-secondary text-secondary-foreground shadow' : 'text-muted-foreground hover:bg-accent',
                        ]"
                        @click="filters.tab = t.key"
                    >
                        {{ t.name }}
                    </button>
                </nav>
                <div class="relative min-w-48 flex-1 basis-56">
                    <Search class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <input v-model="filters.q" type="search" placeholder="Search product: code, name, part no.…" class="h-9 w-full rounded-md border border-input bg-background pl-9 pr-3 text-sm" />
                </div>
                <select v-model="filters.has_bom" class="h-9 w-40 rounded-md border border-input bg-background px-2 text-sm" title="BOM">
                    <option value="">BOM: all</option>
                    <option value="no">Without BOM</option>
                    <option value="yes">With BOM</option>
                </select>
                <label class="flex cursor-pointer items-center gap-2 text-sm">
                    <span class="relative inline-flex h-5 w-9 items-center rounded-full transition-colors" :class="filters.eol ? 'bg-primary' : 'bg-input'">
                        <input v-model="filters.eol" type="checkbox" class="peer sr-only" />
                        <span class="inline-block size-4 rounded-full bg-white shadow transition-transform" :class="filters.eol ? 'translate-x-4' : 'translate-x-0.5'"></span>
                    </span>
                    Show EOL
                </label>
            </div>

            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="w-14 px-2 py-2">Photo</th>
                            <th class="px-3 py-2">Code</th>
                            <th class="px-3 py-2">Part No.</th>
                            <th class="px-3 py-2">Name</th>
                            <th class="px-3 py-2">Category</th>
                            <th class="px-3 py-2">Revision</th>
                            <th class="px-3 py-2 text-right">Parts</th>
                            <th class="px-3 py-2 text-right">Open WOs</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="r in rows"
                            :key="r.uuid"
                            :class="['cursor-pointer border-b hover:bg-muted/40', r.is_eol ? 'text-muted-foreground' : '']"
                            @click="router.visit(route('production.boms.show', r.uuid))"
                        >
                            <td class="px-2 py-1">
                                <img v-if="r.thumb" :src="r.thumb" alt="" loading="lazy" class="size-10 rounded border object-cover" />
                                <div v-else class="flex size-10 items-center justify-center rounded border bg-muted"><ImageOff class="size-4 text-muted-foreground" /></div>
                            </td>
                            <td class="whitespace-nowrap px-3 py-1.5 font-mono text-xs">{{ r.code }}</td>
                            <td class="whitespace-nowrap px-3 py-1.5">{{ r.part_number || '—' }}<CopyText :text="r.part_number" /></td>
                            <td class="px-3 py-1.5 font-medium">
                                {{ r.name }}
                                <span v-if="r.is_eol" class="ml-1 rounded bg-muted-foreground px-1 text-[10px] font-semibold text-white">EOL</span>
                            </td>
                            <td class="px-3 py-1.5 text-muted-foreground">{{ r.category }}</td>
                            <td class="px-3 py-1.5">
                                {{ r.revision ?? '' }}<span v-if="!r.revision" class="text-xs text-amber-700">no BOM yet</span
                                ><span v-else-if="!Number(r.lines)" class="ml-1 text-xs text-amber-700">no parts yet</span>
                            </td>
                            <td class="px-3 py-1.5 text-right">{{ r.revision ? r.lines : '' }}</td>
                            <td class="px-3 py-1.5 text-right">{{ r.open_wos || '' }}</td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td colspan="8" class="px-3 py-8 text-center text-muted-foreground">
                                <template v-if="filters.has_bom || filters.q">No products match the filters.</template>
                                <template v-else>No products. Products appear here when "Enable Assembly" is ticked in Inventory.</template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
