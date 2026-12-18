import { onMounted, onUnmounted, shallowRef } from 'vue';

/**
 * The app's own right-click menu, everywhere: the browser's menu never
 * opens. A right click that a component already handled (the files
 * listing calls preventDefault and opens its own menu) is left alone; any
 * other one opens this menu with
 *
 * 1. the groups of the page providers whose area contains the target
 *    (see useContextMenuProvider), then
 * 2. built-in groups for what is under the pointer: a text field, a link,
 *    an image, selected text, and
 * 3. Back / Forward / Reload when nothing else applies.
 *
 * Long-pressing a text field on a touch screen keeps the system's own
 * selection handles: there is no browser "menu" there to replace.
 */

export interface AppMenuItem {
    key: string;
    icon: string;
    label: string;
    /** Shown dimmed on the right, e.g. "Ctrl C". */
    hint?: string;
    danger?: boolean;
    disabled?: boolean;
    run: () => void;
}

export type AppMenuGroup = AppMenuItem[];

/** Returns the groups for a right click on `target`, or null to pass. */
export type AppMenuProvider = (
    target: Element,
    event: MouseEvent,
) => AppMenuGroup[] | null;

export interface AppMenuState {
    x: number;
    y: number;
    groups: AppMenuGroup[];
}

type Translate = (key: string) => string;

export const appMenu = shallowRef<AppMenuState | null>(null);

const providers: AppMenuProvider[] = [];

/** Adds page-specific groups while the calling component is mounted. */
export function useContextMenuProvider(provider: AppMenuProvider): void {
    onMounted(() => providers.unshift(provider));
    onUnmounted(() => {
        const index = providers.indexOf(provider);

        if (index !== -1) {
            providers.splice(index, 1);
        }
    });
}

export function closeAppMenu(): void {
    appMenu.value = null;
}

type TextField = HTMLInputElement | HTMLTextAreaElement;

const TEXT_INPUTS = new Set([
    'text',
    'search',
    'url',
    'email',
    'tel',
    'password',
    'number',
]);

function textField(target: Element): TextField | null {
    if (target instanceof HTMLTextAreaElement) {
        return target;
    }

    if (target instanceof HTMLInputElement && TEXT_INPUTS.has(target.type)) {
        return target;
    }

    return null;
}

function editableHost(target: Element): HTMLElement | null {
    const host = target.closest<HTMLElement>('[contenteditable]');

    return host?.isContentEditable ? host : null;
}

function fieldSelection(field: TextField): string {
    try {
        const start = field.selectionStart ?? 0;
        const end = field.selectionEnd ?? 0;

        return field.value.slice(start, end);
    } catch {
        // number inputs have no selection API
        return '';
    }
}

async function writeClipboard(text: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(text);
    } catch {
        document.execCommand('copy');
    }
}

function insertText(element: HTMLElement, text: string): void {
    element.focus();

    if (document.execCommand('insertText', false, text)) {
        return;
    }

    const field = element as TextField;

    if ('setRangeText' in field) {
        field.setRangeText(
            text,
            field.selectionStart ?? field.value.length,
            field.selectionEnd ?? field.value.length,
            'end',
        );
        field.dispatchEvent(new Event('input', { bubbles: true }));
    }
}

function editGroup(
    t: Translate,
    element: HTMLElement,
    selected: string,
    readOnly: boolean,
    password: boolean,
): AppMenuGroup[] {
    const canCopy = selected !== '' && !password;

    return [
        [
            {
                key: 'cut',
                icon: 'content_cut',
                label: t('contextMenu.cut'),
                hint: 'Ctrl X',
                disabled: !canCopy || readOnly,
                run: () => {
                    element.focus();

                    if (!document.execCommand('cut')) {
                        void writeClipboard(selected);
                        insertText(element, '');
                    }
                },
            },
            {
                key: 'copy',
                icon: 'content_copy',
                label: t('contextMenu.copy'),
                hint: 'Ctrl C',
                disabled: !canCopy,
                run: () => void writeClipboard(selected),
            },
            {
                key: 'paste',
                icon: 'content_paste',
                label: t('contextMenu.paste'),
                hint: 'Ctrl V',
                disabled: readOnly || !navigator.clipboard?.readText,
                run: () => {
                    navigator.clipboard
                        .readText()
                        .then((text) => insertText(element, text))
                        .catch(() => element.focus());
                },
            },
        ],
        [
            {
                key: 'select-all',
                icon: 'select_all',
                label: t('contextMenu.selectAll'),
                hint: 'Ctrl A',
                run: () => {
                    element.focus();

                    if (element instanceof HTMLInputElement) {
                        element.select();
                    } else if (element instanceof HTMLTextAreaElement) {
                        element.select();
                    } else {
                        document.execCommand('selectAll');
                    }
                },
            },
        ],
    ];
}

function builtInGroups(t: Translate, target: Element): AppMenuGroup[] {
    const groups: AppMenuGroup[] = [];

    const field = textField(target);
    const host = field ? null : editableHost(target);

    if (field) {
        return editGroup(
            t,
            field,
            fieldSelection(field),
            field.readOnly || field.disabled,
            field.type === 'password',
        );
    }

    if (host) {
        return editGroup(
            t,
            host,
            window.getSelection()?.toString() ?? '',
            false,
            false,
        );
    }

    const link = target.closest<HTMLAnchorElement>('a[href]');

    if (link && /^https?:/.test(link.href)) {
        groups.push([
            {
                key: 'open-link',
                icon: 'arrow_forward',
                label: t('contextMenu.open'),
                run: () => link.click(),
            },
            {
                key: 'open-link-tab',
                icon: 'open_in_new',
                label: t('contextMenu.openInNewTab'),
                run: () => window.open(link.href, '_blank', 'noopener'),
            },
            {
                key: 'copy-link',
                icon: 'link',
                label: t('contextMenu.copyLink'),
                run: () => void writeClipboard(link.href),
            },
        ]);
    }

    const image = target.closest('img');

    if (image && !link && /^https?:/.test(image.currentSrc)) {
        groups.push([
            {
                key: 'open-image',
                icon: 'open_in_new',
                label: t('contextMenu.openImage'),
                run: () => window.open(image.currentSrc, '_blank', 'noopener'),
            },
        ]);
    }

    const selected = window.getSelection()?.toString() ?? '';

    if (selected.trim() !== '') {
        groups.unshift([
            {
                key: 'copy',
                icon: 'content_copy',
                label: t('contextMenu.copy'),
                hint: 'Ctrl C',
                run: () => void writeClipboard(selected),
            },
        ]);
    }

    return groups;
}

function navigationGroup(t: Translate): AppMenuGroup {
    return [
        {
            key: 'back',
            icon: 'arrow_back',
            label: t('contextMenu.back'),
            hint: 'Alt ←',
            run: () => history.back(),
        },
        {
            key: 'forward',
            icon: 'arrow_forward',
            label: t('contextMenu.forward'),
            hint: 'Alt →',
            run: () => history.forward(),
        },
        {
            key: 'reload',
            icon: 'refresh',
            label: t('contextMenu.reload'),
            hint: 'F5',
            run: () => location.reload(),
        },
    ];
}

function isTouch(event: MouseEvent): boolean {
    return (event as PointerEvent).pointerType === 'touch';
}

/** Installs the document listener once; returns the remover. */
export function installAppContextMenu(t: Translate): () => void {
    function onContextMenu(event: MouseEvent) {
        if (event.defaultPrevented) {
            return;
        }

        const target = event.target instanceof Element ? event.target : null;

        if (!target) {
            event.preventDefault();

            return;
        }

        if (
            isTouch(event) &&
            (textField(target) ||
                editableHost(target) ||
                (window.getSelection()?.toString() ?? '') !== '')
        ) {
            return;
        }

        event.preventDefault();

        const groups: AppMenuGroup[] = [];

        for (const provider of providers) {
            const provided = provider(target, event);

            if (provided) {
                groups.push(...provided.filter((group) => group.length));
            }
        }

        groups.push(...builtInGroups(t, target));

        if (!groups.length) {
            groups.push(navigationGroup(t));
        }

        appMenu.value = { x: event.clientX, y: event.clientY, groups };
    }

    document.addEventListener('contextmenu', onContextMenu);

    return () => document.removeEventListener('contextmenu', onContextMenu);
}
