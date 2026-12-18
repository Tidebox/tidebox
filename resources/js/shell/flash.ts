import { router, usePage } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';
import { i18n } from '@/i18n';

/**
 * Toasts for messages flashed through the session into the shared `flash`
 * prop (`back()->with('flash', [...])`). Messages sent with
 * `Inertia::flash('toast', ...)` travel outside the props and are shown by
 * `@/lib/flashToast`; both end up in the <Toaster /> of the app layout.
 *
 * Understood shapes of the `flash` prop:
 *   { toast: { type, message } }       one typed message
 *   { success | info | warning | error: 'text' }
 *   { share_token: '...' }             a share link was just created
 */
const TYPES = ['success', 'info', 'warning', 'error'] as const;

type ToastType = (typeof TYPES)[number];

function isToastType(value: unknown): value is ToastType {
    return TYPES.includes(value as ToastType);
}

function text(value: unknown): string | null {
    return typeof value === 'string' && value.trim() !== '' ? value : null;
}

function show(flash: unknown): void {
    // An empty PHP array arrives as [].
    if (typeof flash !== 'object' || flash === null || Array.isArray(flash)) {
        return;
    }

    const data = flash as Record<string, unknown>;
    const typed = data.toast;

    if (typeof typed === 'object' && typed !== null) {
        const { type, message } = typed as Record<string, unknown>;
        const body = text(message);

        if (body) {
            toast[isToastType(type) ? type : 'info'](body);
        }
    }

    for (const type of TYPES) {
        const body = text(data[type]);

        if (body) {
            toast[type](body);
        }
    }

    if (text(data.share_token)) {
        toast.success(i18n.global.t('shell.toasts.shareCreated'));
    }
}

type VisitScope = { only: string[]; except: string[]; prefetch: boolean };

// A partial reload that leaves `flash` out keeps the previous value in the
// page props; showing it again would repeat an old message.
function carriesFlash(visit: VisitScope): boolean {
    if (visit.prefetch) {
        return false;
    }

    if (visit.only.length > 0 && !visit.only.includes('flash')) {
        return false;
    }

    return !visit.except.includes('flash');
}

let listening = false;

/**
 * Start showing flashed messages. Called by the app layout; the listeners
 * are registered once and live as long as the application.
 *
 * A message is shown when a visit delivered a page ('success') and then
 * finished, and that visit could carry a fresh `flash`. Pages restored from
 * the browser history (Back / Forward) fire neither event, so an old message
 * stored with them is not repeated, and a failed request never re-shows the
 * message of the page that is still on screen.
 */
export function useFlashToasts(): void {
    if (listening || typeof window === 'undefined') {
        return;
    }

    listening = true;

    const page = usePage();
    // True from the start: when the layout mounts in the middle of a visit
    // (coming from the sign-in page) that visit's 'success' may already be
    // gone, while its 'finish' is still to come.
    let delivered = true;
    let finished = false;

    router.on('success', () => {
        delivered = true;
    });

    router.on('finish', (event) => {
        const fresh = delivered;

        delivered = false;
        finished = true;

        if (
            fresh &&
            event.detail.visit.completed &&
            carriesFlash(event.detail.visit)
        ) {
            show(page.props.flash);
        }
    });

    // A full page load has no visit: show what the first response carried,
    // once the <Toaster /> is mounted. Not when the document itself was
    // reached with Back / Forward: Inertia then restores the page stored in
    // the history entry, old `flash` included, without firing any visit.
    const [navigation] =
        window.performance?.getEntriesByType?.('navigation') ?? [];
    const restored =
        (navigation as PerformanceNavigationTiming | undefined)?.type ===
        'back_forward';

    window.setTimeout(() => {
        if (!finished && !restored) {
            show(page.props.flash);
        }

        delivered = false;
    }, 0);
}
