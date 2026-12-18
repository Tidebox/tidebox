<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, ref, shallowRef } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import { destroyAll } from '@/actions/App/Http/Controllers/FileVersionsController';
import { destroyVersions } from '@/actions/App/Http/Controllers/Settings/StorageController';
import { update as updateQuota } from '@/actions/App/Http/Controllers/Settings/StorageQuotaController';
import Icon from '@/components/Icon.vue';
import SettingsHeader from '@/components/settings/SettingsHeader.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { ConfirmDialog } from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    formatBytes,
    formatDateTime,
    formatRelative,
} from '@/composables/useFormat';
import { fileIcon, folderUrl, iconColor } from '@/lib/files';

/**
 * Settings > Storage: where the space goes (current files, previous
 * versions, trash), the files with the largest version history, the
 * retention policy, Delete all versions and, for admins, the space given
 * to Tidebox on the server's disk.
 */
interface Bucket {
    bytes: number;
    count: number;
}

interface TopFile {
    id: string;
    parent_id: string | null;
    name: string;
    mime_type: string | null;
    size: number;
    is_trashed: boolean;
    parent_path: string;
    versions_count: number;
    versions_size: number;
    versions_latest: string | null;
}

const props = defineProps<{
    breakdown: {
        files: Bucket;
        trash: Bucket & { items: number };
        versions: Bucket & { files: number };
        total: number;
    };
    topFiles: TopFile[];
    policy: {
        versionsKeep: number;
        versionsMinInterval: number;
        trashRetentionDays: number;
        /** This account's effective limit (0: none). */
        quota: number;
    };
    /** The server's disk and the space given to Tidebox (every account): admins only. */
    allocation: {
        quota: number;
        used: number;
        diskTotal: number | null;
        diskFree: number | null;
        margin: number;
        min: number;
        max: number | null;
    } | null;
}>();

const { t } = useI18n();
const page = usePage();

// ── Usage ───────────────────────────────────────────────────────────────────
/** Free bytes from the shared `storage` prop (quota and disk), if known. */
const free = computed(() => {
    const value = (page.props.storage as { free?: unknown } | undefined)?.free;

    return typeof value === 'number' && Number.isFinite(value) && value >= 0
        ? value
        : null;
});

const hasQuota = computed(() => props.policy.quota > 0);

/** What the bar is drawn against: the quota, or what is used plus free. */
const capacity = computed(() => {
    if (hasQuota.value) {
        return props.policy.quota;
    }

    return free.value === null
        ? props.breakdown.total
        : props.breakdown.total + free.value;
});

/**
 * Without a quota the bar shows what the used space is made of (free disk
 * space is a figure beside it: next to terabytes the parts would be
 * invisible); with a quota it is drawn against the quota.
 */
const barTotal = computed(() =>
    hasQuota.value
        ? Math.max(capacity.value, props.breakdown.total, 1)
        : Math.max(props.breakdown.total, 1),
);

const segments = computed(() => {
    const total = barTotal.value;

    return [
        {
            key: 'files',
            bytes: props.breakdown.files.bytes,
            color: 'bg-primary',
            chip: 'bg-primary text-on-primary',
            icon: 'description',
            label: t('storageSettings.kinds.files'),
            detail: t(
                'storageSettings.counts.files',
                { n: props.breakdown.files.count },
                props.breakdown.files.count,
            ),
        },
        {
            key: 'versions',
            bytes: props.breakdown.versions.bytes,
            color: 'bg-tertiary',
            chip: 'bg-tertiary text-on-tertiary',
            icon: 'history',
            label: t('storageSettings.kinds.versions'),
            detail: t(
                'storageSettings.counts.versions',
                {
                    n: props.breakdown.versions.count,
                    files: props.breakdown.versions.files,
                },
                props.breakdown.versions.count,
            ),
        },
        {
            key: 'trash',
            bytes: props.breakdown.trash.bytes,
            color: 'bg-secondary',
            chip: 'bg-secondary text-on-secondary',
            icon: 'delete',
            label: t('storageSettings.kinds.trash'),
            detail: t(
                'storageSettings.counts.trash',
                { n: props.breakdown.trash.items },
                props.breakdown.trash.items,
            ),
        },
    ].map((segment) => ({
        ...segment,
        // Anything stored stays visible as a sliver.
        width:
            segment.bytes > 0
                ? Math.max((segment.bytes / total) * 100, 0.75)
                : 0,
    }));
});

/** Whether the bar has room left after what is used (quota or free space). */
const hasRest = computed(
    () => hasQuota.value && capacity.value > props.breakdown.total,
);

/** Share of the quota that is used, when there is a quota. */
const quotaPercent = computed(() =>
    hasQuota.value
        ? Math.min(
              Math.round((props.breakdown.total / props.policy.quota) * 100),
              100,
          )
        : null,
);

/** The trash row: how many items, and their size when there are any. */
const trashSummary = computed(() => {
    const items = props.breakdown.trash.items;
    const count = t('storageSettings.counts.trash', { n: items }, items);

    return items > 0
        ? `${count} · ${formatBytes(props.breakdown.trash.bytes)}`
        : count;
});

const collapseMinutes = computed(() =>
    Math.round(props.policy.versionsMinInterval / 60),
);

// ── Versions of one file ────────────────────────────────────────────────────
const target = shallowRef<TopFile | null>(null);
const targetOpen = ref(false);
const targetBusy = ref(false);

function openFileHref(file: TopFile): string {
    if (file.is_trashed) {
        return '/trash';
    }

    return `${folderUrl(file.parent_id)}?preview=${encodeURIComponent(file.id)}`;
}

function location(file: TopFile): string {
    if (file.is_trashed) {
        return t('storageSettings.top.inTrash');
    }

    return file.parent_path || t('storageSettings.top.root');
}

function iconOf(file: TopFile) {
    return {
        name: file.name,
        type: 'file' as const,
        mime_type: file.mime_type,
        is_image: (file.mime_type ?? '').startsWith('image/'),
    };
}

function askFile(file: TopFile): void {
    target.value = file;
    targetOpen.value = true;
}

/** Reload what this page shows, and the sidebar's storage figure. */
function refresh(): void {
    router.reload({ only: ['breakdown', 'topFiles', 'storage'] });
}

async function deleteFileVersions(): Promise<void> {
    const file = target.value;

    if (!file || targetBusy.value) {
        return;
    }

    targetBusy.value = true;

    try {
        const response = await axios.delete<{ deleted: number }>(
            destroyAll.url(file.id),
        );
        const deleted = response.data.deleted ?? 0;

        toast.success(
            t(
                'storageSettings.top.deleted',
                { n: deleted, name: file.name },
                deleted,
            ),
        );
        targetOpen.value = false;
    } catch {
        toast.error(t('storageSettings.top.error'));
    } finally {
        targetBusy.value = false;
        refresh();
    }
}

// ── Every version ───────────────────────────────────────────────────────────
const allOpen = ref(false);
const allBusy = ref(false);

function deleteAllVersions(): void {
    if (allBusy.value) {
        return;
    }

    allBusy.value = true;

    router.delete(destroyVersions.url(), {
        preserveScroll: true,
        onSuccess: (response) => {
            const flashed = (
                response.flash as Record<string, unknown> | undefined
            )?.versionsDeleted;
            const deleted = typeof flashed === 'number' ? flashed : 0;

            toast.success(t('storageSettings.deleteAll.done', deleted));
            allOpen.value = false;
        },
        onError: () => {
            toast.error(t('storageSettings.deleteAll.error'));
        },
        onFinish: () => {
            allBusy.value = false;
        },
    });
}

// ── Space for Tidebox ───────────────────────────────────────────────────────
// How much of the server's disk Tidebox may use, in whole GB: at least what
// is stored, at most what leaves the margin free on the disk.
const GIB = 1024 ** 3;
const minGb = computed(() => Math.round((props.allocation?.min ?? 0) / GIB));
const maxGb = computed(() =>
    props.allocation?.max == null
        ? null
        : Math.round(props.allocation.max / GIB),
);
const clampGb = (value: number): number => {
    const n = Math.round(Number.isFinite(value) ? value : minGb.value);

    return Math.max(
        minGb.value,
        maxGb.value === null ? n : Math.min(maxGb.value, n),
    );
};
const savedGb = computed(() =>
    props.allocation && props.allocation.quota > 0
        ? Math.round(props.allocation.quota / GIB)
        : null,
);
const chosenGb = ref(clampGb(savedGb.value ?? minGb.value));
const quotaBusy = ref(false);
const quotaChanged = computed(() => chosenGb.value !== savedGb.value);
const quotaPresets = computed(() =>
    [50, 100, 200, 500, 1000].filter(
        (gb) =>
            gb >= minGb.value && (maxGb.value === null || gb <= maxGb.value),
    ),
);

/** The disk bar: other data, Tidebox's files, the rest of its allocation. */
const diskBar = computed(() => {
    const allocation = props.allocation;
    const total = allocation?.diskTotal ?? 0;

    if (!allocation || total <= 0) {
        return null;
    }

    const used = allocation.used;
    const free = allocation.diskFree ?? 0;
    const other = Math.max(0, total - free - used);
    const rest = Math.min(free, Math.max(0, chosenGb.value * GIB - used));
    const pct = (bytes: number) => (bytes / total) * 100;

    return {
        other,
        used,
        rest,
        otherPct: pct(other),
        usedPct: pct(used),
        restPct: pct(rest),
    };
});

function onQuotaInput(event: Event): void {
    const value = Number((event.target as HTMLInputElement).value);

    if (Number.isFinite(value)) {
        chosenGb.value = clampGb(value);
    }
}

function saveQuota(): void {
    chosenGb.value = clampGb(chosenGb.value);
    quotaBusy.value = true;
    router.visit(updateQuota(), {
        data: { gb: chosenGb.value },
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            toast.success(
                t('storageSettings.allocation.saved', {
                    size: t('storageSettings.allocation.preset', {
                        n: chosenGb.value,
                    }),
                }),
            );
        },
        onError: () => {
            toast.error(t('storageSettings.allocation.error'));
        },
        onFinish: () => {
            quotaBusy.value = false;
        },
    });
}
</script>

<template>
    <Head :title="t('storageSettings.title')" />

    <SettingsHeader
        :title="t('storageSettings.title')"
        :description="t('storageSettings.description')"
    />

    <!-- Usage: the figure, the bar, and what it is made of -->
    <SettingsSection
        :title="t('storageSettings.usage.title')"
        padded
        data-storage="usage"
    >
        <div class="grid gap-5">
            <div
                class="flex flex-wrap items-end justify-between gap-x-4 gap-y-2"
            >
                <p class="min-w-0">
                    <span
                        class="block type-display-small text-on-surface tabular-nums"
                        >{{ formatBytes(breakdown.total) }}</span
                    >
                    <span class="type-body-medium text-on-surface-variant">
                        {{
                            hasQuota
                                ? t('storageSettings.usage.usedOf', {
                                      quota: formatBytes(policy.quota),
                                  })
                                : t('storageSettings.usage.used')
                        }}
                    </span>
                </p>
                <div class="flex flex-wrap items-center gap-2">
                    <span
                        v-if="quotaPercent !== null"
                        class="rounded-full bg-primary-container px-3 py-1 type-label-large text-on-primary-container tabular-nums"
                    >
                        {{
                            t('storageSettings.usage.percent', {
                                n: quotaPercent,
                            })
                        }}
                    </span>
                    <span
                        v-if="free !== null"
                        class="rounded-full bg-surface-container-high px-3 py-1 type-label-large text-on-surface-variant tabular-nums"
                    >
                        {{
                            t('storageSettings.usage.left', {
                                free: formatBytes(free),
                            })
                        }}
                    </span>
                </div>
            </div>

            <div
                class="flex h-4 gap-1 overflow-hidden rounded-full"
                role="img"
                :aria-label="t('storageSettings.usage.barLabel')"
            >
                <template v-for="segment in segments" :key="segment.key">
                    <div
                        v-if="segment.width > 0"
                        class="h-full min-w-1.5 rounded-full transition-[width]"
                        :class="segment.color"
                        :style="{ width: `${segment.width}%` }"
                    ></div>
                </template>
                <div
                    v-if="hasRest || breakdown.total === 0"
                    class="h-full min-w-0 flex-1 rounded-full bg-surface-container-highest"
                ></div>
            </div>

            <ul class="grid gap-1">
                <li
                    v-for="segment in segments"
                    :key="segment.key"
                    class="flex items-center gap-3 rounded-2xl bg-surface-container px-3 py-2.5"
                    :data-kind="segment.key"
                >
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-full"
                        :class="segment.chip"
                        aria-hidden="true"
                    >
                        <Icon :name="segment.icon" :size="20" />
                    </span>
                    <span class="grid min-w-0 flex-1">
                        <span class="truncate type-title-small text-on-surface">
                            {{ segment.label }}
                        </span>
                        <span
                            class="truncate type-body-small text-on-surface-variant"
                        >
                            {{ segment.detail }}
                        </span>
                    </span>
                    <span
                        class="shrink-0 type-label-large text-on-surface tabular-nums"
                    >
                        {{ formatBytes(segment.bytes) }}
                    </span>
                </li>
            </ul>

            <p class="flex gap-2 px-1 type-body-small text-on-surface-variant">
                <Icon name="info" :size="16" class="mt-px shrink-0" />
                <span>{{ t('storageSettings.trashNote') }}</span>
            </p>
        </div>
    </SettingsSection>

    <!-- Space for Tidebox: how much of the server's disk it may use -->
    <SettingsSection
        v-if="allocation && diskBar"
        :title="t('storageSettings.allocation.title')"
        :description="t('storageSettings.allocation.description')"
        padded
        data-storage="allocation"
    >
        <div class="grid gap-4">
            <div
                class="flex flex-wrap justify-between gap-x-4 gap-y-1 type-body-small text-on-surface-variant tabular-nums"
            >
                <span>{{
                    t('storageSettings.allocation.disk', {
                        total: formatBytes(allocation.diskTotal),
                    })
                }}</span>
                <span>{{
                    t('storageSettings.allocation.diskFree', {
                        free: formatBytes(allocation.diskFree),
                    })
                }}</span>
            </div>

            <div
                class="flex h-4 gap-1 overflow-hidden rounded-full"
                role="img"
                :aria-label="t('storageSettings.allocation.barLabel')"
            >
                <div
                    v-if="diskBar.other > 0"
                    class="h-full min-w-1.5 rounded-full bg-outline"
                    :style="{ width: `${diskBar.otherPct}%` }"
                ></div>
                <div
                    class="h-full min-w-1.5 rounded-full bg-primary"
                    :style="{ width: `${diskBar.usedPct}%` }"
                ></div>
                <div
                    v-if="diskBar.rest > 0"
                    class="h-full min-w-1.5 rounded-full bg-primary-container transition-[width]"
                    :style="{ width: `${diskBar.restPct}%` }"
                ></div>
                <div
                    class="h-full min-w-0 flex-1 rounded-full bg-surface-container-highest"
                ></div>
            </div>

            <ul
                class="flex flex-wrap gap-x-5 gap-y-1 type-body-small text-on-surface-variant tabular-nums"
            >
                <li class="flex items-center gap-2">
                    <span class="size-2.5 rounded-full bg-outline"></span>
                    {{
                        t('storageSettings.allocation.other', {
                            size: formatBytes(diskBar.other),
                        })
                    }}
                </li>
                <li class="flex items-center gap-2">
                    <span class="size-2.5 rounded-full bg-primary"></span>
                    {{
                        t('storageSettings.allocation.used', {
                            size: formatBytes(diskBar.used),
                        })
                    }}
                </li>
                <li class="flex items-center gap-2">
                    <span
                        class="size-2.5 rounded-full bg-primary-container"
                    ></span>
                    {{
                        t('storageSettings.allocation.rest', {
                            size: formatBytes(diskBar.rest),
                        })
                    }}
                </li>
            </ul>

            <div class="flex flex-wrap items-center gap-3">
                <label
                    for="storage-quota"
                    class="type-label-large text-on-surface"
                    >{{ t('storageSettings.allocation.label') }}</label
                >
                <input
                    id="storage-quota-range"
                    type="range"
                    class="min-w-40 flex-1 accent-primary"
                    :min="minGb"
                    :max="maxGb ?? minGb * 4"
                    step="1"
                    :value="chosenGb"
                    :aria-label="t('storageSettings.allocation.label')"
                    @input="onQuotaInput"
                />
                <span class="flex items-center gap-2">
                    <Input
                        id="storage-quota"
                        type="number"
                        class="w-24 tabular-nums"
                        :min="minGb"
                        :max="maxGb ?? undefined"
                        step="1"
                        :model-value="chosenGb"
                        @change="onQuotaInput"
                    />
                    <span class="type-body-medium text-on-surface">{{
                        t('storageSettings.allocation.unit')
                    }}</span>
                </span>
            </div>
            <p
                class="flex flex-wrap justify-between gap-x-4 type-body-small text-on-surface-variant tabular-nums"
            >
                <span>{{
                    t('storageSettings.allocation.min', {
                        size: t('storageSettings.allocation.preset', {
                            n: minGb,
                        }),
                    })
                }}</span>
                <span v-if="maxGb !== null">{{
                    t('storageSettings.allocation.max', {
                        size: t('storageSettings.allocation.preset', {
                            n: maxGb,
                        }),
                        margin: formatBytes(allocation.margin),
                    })
                }}</span>
            </p>

            <div class="flex flex-wrap items-center gap-2">
                <Button
                    v-for="gb in quotaPresets"
                    :key="gb"
                    variant="outline"
                    size="sm"
                    @click="chosenGb = gb"
                    >{{
                        t('storageSettings.allocation.preset', { n: gb })
                    }}</Button
                >
                <span class="flex-1"></span>
                <Button
                    :disabled="!quotaChanged || quotaBusy"
                    @click="saveQuota"
                >
                    {{ t('storageSettings.allocation.save') }}
                </Button>
            </div>
        </div>
    </SettingsSection>

    <!-- Retention -->
    <SettingsSection
        :title="t('storageSettings.policy.title')"
        data-storage="policy"
    >
        <SettingsRow
            icon="history"
            :label="t('storageSettings.policy.labels.versions')"
            :description="
                policy.versionsKeep > 0
                    ? t('storageSettings.policy.versionsKeep', {
                          n: policy.versionsKeep,
                      })
                    : t('storageSettings.policy.versionsOff')
            "
        />
        <SettingsRow
            v-if="policy.versionsKeep > 0"
            icon="edit_note"
            :label="t('storageSettings.policy.labels.collapse')"
            :description="
                collapseMinutes > 0
                    ? t('storageSettings.policy.collapse', {
                          minutes: collapseMinutes,
                      })
                    : t('storageSettings.policy.collapseOff')
            "
        />
        <SettingsRow
            icon="delete"
            :label="t('storageSettings.policy.labels.trash')"
            :description="
                policy.trashRetentionDays > 0
                    ? t('storageSettings.policy.trashDays', {
                          n: policy.trashRetentionDays,
                      })
                    : t('storageSettings.policy.trashKeep')
            "
        />
        <SettingsRow
            icon="hard_drive"
            :label="t('storageSettings.policy.labels.quota')"
            :description="
                hasQuota
                    ? t('storageSettings.policy.quota', {
                          quota: formatBytes(policy.quota),
                      })
                    : t('storageSettings.usage.noQuota')
            "
        />
    </SettingsSection>

    <!-- Largest version history -->
    <SettingsSection
        :title="t('storageSettings.top.title')"
        :description="t('storageSettings.top.description')"
        data-storage="top-files"
    >
        <template v-if="topFiles.length">
            <div
                v-for="file in topFiles"
                :key="file.id"
                class="flex min-h-14 items-center gap-3 py-2.5 ps-4 pe-3 sm:gap-4 sm:ps-5"
                data-settings-row
                data-top-file
            >
                <span
                    class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-surface-container-high"
                    aria-hidden="true"
                >
                    <Icon
                        :name="fileIcon(iconOf(file))"
                        :size="22"
                        :class="iconColor(iconOf(file))"
                    />
                </span>
                <span class="grid min-w-0 flex-1 gap-0.5">
                    <span
                        class="truncate type-body-large text-on-surface"
                        :title="file.name"
                        >{{ file.name }}</span
                    >
                    <span class="type-body-medium text-on-surface-variant">
                        <span class="text-on-surface tabular-nums">{{
                            formatBytes(file.versions_size)
                        }}</span>
                        ·
                        {{
                            t(
                                'storageSettings.top.versions',
                                { n: file.versions_count },
                                file.versions_count,
                            )
                        }}
                        <template v-if="file.versions_latest">
                            ·
                            <span :title="formatDateTime(file.versions_latest)">
                                {{ formatRelative(file.versions_latest) }}
                            </span>
                        </template>
                    </span>
                    <span
                        class="flex min-w-0 items-center gap-1 type-body-small text-on-surface-variant"
                        :title="location(file)"
                    >
                        <Icon
                            :name="file.is_trashed ? 'delete' : 'folder'"
                            :size="14"
                            class="shrink-0"
                        />
                        <span class="truncate">{{ location(file) }}</span>
                    </span>
                </span>
                <span class="flex shrink-0 items-center">
                    <Button variant="ghost" size="icon" as-child>
                        <Link
                            :href="openFileHref(file)"
                            :title="
                                t('storageSettings.top.open', {
                                    name: file.name,
                                })
                            "
                            :aria-label="
                                t('storageSettings.top.open', {
                                    name: file.name,
                                })
                            "
                        >
                            <Icon name="open_in_new" :size="20" />
                        </Link>
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon"
                        class="text-error"
                        :title="
                            t('storageSettings.top.deleteVersions', {
                                name: file.name,
                            })
                        "
                        :aria-label="
                            t('storageSettings.top.deleteVersions', {
                                name: file.name,
                            })
                        "
                        data-action="delete-file-versions"
                        @click="askFile(file)"
                    >
                        <Icon name="delete_sweep" :size="20" />
                    </Button>
                </span>
            </div>
        </template>
        <div v-else class="grid justify-items-center gap-3 px-6 py-10">
            <span
                class="flex size-14 items-center justify-center rounded-full bg-surface-container-high"
                aria-hidden="true"
            >
                <Icon
                    name="history_toggle_off"
                    :size="28"
                    class="text-on-surface-variant"
                />
            </span>
            <p class="text-center type-body-medium text-on-surface-variant">
                {{ t('storageSettings.top.empty') }}
            </p>
        </div>
    </SettingsSection>

    <!-- Free up space -->
    <SettingsSection
        :title="t('storageSettings.cleanup.title')"
        data-storage="delete-all"
    >
        <SettingsRow
            href="/trash"
            icon="delete"
            :label="t('storageSettings.openTrash')"
            :description="trashSummary"
            data-action="open-trash"
        />
        <SettingsRow
            clickable
            destructive
            icon="delete_sweep"
            :label="t('storageSettings.deleteAll.button')"
            :description="t('storageSettings.deleteAll.description')"
            :disabled="breakdown.versions.count === 0 || allBusy"
            class="disabled:cursor-default disabled:opacity-40 disabled:hover:bg-transparent"
            data-action="delete-all-versions"
            @click="allOpen = true"
        />
    </SettingsSection>

    <!-- Confirm: versions of one file -->
    <ConfirmDialog
        v-model:open="targetOpen"
        destructive
        :busy="targetBusy"
        :title="
            t('storageSettings.top.confirmTitle', {
                name: target?.name ?? '',
            })
        "
        :description="
            target
                ? t(
                      'storageSettings.top.confirmText',
                      {
                          n: target.versions_count,
                          size: formatBytes(target.versions_size),
                      },
                      target.versions_count,
                  )
                : ''
        "
        :confirm-label="
            targetBusy
                ? t('storageSettings.deleteAll.deleting')
                : t('storageSettings.deleteAll.confirm')
        "
        :confirm-attrs="{ 'data-action': 'confirm' }"
        @confirm="deleteFileVersions"
    />

    <!-- Confirm: every version -->
    <ConfirmDialog
        v-model:open="allOpen"
        destructive
        :busy="allBusy"
        :title="t('storageSettings.deleteAll.confirmTitle')"
        :description="
            t(
                'storageSettings.deleteAll.confirmText',
                {
                    n: breakdown.versions.count,
                    files: breakdown.versions.files,
                    size: formatBytes(breakdown.versions.bytes),
                },
                breakdown.versions.count,
            )
        "
        :confirm-label="
            allBusy
                ? t('storageSettings.deleteAll.deleting')
                : t('storageSettings.deleteAll.confirm')
        "
        :confirm-attrs="{ 'data-action': 'confirm' }"
        @confirm="deleteAllVersions"
    />
</template>
