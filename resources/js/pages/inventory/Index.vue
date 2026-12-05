<script setup lang="ts">
import FlashMessage from '@/components/erp/FlashMessage.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { usePermissions } from '@/composables/usePermissions';
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

interface Section {
    id: number;
    name: string;
    icon_svg: string | null;
    items_count: number;
    categories_count: number;
}

defineProps<{ sections: Section[] }>();

const { can } = usePermissions();
const breadcrumbs = [{ title: 'Inventory', href: '/inventory' }];
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head title="Inventory" />

        <div class="space-y-6 px-4 py-6">
            <Heading title="Inventory" description="The item list with search and the attribute window come in the next step." />
            <FlashMessage />

            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <div v-for="section in sections" :key="section.id" class="flex items-center gap-4 rounded-xl border p-5">
                    <!-- icon_svg is sanitized on the server (SvgSanitizer) -->
                    <div class="flex size-12 shrink-0 items-center justify-center rounded-lg bg-muted [&>svg]:size-7" v-html="section.icon_svg"></div>
                    <div>
                        <div class="font-semibold">{{ section.name }}</div>
                        <div class="text-sm text-muted-foreground">{{ section.items_count }} items · {{ section.categories_count }} categories</div>
                    </div>
                </div>
            </div>

            <Button v-if="can('inventory.settings.manage')" variant="outline" as-child>
                <Link href="/inventory/settings">Inventory Settings</Link>
            </Button>
        </div>
    </AppLayout>
</template>
