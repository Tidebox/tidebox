<script setup lang="ts">
import { useElementSize } from '@vueuse/core';
import { computed, useTemplateRef } from 'vue';
import { useI18n } from 'vue-i18n';
import type { ResolvedAction } from '@/components/files/context';
import { useFileContext } from '@/components/files/context';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';

const { t } = useI18n();
const files = useFileContext();

/**
 * Actions drawn as icons on the bar, in this order; every other bulk action
 * goes in the overflow menu. `copy` moves into the menu when the listing
 * column is narrow (a phone, or the details card open beside it).
 */
const ON_BAR = ['move', 'copy', 'bulk-download', 'trash'];
const WIDE_ONLY = new Set(['copy']);

const host = useTemplateRef<HTMLElement>('host');
const { width } = useElementSize(host);
const compact = computed(() => width.value > 0 && width.value < 384);

const count = computed(() => files.selection.selected.value.size);
const actions = computed(() =>
    files.actions('bulk', files.selectedItems.value),
);
const allSelected = computed(() => count.value >= files.items.value.length);

const onBar = computed(() =>
    ON_BAR.map((key) => actions.value.find((a) => a.key === key)).filter(
        (action): action is ResolvedAction => action !== undefined,
    ),
);
const inMenu = computed(() =>
    actions.value.filter((action) => !ON_BAR.includes(action.key)),
);
const narrowMenu = computed(() =>
    compact.value
        ? onBar.value.filter((action) => WIDE_ONLY.has(action.key))
        : [],
);
const shownOnBar = computed(() =>
    compact.value
        ? onBar.value.filter((action) => !WIDE_ONLY.has(action.key))
        : onBar.value,
);
</script>

<template>
    <!-- Floats at the bottom of the listing column while something is
         selected; sticky, so it never covers the page's last row. -->
    <div
        v-if="count > 0"
        ref="host"
        class="pointer-events-none sticky bottom-4 z-30 mt-auto flex justify-center pt-4"
    >
        <div
            class="pointer-events-auto flex max-w-full origin-bottom animate-bar-in items-center gap-0.5 rounded-full bg-surface-container-highest py-1.5 ps-1.5 pe-2 text-on-surface shadow-lg"
            role="toolbar"
            :aria-label="t('files.selectedCount', { n: count })"
            data-bulk-bar
        >
            <Button
                variant="ghost"
                size="icon"
                :title="t('files.clearSelection')"
                :aria-label="t('files.clearSelection')"
                data-action="clear-selection"
                @click="files.selection.clear()"
            >
                <Icon name="close" :size="20" />
            </Button>
            <span
                class="me-1 ps-1 type-label-large whitespace-nowrap"
                aria-live="polite"
            >
                {{ compact ? count : t('files.selectedCount', { n: count }) }}
            </span>
            <span
                class="mx-1 h-6 w-px shrink-0 bg-outline-variant"
                aria-hidden="true"
            ></span>

            <template v-for="action in shownOnBar" :key="action.key">
                <Button
                    :as="action.href ? 'a' : 'button'"
                    :href="action.href ?? undefined"
                    variant="ghost"
                    size="icon"
                    :class="action.danger ? 'text-error hover:text-error' : ''"
                    :title="action.label"
                    :aria-label="action.label"
                    :data-action="action.key"
                    @click="action.href ? undefined : action.run()"
                >
                    <Icon :name="action.icon" :size="20" />
                </Button>
            </template>

            <DropdownMenu
                v-if="inMenu.length || narrowMenu.length || !allSelected"
            >
                <DropdownMenuTrigger as-child>
                    <Button
                        variant="ghost"
                        size="icon"
                        :title="t('files.moreActions')"
                        :aria-label="t('files.moreActions')"
                        data-action="bulk-more"
                    >
                        <Icon name="more_vert" :size="20" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    side="top"
                    align="end"
                    :side-offset="8"
                    class="min-w-56"
                >
                    <DropdownMenuItem
                        v-if="!allSelected"
                        data-action="select-all"
                        @select="files.selectAll()"
                    >
                        <Icon name="select_all" :size="20" />
                        {{ t('files.selectAll') }}
                    </DropdownMenuItem>
                    <DropdownMenuSeparator
                        v-if="
                            !allSelected && (inMenu.length || narrowMenu.length)
                        "
                    />
                    <DropdownMenuItem
                        v-for="action in narrowMenu"
                        :key="`narrow-${action.key}`"
                        :data-action="action.key"
                        @select="action.run()"
                    >
                        <Icon :name="action.icon" :size="20" />
                        {{ action.label }}
                    </DropdownMenuItem>
                    <template v-for="action in inMenu" :key="action.key">
                        <DropdownMenuItem
                            v-if="action.href"
                            as-child
                            :variant="action.danger ? 'destructive' : 'default'"
                        >
                            <a :href="action.href" :data-action="action.key">
                                <Icon :name="action.icon" :size="20" />
                                {{ action.label }}
                            </a>
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            v-else
                            :variant="action.danger ? 'destructive' : 'default'"
                            :data-action="action.key"
                            @select="action.run()"
                        >
                            <Icon :name="action.icon" :size="20" />
                            {{ action.label }}
                        </DropdownMenuItem>
                    </template>
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    </div>
</template>
