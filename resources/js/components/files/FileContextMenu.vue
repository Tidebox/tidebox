<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFileContext } from '@/components/files/context';
import type { ResolvedAction } from '@/components/files/context';
import FolderGlyph from '@/components/files/FolderGlyph.vue';
import Icon from '@/components/Icon.vue';
import { fileKindLabel } from '@/lib/fileKindLabel';
import { fileIcon, iconColor } from '@/lib/files';
import { folderTintClass } from '@/lib/folderAppearance';
import { placeMenu } from '@/lib/menuPlacement';
import type { MenuPlacement } from '@/lib/menuPlacement';

const MARGIN = 8;

/**
 * Actions drawn as square buttons in the row under the header, in this
 * order; the list below holds every other action.
 */
const QUICK = ['share', 'download', 'bulk-download', 'star', 'rename', 'trash'];

const { t } = useI18n();
const files = useFileContext();

const menu = ref<HTMLElement>();
const position = ref<MenuPlacement>({ x: 0, y: 0, origin: 'top left' });
const state = computed(() => files.contextMenu.value);

const actions = computed<ResolvedAction[]>(() =>
    state.value ? files.actions(state.value.placement, state.value.items) : [],
);

const quick = computed(() => {
    const found = QUICK.map((key) =>
        actions.value.find((action) => action.key === key),
    ).filter((action): action is ResolvedAction => action !== undefined);

    // One lonely button reads worse than a plain list row.
    return found.length >= 2 ? found : [];
});

/** The other actions, split where the group changes. */
const groups = computed<ResolvedAction[][]>(() => {
    const result: ResolvedAction[][] = [];
    let previous: string | null = null;

    for (const action of actions.value) {
        if (quick.value.includes(action)) {
            continue;
        }

        if (action.group !== previous) {
            result.push([]);
            previous = action.group;
        }

        result[result.length - 1].push(action);
    }

    return result;
});

/** The one item the menu is about, null for a selection. */
const single = computed(() =>
    state.value && state.value.placement !== 'bulk'
        ? (state.value.items[0] ?? null)
        : null,
);

const subtitle = computed(() => {
    const item = single.value;

    if (!item) {
        return '';
    }

    const kind = fileKindLabel(t, item);

    return item.type === 'folder' ? kind : `${kind} · ${item.size}`;
});

function menuItems(): HTMLElement[] {
    return Array.from(
        menu.value?.querySelectorAll<HTMLElement>('[role="menuitem"]') ?? [],
    );
}

// Open at the pointer, then pull the menu back inside the viewport once
// its real size is known.
watch(
    state,
    async (current) => {
        if (!current) {
            return;
        }

        position.value = { x: current.x, y: current.y, origin: 'top left' };
        await nextTick();

        const element = menu.value;

        if (!element || files.contextMenu.value !== current) {
            return;
        }

        position.value = placeMenu(current.x, current.y, element, MARGIN);
        menuItems()[0]?.focus({ preventScroll: true });
    },
    { flush: 'post' },
);

function onKeydown(event: KeyboardEvent) {
    const items = menuItems();
    const index = items.indexOf(document.activeElement as HTMLElement);
    let next: number;

    switch (event.key) {
        case 'ArrowDown':
        case 'ArrowRight':
            next = (index + 1) % items.length;
            break;
        case 'ArrowUp':
        case 'ArrowLeft':
            next = (index - 1 + items.length) % items.length;
            break;
        case 'Home':
            next = 0;
            break;
        case 'End':
            next = items.length - 1;
            break;
        case 'Tab':
            files.closeContext();

            return;
        default:
            return;
    }

    event.preventDefault();
    items[next]?.focus({ preventScroll: true });
}

function activate(action: ResolvedAction) {
    if (action.href) {
        files.closeContext();
    } else {
        action.run();
    }
}

onMounted(() => window.addEventListener('resize', files.closeContext));
onUnmounted(() => window.removeEventListener('resize', files.closeContext));
</script>

<template>
    <Teleport to="body">
        <template v-if="state">
            <div
                class="fixed inset-0 z-40"
                @click="files.closeContext()"
                @contextmenu.prevent="files.closeContext()"
            ></div>
            <div
                ref="menu"
                class="fixed z-50 max-h-[calc(100dvh-16px)] w-64 animate-menu-in overflow-y-auto rounded-2xl bg-surface-container-high p-1.5 text-on-surface shadow-lg"
                :style="{
                    top: `${position.y}px`,
                    left: `${position.x}px`,
                    transformOrigin: position.origin,
                }"
                role="menu"
                :aria-label="t('files.itemActions')"
                data-context-menu
                @click.stop
                @contextmenu.prevent
                @keydown="onKeydown"
            >
                <!-- What the menu acts on -->
                <div class="flex items-center gap-3 px-2.5 pt-2 pb-2.5">
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-xl"
                        :class="
                            single?.type === 'folder'
                                ? folderTintClass(single.color)
                                : single
                                  ? 'bg-surface-container-highest'
                                  : 'bg-secondary-container text-on-secondary-container'
                        "
                    >
                        <FolderGlyph
                            v-if="single?.type === 'folder'"
                            :color="single.color"
                            :icon="single.icon"
                            :size="22"
                        />
                        <Icon
                            v-else-if="single"
                            :name="fileIcon(single)"
                            :size="20"
                            :class="iconColor(single)"
                        />
                        <Icon v-else name="library_add_check" :size="20" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <p
                            class="truncate type-title-small"
                            :title="single?.name"
                        >
                            {{
                                single
                                    ? single.name
                                    : t('files.selectedCount', {
                                          n: state.items.length,
                                      })
                            }}
                        </p>
                        <p
                            v-if="subtitle"
                            class="truncate type-body-small text-on-surface-variant"
                        >
                            {{ subtitle }}
                        </p>
                    </div>
                </div>

                <!-- Quick actions -->
                <div
                    v-if="quick.length"
                    class="flex justify-between gap-1 px-1 pb-1.5"
                >
                    <component
                        :is="action.href ? 'a' : 'button'"
                        v-for="action in quick"
                        :key="action.key"
                        :href="action.href ?? undefined"
                        :type="action.href ? undefined : 'button'"
                        class="flex size-10 items-center justify-center rounded-xl bg-surface-container-highest outline-none focus-visible:ring-2 focus-visible:ring-primary"
                        :class="
                            action.danger
                                ? 'text-error hover:bg-error-container focus-visible:bg-error-container'
                                : 'text-on-surface-variant hover:bg-secondary-container hover:text-on-secondary-container focus-visible:bg-secondary-container'
                        "
                        role="menuitem"
                        :title="action.label"
                        :aria-label="action.label"
                        :data-action="action.key"
                        @click="activate(action)"
                    >
                        <Icon
                            :name="action.icon"
                            :fill="action.iconFill"
                            :size="20"
                        />
                    </component>
                </div>

                <template v-for="group in groups" :key="group[0].group">
                    <div
                        class="mx-2 my-1 h-px bg-outline-variant"
                        role="separator"
                    ></div>
                    <component
                        :is="action.href ? 'a' : 'button'"
                        v-for="action in group"
                        :key="action.key"
                        :href="action.href ?? undefined"
                        :type="action.href ? undefined : 'button'"
                        class="flex h-10 w-full items-center gap-3 rounded-xl px-3 text-left type-label-large outline-none"
                        :class="
                            action.danger
                                ? 'text-error hover:bg-error-container focus-visible:bg-error-container'
                                : 'hover:bg-secondary-container hover:text-on-secondary-container focus-visible:bg-secondary-container focus-visible:text-on-secondary-container'
                        "
                        role="menuitem"
                        :data-action="action.key"
                        @click="activate(action)"
                    >
                        <Icon
                            :name="action.icon"
                            :fill="action.iconFill"
                            :size="20"
                            :class="action.danger ? '' : 'opacity-80'"
                        />
                        {{ action.label }}
                    </component>
                </template>
            </div>
        </template>
    </Teleport>
</template>
