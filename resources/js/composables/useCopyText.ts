import type { Ref } from 'vue';
import { onScopeDispose, ref } from 'vue';

export type UseCopyTextReturn = {
    /**
     * Copy `value` to the clipboard. `key` names the button that asked, so
     * a view with several copy buttons can mark the right one. Resolves to
     * whether the text really reached the clipboard.
     */
    copyText: (
        key: string,
        value: string,
        container?: HTMLElement | null,
    ) => Promise<boolean>;
    /** Key of the last successful copy, cleared after `resetAfter` ms. */
    copiedKey: Readonly<Ref<string | null>>;
    /** Key of the last copy that failed, until the next attempt. */
    failedKey: Readonly<Ref<string | null>>;
};

/**
 * `document.execCommand('copy')` through a temporary text area, for pages
 * that are not served over https (no Clipboard API there). The text area
 * goes inside `container` when one is given: a modal dialog keeps the focus
 * inside itself, and an element outside it could not be selected.
 */
function copyWithSelection(
    value: string,
    container?: HTMLElement | null,
): boolean {
    if (typeof document === 'undefined') {
        return false;
    }

    const previous =
        document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
    const area = document.createElement('textarea');

    area.value = value;
    area.setAttribute('readonly', '');
    area.setAttribute('aria-hidden', 'true');
    area.tabIndex = -1;
    area.style.position = 'fixed';
    area.style.top = '0';
    area.style.left = '0';
    area.style.width = '1px';
    area.style.height = '1px';
    area.style.opacity = '0';
    // Below 16px iOS zooms the page when the field is focused.
    area.style.fontSize = '16px';

    (container ?? document.body).appendChild(area);

    let copied = false;

    try {
        area.focus({ preventScroll: true });
        area.select();
        area.setSelectionRange(0, value.length);
        copied = document.execCommand('copy');
    } catch {
        copied = false;
    } finally {
        area.remove();
        previous?.focus({ preventScroll: true });
    }

    return copied;
}

/**
 * Copy to the clipboard and know whether it worked. `useClipboard` from
 * VueUse reports success even when nothing was copied, which is not good
 * enough for a secret that is shown only once.
 */
export function useCopyText(resetAfter = 2000): UseCopyTextReturn {
    const copiedKey = ref<string | null>(null);
    const failedKey = ref<string | null>(null);
    let timer: ReturnType<typeof setTimeout> | undefined;

    async function copyText(
        key: string,
        value: string,
        container?: HTMLElement | null,
    ): Promise<boolean> {
        let copied = false;

        if (
            typeof navigator !== 'undefined' &&
            typeof navigator.clipboard?.writeText === 'function'
        ) {
            try {
                await navigator.clipboard.writeText(value);
                copied = true;
            } catch {
                copied = false;
            }
        }

        if (!copied) {
            copied = copyWithSelection(value, container);
        }

        clearTimeout(timer);
        copiedKey.value = copied ? key : null;
        failedKey.value = copied ? null : key;

        if (copied) {
            timer = setTimeout(() => {
                copiedKey.value = null;
            }, resetAfter);
        }

        return copied;
    }

    onScopeDispose(() => clearTimeout(timer));

    return { copyText, copiedKey, failedKey };
}
