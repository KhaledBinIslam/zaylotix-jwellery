import { watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useToast } from '@/composables/useToast';

/**
 * The shop layout does not show the server's flash messages, so the party screens show them themselves.
 * Watches the whole `flash` object (a new object on every response) so the same text twice still toasts twice.
 */
export function useFlashToast() {
    const page = usePage();
    const { toast } = useToast();
    watch(() => page.props.flash, (flash) => {
        if (flash?.success) toast(flash.success);
        else if (flash?.error) toast('⚠ ' + flash.error, 5000);
    });
}
