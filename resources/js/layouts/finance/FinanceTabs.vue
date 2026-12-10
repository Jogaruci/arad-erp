<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Calculator, Coins, ListChecks, Sigma } from 'lucide-vue-next';

const page = usePage();
const tabs = [
    { title: 'BOM costing', href: '/finance', icon: Sigma },
    { title: 'Production calculations', href: '/finance/calculations', icon: Calculator },
    { title: 'Component prices', href: '/finance/prices', icon: ListChecks },
    { title: 'Currency rates', href: '/finance/currency-rates', icon: Coins },
];
const path = () => page.url.split('?')[0];
const active = (href: string) => (href === '/finance' ? path() === '/finance' || path().startsWith('/finance/costings') : path().startsWith(href));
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
