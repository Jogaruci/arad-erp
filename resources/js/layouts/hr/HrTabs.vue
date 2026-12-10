<script setup lang="ts">
import { usePermissions } from '@/composables/usePermissions';
import { Link, usePage } from '@inertiajs/vue3';
import { CalendarClock, CalendarDays, ClipboardCheck, Clock, CreditCard, FileText, TreePalm, Receipt, Settings, Users, Wallet } from 'lucide-vue-next';
import { computed } from 'vue';

const page = usePage();
const { can } = usePermissions();

const tabs = computed(() =>
    [
        { title: 'Employees', href: '/hr/employees', icon: Users, show: can('hr.employee.view') },
        { title: 'Payroll', href: '/hr/payroll', icon: Wallet, show: can('hr.payroll.view') },
        { title: 'Leave', href: '/hr/leave', icon: TreePalm, show: can('hr.leave.view') },
        { title: 'Attendance', href: '/hr/attendance', icon: Clock, show: can('hr.attendance.view') },
        { title: 'Work shifts', href: '/hr/shifts', icon: CalendarClock, show: can('hr.attendance.view') },
        { title: 'Calendar', href: '/hr/calendar', icon: CalendarDays, show: true },
        { title: 'Expenses', href: '/hr/expenses', icon: Receipt, show: can('hr.expense.view') },
        { title: 'ID & cards', href: '/hr/cards', icon: CreditCard, show: can('hr.cards.manage') },
        { title: 'Policies', href: '/hr/policies', icon: FileText, show: can('hr.policy.manage') },
        { title: 'Settings', href: '/hr/settings', icon: Settings, show: can('hr.settings.manage') },
        { title: 'My HR', href: '/hr/me', icon: ClipboardCheck, show: can('hr.self.view') },
    ].filter((t) => t.show),
);
const path = () => page.url.split('?')[0];
const active = (href: string) => path() === href || path().startsWith(href + '/') || (href === '/hr/payroll' && path().startsWith('/hr/payroll'));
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
