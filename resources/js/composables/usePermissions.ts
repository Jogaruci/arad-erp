import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * Permission checks for the UI (hiding buttons and menu entries).
 * The server checks every request again, so this is a convenience, not security.
 */
export function usePermissions() {
    const page = usePage<SharedData>();
    const granted = computed(() => new Set(page.props.auth.permissions ?? []));

    const can = (permission: string): boolean => granted.value.has(permission);
    const canAny = (...permissions: string[]): boolean => permissions.some((p) => granted.value.has(p));

    return { can, canAny };
}
