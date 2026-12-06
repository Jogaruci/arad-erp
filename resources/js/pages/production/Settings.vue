<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import ProductionTabs from '@/layouts/production/ProductionTabs.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, Plus, X } from 'lucide-vue-next';

const props = defineProps<{
    categories: { id: number; name: string; depth: number; section: string }[];
    tabCategories: number[];
    stages: { id: number; name: string; sort: number; is_active: boolean; version: number }[];
    multiWarehouse: boolean;
    serialsRequired: boolean;
}>();

const breadcrumbs = [
    { title: 'Production', href: '/production' },
    { title: 'Settings', href: '/production/settings' },
];

const tabsForm = useForm({ categories: [...props.tabCategories], multi_warehouse: props.multiWarehouse, serials_required: props.serialsRequired });
const saveTabs = () => tabsForm.put(route('production.settings.update'), { preserveScroll: true });

const stagesForm = useForm({ stages: props.stages.map((s) => ({ id: s.id as number | null, name: s.name, is_active: s.is_active })) });
function move(i: number, d: -1 | 1) {
    const j = i + d;
    if (j < 0 || j >= stagesForm.stages.length) return;
    [stagesForm.stages[i], stagesForm.stages[j]] = [stagesForm.stages[j], stagesForm.stages[i]];
}
const saveStages = () => stagesForm.put(route('production.settings.stages'), { preserveScroll: true });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Production settings" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><ProductionTabs /></div>

            <div class="grid gap-4 lg:grid-cols-2">
                <section class="space-y-3 rounded-xl border p-4">
                    <h3 class="font-semibold">BOM tabs</h3>
                    <p class="text-sm text-muted-foreground">
                        Categories with their own tab in the BOM list (e.g. Final Products and Boards of the section Finished Products), each with its
                        subcategories. Every other product with "Enable Assembly" is in "Others". Nothing ticked = the categories of Finished Products (if it has only one top category, its subcategories, e.g. Products and Boards).
                    </p>
                    <div class="max-h-72 overflow-y-auto rounded-md border p-2">
                        <template v-for="(c, i) in categories" :key="c.id">
                            <div v-if="i === 0 || categories[i - 1].section !== c.section" class="pt-1 text-xs font-semibold uppercase text-muted-foreground">{{ c.section }}</div>
                            <label class="flex items-center gap-2 text-sm" :style="{ paddingLeft: `${(c.depth - 1) * 14}px` }">
                                <input v-model="tabsForm.categories" type="checkbox" :value="c.id" class="size-4" /> {{ c.name }}
                            </label>
                        </template>
                    </div>
                    <hr />
                    <label class="flex items-center gap-2 text-sm">
                        <input v-model="tabsForm.multi_warehouse" type="checkbox" class="size-4" />
                        Several warehouses in production (show the warehouse choice in work orders; off = always the main warehouse)
                    </label>
                    <label class="flex items-center gap-2 text-sm">
                        <input v-model="tabsForm.serials_required" type="checkbox" class="size-4" />
                        Require serial numbers before “Done” (products with serial numbers on; a WO can switch them off) – leave off while starting with the system
                    </label>
                    <Button :disabled="tabsForm.processing" @click="saveTabs">Save</Button>
                </section>

                <section class="space-y-3 rounded-xl border p-4">
                    <h3 class="font-semibold">Production stages</h3>
                    <p class="text-sm text-muted-foreground">Optional steps a worker can mark in a work order. Start and Done are always there.</p>
                    <div v-for="(s, i) in stagesForm.stages" :key="i" class="flex items-center gap-2">
                        <input v-model="s.name" class="h-9 flex-1 rounded-md border border-input bg-background px-2 text-sm" required />
                        <label class="flex items-center gap-1 text-xs"><input v-model="s.is_active" type="checkbox" class="size-4" /> active</label>
                        <button type="button" class="text-muted-foreground hover:text-foreground" @click="move(i, -1)"><ArrowUp class="size-4" /></button>
                        <button type="button" class="text-muted-foreground hover:text-foreground" @click="move(i, 1)"><ArrowDown class="size-4" /></button>
                        <button type="button" class="text-muted-foreground hover:text-red-600" title="Remove (used stages are only deactivated)" @click="stagesForm.stages.splice(i, 1)">
                            <X class="size-4" />
                        </button>
                    </div>
                    <InputError :message="Object.values(stagesForm.errors)[0]" />
                    <div class="flex gap-2">
                        <Button variant="outline" @click="stagesForm.stages.push({ id: null, name: '', is_active: true })"><Plus /> Stage</Button>
                        <Button :disabled="stagesForm.processing" @click="saveStages">Save stages</Button>
                    </div>
                </section>
            </div>
        </div>
    </AppLayout>
</template>
