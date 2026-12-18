<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import Icon from '@/components/Icon.vue';
import ShareDialog from '@/components/sharing/ShareDialog.vue';
import ConfirmDialog from '@/components/ui/alert-dialog/ConfirmDialog.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { chipClass } from '@/components/ui/select/styles';
import { formatDate, formatDateTime } from '@/composables/useFormat';
import { useSelection } from '@/composables/useSelection';
import { fileIcon, folderUrl, iconColor } from '@/lib/files';
import { copyText, personInitial } from '@/lib/shares';
import type { PersonGrant, ShareFile, ShareLink } from '@/lib/shares';

/**
 * Every public link of the owner, newest first, in two groups: the links
 * that open today, then the expired ones and those of items in the trash.
 * Filter chips narrow the list (password, file requests). Each row says
 * in one line what the link allows, until when and how often it was used;
 * "Copy link" is at hand, the rest (edit, show in Files, open, revoke) in
 * its menu. An expired link offers "Renew", which opens the same dialog as
 * Share in Files. Links can be selected (click the icon) and revoked in
 * bulk. Below, the items shared with people of this server, each with
 * its people; "Manage" opens the People tab of the same dialog.
 */
type ShareRow = ShareLink & { file: ShareFile };

interface PeopleRow {
    file: ShareFile;
    grants: PersonGrant[];
}

const props = withDefaults(
    defineProps<{
        shares: ShareRow[];
        truncated: boolean;
        counts: { total: number; active: number };
        people?: PeopleRow[];
    }>(),
    { people: () => [] },
);

const { t } = useI18n();

// Rows without a file cannot happen (the file id is a cascading foreign
// key), but a missing one must not break the page.
const all = computed(() => props.shares.filter((share) => share.file));

type Filter = 'all' | 'protected' | 'requests';
const filter = ref<Filter>('all');

const filters = computed(() => {
    const list: { key: Filter; icon: string; count: number }[] = [
        { key: 'all', icon: 'link', count: all.value.length },
        {
            key: 'protected',
            icon: 'lock',
            count: all.value.filter((share) => share.has_password).length,
        },
        {
            key: 'requests',
            icon: 'inbox',
            count: all.value.filter((share) => share.permission === 'upload')
                .length,
        },
    ];

    // A chip that would show nothing is left out (the current one stays).
    return list.filter(
        (chip) =>
            chip.key === 'all' || chip.count > 0 || chip.key === filter.value,
    );
});

/** Opens today: not expired, item not in the trash. */
function isLive(share: ShareRow): boolean {
    return !share.is_expired && !share.file.is_trashed;
}

// In the order shown (live links first), so a shift-click range follows
// what the owner sees.
const rows = computed(() => {
    const shown = all.value.filter((share) =>
        filter.value === 'protected'
            ? share.has_password
            : filter.value === 'requests'
              ? share.permission === 'upload'
              : true,
    );

    return [
        ...shown.filter(isLive),
        ...shown.filter((share) => !isLive(share)),
    ];
});

const groups = computed(() =>
    [
        {
            key: 'active',
            title: t('sharing.groups.active'),
            items: rows.value.filter(isLive),
        },
        {
            key: 'inactive',
            title: t('sharing.groups.inactive'),
            items: rows.value.filter((share) => !isLive(share)),
        },
    ].filter((group) => group.items.length > 0),
);

/** Position of a row in `rows`, for range selection across groups. */
function rowIndex(share: ShareRow): number {
    return rows.value.indexOf(share);
}

// Shift-click selects a range from the last touched item, ctrl/cmd-click
// toggles one item on top of the current selection.
const selection = useSelection(rows);
const selected = selection.selected;

// A reload can drop links (revoked elsewhere): keep only ids still listed.
watch(rows, (list) => {
    const ids = new Set(list.map((share) => share.id));
    const kept = [...selected.value].filter((id) => ids.has(id));

    if (kept.length !== selected.value.size) {
        selected.value = new Set(kept);
    }
});

function onSelectClick(share: ShareRow, event: MouseEvent) {
    const index = rowIndex(share);

    if (event.shiftKey) {
        selection.selectRange(index);

        return;
    }

    selection.toggle(share.id, index);
}

function refresh() {
    router.reload({ only: ['shares', 'truncated', 'counts', 'people'] });
}

// ── Copy ────────────────────────────────────────────────────────────────────
async function copyLink(share: ShareRow) {
    if (await copyText(share.url)) {
        toast.success(t('sharing.copied'));
    } else {
        toast.error(t('sharing.copyFailed'));
    }
}

// ── Edit ────────────────────────────────────────────────────────────────────
const editing = ref<{
    file: ShareFile;
    focusShareId: string;
    tab?: 'link' | 'people';
} | null>(null);

function edit(share: ShareRow) {
    editing.value = { file: share.file, focusShareId: share.id };
}

function managePeople(row: PeopleRow) {
    editing.value = {
        file: row.file,
        focusShareId: '',
        tab: 'people',
    };
}

function peopleSummary(row: PeopleRow): string {
    const names = row.grants.map(
        (grant) =>
            `${grant.user.name} (${t(`sharing.people.permissions.${grant.permission}`)})`,
    );

    return names.join(', ');
}

function peopleLocation(row: PeopleRow): string {
    if (row.file.is_trashed) {
        return '/trash';
    }

    return row.file.type === 'folder'
        ? folderUrl(row.file.id)
        : folderUrl(row.file.parent_id);
}

// ── Revoke ──────────────────────────────────────────────────────────────────
const confirmTarget = ref<ShareRow | 'selected' | null>(null);
const revoking = ref(false);

const confirmTitle = computed(() =>
    confirmTarget.value === 'selected'
        ? t('sharing.revokeSelectedTitle', selected.value.size)
        : t('sharing.revokeTitle'),
);

const confirmMessage = computed(() => {
    const target = confirmTarget.value;

    if (target === 'selected') {
        return t('sharing.revokeSelectedMessage');
    }

    return target ? t('sharing.revokeMessage', { name: target.file.name }) : '';
});

function confirmRevoke() {
    const target = confirmTarget.value;

    if (!target || revoking.value) {
        return;
    }

    revoking.value = true;

    const done = {
        preserveScroll: true,
        onFinish: () => {
            revoking.value = false;
            confirmTarget.value = null;
        },
    };

    if (target === 'selected') {
        const count = selected.value.size;

        router.post(
            '/shares/bulk',
            { ids: [...selected.value] },
            {
                ...done,
                onSuccess: () => {
                    selection.clear();
                    toast.success(t('sharing.linksRevoked', count));
                },
                onError: () => toast.error(t('sharing.errors.generic')),
            },
        );

        return;
    }

    router.delete(`/shares/${encodeURIComponent(target.id)}`, {
        ...done,
        onSuccess: () => toast.success(t('sharing.linkRevoked')),
        onError: () => toast.error(t('sharing.errors.generic')),
    });
}

// ── Labels ──────────────────────────────────────────────────────────────────
function iconSource(file: ShareFile) {
    return {
        type: file.type,
        mime_type: file.mime_type,
        name: file.name,
        is_image: (file.mime_type ?? '').startsWith('image/'),
    };
}

/** One line: what it allows · until when · how much it was used. */
function summary(share: ShareRow): string {
    const parts = [t(`sharing.permissions.${share.permission}`)];

    if (share.file.is_trashed) {
        parts.push(t('sharing.inTrash'));
    } else if (share.expires_at) {
        parts.push(
            share.is_expired
                ? t('sharing.expiredOn', {
                      date: formatDate(share.expires_at),
                  })
                : t('sharing.expiresOn', {
                      date: formatDate(share.expires_at),
                  }),
        );
    } else {
        parts.push(t('sharing.neverExpires'));
    }

    parts.push(
        share.permission === 'upload'
            ? t('sharing.uploadsCount', share.uploads_count ?? 0)
            : t('sharing.accessCount', share.access_count),
    );

    return parts.join(' · ');
}

function permissionIcon(share: ShareRow): string {
    return share.permission === 'download'
        ? 'download'
        : share.permission === 'upload'
          ? 'upload'
          : 'visibility';
}

function locationUrl(share: ShareRow): string {
    if (share.file.is_trashed) {
        return '/trash';
    }

    return share.file.type === 'folder'
        ? folderUrl(share.file.id)
        : folderUrl(share.file.parent_id);
}

// ── Escape closes the dialog (the confirm modal handles its own) ────────────
function onKeydown(event: KeyboardEvent) {
    if (event.key !== 'Escape' || event.defaultPrevented) {
        return;
    }

    if (editing.value) {
        editing.value = null;
    } else if (selected.value.size > 0 && !confirmTarget.value) {
        selection.clear();
    }
}

onMounted(() => document.addEventListener('keydown', onKeydown));
onUnmounted(() => document.removeEventListener('keydown', onKeydown));
</script>

<template>
    <Head :title="t('sharing.title')" />

    <div class="p-4 sm:p-6 md:p-8" data-page="sharing">
        <!-- Header -->
        <div class="mb-5">
            <h1 class="type-headline-medium text-on-surface">
                {{ t('sharing.title') }}
            </h1>
            <p
                class="mt-1 type-body-medium text-on-surface-variant"
                data-count="active"
            >
                <template v-if="counts.total > 0">
                    {{ t('sharing.activeCount', counts.active) }}
                    <template v-if="counts.total !== counts.active">
                        ·
                        {{
                            t(
                                'sharing.inactiveCount',
                                counts.total - counts.active,
                            )
                        }}
                    </template>
                </template>
                <template v-else>{{ t('sharing.subtitle') }}</template>
            </p>
        </div>

        <!-- Filters -->
        <div
            v-if="all.length > 0"
            class="mb-4 flex flex-wrap items-center gap-2"
            role="group"
            :aria-label="t('sharing.filters.label')"
        >
            <button
                v-for="chip in filters"
                :key="chip.key"
                type="button"
                :class="chipClass(filter === chip.key)"
                :aria-pressed="filter === chip.key"
                :data-filter="chip.key"
                @click="filter = chip.key"
            >
                <Icon
                    :name="filter === chip.key ? 'check' : chip.icon"
                    :size="18"
                />
                {{ t(`sharing.filters.${chip.key}`) }}
                <span class="text-on-surface-variant">{{ chip.count }}</span>
            </button>
        </div>

        <!-- Truncated list -->
        <div
            v-if="truncated"
            class="mb-4 flex gap-2 rounded-2xl bg-surface-container px-4 py-3 type-body-medium text-on-surface-variant"
            data-notice="truncated"
        >
            <Icon name="info" :size="20" class="shrink-0" />
            <span>{{
                t('sharing.truncated', { n: all.length, total: counts.total })
            }}</span>
        </div>

        <!-- Bulk action bar -->
        <div
            v-if="selected.size > 0"
            class="sticky top-2 z-10 mb-4 flex flex-wrap items-center gap-2 rounded-full bg-secondary-container py-1.5 ps-2 pe-2 text-on-secondary-container shadow-elevation-2"
            data-bar="bulk"
        >
            <Button
                variant="ghost"
                size="icon"
                :title="t('sharing.clearSelection')"
                :aria-label="t('sharing.clearSelection')"
                @click="selection.clear"
            >
                <Icon name="close" :size="20" />
            </Button>
            <span class="type-label-large">{{
                t('sharing.selected', { n: selected.size })
            }}</span>
            <div class="flex-1"></div>
            <Button
                variant="destructive-tonal"
                size="sm"
                data-action="bulk-revoke"
                @click="confirmTarget = 'selected'"
            >
                <Icon name="link_off" :size="18" />
                {{ t('sharing.revokeShort') }}
            </Button>
        </div>

        <!-- Empty state -->
        <div
            v-if="!all.length"
            class="flex flex-col items-center rounded-3xl bg-surface-container-low px-6 py-12 text-center sm:py-16"
            data-empty="sharing"
        >
            <div
                class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
            >
                <Icon name="link" :size="32" />
            </div>
            <h2 class="mb-2 type-title-large text-on-surface">
                {{ t('sharing.emptyTitle') }}
            </h2>
            <p class="mb-6 max-w-md type-body-medium text-on-surface-variant">
                {{ t('sharing.emptyHint') }}
            </p>
            <Button as-child>
                <Link href="/files">
                    <Icon name="folder_open" :size="18" />
                    {{ t('sharing.goToFiles') }}
                </Link>
            </Button>
        </div>

        <!-- Nothing for this filter -->
        <p
            v-else-if="!rows.length"
            class="rounded-3xl bg-surface-container-low px-6 py-10 text-center type-body-medium text-on-surface-variant"
        >
            {{ t('sharing.filters.none') }}
        </p>

        <!-- Groups -->
        <section
            v-for="group in groups"
            :key="group.key"
            class="mb-6 grid gap-2"
            :data-group="group.key"
        >
            <h2
                class="px-4 type-title-small"
                :class="
                    group.key === 'active'
                        ? 'text-primary'
                        : 'text-on-surface-variant'
                "
            >
                {{ group.title }} · {{ group.items.length }}
            </h2>

            <ul
                class="overflow-hidden rounded-3xl bg-surface-container-low [&>li+li]:border-t [&>li+li]:border-outline-variant/60"
            >
                <li
                    v-for="share in group.items"
                    :key="share.id"
                    class="flex items-center gap-3 px-3 py-3 transition-colors sm:gap-4 sm:px-4"
                    :class="
                        selected.has(share.id)
                            ? 'bg-secondary-container/50'
                            : 'hover:bg-surface-container'
                    "
                    :data-share-id="share.id"
                >
                    <!-- Icon; becomes the selection box -->
                    <button
                        type="button"
                        class="group/select relative flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl transition-colors"
                        :class="
                            selected.has(share.id)
                                ? 'bg-primary text-on-primary'
                                : 'bg-surface-container-highest'
                        "
                        :title="
                            selected.has(share.id)
                                ? t('sharing.deselect')
                                : t('sharing.select')
                        "
                        :aria-label="
                            selected.has(share.id)
                                ? t('sharing.deselect')
                                : t('sharing.select')
                        "
                        :aria-pressed="selected.has(share.id)"
                        data-action="select"
                        @click="onSelectClick(share, $event)"
                    >
                        <Icon
                            v-if="selected.has(share.id)"
                            name="check"
                            :size="22"
                        />
                        <template v-else>
                            <Icon
                                :name="fileIcon(iconSource(share.file))"
                                :size="22"
                                class="group-hover/select:hidden"
                                :class="
                                    isLive(share)
                                        ? iconColor(iconSource(share.file))
                                        : 'text-on-surface-variant'
                                "
                            />
                            <Icon
                                name="check_box_outline_blank"
                                :size="22"
                                class="hidden text-on-surface-variant group-hover/select:inline"
                            />
                        </template>
                    </button>

                    <!-- Name and summary -->
                    <div class="min-w-0 flex-1">
                        <p
                            class="flex min-w-0 items-center gap-1.5 type-title-small"
                            :class="
                                isLive(share)
                                    ? 'text-on-surface'
                                    : 'text-on-surface-variant'
                            "
                        >
                            <span class="truncate" :title="share.file.name">{{
                                share.file.name
                            }}</span>
                            <Icon
                                v-if="share.has_password"
                                name="lock"
                                :size="16"
                                class="shrink-0 text-on-surface-variant"
                                :title="t('sharing.protected')"
                                aria-hidden="false"
                                role="img"
                                :aria-label="t('sharing.protected')"
                                data-chip="protected"
                            />
                        </p>
                        <p
                            class="line-clamp-2 type-body-small sm:truncate"
                            :class="
                                share.is_expired && !share.file.is_trashed
                                    ? 'text-error'
                                    : 'text-on-surface-variant'
                            "
                            :title="
                                share.file.is_trashed
                                    ? t('sharing.inTrashHint')
                                    : share.expires_at
                                      ? formatDateTime(share.expires_at)
                                      : undefined
                            "
                        >
                            <Icon
                                :name="permissionIcon(share)"
                                :size="14"
                                class="me-0.5 align-[-2px]"
                            />
                            {{ summary(share) }}
                        </p>
                    </div>

                    <!-- Main action -->
                    <Button
                        v-if="isLive(share)"
                        variant="tonal"
                        size="sm"
                        class="shrink-0"
                        :aria-label="t('sharing.copyLink')"
                        data-action="copy-link"
                        @click="copyLink(share)"
                    >
                        <Icon name="content_copy" :size="18" />
                        <span class="hidden sm:inline">{{
                            t('sharing.copyLink')
                        }}</span>
                    </Button>
                    <Button
                        v-else-if="share.is_expired && !share.file.is_trashed"
                        variant="outlined"
                        size="sm"
                        class="shrink-0"
                        :aria-label="t('sharing.renew')"
                        data-action="renew-link"
                        @click="edit(share)"
                    >
                        <Icon name="update" :size="18" />
                        <span class="hidden sm:inline">{{
                            t('sharing.renew')
                        }}</span>
                    </Button>

                    <!-- Everything else -->
                    <DropdownMenu>
                        <DropdownMenuTrigger as-child>
                            <Button
                                variant="ghost"
                                size="icon"
                                class="shrink-0"
                                :title="t('sharing.more')"
                                :aria-label="t('sharing.more')"
                                data-action="share-menu"
                            >
                                <Icon name="more_vert" :size="20" />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" class="min-w-56">
                            <DropdownMenuItem
                                data-action="edit-link"
                                @select="edit(share)"
                            >
                                <Icon name="edit" :size="20" />
                                {{ t('sharing.edit') }}
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                v-if="!isLive(share)"
                                data-action="copy-link"
                                @select="copyLink(share)"
                            >
                                <Icon name="content_copy" :size="20" />
                                {{ t('sharing.copyLink') }}
                            </DropdownMenuItem>
                            <DropdownMenuItem as-child>
                                <Link :href="locationUrl(share)">
                                    <Icon
                                        :name="
                                            share.file.is_trashed
                                                ? 'delete'
                                                : 'folder_open'
                                        "
                                        :size="20"
                                    />
                                    {{
                                        share.file.is_trashed
                                            ? t('sharing.openTrash')
                                            : t('sharing.openLocation')
                                    }}
                                </Link>
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                v-if="!share.file.is_trashed"
                                as-child
                            >
                                <a
                                    :href="share.url"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    <Icon name="open_in_new" :size="20" />
                                    {{ t('sharing.openLink') }}
                                </a>
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                                variant="destructive"
                                data-action="revoke-link"
                                @select="confirmTarget = share"
                            >
                                <Icon name="link_off" :size="20" />
                                {{ t('sharing.revoke') }}
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </li>
            </ul>
        </section>

        <!-- Shared with people of this server -->
        <section
            v-if="people.length"
            class="mb-6 grid gap-2"
            data-group="people"
        >
            <h2 class="px-4 type-title-small text-primary">
                {{ t('sharing.people.pageTitle') }} · {{ people.length }}
            </h2>
            <ul
                class="overflow-hidden rounded-3xl bg-surface-container-low [&>li+li]:border-t [&>li+li]:border-outline-variant/60"
            >
                <li
                    v-for="row in people"
                    :key="row.file.id"
                    class="flex items-center gap-3 px-3 py-3 transition-colors hover:bg-surface-container sm:gap-4 sm:px-4"
                    :data-people-file="row.file.id"
                >
                    <span
                        class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-surface-container-highest"
                    >
                        <Icon
                            :name="fileIcon(iconSource(row.file))"
                            :size="22"
                            :class="
                                row.file.is_trashed
                                    ? 'text-on-surface-variant'
                                    : iconColor(iconSource(row.file))
                            "
                        />
                    </span>
                    <div class="min-w-0 flex-1">
                        <p
                            class="truncate type-title-small"
                            :class="
                                row.file.is_trashed
                                    ? 'text-on-surface-variant'
                                    : 'text-on-surface'
                            "
                            :title="row.file.name"
                        >
                            {{ row.file.name }}
                        </p>
                        <p
                            class="flex min-w-0 items-center gap-2 type-body-small text-on-surface-variant"
                        >
                            <span
                                class="flex shrink-0 -space-x-1.5"
                                aria-hidden="true"
                            >
                                <span
                                    v-for="grant in row.grants.slice(0, 3)"
                                    :key="grant.id"
                                    class="flex size-5 items-center justify-center rounded-full bg-primary-container text-[10px] font-semibold text-on-primary-container ring-2 ring-surface-container-low"
                                    >{{
                                        personInitial(
                                            grant.user.name,
                                            grant.user.email,
                                        )
                                    }}</span
                                >
                            </span>
                            <span class="truncate" :title="peopleSummary(row)">
                                {{
                                    row.file.is_trashed
                                        ? t('sharing.inTrash')
                                        : peopleSummary(row)
                                }}
                            </span>
                        </p>
                    </div>
                    <Button
                        v-if="!row.file.is_trashed"
                        variant="tonal"
                        size="sm"
                        class="shrink-0"
                        data-action="manage-people"
                        @click="managePeople(row)"
                    >
                        <Icon name="group" :size="18" />
                        <span class="hidden sm:inline">{{
                            t('sharing.people.manage')
                        }}</span>
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon"
                        class="shrink-0"
                        as-child
                    >
                        <Link
                            :href="peopleLocation(row)"
                            :title="
                                row.file.is_trashed
                                    ? t('sharing.openTrash')
                                    : t('sharing.openLocation')
                            "
                            :aria-label="
                                row.file.is_trashed
                                    ? t('sharing.openTrash')
                                    : t('sharing.openLocation')
                            "
                        >
                            <Icon
                                :name="
                                    row.file.is_trashed
                                        ? 'delete'
                                        : 'folder_open'
                                "
                                :size="20"
                            />
                        </Link>
                    </Button>
                </li>
            </ul>
        </section>
    </div>

    <Teleport to="body">
        <ShareDialog
            v-if="editing"
            :key="`${editing.tab ?? 'link'}-${editing.focusShareId}`"
            :file="editing.file"
            :initial-tab="editing.tab ?? 'link'"
            :focus-share-id="editing.focusShareId"
            @close="editing = null"
            @changed="refresh"
        />
    </Teleport>

    <ConfirmDialog
        :open="confirmTarget !== null"
        destructive
        icon="link_off"
        :busy="revoking"
        :title="confirmTitle"
        :description="confirmMessage"
        :confirm-label="t('sharing.revokeShort')"
        :confirm-attrs="{ 'data-action': 'confirm-revoke' }"
        @update:open="(open) => open || revoking || (confirmTarget = null)"
        @confirm="confirmRevoke"
    />
</template>
