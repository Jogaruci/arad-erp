import type { LucideIcon } from 'lucide-vue-next';

export interface Auth {
    user: User;
    /** Permission codes of the logged-in user (the server checks every action again). */
    permissions: string[];
}

export interface ModuleNavItem {
    title: string;
    href: string;
    icon: string;
    permission: string | null;
    group: string;
    module: string;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavItem {
    title: string;
    href: string;
    icon?: LucideIcon;
    isActive?: boolean;
}

export interface SharedData {
    name: string;
    auth: Auth;
    navigation: ModuleNavItem[];
    flash: { success: string | null; error: string | null };
    aster: { online: boolean; last_seen: string | null } | null;
    errors: Record<string, string>;
    ziggy: {
        location: string;
        url: string;
        port: null | number;
        defaults: Record<string, unknown>;
        routes: Record<string, string>;
    };
}

export interface User {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    is_super_admin?: boolean;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
}

export type BreadcrumbItemType = BreadcrumbItem;
