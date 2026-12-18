<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { ConfirmDialog } from '@/components/ui/alert-dialog';
import { formatDate, formatDateTime } from '@/composables/useFormat';
import { useSelection } from '@/composables/useSelection';
import { fileIcon, folderUrl, iconColor, sizeLabel } from '@/lib/files';
import type { FileItem, ItemsMeta } from '@/lib/files';

/**
 * The trash: what was deleted on its own (a deleted folder brings its
 * content along), most recently deleted first. Each row says where the
 * item was, which is also where Restore puts it back (the top of My Files
 * when that folder is gone).
 */
/** The FileData shape; parent_path is "" for the top of My Files. */
type TrashItem = FileItem;

const props = defineProps<{
    items: TrashItem[];
    retention_days: number;
    /** Set when the server cut the list (tidebox.listing_max). */
    itemsMeta?: ItemsMeta | null;
}>();

const { t, n } = useI18n();

// Shift-click selects a range from the last touched item, ctrl/cmd-click
// toggles one item on top of the current selection.
const selection = useSelection(computed(() => props.items));
const selected = selection.selected;

// Items that left the list (restored, deleted, purged) leave the selection.
watch(
    () => props.items,
    (items) => {
        const ids = new Set(items.map((item) => item.id));
        const kept = [...selected.value].filter((id) => ids.has(id));

        if (kept.length !== selected.value.size) {
            selected.value = new Set(kept);
        }
    },
);

const truncated = computed(
    () =>
        props.itemsMeta?.truncated === true &&
        props.itemsMeta.total > props.items.length,
);
const total = computed(() =>
    truncated.value && props.itemsMeta
        ? props.itemsMeta.total
        : props.items.length,
);

function onRowClick(item: TrashItem, index: number, event: MouseEvent) {
    selection.handleClick(item, index, event);
}

function onCheckboxClick(item: TrashItem, index: number, event: MouseEvent) {
    if (event.shiftKey) {
        selection.selectRange(index);

        return;
    }

    selection.toggle(item.id, index);
}

const confirmTarget = ref<TrashItem | 'all' | 'selected' | null>(null);
const busy = ref(false);

function restore(item: TrashItem) {
    router.post(`/files/${item.id}/restore`, {}, { preserveScroll: true });
}

function bulkRestore() {
    router.post(
        '/files/bulk',
        { action: 'restore', ids: [...selected.value] },
        {
            preserveScroll: true,
            onSuccess: selection.clear,
        },
    );
}

function confirmDelete() {
    const target = confirmTarget.value;

    if (!target || busy.value) {
        return;
    }

    const options = {
        preserveScroll: true,
        onStart: () => {
            busy.value = true;
        },
        onSuccess: () => {
            confirmTarget.value = null;
        },
        onFinish: () => {
            busy.value = false;
        },
    };

    if (target === 'all') {
        router.delete('/trash', options);
    } else if (target === 'selected') {
        router.post(
            '/files/bulk',
            { action: 'forever', ids: [...selected.value] },
            {
                ...options,
                onSuccess: () => {
                    confirmTarget.value = null;
                    selection.clear();
                },
            },
        );
    } else {
        router.delete(`/trash/${target.id}`, options);
    }
}

function daysLeft(item: TrashItem): number {
    if (!item.trashed_at) {
        return props.retention_days;
    }

    const elapsed =
        (Date.now() - new Date(item.trashed_at).getTime()) / 86_400_000;

    return Math.max(0, Math.ceil(props.retention_days - elapsed));
}

/** Where the item was ("Documents / Invoices"), My Files at the top. */
function locationLabel(item: TrashItem): string {
    return item.parent_path ? item.parent_path : t('files.myFiles');
}

const confirmTitle = computed(() => {
    const target = confirmTarget.value;

    if (target === 'all') {
        return t('trash.confirmEmptyTitle');
    }

    if (target === 'selected') {
        return t(
            'trash.confirmSelectedTitle',
            { n: n(selected.value.size) },
            selected.value.size,
        );
    }

    return target ? t('trash.confirmDeleteTitle', { name: target.name }) : '';
});

const confirmBody = computed(() => {
    const target = confirmTarget.value;

    if (target === 'all') {
        return t('trash.confirmEmptyBody', { n: n(total.value) }, total.value);
    }

    if (target === 'selected') {
        return t('trash.confirmSelectedBody');
    }

    return t('trash.confirmDeleteBody');
});

/**
 * The folder the item was in. A plain click is an Inertia visit; a click
 * for a new tab is left to the browser. Never selects the row.
 */
function openLocation(event: MouseEvent, item: TrashItem) {
    event.stopPropagation();

    if (
        event.button !== 0 ||
        event.metaKey ||
        event.ctrlKey ||
        event.shiftKey ||
        event.altKey
    ) {
        return;
    }

    event.preventDefault();
    router.visit(folderUrl(item.parent_id ?? null));
}

function onKeydown(event: KeyboardEvent) {
    if (event.key !== 'Escape' || event.defaultPrevented) {
        return;
    }

    if (confirmTarget.value) {
        if (!busy.value) {
            confirmTarget.value = null;
        }
    } else if (selected.value.size > 0) {
        selection.clear();
    }
}

onMounted(() => document.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => document.removeEventListener('keydown', onKeydown));
</script>

<template>
    <Head :title="t('trash.title')" />

    <div class="min-h-full p-4 sm:p-6 md:p-8">
        <!-- Header -->
        <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-[20px] font-semibold text-on-surface">
                    {{ t('trash.title') }}
                </h1>
                <p class="mt-0.5 text-[13px] text-on-surface-variant">
                    {{
                        t(
                            'trash.retentionNotice',
                            { days: n(retention_days) },
                            retention_days,
                        )
                    }}
                </p>
            </div>
            <button
                v-if="items.length"
                type="button"
                class="flex items-center gap-1.5 rounded-xl border border-error/40 px-3 py-2 text-[13px] font-medium text-error transition-colors hover:bg-error-container focus-visible:ring-2 focus-visible:ring-error/40 focus-visible:outline-none"
                data-action="empty-trash"
                @click="confirmTarget = 'all'"
            >
                <Icon name="delete_forever" :size="17" />
                {{ t('trash.empty') }}
            </button>
        </div>

        <!-- The list was cut at the server's limit -->
        <div
            v-if="truncated && itemsMeta"
            class="mb-4 flex items-start gap-3 rounded-xl border border-outline-variant bg-surface-container-low px-4 py-3"
            role="status"
            data-banner="truncated"
            :data-total="itemsMeta.total"
        >
            <Icon name="info" :size="20" class="mt-0.5 shrink-0 text-primary" />
            <div class="min-w-0">
                <p class="text-[14px] font-medium text-on-surface">
                    {{
                        t('trash.truncated.title', {
                            shown: n(items.length),
                            total: n(itemsMeta.total),
                        })
                    }}
                </p>
                <p class="mt-0.5 text-[13px] text-on-surface-variant">
                    {{ t('trash.truncated.hint') }}
                </p>
            </div>
        </div>

        <!-- Bulk action bar -->
        <div
            v-if="selected.size > 0"
            class="mb-4 flex flex-wrap items-center gap-2 rounded-xl border border-primary/30 bg-secondary-container/60 px-4 py-2.5"
            data-trash-bulk
        >
            <span class="text-[13px] font-medium text-primary">
                {{
                    t('trash.selected', { n: n(selected.size) }, selected.size)
                }}
            </span>
            <div class="flex-1"></div>
            <button
                type="button"
                class="flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-[13px] font-medium text-on-surface transition-colors hover:bg-surface-container-low"
                data-action="bulk-restore"
                @click="bulkRestore"
            >
                <Icon name="restore_from_trash" :size="17" />
                {{ t('common.restore') }}
            </button>
            <button
                type="button"
                class="flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-[13px] font-medium text-error transition-colors hover:bg-error-container"
                data-action="bulk-delete-forever"
                @click="confirmTarget = 'selected'"
            >
                <Icon name="delete_forever" :size="17" />
                {{ t('trash.deleteForever') }}
            </button>
            <button
                type="button"
                class="flex items-center rounded-lg p-1.5 text-on-surface-variant transition-colors hover:bg-surface-container-low"
                :title="t('trash.clearSelection')"
                :aria-label="t('trash.clearSelection')"
                @click="selection.clear"
            >
                <Icon name="close" :size="17" />
            </button>
        </div>

        <!-- Empty state -->
        <div
            v-if="!items.length"
            class="flex flex-col items-center justify-center rounded-2xl border-2 border-dashed border-outline-variant bg-surface-container-low/50 p-10 text-center sm:p-16"
        >
            <div
                class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-surface-container-highest text-on-surface-variant"
            >
                <Icon name="delete" :size="32" />
            </div>
            <h3 class="mb-2 text-[18px] font-semibold text-on-surface">
                {{ t('trash.emptyTitle') }}
            </h3>
            <p class="text-[14px] text-on-surface-variant">
                {{ t('trash.emptyHint') }}
            </p>
        </div>

        <!-- List -->
        <div
            v-else
            class="overflow-hidden rounded-xl border border-outline-variant"
        >
            <table class="w-full table-fixed text-[14px]">
                <thead
                    class="border-b border-outline-variant bg-surface-container-low"
                >
                    <tr>
                        <th
                            class="px-4 py-3 text-left font-medium text-on-surface-variant"
                        >
                            {{ t('common.name') }}
                        </th>
                        <th
                            class="hidden w-28 px-4 py-3 text-left font-medium text-on-surface-variant sm:table-cell"
                        >
                            {{ t('common.size') }}
                        </th>
                        <th
                            class="hidden w-36 px-4 py-3 text-left font-medium text-on-surface-variant md:table-cell"
                        >
                            {{ t('trash.deleted') }}
                        </th>
                        <th
                            class="hidden w-32 px-4 py-3 text-left font-medium text-on-surface-variant md:table-cell"
                        >
                            {{ t('trash.expiresIn') }}
                        </th>
                        <th class="w-24 px-4 py-3">
                            <span class="sr-only">{{
                                t('common.actions')
                            }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody
                    class="divide-y divide-outline-variant bg-surface-container-lowest"
                >
                    <tr
                        v-for="(item, i) in items"
                        :key="item.id"
                        class="group cursor-pointer transition-colors"
                        :class="
                            selected.has(item.id)
                                ? 'bg-secondary-container/30'
                                : 'hover:bg-surface-container-low'
                        "
                        :data-file-id="item.id"
                        :data-selected="selected.has(item.id) ? '' : undefined"
                        @click="onRowClick(item, i, $event)"
                    >
                        <td class="px-4 py-3">
                            <div class="flex min-w-0 items-center gap-3">
                                <button
                                    type="button"
                                    role="checkbox"
                                    class="h-5 w-5 shrink-0 items-center justify-center rounded-md border transition-all pointer-coarse:flex"
                                    :class="
                                        selected.has(item.id)
                                            ? 'flex border-primary bg-primary text-on-primary'
                                            : [
                                                  'border-outline-variant bg-surface group-hover:flex focus-visible:flex',
                                                  selected.size > 0
                                                      ? 'flex'
                                                      : 'hidden',
                                              ]
                                    "
                                    :aria-checked="selected.has(item.id)"
                                    :aria-label="
                                        selected.has(item.id)
                                            ? t('trash.deselect', {
                                                  name: item.name,
                                              })
                                            : t('trash.select', {
                                                  name: item.name,
                                              })
                                    "
                                    @click.stop="
                                        onCheckboxClick(item, i, $event)
                                    "
                                >
                                    <Icon
                                        v-if="selected.has(item.id)"
                                        name="check"
                                        :size="14"
                                    />
                                </button>
                                <Icon
                                    :name="fileIcon(item)"
                                    :fill="item.type === 'folder'"
                                    :size="22"
                                    class="shrink-0"
                                    :class="iconColor(item)"
                                />
                                <div class="min-w-0 flex-1">
                                    <span
                                        class="block truncate font-medium text-on-surface"
                                        :title="item.name"
                                        >{{ item.name }}</span
                                    >
                                    <a
                                        :href="
                                            folderUrl(item.parent_id ?? null)
                                        "
                                        class="flex w-fit max-w-full items-center gap-1 text-[12px] text-on-surface-variant/80 hover:text-primary hover:underline focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none"
                                        :title="
                                            t('trash.originalLocation', {
                                                path: locationLabel(item),
                                            })
                                        "
                                        data-location
                                        @click="openLocation($event, item)"
                                    >
                                        <Icon
                                            name="folder"
                                            :size="13"
                                            class="shrink-0"
                                        />
                                        <span class="truncate">{{
                                            locationLabel(item)
                                        }}</span>
                                    </a>
                                    <span
                                        class="block truncate text-[12px] text-on-surface-variant md:hidden"
                                    >
                                        {{
                                            [
                                                sizeLabel(item),
                                                t(
                                                    'trash.daysLeft',
                                                    { n: n(daysLeft(item)) },
                                                    daysLeft(item),
                                                ),
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')
                                        }}
                                    </span>
                                </div>
                            </div>
                        </td>
                        <td
                            class="hidden px-4 py-3 text-on-surface-variant sm:table-cell"
                        >
                            {{ item.type === 'folder' ? '—' : sizeLabel(item) }}
                        </td>
                        <td
                            class="hidden px-4 py-3 text-on-surface-variant md:table-cell"
                            :title="
                                item.trashed_at
                                    ? formatDateTime(item.trashed_at)
                                    : undefined
                            "
                        >
                            {{
                                item.trashed_at
                                    ? formatDate(item.trashed_at)
                                    : '—'
                            }}
                        </td>
                        <td class="hidden px-4 py-3 md:table-cell">
                            <span
                                class="text-on-surface-variant"
                                :class="
                                    daysLeft(item) <= 3
                                        ? 'font-medium text-error'
                                        : ''
                                "
                            >
                                {{
                                    t(
                                        'trash.daysLeft',
                                        { n: n(daysLeft(item)) },
                                        daysLeft(item),
                                    )
                                }}
                            </span>
                        </td>
                        <td class="px-2 py-3 sm:px-4">
                            <div
                                class="flex items-center justify-end gap-1 opacity-0 transition-opacity group-focus-within:opacity-100 group-hover:opacity-100 pointer-coarse:opacity-100"
                            >
                                <button
                                    type="button"
                                    class="rounded-lg p-1.5 text-on-surface-variant transition-colors hover:bg-surface-container hover:text-primary"
                                    :title="t('common.restore')"
                                    :aria-label="t('common.restore')"
                                    data-action="restore"
                                    @click.stop="restore(item)"
                                >
                                    <Icon
                                        name="restore_from_trash"
                                        :size="18"
                                    />
                                </button>
                                <button
                                    type="button"
                                    class="rounded-lg p-1.5 text-on-surface-variant transition-colors hover:bg-error-container hover:text-error"
                                    :title="t('trash.deleteForever')"
                                    :aria-label="t('trash.deleteForever')"
                                    data-action="delete-forever"
                                    @click.stop="confirmTarget = item"
                                >
                                    <Icon name="delete_forever" :size="18" />
                                </button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Confirm dialog -->
    <ConfirmDialog
        :open="confirmTarget !== null"
        destructive
        icon="delete_forever"
        :busy="busy"
        :title="confirmTitle"
        :description="`${confirmBody} ${t('trash.cannotUndo')}`"
        :confirm-label="t('common.delete')"
        :confirm-attrs="{ 'data-action': 'confirm-delete' }"
        @update:open="(open) => open || busy || (confirmTarget = null)"
        @confirm="confirmDelete"
    />
</template>
