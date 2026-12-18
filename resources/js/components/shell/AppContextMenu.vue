<script setup lang="ts">
import { nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import type { AppMenuItem } from '@/lib/appContextMenu';
import {
    appMenu,
    closeAppMenu,
    installAppContextMenu,
} from '@/lib/appContextMenu';
import { placeMenu } from '@/lib/menuPlacement';
import type { MenuPlacement } from '@/lib/menuPlacement';

/**
 * The app-wide right-click menu (lib/appContextMenu.ts), mounted once
 * beside the Inertia app so share and sign-in pages have it too. Same
 * surface as the files menu (components/files/FileContextMenu.vue).
 */
const MARGIN = 8;

const { t } = useI18n();
const menu = ref<HTMLElement>();
const position = ref<MenuPlacement>({ x: 0, y: 0, origin: 'top left' });

function menuItems(): HTMLElement[] {
    return Array.from(
        menu.value?.querySelectorAll<HTMLElement>(
            '[role="menuitem"]:not([disabled])',
        ) ?? [],
    );
}

watch(
    appMenu,
    async (current) => {
        if (!current) {
            return;
        }

        position.value = { x: current.x, y: current.y, origin: 'top left' };
        await nextTick();

        const element = menu.value;

        if (!element || appMenu.value !== current) {
            return;
        }

        position.value = placeMenu(current.x, current.y, element, MARGIN);
    },
    { flush: 'post' },
);

function onKeydown(event: KeyboardEvent) {
    const items = menuItems();
    const index = items.indexOf(document.activeElement as HTMLElement);
    let next: number;

    switch (event.key) {
        case 'Escape':
        case 'Tab':
            event.preventDefault();
            closeAppMenu();

            return;
        case 'ArrowDown':
            next = (index + 1) % items.length;
            break;
        case 'ArrowUp':
            next = index <= 0 ? items.length - 1 : index - 1;
            break;
        case 'Home':
            next = 0;
            break;
        case 'End':
            next = items.length - 1;
            break;
        default:
            return;
    }

    event.preventDefault();
    items[next]?.focus({ preventScroll: true });
}

/** Escape while the pointer menu is open but nothing in it has focus. */
function onWindowKeydown(event: KeyboardEvent) {
    if (!appMenu.value) {
        return;
    }

    if (event.key === 'Escape') {
        // Only the menu closes: the page's own Escape (closing a panel,
        // clearing the selection) must not run as well.
        event.preventDefault();
        event.stopImmediatePropagation();
        closeAppMenu();
    } else if (
        (event.key === 'ArrowDown' || event.key === 'ArrowUp') &&
        !menu.value?.contains(document.activeElement)
    ) {
        event.preventDefault();
        menuItems()[0]?.focus({ preventScroll: true });
    }
}

function choose(item: AppMenuItem) {
    closeAppMenu();
    item.run();
}

let uninstall: (() => void) | null = null;

onMounted(() => {
    uninstall = installAppContextMenu((key) => t(key));
    window.addEventListener('resize', closeAppMenu);
    window.addEventListener('blur', closeAppMenu);
    window.addEventListener('keydown', onWindowKeydown, true);
});

onUnmounted(() => {
    uninstall?.();
    window.removeEventListener('resize', closeAppMenu);
    window.removeEventListener('blur', closeAppMenu);
    window.removeEventListener('keydown', onWindowKeydown, true);
});
</script>

<template>
    <Teleport to="body">
        <template v-if="appMenu">
            <div
                class="fixed inset-0 z-[90]"
                @pointerdown="closeAppMenu()"
                @contextmenu.prevent="closeAppMenu()"
            ></div>
            <div
                ref="menu"
                class="fixed z-[91] max-h-[calc(100dvh-16px)] w-60 animate-menu-in overflow-y-auto rounded-2xl bg-surface-container-high p-1.5 text-on-surface shadow-lg"
                :style="{
                    top: `${position.y}px`,
                    left: `${position.x}px`,
                    transformOrigin: position.origin,
                }"
                role="menu"
                :aria-label="t('contextMenu.label')"
                data-app-context-menu
                @contextmenu.prevent
                @keydown="onKeydown"
                @mousedown.prevent
            >
                <template v-for="(group, g) in appMenu.groups" :key="g">
                    <div
                        v-if="g > 0"
                        class="mx-2 my-1 h-px bg-outline-variant"
                        role="separator"
                    ></div>
                    <button
                        v-for="item in group"
                        :key="item.key"
                        type="button"
                        class="flex h-10 w-full items-center gap-3 rounded-xl px-3 text-left type-label-large outline-none disabled:opacity-40"
                        :class="
                            item.danger
                                ? 'text-error focus-visible:bg-error-container enabled:hover:bg-error-container'
                                : 'focus-visible:bg-secondary-container focus-visible:text-on-secondary-container enabled:hover:bg-secondary-container enabled:hover:text-on-secondary-container'
                        "
                        role="menuitem"
                        :disabled="item.disabled"
                        :data-action="item.key"
                        @click="choose(item)"
                    >
                        <Icon
                            :name="item.icon"
                            :size="20"
                            :class="item.danger ? '' : 'opacity-80'"
                        />
                        <span class="min-w-0 flex-1 truncate">{{
                            item.label
                        }}</span>
                        <span
                            v-if="item.hint"
                            class="shrink-0 type-label-small text-on-surface-variant"
                            >{{ item.hint }}</span
                        >
                    </button>
                </template>
            </div>
        </template>
    </Teleport>
</template>
