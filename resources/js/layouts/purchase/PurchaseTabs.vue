<script setup lang="ts">
import { usePermissions } from '@/composables/usePermissions';
import { Link, usePage } from '@inertiajs/vue3';
import { ClipboardList, FileQuestion, FileText, PackageCheck, PackageMinus, ReceiptText, Settings, TriangleAlert, Truck, Undo2 } from 'lucide-vue-next';

const page = usePage();
const { can } = usePermissions();

// permission: one code or a list (any of them); without one = purchase.list.view
const tabs = [
    { title: 'Production Deficit', href: '/purchase', icon: TriangleAlert },
    { title: 'Minimum Stock', href: '/purchase/min-stock', icon: PackageMinus },
    { title: 'Requests', href: '/purchase/requests', icon: ClipboardList, permission: ['purchase.list.view', 'purchase.request.create'] },
    { title: 'RFQ List', href: '/purchase/rfqs', icon: FileQuestion },
    { title: 'PO List', href: '/purchase/pos', icon: FileText },
    { title: 'Receipt Notes', href: '/purchase/receipts', icon: PackageCheck },
    { title: 'Returns', href: '/purchase/returns', icon: Undo2 },
    { title: 'Invoices', href: '/purchase/invoices', icon: ReceiptText, permission: 'purchase.price.view' },
    { title: 'Vendors', href: '/purchase/vendors', icon: Truck },
    { title: 'Settings', href: '/purchase/settings', icon: Settings, permission: 'purchase.settings.manage' },
];
const visible = (t: { permission?: string | string[] }) => [t.permission ?? 'purchase.list.view'].flat().some((p) => can(p));
const path = () => page.url.split('?')[0];
const active = (href: string) => (href === '/purchase' ? path() === '/purchase' : path().startsWith(href));
</script>

<template>
    <nav class="flex min-w-0 max-w-full flex-wrap gap-1 rounded-lg bg-background p-1 shadow-sm">
        <template v-for="t in tabs.filter(visible)" :key="t.title">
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
            <span
                v-else
                class="flex cursor-default items-center gap-1.5 whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-medium text-muted-foreground/50"
                title="Coming in the next package"
            >
                <component :is="t.icon" class="size-4" /> {{ t.title }}
            </span>
        </template>
    </nav>
</template>
