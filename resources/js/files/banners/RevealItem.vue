<script lang="ts">
// eslint-disable-next-line import/order -- the meta block comes first (files/registry.ts)
import type { ExtensionMeta } from '@/files/registry';

export const meta: ExtensionMeta = {
    order: 1,
    views: ['files'],
};
</script>

<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { nextTick, watch } from 'vue';
import { useFileContext } from '@/components/files/context';
import { useRenderWindow } from '@/composables/useRenderWindow';
import { REVEAL_PARAM } from '@/files/actions/location';
import type { FileItem } from '@/lib/files';

/**
 * No markup: when the folder listing is opened with ?reveal=<id> ("Open
 * location" from a search result, a starred item or a notice), the item is
 * rendered even when it lies beyond the first part of a long listing,
 * scrolled to the middle of the screen and given the keyboard cursor
 * outline. Each address is handled once, so a reload of the items (after
 * a rename, an upload) does not scroll the page back to it.
 */
const page = usePage();
const files = useFileContext();
const renderWindow = useRenderWindow<FileItem>();

let handledUrl: string | null = null;

function targetOf(url: string): string | null {
    try {
        const value = new URL(url, 'http://localhost').searchParams.get(
            REVEAL_PARAM,
        );

        return value && value.length <= 64 ? value : null;
    } catch {
        return null;
    }
}

async function reveal(url: string, items: FileItem[]): Promise<void> {
    const id = targetOf(url);

    if (id === null || handledUrl === url) {
        return;
    }

    const index = items.findIndex((item) => item.id === id);

    // Moved or deleted in the meantime, or beyond a cut listing: the
    // folder is shown as it is.
    if (index === -1) {
        return;
    }

    handledUrl = url;
    renderWindow.reveal(index);
    files.cursorId.value = id;

    await nextTick();

    if (typeof document === 'undefined') {
        return;
    }

    const element = document.querySelector<HTMLElement>(
        `[data-file-id="${CSS.escape(id)}"]`,
    );

    element?.scrollIntoView({ block: 'center', behavior: 'smooth' });
}

watch(
    [() => page.url, () => files.items.value],
    ([url, items]) => {
        void reveal(url, items);
    },
    { immediate: true },
);
</script>

<template>
    <span hidden data-banner="reveal-item"></span>
</template>
