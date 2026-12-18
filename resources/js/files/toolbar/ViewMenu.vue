<script lang="ts">
// eslint-disable-next-line import/order -- the meta block comes first (files/registry.ts)
import type { ExtensionMeta } from '@/files/registry';

// On the right, before the details toggle (900). In every listing; the
// sort part only where the order is the owner's (search keeps the server's).
export const meta: ExtensionMeta = {
    order: 700,
};
</script>

<script setup lang="ts">
import { DropdownMenuRadioItem as SegmentItem } from 'reka-ui';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFileContext } from '@/components/files/context';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuShortcut,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SHORTCUTS_OVERLAY } from '@/composables/useFileKeyboard';
import { GRID_DENSITIES, useFilePrefs } from '@/composables/useFilePrefs';
import { useFileUi } from '@/composables/useFileUi';
import { SORT_KEYS } from '@/lib/files';
import type { ViewMode } from '@/lib/files';
import type { SortDirection } from '@/types/shared';

/**
 * Everything about how the listing looks, in one menu: layout (grid or
 * list), tile size, sort column and direction, plus the keyboard
 * shortcuts. The trigger says the current state ("Grid · Name ↑"). Picking
 * an option keeps the menu open, so the owner sees the listing change and
 * can adjust several things at once. Writes the same preferences as the
 * list headers (useFilePrefs).
 */
const { t } = useI18n();
const files = useFileContext();
const prefs = useFilePrefs();
const ui = useFileUi();

const LAYOUTS = [
    { mode: 'grid', icon: 'grid_view' },
    { mode: 'list', icon: 'view_list' },
] as const;
const DIRECTIONS: readonly SortDirection[] = ['asc', 'desc'];

/** Search results keep the server's order: no sort there. */
const sortable = computed(() => files.view.value !== 'search');
const grid = computed(() => files.viewMode.value === 'grid');

const layoutIcon = computed(() => (grid.value ? 'grid_view' : 'view_list'));
const layoutLabel = computed(() => t(`files.viewMenu.${files.viewMode.value}`));
const sortLabel = computed(() => t(`sort.by.${prefs.sort.value}`));

const summary = computed(() =>
    sortable.value
        ? t('files.viewMenu.summarySorted', {
              layout: layoutLabel.value,
              order: t('sort.summary', {
                  column: sortLabel.value,
                  order: t(`sort.order.${prefs.sort.value}.${prefs.dir.value}`),
              }),
          })
        : t('files.viewMenu.summary', { layout: layoutLabel.value }),
);

function onLayout(value: unknown) {
    const layout = LAYOUTS.find((candidate) => candidate.mode === value);

    if (layout) {
        files.viewMode.value = layout.mode as ViewMode;
    }
}

function onDensity(value: unknown) {
    const density = GRID_DENSITIES.find((candidate) => candidate === value);

    if (density) {
        prefs.setDensity(density);
    }
}

function onSort(value: unknown) {
    const key = SORT_KEYS.find((candidate) => candidate === value);

    if (key) {
        prefs.setSort(key);
    }
}

function onDirection(value: unknown) {
    const direction = DIRECTIONS.find((candidate) => candidate === value);

    if (direction) {
        prefs.setDirection(direction);
    }
}

/** Material segmented button, as menu radio items. */
const segmentClass =
    'state-layer flex h-10 min-w-0 flex-1 cursor-pointer items-center justify-center gap-1.5 px-3 type-label-large text-on-surface outline-none select-none not-first:border-s not-first:border-outline data-[highlighted]:bg-on-surface/10 data-[state=checked]:bg-secondary-container data-[state=checked]:text-on-secondary-container';
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <Button
                variant="outlined"
                class="gap-1.5 ps-3 pe-2 text-on-surface-variant data-[state=open]:bg-on-surface-variant/10 max-sm:w-10 max-sm:px-0"
                :title="summary"
                :aria-label="summary"
                data-action="view-menu"
                :data-view-mode="files.viewMode.value"
                :data-sort="prefs.sort.value"
                :data-sort-dir="prefs.dir.value"
            >
                <Icon :name="layoutIcon" :size="20" />
                <span class="max-sm:hidden">{{ layoutLabel }}</span>
                <template v-if="sortable">
                    <span class="text-outline max-sm:hidden" aria-hidden="true"
                        >·</span
                    >
                    <span class="max-sm:hidden">{{ sortLabel }}</span>
                    <Icon
                        :name="
                            prefs.dir.value === 'asc'
                                ? 'arrow_upward'
                                : 'arrow_downward'
                        "
                        :size="16"
                        class="max-sm:hidden"
                    />
                </template>
                <Icon name="arrow_drop_down" :size="20" class="max-sm:hidden" />
            </Button>
        </DropdownMenuTrigger>

        <DropdownMenuContent align="end" class="w-72" data-view-menu>
            <DropdownMenuLabel>{{
                t('files.viewMenu.layout')
            }}</DropdownMenuLabel>
            <DropdownMenuRadioGroup
                :model-value="files.viewMode.value"
                class="mx-2 mb-1 flex overflow-hidden rounded-full border border-outline"
                @update:model-value="onLayout"
            >
                <SegmentItem
                    v-for="layout in LAYOUTS"
                    :key="layout.mode"
                    :value="layout.mode"
                    :class="segmentClass"
                    :data-view-option="layout.mode"
                    @select.prevent
                >
                    <Icon :name="layout.icon" :size="18" />
                    {{ t(`files.viewMenu.${layout.mode}`) }}
                </SegmentItem>
            </DropdownMenuRadioGroup>

            <template v-if="grid">
                <DropdownMenuLabel>{{
                    t('files.grid.density')
                }}</DropdownMenuLabel>
                <DropdownMenuRadioGroup
                    :model-value="prefs.density.value"
                    class="mx-2 mb-1 flex overflow-hidden rounded-full border border-outline"
                    @update:model-value="onDensity"
                >
                    <SegmentItem
                        v-for="density in GRID_DENSITIES"
                        :key="density"
                        :value="density"
                        :class="segmentClass"
                        :data-density-option="density"
                        @select.prevent
                    >
                        {{ t(`files.grid.densities.${density}`) }}
                    </SegmentItem>
                </DropdownMenuRadioGroup>
            </template>

            <template v-if="sortable">
                <DropdownMenuSeparator />
                <DropdownMenuLabel>{{ t('sort.sortBy') }}</DropdownMenuLabel>
                <DropdownMenuRadioGroup
                    :model-value="prefs.sort.value"
                    @update:model-value="onSort"
                >
                    <DropdownMenuRadioItem
                        v-for="key in SORT_KEYS"
                        :key="key"
                        :value="key"
                        :data-sort-option="key"
                        @select.prevent
                    >
                        <template #indicator-icon>
                            <Icon name="check" :size="20" />
                        </template>
                        {{ t(`sort.by.${key}`) }}
                    </DropdownMenuRadioItem>
                </DropdownMenuRadioGroup>

                <DropdownMenuLabel>{{ t('sort.direction') }}</DropdownMenuLabel>
                <DropdownMenuRadioGroup
                    :model-value="prefs.dir.value"
                    @update:model-value="onDirection"
                >
                    <DropdownMenuRadioItem
                        v-for="direction in DIRECTIONS"
                        :key="direction"
                        :value="direction"
                        :data-sort-direction="direction"
                        @select.prevent
                    >
                        <template #indicator-icon>
                            <Icon name="check" :size="20" />
                        </template>
                        {{ t(`sort.order.${prefs.sort.value}.${direction}`) }}
                    </DropdownMenuRadioItem>
                </DropdownMenuRadioGroup>
            </template>

            <!-- Only where a keyboard is likely (wide screen, fine pointer);
                 "?" opens the same list from anywhere. -->
            <div class="hidden md:pointer-fine:block">
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    data-action="show-shortcuts"
                    @select="ui.open(SHORTCUTS_OVERLAY)"
                >
                    <Icon name="keyboard" :size="20" />
                    {{ t('shortcuts.title') }}
                    <DropdownMenuShortcut>?</DropdownMenuShortcut>
                </DropdownMenuItem>
            </div>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
