<script setup lang="ts">
import { usePermissions } from '@/composables/usePermissions';
import { Link, usePage } from '@inertiajs/vue3';
import { ClipboardList, Inbox, ListTree, RadioTower, ScanBarcode, Settings } from 'lucide-vue-next';
import { computed } from 'vue';

const page = usePage();
const { can } = usePermissions();

const tabs = computed(() =>
    [
        { title: 'BOM', href: '/production', icon: ListTree, show: can('production.bom.view') },
        { title: 'Sales Orders', href: '/production/sales-orders', icon: Inbox, show: can('production.so.view') },
        { title: 'Work Orders', href: '/production/work-orders', icon: ClipboardList, show: can('production.wo.view') },
        { title: 'Serial numbers', href: '/production/serials', icon: ScanBarcode, show: can('production.serial.view') },
        { title: 'Aster Data', href: '/production/aster-data', icon: RadioTower, show: can('production.aster.view') },
        { title: 'Settings', href: '/production/settings', icon: Settings, show: can('production.settings.manage') },
    ].filter((t) => t.show),
);
const path = () => page.url.split('?')[0];
const active = (href: string) => (href === '/production' ? path() === '/production' || path().startsWith('/production/boms') : path().startsWith(href));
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
