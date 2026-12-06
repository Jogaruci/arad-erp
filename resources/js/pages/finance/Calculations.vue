<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import FinanceTabs from '@/layouts/finance/FinanceTabs.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Download, Plus } from 'lucide-vue-next';

defineProps<{
    calculations: { uuid: string; name: string; currency_code: string; note: string | null; created_at: string; updated_at: string; user: string | null; products: number }[];
    canEdit: boolean;
}>();

const breadcrumbs = [
    { title: 'Finance', href: '/finance' },
    { title: 'Production calculations', href: '/finance/calculations' },
];
const dt = (v: string) => new Date(v).toLocaleString('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Production calculations" />
        <div class="space-y-3 px-4 py-4">
            <FlashMessage />
            <div class="flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2">
                <FinanceTabs />
                <div class="flex-1" />
                <Button v-if="canEdit" size="sm" as-child>
                    <Link :href="route('finance.calculations.create')"><Plus class="mr-1 size-4" /> New calculation</Link>
                </Button>
            </div>
            <p class="text-sm text-muted-foreground">
                Several products × quantity → total production cost. Each product uses its newest saved costing (with assembly and extra costs). Only a calculator – nothing
                is sent to production.
            </p>
            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-left text-sm">
                    <thead class="bg-muted">
                        <tr class="border-b text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                            <th class="px-3 py-2">Name</th>
                            <th class="px-3 py-2">Products</th>
                            <th class="px-3 py-2">Currency</th>
                            <th class="px-3 py-2">Changed</th>
                            <th class="w-12 px-3 py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="c in calculations"
                            :key="c.uuid"
                            class="cursor-pointer border-b hover:bg-accent/50"
                            @click="router.visit(route('finance.calculations.show', c.uuid))"
                        >
                            <td class="px-3 py-2">
                                <div class="font-medium">{{ c.name }}</div>
                                <div v-if="c.note" class="line-clamp-1 text-xs text-muted-foreground">{{ c.note }}</div>
                            </td>
                            <td class="px-3 py-2">{{ c.products }}</td>
                            <td class="px-3 py-2">{{ c.currency_code }}</td>
                            <td class="px-3 py-2 text-xs text-muted-foreground">{{ dt(c.updated_at) }} · {{ c.user }}</td>
                            <td class="px-3 py-2" @click.stop>
                                <a :href="route('finance.calculations.export', c.uuid)" class="rounded p-1.5 text-muted-foreground hover:bg-accent" title="Export XLSX"
                                    ><Download class="inline size-4"
                                /></a>
                            </td>
                        </tr>
                        <tr v-if="!calculations.length">
                            <td colspan="5" class="px-3 py-6 text-center text-muted-foreground">No calculations yet.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
