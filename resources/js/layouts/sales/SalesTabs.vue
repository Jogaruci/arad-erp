<script setup lang="ts">
import { usePermissions } from '@/composables/usePermissions';
import { Link, usePage } from '@inertiajs/vue3';
import { ClipboardList, FileText, Handshake, Package, Receipt, ReceiptText, ScanBarcode, Settings, Tags, Truck, Undo2, Users } from 'lucide-vue-next';

const page = usePage();
const { can } = usePermissions();
const tabs = [
    ...(can('sales.crm.use') ? [{ title: 'CRM', href: '/sales/crm', icon: Handshake }] : []),
    ...(can('sales.crm.use') ? [{ title: 'Quotations', href: '/sales/quotations', icon: Receipt }] : []),
    { title: 'Sales Orders', href: '/sales/orders', icon: ClipboardList },
    { title: 'Customers', href: '/sales/customers', icon: Users },
    ...(can('sales.catalog.view') ? [{ title: 'Products Catalog', href: '/sales/catalog', icon: Package }] : []),
    { title: 'Price list & categories', href: '/sales/prices', icon: Tags },
    { title: 'Delivery notes', href: '/sales/deliveries', icon: Truck },
    { title: 'Returns (RMA)', href: '/sales/returns', icon: Undo2 },
    { title: 'Serial numbers', href: '/production/serials', icon: ScanBarcode },
    ...(can('sales.crm.use') ? [{ title: 'Documents', href: '/sales/crm/documents', icon: FileText }] : []),
    { title: 'Invoices', href: null, icon: ReceiptText },
    ...(can('sales.settings.manage') || can('sales.catalog.manage')
        ? [{ title: 'Settings', href: can('sales.settings.manage') ? '/sales/settings' : '/sales/settings/catalog', icon: Settings }]
        : []),
];
const path = () => page.url.split('?')[0];
const active = (href: string) =>
    href === '/sales/orders'
        ? path().startsWith('/sales/orders')
        : href === '/sales/crm'
          ? path().startsWith('/sales/crm') && !path().startsWith('/sales/crm/documents')
          : href.startsWith('/sales/settings')
            ? path().startsWith('/sales/settings')
            : path().startsWith(href);
</script>

<template>
    <nav class="flex min-w-0 max-w-full flex-wrap gap-1 rounded-lg bg-background p-1 shadow-sm">
        <template v-for="t in tabs" :key="t.title">
            <Link
                v-if="t.href"
                :href="t.href"
                :class="[
                    'flex items-center gap-1.5 whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-medium transition-colors',
                    active(t.href) ? 'bg-primary text-primary-foreground shadow' : 'text-muted-foreground hover:bg-accent hover:text-accent-foreground',
                ]"
            >
                <component :is="t.icon" class="size-4" /> {{ t.title }}
            </Link>
            <span v-else class="flex cursor-default items-center gap-1.5 whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-medium text-muted-foreground/50" title="Coming later">
                <component :is="t.icon" class="size-4" /> {{ t.title }}
            </span>
        </template>
    </nav>
</template>
