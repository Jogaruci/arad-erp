<script setup lang="ts">
import InventoryTabs from '@/layouts/inventory/InventoryTabs.vue';
import FlashMessage from '@/components/erp/FlashMessage.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { Link, usePage } from '@inertiajs/vue3';

const page = usePage();

const groups = [
    {
        label: 'Structure',
        items: [
            { title: 'Sections', href: '/inventory/settings/sections' },
            { title: 'Categories', href: '/inventory/settings/categories' },
            { title: 'Attributes', href: '/inventory/settings/attributes' },
            { title: 'Labels', href: '/inventory/settings/labels' },
            { title: 'List columns', href: '/inventory/settings/list-columns' },
            { title: 'List layouts', href: '/inventory/settings/list-layouts' },
        ],
    },
    {
        label: 'Lists',
        items: [
            { title: 'Manufacturers', href: '/inventory/settings/lists/manufacturers' },
            { title: 'Packages', href: '/inventory/settings/lists/packages' },
            { title: 'Package photos', href: '/inventory/settings/package-images' },
            { title: 'Mounting', href: '/inventory/settings/lists/mounting-types' },
            { title: 'Packing', href: '/inventory/settings/lists/packing-types' },
            { title: 'Warehouses', href: '/inventory/settings/lists/warehouses' },
        ],
    },
    {
        label: 'Data',
        items: [
            { title: 'Import', href: '/inventory/import' },
            { title: 'LCSC import', href: '/inventory/import/lcsc' },
        ],
    },
];

const isActive = (href: string) => page.url === href || page.url.startsWith(`${href}?`);
</script>

<template>
    <div class="px-4 py-4">
        <div class="mb-4 flex flex-wrap items-center gap-2 rounded-xl border bg-muted/60 p-2"><InventoryTabs /></div>
        <Heading title="Inventory Settings" description="Structure of the inventory and the lists used in item fields" />

        <div class="flex flex-col space-y-8 lg:flex-row lg:space-x-10 lg:space-y-0">
            <aside class="w-full lg:w-48 lg:shrink-0">
                <nav class="flex flex-col space-y-1">
                    <template v-for="group in groups" :key="group.label">
                        <div class="px-3 pb-1 pt-3 text-xs font-medium uppercase tracking-wide text-muted-foreground first:pt-0">{{ group.label }}</div>
                        <Button
                            v-for="item in group.items"
                            :key="item.href"
                            variant="ghost"
                            :class="['w-full justify-start', { 'bg-muted': isActive(item.href) }]"
                            as-child
                        >
                            <Link :href="item.href">{{ item.title }}</Link>
                        </Button>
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
