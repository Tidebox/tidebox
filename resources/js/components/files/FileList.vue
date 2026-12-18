<script setup lang="ts">
import { computed, useTemplateRef } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFileContext } from '@/components/files/context';
import FileListRow from '@/components/files/FileListRow.vue';
import Icon from '@/components/Icon.vue';
import { useFilePrefs } from '@/composables/useFilePrefs';
import {
    useRenderSentinel,
    useRenderWindow,
} from '@/composables/useRenderWindow';
import { defaultSortDirection } from '@/lib/files';
import type { FileItem } from '@/lib/files';
import type { FileSortKey, SortDirection } from '@/types/shared';

const { t, n } = useI18n();
const files = useFileContext();
const prefs = useFilePrefs();
const renderWindow = useRenderWindow<FileItem>();

useRenderSentinel(renderWindow, useTemplateRef<HTMLElement>('sentinel'));

// Size and date appear as the listing gets wider (container queries); the
// toolbar's sort menu offers the hidden columns on narrow screens.
const columns: { key: FileSortKey; labelKey: string; cell: string }[] = [
    { key: 'name', labelKey: 'common.name', cell: '' },
    { key: 'size', labelKey: 'common.size', cell: 'hidden @lg:block' },
    { key: 'date', labelKey: 'common.modified', cell: 'hidden @2xl:block' },
];

/** Search results keep the server's order: their headers are plain text. */
const sortable = computed(() => files.view.value !== 'search');

/** The direction a click on the column leads to. */
function nextDirection(key: FileSortKey): SortDirection {
    if (prefs.sort.value !== key) {
        return defaultSortDirection(key);
    }

    return prefs.dir.value === 'asc' ? 'desc' : 'asc';
}

function ariaSort(key: FileSortKey): 'ascending' | 'descending' | 'none' {
    if (prefs.sort.value !== key) {
        return 'none';
    }

    return prefs.dir.value === 'asc' ? 'ascending' : 'descending';
}

/** Arrow of the active column; a faint hint of the next one on the others. */
function arrow(key: FileSortKey): string {
    const direction =
        prefs.sort.value === key ? prefs.dir.value : defaultSortDirection(key);

    return direction === 'asc' ? 'arrow_upward' : 'arrow_downward';
}
</script>

<template>
    <!-- One CSS grid for the whole table: the header and every row are
         subgrids of it, so the column template lives here only. -->
    <div
        class="@container overflow-hidden rounded-xl border border-outline-variant"
        data-files-list
    >
        <div
            class="grid grid-cols-[minmax(0,1fr)_auto] bg-surface-container-lowest text-[14px] @lg:grid-cols-[minmax(0,1fr)_7rem_auto] @2xl:grid-cols-[minmax(0,1fr)_7rem_10rem_auto]"
            role="table"
            :aria-label="t('files.title')"
        >
            <div
                class="col-span-full grid grid-cols-subgrid bg-surface-container-low font-medium text-on-surface-variant"
                role="row"
            >
                <div
                    v-for="column in columns"
                    :key="column.key"
                    class="px-4 py-3"
                    :class="column.cell"
                    role="columnheader"
                    :data-column="column.key"
                    :aria-sort="sortable ? ariaSort(column.key) : undefined"
                >
                    <button
                        v-if="sortable"
                        type="button"
                        class="group/sort -mx-2 -my-1 flex max-w-full items-center gap-1 rounded-lg px-2 py-1 transition-colors hover:bg-surface-container hover:text-on-surface focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none"
                        :class="
                            prefs.sort.value === column.key
                                ? 'text-on-surface'
                                : ''
                        "
                        :title="
                            t('sort.headerHint', {
                                column: t(column.labelKey),
                                order: t(
                                    `sort.order.${column.key}.${nextDirection(column.key)}`,
                                ),
                            })
                        "
                        :data-sort="column.key"
                        :data-sort-active="
                            prefs.sort.value === column.key ? '' : undefined
                        "
                        :data-sort-dir="
                            prefs.sort.value === column.key
                                ? prefs.dir.value
                                : undefined
                        "
                        @click="prefs.toggleSort(column.key)"
                    >
                        <span class="truncate">{{ t(column.labelKey) }}</span>
                        <Icon
                            :name="arrow(column.key)"
                            :size="16"
                            class="shrink-0 transition-opacity"
                            :class="
                                prefs.sort.value === column.key
                                    ? 'text-primary'
                                    : 'opacity-0 group-hover/sort:opacity-50 group-focus-visible/sort:opacity-50'
                            "
                        />
                    </button>
                    <template v-else>{{ t(column.labelKey) }}</template>
                </div>
                <div class="w-12" role="columnheader">
                    <span class="sr-only">{{ t('common.actions') }}</span>
                </div>
            </div>
            <FileListRow
                v-for="(item, i) in renderWindow.visible.value"
                :key="item.id"
                :item="item"
                :index="i"
            />
        </div>

        <!-- End of the rendered part: coming near it renders the next one. -->
        <div
            v-if="renderWindow.hasMore.value"
            ref="sentinel"
            class="flex flex-wrap items-center justify-center gap-x-3 gap-y-1 border-t border-outline-variant bg-surface-container-lowest px-4 py-3 text-[13px] text-on-surface-variant"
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
