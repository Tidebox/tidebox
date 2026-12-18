<script setup lang="ts">
import { computed, mergeProps } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFileItem, vRenameFocus } from '@/components/files/context';
import FolderGlyph from '@/components/files/FolderGlyph.vue';
import StarBadge from '@/components/files/StarBadge.vue';
import Icon from '@/components/Icon.vue';
import { isArrived } from '@/composables/useLiveActivity';
import { locationHref, visitLocation } from '@/files/actions/location';
import type { FileItem } from '@/lib/files';
import { ENTER_LIMIT } from '@/lib/motion';

/**
 * A folder in the grid: a compact tile in the band above the files
 * (FileGrid). The checkbox takes the place of the folder glyph on hover
 * and while a selection is active.
 */
const props = defineProps<{
    item: FileItem;
    /** Position in the listing (selection ranges walk it). */
    index: number;
}>();

const { t } = useI18n();
const {
    files,
    selected,
    selecting,
    renaming,
    isCursor,
    shared,
    sharedPeople,
    location,
    locationLinked,
    dragProps,
    pressProps,
    consumeLongPress,
    onRenameKeydown,
    openShare,
    openPeople,
} = useFileItem(() => props.item);

const rootProps = computed(() => mergeProps(dragProps.value, pressProps));

const count = computed(() =>
    props.item.child_count === undefined
        ? t('files.folder')
        : t('files.grid.items', props.item.child_count),
);

/** The checkbox shows instead of the glyph. */
const checkShown = computed(() => selected.value || selecting.value);

function onClick(event: MouseEvent) {
    if (consumeLongPress(event)) {
        return;
    }

    files.open(props.item, props.index, event);
}

function onContextMenu(event: MouseEvent) {
    event.preventDefault();

    if (consumeLongPress(event)) {
        return;
    }

    files.openContext(event, props.item);
}
</script>

<template>
    <div
        class="cs-tile group relative flex min-h-14 cursor-pointer items-center gap-3 rounded-xl py-2 pr-1 pl-3 transition-[background-color,box-shadow] duration-150 select-none [-webkit-touch-callout:none] data-[dragging]:opacity-50 data-[drop-over]:bg-primary/15 data-[drop-over]:ring-2 data-[drop-over]:ring-primary"
        :class="[
            selected
                ? 'bg-secondary-container ring-2 ring-primary'
                : 'bg-surface-container-low hover:bg-surface-container',
            renaming ? 'ring-2 ring-primary' : '',
            isCursor ? 'outline-2 outline-offset-2 outline-primary' : '',
        ]"
        data-folder-tile
        :data-file-id="item.id"
        :data-enter="index < ENTER_LIMIT ? '' : undefined"
        :style="index < ENTER_LIMIT ? { '--enter-i': index } : undefined"
        :data-file-type="item.type"
        :data-selected="selected ? '' : undefined"
        :data-arrived="isArrived(item.id) ? '' : undefined"
        v-bind="rootProps"
        @click="onClick"
        @contextmenu="onContextMenu"
    >
        <span
            class="relative flex h-7 w-7 shrink-0 items-center justify-center"
        >
            <FolderGlyph
                :color="item.color"
                :icon="item.icon"
                :size="24"
                class="cs-conceal"
                :class="{ 'is-hidden': checkShown }"
            />
            <StarBadge v-if="item.is_starred" />
            <button
                type="button"
                role="checkbox"
                class="cs-reveal absolute inset-0 m-auto flex h-5 w-5 items-center justify-center rounded-full border-2 focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none pointer-coarse:h-6 pointer-coarse:w-6"
                :class="[
                    selected
                        ? 'border-primary bg-primary text-on-primary'
                        : 'border-on-surface-variant/60 bg-surface-container-lowest',
                    { 'is-shown': checkShown },
                ]"
                :aria-checked="selected"
                :aria-label="
                    selected ? t('files.deselectItem') : t('files.selectItem')
                "
                :title="
                    selected ? t('files.deselectItem') : t('files.selectItem')
                "
                @click.stop="files.onCheckboxClick(item, index, $event)"
            >
                <Icon v-if="selected" name="check" :size="14" />
            </button>
        </span>

        <div class="min-w-0 flex-1">
            <input
                v-if="renaming"
                v-model="files.renameValue.value"
                v-rename-focus="item.type"
                type="text"
                maxlength="255"
                :aria-label="t('common.rename')"
                class="w-full truncate rounded border border-primary bg-transparent px-1 text-[13px] font-medium text-on-surface outline-none"
                data-rename-input
                @keydown="onRenameKeydown"
                @blur="files.commitRename('blur')"
                @click.stop
                @contextmenu.stop
            />
            <p
                v-else
                class="truncate text-[13px] leading-5 font-medium text-on-surface"
                :title="item.name"
            >
                {{ item.name }}
            </p>
            <p
                class="truncate text-[11.5px] leading-4 text-on-surface-variant"
                data-folder-count
            >
                {{ count }}
            </p>
            <a
                v-if="location !== null && locationLinked"
                class="mt-0.5 flex w-fit max-w-full items-center gap-1 text-[11px] text-on-surface-variant/80 hover:text-primary hover:underline focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none"
                :href="locationHref(item)"
                :title="location"
                data-location
                @click="visitLocation($event, item)"
            >
                <Icon name="folder" :size="12" class="shrink-0" />
                <span class="truncate">{{ location }}</span>
            </a>
            <span
                v-else-if="location !== null"
                class="mt-0.5 flex w-fit max-w-full items-center gap-1 text-[11px] text-on-surface-variant/80"
                :title="location"
                data-location
            >
                <Icon name="person" :size="12" class="shrink-0" />
                <span class="truncate">{{ location }}</span>
            </span>
        </div>
        <button
            v-if="shared"
            type="button"
            class="flex shrink-0 rounded-md p-0.5 text-primary hover:bg-surface-container-high focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none"
            :title="t('files.sharedBadge')"
            :aria-label="t('files.sharedBadge')"
            data-badge="shared"
            @click.stop="openShare"
        >
            <Icon name="link" :size="15" />
        </button>
        <button
            v-if="sharedPeople"
            type="button"
            class="flex shrink-0 rounded-md p-0.5 text-primary hover:bg-surface-container-high focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none"
            :title="t('files.sharedPeopleBadge')"
            :aria-label="t('files.sharedPeopleBadge')"
            data-badge="shared-people"
            @click.stop="openPeople"
        >
            <Icon name="group" :size="15" />
        </button>

        <button
            type="button"
            class="cs-reveal cs-reveal-touch flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-on-surface-variant hover:bg-surface-container-highest focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none"
            :title="t('files.moreActions')"
            :aria-label="t('files.moreActions')"
            data-action="more"
            @click.stop="files.openContext($event, item)"
        >
            <Icon name="more_vert" :size="18" />
        </button>
    </div>
</template>
