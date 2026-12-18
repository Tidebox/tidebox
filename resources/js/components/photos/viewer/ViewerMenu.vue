<script setup lang="ts">
import { onClickOutside } from '@vueuse/core';
import { nextTick, ref, useTemplateRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import type { ViewerMenuItem } from './types';

/**
 * The "More" menu of the viewer's top bar. Arrow keys move between the
 * entries, Escape closes it and gives the focus back to its button; keys
 * used here never reach the viewer (no photo change while choosing).
 */

const props = defineProps<{
    items: ViewerMenuItem[];
    buttonClass: string;
}>();

const emit = defineEmits<{
    'open-change': [open: boolean];
}>();

const { t } = useI18n();

const open = ref(false);
const root = useTemplateRef<HTMLElement>('root');
const trigger = useTemplateRef<HTMLButtonElement>('trigger');
const menu = useTemplateRef<HTMLElement>('menu');

watch(open, (value) => emit('open-change', value));

onClickOutside(root, () => {
    open.value = false;
});

function entries(): HTMLElement[] {
    return Array.from(
        menu.value?.querySelectorAll<HTMLElement>(
            '[role="menuitem"]:not([aria-disabled="true"])',
        ) ?? [],
    );
}

function focusEntry(position: 'first' | 'last' | number): void {
    const list = entries();

    if (list.length === 0) {
        return;
    }

    const at =
        position === 'first'
            ? 0
            : position === 'last'
              ? list.length - 1
              : (position + list.length) % list.length;

    list[at]?.focus();
}

async function show(focus: 'first' | 'last' = 'first'): Promise<void> {
    open.value = true;
    await nextTick();
    focusEntry(focus);
}

function hide(returnFocus: boolean): void {
    open.value = false;

    if (returnFocus) {
        trigger.value?.focus();
    }
}

function onTriggerKeydown(event: KeyboardEvent): void {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        event.stopPropagation();
        void show(event.key === 'ArrowDown' ? 'first' : 'last');
    }
}

function onMenuKeydown(event: KeyboardEvent): void {
    // Nothing typed in the menu is for the viewer behind it.
    event.stopPropagation();

    const list = entries();
    const at = list.indexOf(document.activeElement as HTMLElement);

    switch (event.key) {
        case 'ArrowDown':
            event.preventDefault();
            focusEntry(at + 1);
            break;
        case 'ArrowUp':
            event.preventDefault();
            focusEntry(at - 1);
            break;
        case 'Home':
            event.preventDefault();
            focusEntry('first');
            break;
        case 'End':
            event.preventDefault();
            focusEntry('last');
            break;
        case 'Escape':
            event.preventDefault();
            hide(true);
            break;
        case 'Tab':
            hide(false);
            break;
    }
}

function choose(item: ViewerMenuItem): void {
    if (item.disabled) {
        return;
    }

    hide(false);
    item.run?.();
}

defineExpose({ close: () => hide(false) });

const itemClass =
    'flex w-full items-center gap-3 px-4 py-2.5 text-left text-[14px] transition-colors hover:bg-white/8 focus-visible:bg-white/10 focus-visible:outline-none aria-disabled:cursor-default aria-disabled:opacity-45 aria-disabled:hover:bg-transparent';
</script>

<template>
    <div ref="root" class="relative">
        <button
            ref="trigger"
            type="button"
            :class="buttonClass"
            :title="t('photoViewer.more')"
            :aria-label="t('photoViewer.more')"
            aria-haspopup="menu"
            :aria-expanded="open"
            data-viewer-more
            @click="open ? hide(false) : show()"
            @keydown="onTriggerKeydown"
        >
            <Icon name="more_vert" />
        </button>

        <Transition name="fade">
            <div
                v-if="open"
                ref="menu"
                class="absolute top-full right-0 z-30 mt-2 w-64 overflow-hidden rounded-2xl bg-surface-container-high/96 py-2 text-on-surface shadow-[0_12px_40px_rgb(0_0_0/0.5)] ring-1 ring-white/8"
                role="menu"
                :aria-label="t('photoViewer.more')"
                @keydown="onMenuKeydown"
            >
                <template v-for="item in props.items" :key="item.id">
                    <a
                        v-if="item.href"
                        :href="item.href"
                        :class="itemClass"
                        role="menuitem"
                        tabindex="-1"
                        :download="item.download ? '' : undefined"
                        :target="item.external ? '_blank' : undefined"
                        :rel="item.external ? 'noopener' : undefined"
                        :data-viewer-action="item.id"
                        @click="hide(false)"
                    >
                        <Icon
                            :name="item.icon"
                            :fill="item.fill"
                            :size="20"
                            class="text-on-surface-variant"
                        />
                        <span class="min-w-0 flex-1 truncate">{{
                            item.label
                        }}</span>
                    </a>
                    <button
                        v-else
                        type="button"
                        :class="[itemClass, item.danger ? 'text-error' : '']"
                        role="menuitem"
                        tabindex="-1"
                        :aria-disabled="item.disabled ? 'true' : undefined"
                        :data-viewer-action="item.id"
                        @click="choose(item)"
                    >
                        <Icon
                            :name="item.icon"
                            :fill="item.fill"
                            :size="20"
                            :class="
                                item.danger ? '' : 'text-on-surface-variant'
                            "
                        />
                        <span class="min-w-0 flex-1 truncate">{{
                            item.label
                        }}</span>
                    </button>
                </template>
            </div>
        </Transition>
    </div>
</template>
