import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { NAV } from '@/navigation';
import { usePermissions } from '@/composables/usePermissions';

/**
 * The sidebar model: NAV filtered down to what this user may see and what actually exists.
 * An entry needs ALL of: an existing route, the permission, the feature grant, and owner-ness where flagged.
 */
export function useNav() {
    const page = usePage();
    const { hasPerm, isOwner } = usePermissions();

    const hasFeature = (key) => !key || (page.props.features || []).includes(key);
    const routeExists = (name) => {
        try {
            return route().has(name);
        } catch {
            return false;
        }
    };
    const isCurrent = (pattern) => {
        try {
            return !!pattern && route().current(pattern);
        } catch {
            return false;
        }
    };

    const visible = (item) => routeExists(item.route)
        && (!item.owner || isOwner.value)
        && hasPerm(item.perm)
        && hasFeature(item.feature);

    const groups = computed(() => {
        // reading page.url makes the "current" highlighting reactive to navigation
        void page.url;

        return NAV
            .map((g) => ({
                key: g.group,
                label: `nav.group.${g.group}`,
                items: g.items.filter(visible).map((i) => ({ ...i, href: route(i.route), on: isCurrent(i.active) })),
            }))
            .filter((g) => g.items.length > 0);
    });

    /** Up to four entries for the phone's bottom tab bar (the rest live in the drawer). */
    const mobileTabs = computed(() => groups.value.flatMap((g) => g.items).filter((i) => i.mobile).slice(0, 4));

    return { groups, mobileTabs };
}
