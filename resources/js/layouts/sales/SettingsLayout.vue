<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import SalesTabs from '@/layouts/sales/SalesTabs.vue';
import { usePermissions } from '@/composables/usePermissions';
import { Link, usePage } from '@inertiajs/vue3';

const page = usePage();
const { can } = usePermissions();
const settings = can('sales.settings.manage');

const all = [
    {
        label: 'CRM',
        items: [
            { title: 'Rules and timers', href: '/sales/settings/crm' },
            { title: 'Stages', href: '/sales/settings/stages' },
            { title: 'Sources', href: '/sales/settings/sources' },
            { title: 'Reasons for lost', href: '/sales/settings/reasons' },
            { title: 'E-mail', href: '/sales/settings/mail' },
            { title: 'Website form', href: '/sales/settings/website' },
        ],
    },
    {
        label: 'Documents',
        items: [{ title: 'Quotations and PI', href: '/sales/settings/quotes' }],
    },
    {
        label: 'Catalogue',
        items: [
            { title: 'Documents for customers', href: '/sales/crm/documents' },
            { title: 'Catalog Settings', href: '/sales/settings/catalog', catalog: true },
        ],
    },
];
// sections: Sales settings (sales.settings.manage); Catalog Settings (sales.catalog.manage)
const groups = all
    .map((g) => ({ ...g, items: g.items.filter((i) => ('catalog' in i ? can('sales.catalog.manage') : settings)) }))
    .filter((g) => g.items.length);
const isActive = (href: string) => page.url === href || page.url.startsWith(`${href}?`);
</script>

<template>
    <div class="px-4 py-4">
        <div class="mb-4 flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><SalesTabs /></div>
        <Heading title="Sales Settings" description="CRM rules, lists, quotations and the website form" />

        <div class="flex flex-col space-y-8 lg:flex-row lg:space-x-10 lg:space-y-0">
            <aside class="w-full lg:w-52 lg:shrink-0">
                <nav class="flex flex-col space-y-1">
                    <template v-for="group in groups" :key="group.label">
                        <div class="px-3 pb-1 pt-3 text-xs font-medium uppercase tracking-wide text-muted-foreground first:pt-0">{{ group.label }}</div>
                        <template v-for="item in group.items" :key="item.title">
                            <Button v-if="item.href" variant="ghost" :class="['w-full justify-start', { 'bg-muted': isActive(item.href) }]" as-child>
                                <Link :href="item.href">{{ item.title }}</Link>
                            </Button>
                            <span v-else class="px-4 py-2 text-sm text-muted-foreground/50" title="Coming later">{{ item.title }}</span>
                        </template>
                    </template>
                </nav>
            </aside>

            <Separator class="my-6 lg:hidden" />

            <div class="min-w-0 flex-1 space-y-6">
                <FlashMessage />
                <slot />
            </div>
        </div>
    </div>
</template>
