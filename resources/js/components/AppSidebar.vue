<script setup lang="ts">
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { ArrowLeftRight, Bookmark, Boxes, Building2, Calculator, Circle, Coins, Contact, Factory, FlaskConical, Handshake, KeyRound, ListTree, Lock, Mail, ScanBarcode, ReceiptText, ServerCog, ShieldCheck, ShoppingCart, SlidersHorizontal, UserRound, Users, Wallet } from 'lucide-vue-next';
import { computed, type Component } from 'vue';
import AppLogo from './AppLogo.vue';
import AsterStatus from './AsterStatus.vue';

/** Icons that module manifests may use (module.php -> navigation -> icon). */
const icons: Record<string, Component> = { ArrowLeftRight, Bookmark, Boxes, Building2, Calculator, Circle, Coins, Contact, Factory, FlaskConical, Handshake, KeyRound, ListTree, Lock, Mail, ScanBarcode, ReceiptText, ServerCog, ShieldCheck, ShoppingCart, SlidersHorizontal, UserRound, Users, Wallet };

const page = usePage<SharedData>();

/** Sidebar entries from the server, already filtered by the user's permissions, grouped by "group". */
const groups = computed(() => {
    const result: { label: string; items: NavItem[] }[] = [];
    for (const item of page.props.navigation ?? []) {
        let group = result.find((g) => g.label === item.group);
        if (!group) {
            group = { label: item.group, items: [] };
            result.push(group);
        }
        group.items.push({ title: item.title, href: item.href, icon: (icons[item.icon] ?? Circle) as NavItem['icon'] });
    }
    return result;
});
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link href="/inventory">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
                <SidebarMenuItem>
                    <AsterStatus />
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain v-for="group in groups" :key="group.label" :items="group.items" :label="group.label" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
