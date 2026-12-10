<script setup lang="ts">
import { usePermissions } from '@/composables/usePermissions';
import { Link, usePage } from '@inertiajs/vue3';
import { ArrowLeftRight, Boxes, ListTree, Package, Settings } from 'lucide-vue-next';
import { computed } from 'vue';

const page = usePage();
const { can } = usePermissions();

const tabs = computed(() =>
    [
        { title: 'Items', href: '/inventory', icon: Boxes, show: can('inventory.item.view') },
        { title: 'Min. stock & Where used', href: '/inventory/where-used', icon: ListTree, show: can('inventory.item.view') },
        { title: 'Stock movements', href: '/inventory/movements', icon: ArrowLeftRight, show: can('inventory.stock.view') },
        { title: 'Products Catalog', href: '/inventory/catalog', icon: Package, show: can('sales.catalog.view') },
        {
            title: 'Settings',
            href: can('inventory.settings.manage') ? '/inventory/settings' : '/inventory/import',
            icon: Settings,
            show: can('inventory.settings.manage') || can('inventory.item.import'),
        },
    ].filter((t) => t.show),
);
const path = () => page.url.split('?')[0];
const active = (href: string) => {
    if (href === '/inventory') return path() === '/inventory' || path().startsWith('/inventory/items');
    if (href === '/inventory/settings' || href === '/inventory/import') return path().startsWith('/inventory/settings') || path().startsWith('/inventory/import');
    return path().startsWith(href);
};
</script>

<template>
    <nav class="flex min-w-0 max-w-full flex-wrap gap-1 rounded-lg bg-background p-1 shadow-sm">
        <Link
            v-for="t in tabs"
            :key="t.title"
            :href="t.href"
            :class="[
                'flex items-center gap-1.5 whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-medium transition-colors',
                active(t.href) ? 'bg-primary text-primary-foreground shadow' : 'text-muted-foreground hover:bg-accent hover:text-accent-foreground',
            ]"
        >
            <component :is="t.icon" class="size-4" /> {{ t.title }}
        </Link>
    </nav>
</template>
