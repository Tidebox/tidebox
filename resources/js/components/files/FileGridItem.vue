<script setup lang="ts">
import { computed, mergeProps } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFileItem, vRenameFocus } from '@/components/files/context';
import FolderGlyph from '@/components/files/FolderGlyph.vue';
import StarBadge from '@/components/files/StarBadge.vue';
import Icon from '@/components/Icon.vue';
import { useFilePrefs } from '@/composables/useFilePrefs';
import { isArrived } from '@/composables/useLiveActivity';
import { locationHref, visitLocation } from '@/files/actions/location';
import { fileIcon, sizeLabel } from '@/lib/files';
import type { FileItem } from '@/lib/files';
import { folderTintClass } from '@/lib/folderAppearance';
import { ENTER_LIMIT } from '@/lib/motion';

/**
 * A file in the grid: the preview fills a borderless 4:3 frame, name and
 * size sit in a caption under it. Without a preview the frame is washed in
 * the colour of the type, with its glyph and badge in the middle. Folders
 * get the compact FileFolderTile; one lands here only in search results,
 * where the server's ranking mixes them with the files.
 */
const props = defineProps<{
    item: FileItem;
    /** Position in the listing (selection ranges walk it). */
    index: number;
}>();

const { t } = useI18n();
const prefs = useFilePrefs();
const {
    files,
    selected,
    selecting,
    renaming,
    isCursor,
    shared,
    sharedPeople,
    thumb,
    isVideo,
    tileBadge,
    tint,
    duration,
    location,
    locationLinked,
    dragProps,
    pressProps,
    consumeLongPress,
    onThumbError,
    onRenameKeydown,
    openShare,
    openPeople,
} = useFileItem(() => props.item);

const rootProps = computed(() => mergeProps(dragProps.value, pressProps));

const isFolder = computed(() => props.item.type === 'folder');

/** Second caption line: size, or what a folder holds. */
const meta = computed(() => {
    if (!isFolder.value) {
        return sizeLabel(props.item);
    }

    return props.item.child_count === undefined
        ? t('files.folder')
        : t('files.grid.items', props.item.child_count);
});

/** A page preview (PDF, office) is shown from its top, not its middle. */
const isPage = computed(
    () => !!thumb.value && !props.item.is_image && !isVideo.value,
);

const glyphSize = computed(() =>
    prefs.density.value === 's' ? 30 : prefs.density.value === 'l' ? 56 : 42,
);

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
        class="cs-tile group relative flex min-w-0 cursor-pointer flex-col select-none [-webkit-touch-callout:none] data-[dragging]:opacity-50"
        data-tile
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
        <!-- Frame: shows through around the preview once it is selected -->
        <div
            class="cs-tile-frame relative aspect-[4/3] overflow-hidden rounded-2xl transition-[background-color,box-shadow] duration-200 group-data-[drop-over]:bg-primary/20 group-data-[drop-over]:ring-2 group-data-[drop-over]:ring-primary group-data-[drop-over]:ring-inset"
            :class="[
                selected
                    ? 'bg-primary-container ring-2 ring-primary ring-inset'
                    : 'bg-surface-container',
                renaming ? 'ring-2 ring-primary ring-inset' : '',
                isCursor ? 'outline-2 outline-offset-2 outline-primary' : '',
            ]"
        >
            <div
                class="absolute inset-0 overflow-hidden transition-[scale,border-radius] duration-200 ease-out motion-reduce:transition-none"
                :class="selected ? 'scale-[0.86] rounded-xl' : 'rounded-2xl'"
            >
                <img
                    v-if="thumb"
                    :src="thumb"
                    :alt="item.name"
                    loading="lazy"
                    decoding="async"
                    draggable="false"
                    class="h-full w-full object-cover"
                    :class="isPage ? 'bg-white object-top' : ''"
                    @error="onThumbError"
                />
                <div
                    v-else
                    class="flex h-full w-full flex-col items-center justify-center gap-2"
                    :class="isFolder ? folderTintClass(item.color) : tint"
                    data-tile-glyph
                >
                    <FolderGlyph
                        v-if="isFolder"
                        :color="item.color"
                        :icon="item.icon"
                        :size="glyphSize"
                    />
                    <Icon v-else :name="fileIcon(item)" :size="glyphSize" />
                    <span
                        v-if="tileBadge"
                        class="rounded-md px-1.5 py-0.5 text-[10px] leading-none font-bold tracking-wide"
                        :class="tileBadge.class"
                        data-badge="type"
                        :data-family="tileBadge.family"
                        aria-hidden="true"
                        >{{ tileBadge.label }}</span
                    >
                </div>

                <!-- Badge of a document with a page preview -->
                <span
                    v-if="thumb && tileBadge"
                    class="absolute bottom-2 left-2 rounded-md px-1.5 py-0.5 text-[10px] leading-none font-bold tracking-wide shadow-sm"
                    :class="tileBadge.class"
                    data-badge="type"
                    :data-family="tileBadge.family"
                    aria-hidden="true"
                    >{{ tileBadge.label }}</span
                >

                <!-- Video: play on hover, length in the corner -->
                <template v-if="isVideo">
                    <span
                        class="cs-reveal pointer-events-none absolute inset-0 m-auto flex h-11 w-11 items-center justify-center rounded-full bg-media/45 text-on-media ring-1 ring-on-media/30 backdrop-blur-sm"
                        aria-hidden="true"
                    >
                        <Icon name="play_arrow" fill :size="26" />
                    </span>
                    <span
                        class="media-chip absolute right-2 bottom-2"
                        :class="duration ? 'pr-2 pl-1' : 'px-1'"
                        data-badge="video"
                        :data-duration="duration || undefined"
                    >
                        <Icon name="play_arrow" fill :size="14" />
                        <span v-if="duration">{{ duration }}</span>
                    </span>
                </template>
            </div>

            <!-- Shade under the controls, so they read on any photo -->
            <div
                v-if="thumb && !selected"
                class="cs-reveal media-shade absolute inset-x-0 top-0 h-16"
                :class="{ 'is-shown': selecting }"
                aria-hidden="true"
            />

            <button
                type="button"
                role="checkbox"
                class="cs-reveal absolute top-2 left-2 z-10 flex h-6 w-6 items-center justify-center rounded-full border-2 focus-visible:ring-2 focus-visible:ring-primary/60 focus-visible:ring-offset-1 focus-visible:outline-none"
                :class="[
                    selected
                        ? 'border-primary bg-primary text-on-primary'
                        : thumb
                          ? 'border-on-media/90 bg-media/20 text-on-media hover:bg-media/35'
                          : 'border-on-surface-variant/60 bg-surface-container-lowest/80',
                    { 'is-shown': selected || selecting },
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
                <Icon v-if="selected" name="check" :size="16" />
            </button>

            <button
                type="button"
                class="cs-reveal cs-reveal-touch absolute top-1.5 right-1.5 z-10 flex h-8 w-8 items-center justify-center rounded-full focus-visible:ring-2 focus-visible:ring-primary/60 focus-visible:outline-none"
                :class="
                    selected
                        ? 'text-on-primary-container hover:bg-primary/15'
                        : thumb
                          ? 'text-on-media hover:bg-media/35'
                          : 'text-on-surface-variant hover:bg-surface-container-highest/80'
                "
                :title="t('files.moreActions')"
                :aria-label="t('files.moreActions')"
                data-action="more"
                @click.stop="files.openContext($event, item)"
            >
                <Icon
                    name="more_vert"
                    :size="20"
                    :class="
                        thumb && !selected
                            ? 'drop-shadow-[0_1px_2px_rgb(0_0_0/0.6)]'
                            : ''
                    "
                />
            </button>
        </div>

        <!-- Caption -->
        <div class="mt-1.5 flex min-w-0 items-start gap-1 px-1">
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
                    :class="selected ? 'text-primary' : ''"
                    :title="item.name"
                >
                    {{ item.name }}
                </p>
                <p
                    v-if="prefs.density.value !== 's' && meta"
                    class="truncate text-[11.5px] leading-4 text-on-surface-variant"
                >
                    {{ meta }}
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

            <StarBadge v-if="item.is_starred" inline class="mt-0.5" />
            <button
                v-if="shared"
                type="button"
                class="mt-px flex shrink-0 rounded-md p-0.5 text-primary hover:bg-surface-container focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none"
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
                class="mt-px flex shrink-0 rounded-md p-0.5 text-primary hover:bg-surface-container focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none"
                :title="t('files.sharedPeopleBadge')"
                :aria-label="t('files.sharedPeopleBadge')"
                data-badge="shared-people"
                @click.stop="openPeople"
            >
                <Icon name="group" :size="15" />
            </button>
        </div>
    </div>
</template>
