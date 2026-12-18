<script setup lang="ts">
import { computed, inject } from 'vue';
import { useI18n } from 'vue-i18n';
import { folderTreeKey } from '@/components/files/treeContext';
import type {
    FolderTreeContext,
    TreeNode,
} from '@/components/files/treeContext';
import Icon from '@/components/Icon.vue';

/** One folder of FolderTree.vue with, when open, the folders inside it. */
const props = defineProps<{
    node: TreeNode;
    depth: number;
}>();

function useTree(): FolderTreeContext {
    const context = inject(folderTreeKey, null);

    if (!context) {
        throw new Error('FolderTreeNode must be rendered inside FolderTree.');
    }

    return context;
}

const { t } = useI18n();
const tree = useTree();

const selected = computed(() => tree.isSelected(props.node));
const disabled = computed(() => tree.isDisabled(props.node));
const marked = computed(() => tree.isMarked(props.node));
const expandable = computed(() => props.node.hasChildren && !disabled.value);

const glyph = computed(() => {
    if (props.node.id === null) {
        return 'home';
    }

    if (tree.isRoot(props.node)) {
        return 'folder_shared';
    }

    return props.node.expanded && !disabled.value ? 'folder_open' : 'folder';
});

function onKeydown(event: KeyboardEvent) {
    if (!expandable.value) {
        return;
    }

    if (
        (event.key === 'ArrowRight' && !props.node.expanded) ||
        (event.key === 'ArrowLeft' && props.node.expanded)
    ) {
        event.preventDefault();
        tree.toggle(props.node);
    }
}
</script>

<template>
    <li role="none">
        <div
            class="flex min-h-11 items-center rounded-full transition-colors"
            :class="
                selected
                    ? 'bg-secondary-container text-on-secondary-container'
                    : disabled
                      ? ''
                      : 'hover:bg-on-surface/8'
            "
            :style="{ paddingLeft: `${depth * 18}px` }"
        >
            <button
                v-if="expandable"
                type="button"
                class="flex size-9 shrink-0 items-center justify-center rounded-full text-on-surface-variant hover:bg-on-surface/8"
                :aria-label="
                    node.expanded
                        ? t('transfer.collapse')
                        : t('transfer.expand')
                "
                :title="
                    node.expanded
                        ? t('transfer.collapse')
                        : t('transfer.expand')
                "
                tabindex="-1"
                data-action="toggle-folder"
                @click="tree.toggle(node)"
            >
                <Icon
                    :name="
                        node.loading
                            ? 'progress_activity'
                            : node.expanded
                              ? 'expand_more'
                              : 'chevron_right'
                    "
                    :size="20"
                    :class="{ 'animate-spin': node.loading }"
                />
            </button>
            <span v-else class="size-9 shrink-0"></span>

            <button
                type="button"
                role="treeitem"
                class="flex min-h-11 min-w-0 flex-1 items-center gap-3 rounded-full py-2 pr-4 text-left type-body-large outline-none focus-visible:ring-2 focus-visible:ring-primary"
                :class="
                    disabled
                        ? 'cursor-not-allowed text-on-surface-variant/60'
                        : selected
                          ? 'font-medium text-on-secondary-container'
                          : 'text-on-surface'
                "
                :aria-selected="selected"
                :aria-expanded="expandable ? node.expanded : undefined"
                :aria-disabled="disabled"
                :disabled="disabled"
                :data-folder-id="node.id ?? 'root'"
                data-tree-row
                @click="tree.select(node)"
                @dblclick="expandable && tree.toggle(node)"
                @keydown="onKeydown"
            >
                <Icon
                    :name="glyph"
                    :fill="selected"
                    :size="20"
                    :class="
                        disabled
                            ? ''
                            : selected
                              ? 'text-on-secondary-container'
                              : 'text-primary'
                    "
                />
                <span class="min-w-0 truncate">{{ node.name }}</span>
                <span
                    v-if="node.hasShare"
                    class="flex shrink-0 text-on-surface-variant"
                    :title="t('transfer.sharedFolder')"
                >
                    <Icon name="link" :size="16" />
                    <span class="sr-only">{{
                        t('transfer.sharedFolder')
                    }}</span>
                </span>
                <span
                    v-if="disabled"
                    class="ml-auto shrink-0 pl-2 type-label-small text-on-surface-variant/80"
                    >{{ tree.disabledLabel() }}</span
                >
                <span
                    v-else-if="marked"
                    class="ml-auto shrink-0 pl-2 type-label-small font-normal text-on-surface-variant"
                    >{{ t('transfer.currentLocation') }}</span
                >
                <Icon
                    v-if="selected"
                    name="check"
                    :size="20"
                    class="shrink-0 text-on-secondary-container"
                    :class="{ 'ml-auto': !marked }"
                />
            </button>
        </div>

        <ul v-if="node.expanded && !disabled" role="group">
            <li
                v-if="node.failed"
                class="flex items-center gap-2 py-2 pr-3 type-body-medium text-error"
                :style="{ paddingLeft: `${(depth + 1) * 18 + 36}px` }"
                role="none"
            >
                <span>{{ t('transfer.loadFailed') }}</span>
                <button
                    type="button"
                    class="rounded-full px-3 py-1 type-label-large text-primary hover:bg-on-surface/8"
                    data-action="retry-folders"
                    @click="tree.retry(node)"
                >
                    {{ t('transfer.retry') }}
                </button>
            </li>
            <FolderTreeNode
                v-for="child in node.children ?? []"
                :key="child.id ?? 'root'"
                :node="child"
                :depth="depth + 1"
            />
        </ul>
    </li>
</template>
