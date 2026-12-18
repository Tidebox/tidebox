<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFileItem, vRenameFocus } from '@/components/files/context';
import FolderGlyph from '@/components/files/FolderGlyph.vue';
import StarBadge from '@/components/files/StarBadge.vue';
import Icon from '@/components/Icon.vue';
import { formatDate, formatDateTime } from '@/composables/useFormat';
import { isArrived } from '@/composables/useLiveActivity';
import { locationHref, visitLocation } from '@/files/actions/location';
import { fileIcon, iconColor, itemDate, sizeLabel } from '@/lib/files';
import type { FileItem } from '@/lib/files';
import { ENTER_LIMIT } from '@/lib/motion';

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
    thumb,
    isVideo,
    typeBadge,
    location,
    locationLinked,
    dragProps,
    onThumbError,
    onRenameKeydown,
    openShare,
    openPeople,
} = useFileItem(() => props.item);

/** Size and date under the name while their columns are hidden. */
const summary = computed(() =>
    [sizeLabel(props.item), formatDate(itemDate(props.item))]
        .filter(Boolean)
        .join(' · '),
);
</script>

<template>
    <div
        class="group col-span-full grid cursor-pointer grid-cols-subgrid items-center border-t border-outline-variant transition-colors data-[dragging]:opacity-50 data-[drop-over]:bg-primary/10 data-[drop-over]:outline-2 data-[drop-over]:-outline-offset-2 data-[drop-over]:outline-primary"
        :class="[
            selected
                ? 'bg-secondary-container/30'
                : 'hover:bg-surface-container-low',
            isCursor ? 'outline-2 -outline-offset-2 outline-primary' : '',
        ]"
        role="row"
        :data-file-id="item.id"
        :data-enter="index < ENTER_LIMIT ? '' : undefined"
        :style="index < ENTER_LIMIT ? { '--enter-i': index } : undefined"
        :data-file-type="item.type"
        :data-selected="selected ? '' : undefined"
        :data-arrived="isArrived(item.id) ? '' : undefined"
        v-bind="dragProps"
        @click="files.open(item, index, $event)"
        @contextmenu.prevent="files.openContext($event, item)"
    >
        <div class="flex min-w-0 items-center gap-3 px-4 py-3" role="cell">
            <button
                type="button"
                role="checkbox"
                class="h-5 w-5 shrink-0 items-center justify-center rounded-md border transition-all pointer-coarse:h-6 pointer-coarse:w-6"
                :class="
                    selected
                        ? 'flex border-primary bg-primary text-on-primary'
                        : [
                              'border-outline-variant bg-surface',
                              selecting
                                  ? 'flex'
                                  : 'hidden group-hover:flex pointer-coarse:flex',
                          ]
                "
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

            <!-- The item's picture or glyph, with the starred badge -->
            <span class="relative flex shrink-0">
                <span
                    v-if="thumb"
                    class="relative h-7 w-7 shrink-0 overflow-hidden rounded-md bg-surface-container"
                >
                    <img
                        :src="thumb"
                        alt=""
                        loading="lazy"
                        decoding="async"
                        draggable="false"
                        class="h-full w-full object-cover"
                        @error="onThumbError"
                    />
                    <span
                        v-if="isVideo"
                        class="absolute inset-0 flex items-center justify-center bg-media/35 text-on-media"
                        data-badge="video"
                    >
                        <Icon name="play_arrow" fill :size="16" />
                    </span>
                </span>
                <FolderGlyph
                    v-else-if="item.type === 'folder'"
                    :color="item.color"
                    :icon="item.icon"
                    :size="22"
                />
                <Icon
                    v-else
                    :name="fileIcon(item)"
                    :size="22"
                    class="shrink-0"
                    :class="iconColor(item)"
                />
                <StarBadge
                    v-if="item.is_starred"
                    ring-class="ring-surface-container-lowest"
                />
            </span>

            <div class="min-w-0 flex-1">
                <input
                    v-if="renaming"
                    v-model="files.renameValue.value"
                    v-rename-focus="item.type"
                    type="text"
                    maxlength="255"
                    :aria-label="t('common.rename')"
                    class="w-full rounded border border-primary bg-transparent px-1 text-[14px] font-medium text-on-surface outline-none"
                    data-rename-input
                    @keydown="onRenameKeydown"
                    @blur="files.commitRename('blur')"
                    @click.stop
                    @contextmenu.stop
                />
                <span
                    v-else
                    class="block truncate font-medium text-on-surface"
                    :title="item.name"
                    >{{ item.name }}</span
                >
                <span
                    v-if="summary"
                    class="block truncate text-[12px] text-on-surface-variant @lg:hidden"
                    >{{ summary }}</span
                >
                <a
                    v-if="location !== null && locationLinked"
                    class="flex w-fit max-w-full items-center gap-1 text-[12px] text-on-surface-variant/80 hover:text-primary hover:underline focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none"
                    :href="locationHref(item)"
                    :title="location"
                    data-location
                    @click="visitLocation($event, item)"
                >
                    <Icon name="folder" :size="13" class="shrink-0" />
                    <span class="truncate">{{ location }}</span>
                </a>
                <span
                    v-else-if="location !== null"
                    class="flex w-fit max-w-full items-center gap-1 text-[12px] text-on-surface-variant/80"
                    :title="location"
                    data-location
                >
                    <Icon name="person" :size="13" class="shrink-0" />
                    <span class="truncate">{{ location }}</span>
                </span>
            </div>

            <button
                v-if="shared"
                type="button"
                class="flex shrink-0 rounded-lg p-1 text-primary hover:bg-surface-container"
                :title="t('files.sharedBadge')"
                :aria-label="t('files.sharedBadge')"
                data-badge="shared"
                @click.stop="openShare"
            >
                <Icon name="link" :size="16" />
            </button>
            <button
                v-if="sharedPeople"
                type="button"
                class="flex shrink-0 rounded-lg p-1 text-primary hover:bg-surface-container"
                :title="t('files.sharedPeopleBadge')"
                :aria-label="t('files.sharedPeopleBadge')"
                data-badge="shared-people"
                @click.stop="openPeople"
            >
                <Icon name="group" :size="16" />
            </button>
            <!-- Type badge column: a fixed slot (empty for folders), so the
                 badges line up and the names truncate at the same edge. -->
            <span class="flex w-11 shrink-0 justify-center" aria-hidden="true">
                <span
                    v-if="typeBadge"
                    class="max-w-full truncate rounded px-1 py-0.5 text-[9px] leading-none font-bold tracking-wide"
                    :class="typeBadge.class"
                    data-badge="type"
                    :data-family="typeBadge.family"
                    >{{ typeBadge.label }}</span
                >
            </span>
        </div>
        <div
            class="hidden px-4 py-3 text-on-surface-variant @lg:block"
            role="cell"
        >
            {{ item.type === 'folder' ? '—' : sizeLabel(item) }}
        </div>
        <div
            class="hidden px-4 py-3 text-on-surface-variant @2xl:block"
            role="cell"
            :title="formatDateTime(itemDate(item))"
        >
            {{ formatDate(itemDate(item)) }}
        </div>
        <div class="flex w-12 justify-center py-3" role="cell">
            <button
                type="button"
                class="flex rounded-lg p-1 text-on-surface-variant opacity-0 transition-opacity group-hover:opacity-100 hover:bg-surface-container focus-visible:opacity-100 pointer-coarse:opacity-100"
                :title="t('files.moreActions')"
                :aria-label="t('files.moreActions')"
                data-action="more"
                @click.stop="files.openContext($event, item)"
            >
                <Icon name="more_vert" :size="18" />
            </button>
        </div>
    </div>
</template>
