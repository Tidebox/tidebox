<script setup lang="ts">
import { computed, useTemplateRef } from 'vue';
import { useI18n } from 'vue-i18n';
import FileFolderTile from '@/components/files/FileFolderTile.vue';
import FileGridItem from '@/components/files/FileGridItem.vue';
import { useFilePrefs } from '@/composables/useFilePrefs';
import {
    useRenderSentinel,
    useRenderWindow,
} from '@/composables/useRenderWindow';
import type { FileItem } from '@/lib/files';

/**
 * The grid: a band of compact folder tiles, then the files as previews.
 * Listings put folders first, so the band is the leading run of folders
 * of the rendered part; a folder further on (search results keep the
 * server's ranking) stays in its place among the files. Indexes are the
 * ones of the full listing, as selection ranges expect.
 */
const { t, n } = useI18n();
const prefs = useFilePrefs();
const renderWindow = useRenderWindow<FileItem>();

useRenderSentinel(renderWindow, useTemplateRef<HTMLElement>('sentinel'));

const split = computed(() => {
    const visible = renderWindow.visible.value;
    let lead = 0;

    while (lead < visible.length && visible[lead].type === 'folder') {
        lead++;
    }

    return {
        folders: visible.slice(0, lead),
        files: visible.slice(lead),
        offset: lead,
    };
});

/** Section titles only when there is something to tell apart. */
const titled = computed(
    () => split.value.folders.length > 0 && split.value.files.length > 0,
);
</script>

<template>
    <!-- Columns follow the width of the listing, not of the window, so the
         grid adapts when the side panel opens (see .cs-tile-grid). -->
    <div data-files-grid :data-density="prefs.density.value">
        <section
            v-if="split.folders.length"
            :aria-label="t('files.grid.folders')"
            data-grid-section="folders"
        >
            <h2
                v-if="titled"
                class="mb-2 px-1 text-[13px] font-medium text-on-surface-variant"
            >
                {{ t('files.grid.folders') }}
            </h2>
            <div class="cs-folder-grid">
                <FileFolderTile
                    v-for="(item, i) in split.folders"
                    :key="item.id"
                    :item="item"
                    :index="i"
                />
            </div>
        </section>

        <section
            v-if="split.files.length"
            :class="split.folders.length ? 'mt-6' : ''"
            :aria-label="titled ? t('files.grid.files') : undefined"
            data-grid-section="files"
        >
            <h2
                v-if="titled"
                class="mb-2 px-1 text-[13px] font-medium text-on-surface-variant"
            >
                {{ t('files.grid.files') }}
            </h2>
            <div class="cs-tile-grid">
                <FileGridItem
                    v-for="(item, i) in split.files"
                    :key="item.id"
                    :item="item"
                    :index="split.offset + i"
                />
            </div>
        </section>

        <!-- End of the rendered part: coming near it renders the next one. -->
        <div
            v-if="renderWindow.hasMore.value"
            ref="sentinel"
            class="mt-4 flex flex-wrap items-center justify-center gap-x-3 gap-y-1 text-[13px] text-on-surface-variant"
            data-render-sentinel
        >
            <span>
                {{
                    t('sort.window.showing', {
                        shown: n(renderWindow.count.value),
                        total: n(renderWindow.total.value),
                    })
                }}
            </span>
            <button
                type="button"
                class="rounded-lg px-2 py-1 font-medium text-primary transition-colors hover:bg-surface-container-low"
                data-action="render-more"
                @click="renderWindow.more()"
            >
                {{ t('sort.window.more') }}
            </button>
        </div>
    </div>
</template>
