import { watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useToast } from '@/composables/useToast';

// The shop shell has no flash display of its own, so a page that redirects back with ->with('success'|'error')
// shows it as a toast through this. Browser only (nothing runs while a page is rendered on the server).
export function useFlashToast() {
    if (typeof window === 'undefined') return;
    const page = usePage();
    const { toast } = useToast();
    watch(() => page.props.flash, (f) => {
        if (f?.error) toast(f.error, 6000);
        else if (f?.success) toast(f.success);
    }, { deep: true, immediate: true });
}
