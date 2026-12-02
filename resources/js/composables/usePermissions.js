import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

// Single source of truth for "can the current user reach X" in the UI. It mirrors — never replaces — the
// server's perm:<key> route middleware (config/staff_permissions.php): hiding a button is cosmetic, the server
// enforces. The server computes `permissions` (HandleInertiaRequests): the full catalogue for an owner, only the
// granted keys for staff, and nothing for a deactivated account.
export function usePermissions() {
    const page = usePage();
    const permissions = computed(() => page.props.permissions || []);
    const isOwner = computed(() => page.props.auth?.user?.role === 'owner');
    const hasPerm = (key) => !key || permissions.value.includes(key);

    return { hasPerm, isOwner, permissions };
}
