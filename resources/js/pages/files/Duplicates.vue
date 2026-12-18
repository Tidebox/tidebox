<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import type { AcceptableValue } from 'reka-ui';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import BurstStrip from '@/components/duplicates/BurstStrip.vue';
import DuplicateChips from '@/components/duplicates/DuplicateChips.vue';
import Icon from '@/components/Icon.vue';
import { ConfirmDialog } from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatBytes, formatDate } from '@/composables/useFormat';
import { fileIcon, folderUrl, formatDuration, iconColor } from '@/lib/files';

/**
 * The duplicate finder, in tiers: identical files (same SHA-256 and size),
 * and files holding the same photo, video or document without being
 * byte-identical (resized, recompressed, re-encoded, saved again).
 *
 * Every group shows its copies side by side; the server suggests the copy
 * to keep and says why (higher resolution, the original, with a position,
 * shared or starred...). "Keep this one" keeps a copy and moves the others
 * to the trash; "Apply suggestions" does that for every group of the page.
 * Trashing a copy a public link reaches asks first. Nothing is deleted for
 * good here, and every move can be undone from the toast.
 *
 * Bursts (shots taken seconds apart) are a strip of shots: the best one,
 * by measured sharpness and exposure, is kept; a tap keeps another shot
 * too or lets it go, and one button trashes the rest. Groups of different
 * shots (bursts, similar shots) can also be kept as they are.
 */
type Tier =
    | 'identical'
    | 'photos'
    | 'bursts'
    | 'similar'
    | 'videos'
    | 'documents';

interface Member {
    id: string;
    name: string;
    size: number;
    width: number | null;
    height: number | null;
    duration: number | null;
    has_location: boolean;
    parent_id: string | null;
    /** Folders above the file, root first; '' at the top of My Files. */
    parent_path: string;
    mime_type: string | null;
    is_image: boolean;
    thumb_url: string | null;
    download_url: string | null;
    modified_at: string | null;
    created_at: string | null;
    /** When the photo was taken, if known. */
    taken_at: string | null;
    /** Measured quality of a photo (sharpness and exposure), when known. */
    quality: { score: number; sharpness: number; flags: string[] } | null;
    is_starred: boolean;
    /** Working public links to the file itself. */
    shares_count: number;
    /** Name of the shared folder the file is visible through, if any. */
    shared_via: string | null;
    /** What this copy lacks next to the suggested one. */
    notes: string[];
}

interface Group {
    key: string;
    tier: Tier;
    /** Size of every copy when they are all the same size. */
    size: number | null;
    copies: number;
    reclaimable: number;
    suggested: string | null;
    /** Why the suggested copy is the one to keep. */
    reasons: string[];
    members: Member[];
}

// A type alias, not an interface: Inertia's request data needs the
// implicit index signature.
type Resolution = {
    keep: string;
    trash: string[];
};

const props = defineProps<{
    tier: Tier;
    tiers: { key: Tier; groups: number; reclaimable: number }[];
    groups: Group[];
    summary: { groups: number; files: number; reclaimable: number };
    pagination: { page: number; lastPage: number; perPage: number };
    minSize: number;
    minSizes: number[];
    /** Deferred: live files without a checksum (and how many are over 1 GB). */
    unchecked?: { total: number; large: number };
    /** Deferred: photos, videos and documents not fingerprinted yet. */
    unprinted?: number;
    trashRetentionDays: number;
    membersMax: number;
}>();

const { t } = useI18n();

const TIER_ICONS: Record<Tier, string> = {
    identical: 'content_copy',
    photos: 'photo_library',
    bursts: 'burst_mode',
    similar: 'compare',
    videos: 'movie',
    documents: 'description',
};

// ── Members ─────────────────────────────────────────────────────────────────
/**
 * Photos and videos are compared by eye: their group shows previews side by
 * side. Any other group (documents, archives, audio) is a list of rows.
 */
function isVisual(group: Group): boolean {
    return group.members.some(
        (member) =>
            member.is_image ||
            member.thumb_url !== null ||
            (member.mime_type ?? '').startsWith('video/'),
    );
}

function isShared(member: Member): boolean {
    return member.shares_count > 0 || member.shared_via !== null;
}

function location(member: Member): string {
    return member.parent_path
        ? `${t('duplicates.member.root')} / ${member.parent_path}`
        : t('duplicates.member.root');
}

function locationUrl(member: Member): string {
    return `${folderUrl(member.parent_id)}?preview=${encodeURIComponent(member.id)}`;
}

function iconSource(member: Member) {
    return {
        type: 'file' as const,
        mime_type: member.mime_type,
        name: member.name,
        is_image: member.is_image,
    };
}

/** "3,8 MB · 4032×3024 · 0:06" */
function facts(member: Member): string {
    const parts = [formatBytes(member.size)];

    if (member.width && member.height) {
        parts.push(`${member.width}×${member.height}`);
    }

    if (member.duration) {
        parts.push(formatDuration(member.duration));
    }

    return parts.join(' · ');
}

/** Distinct names of a group, so a header can say "a.jpg, b.jpg". */
function groupTitle(group: Group): string {
    const names = [...new Set(group.members.map((member) => member.name))];

    return names.length <= 2
        ? names.join(', ')
        : `${names.slice(0, 2).join(', ')} +${names.length - 2}`;
}

function isSuggested(group: Group, member: Member): boolean {
    return group.suggested === member.id;
}

/** The suggested copy first, then the others as the server sent them. */
function ordered(group: Group): Member[] {
    return [...group.members].sort(
        (a, b) => Number(isSuggested(group, b)) - Number(isSuggested(group, a)),
    );
}

// Thumbnails that failed to load fall back to the icon.
const brokenThumbs = ref(new Set<string>());

function onThumbError(id: string): void {
    brokenThumbs.value = new Set(brokenThumbs.value).add(id);
}

// ── Resolving ───────────────────────────────────────────────────────────────
const busy = ref(false);

/** A request waiting for the owner to confirm trashing shared copies. */
const pending = ref<{
    resolutions: Resolution[];
    shared: Member[];
    message?: string;
} | null>(null);

const pendingOpen = computed({
    get: () => pending.value !== null,
    set: (open: boolean) => {
        if (!open && !busy.value) {
            pending.value = null;
        }
    },
});

const membersById = computed(() => {
    const map = new Map<string, Member>();

    for (const group of props.groups) {
        for (const member of group.members) {
            map.set(member.id, member);
        }
    }

    return map;
});

function sharedAmong(resolutions: Resolution[]): Member[] {
    const shared: Member[] = [];

    for (const resolution of resolutions) {
        for (const id of resolution.trash) {
            const member = membersById.value.get(id);

            if (member && isShared(member)) {
                shared.push(member);
            }
        }
    }

    return shared;
}

/** Keep `keep` and move every other listed copy of its group to the trash. */
function keepOnly(group: Group, keepId: string): Resolution | null {
    const trash = group.members
        .filter((member) => member.id !== keepId)
        .map((member) => member.id);

    return trash.length ? { keep: keepId, trash } : null;
}

function keepThis(group: Group, member: Member): void {
    const resolution = keepOnly(group, member.id);

    if (resolution) {
        request([resolution]);
    }
}

function keepSuggested(group: Group): void {
    const resolution = group.suggested
        ? keepOnly(group, group.suggested)
        : null;

    if (resolution) {
        request([resolution]);
    }
}

/** Trash one copy, keeping the suggested one (or the first other copy). */
function trashOne(group: Group, member: Member): void {
    const keep =
        group.suggested && group.suggested !== member.id
            ? group.suggested
            : group.members.find((other) => other.id !== member.id)?.id;

    if (keep) {
        request([{ keep, trash: [member.id] }]);
    }
}

// ── Bursts ──────────────────────────────────────────────────────────────────
/** Shots the owner marked to keep, per burst; by default the suggested one. */
const burstKept = ref<Record<string, string[]>>({});

function keptIds(group: Group): string[] {
    const chosen = burstKept.value[group.key]?.filter((id) =>
        group.members.some((member) => member.id === id),
    );

    if (chosen && chosen.length) {
        return chosen;
    }

    const first = group.suggested ?? group.members[0]?.id;

    return first ? [first] : [];
}

function toggleShot(group: Group, id: string): void {
    const kept = new Set(keptIds(group));

    if (kept.has(id)) {
        if (kept.size === 1) {
            toast.info(t('duplicates.bursts.lastKept'));

            return;
        }

        kept.delete(id);
    } else {
        kept.add(id);
    }

    burstKept.value = { ...burstKept.value, [group.key]: [...kept] };
}

/** Keep the marked shots (the suggested one as "the" copy kept), trash the rest. */
function burstResolution(group: Group): Resolution | null {
    const kept = keptIds(group);
    const keep =
        group.suggested && kept.includes(group.suggested)
            ? group.suggested
            : kept[0];
    const trash = group.members
        .filter((member) => !kept.includes(member.id))
        .map((member) => member.id);

    return keep && trash.length ? { keep, trash } : null;
}

function burstFrees(group: Group): number {
    const kept = keptIds(group);

    return group.members
        .filter((member) => !kept.includes(member.id))
        .reduce((sum, member) => sum + member.size, 0);
}

function burstLabel(group: Group): string {
    const kept = keptIds(group).length;
    const trash = group.members.length - kept;

    if (trash === 0) {
        return t('duplicates.bursts.keepAll');
    }

    return kept === 1
        ? t('duplicates.bursts.keepBest', { n: trash })
        : t('duplicates.bursts.keepSome', { kept, n: trash });
}

function cleanBurst(group: Group): void {
    const resolution = burstResolution(group);

    if (resolution) {
        request([resolution]);
    } else {
        keepAll(group);
    }
}

/** "18:42:07–18:42:10" or "14 Jul 2026, 18:42:07–18:42:10" for the header. */
function burstWhen(group: Group): string {
    const times = group.members
        .map((member) => member.taken_at)
        .filter((at): at is string => !!at)
        .sort();

    if (!times.length) {
        return '';
    }

    const clock: Intl.DateTimeFormatOptions = {
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    };
    const first = `${formatDate(times[0])}, ${formatDate(times[0], clock)}`;
    const last = formatDate(times[times.length - 1], clock);

    return times.length > 1 && last !== formatDate(times[0], clock)
        ? `${first}–${last}`
        : first;
}

/** The folder every shot is in, or '' when they are in several. */
function burstFolder(group: Group): string {
    const folders = new Set(group.members.map((member) => location(member)));

    return folders.size === 1 ? [...folders][0] : '';
}

// ── Keeping a group of shots as it is ───────────────────────────────────────
function keepAll(group: Group): void {
    if (busy.value) {
        return;
    }

    busy.value = true;

    router.post(
        '/duplicates/dismiss',
        { tier: group.tier, ids: group.members.map((member) => member.id) },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                const flashed = (
                    page.flash as Record<string, unknown> | undefined
                )?.duplicatesDismissed as
                    | { tier?: string; signature?: string }
                    | undefined;

                toast.success(t('duplicates.group.dismissed'), {
                    action: flashed?.signature
                        ? {
                              label: t('duplicates.undo'),
                              onClick: () =>
                                  router.delete('/duplicates/dismiss', {
                                      data: {
                                          tier: flashed.tier,
                                          signature: flashed.signature,
                                      },
                                      preserveScroll: true,
                                      preserveState: true,
                                  }),
                          }
                        : undefined,
                });
            },
            onError: (errors) =>
                toast.error(
                    Object.values(errors as Record<string, string>)[0] ??
                        t('duplicates.errors.generic'),
                ),
            onFinish: () => {
                busy.value = false;
            },
        },
    );
}

/** Every group of the page, resolved as the server suggests (bursts: as marked). */
const suggestions = computed(() =>
    props.groups
        .map((group) =>
            group.tier === 'bursts'
                ? burstResolution(group)
                : group.suggested
                  ? keepOnly(group, group.suggested)
                  : null,
        )
        .filter((resolution): resolution is Resolution => resolution !== null),
);

const suggestionsBytes = computed(() =>
    props.groups.reduce(
        (sum, group) =>
            sum +
            (group.tier === 'bursts'
                ? burstFrees(group)
                : group.suggested
                  ? group.reclaimable
                  : 0),
        0,
    ),
);

/** The "apply" texts, or the bursts' own ones on that tab. */
const applyTexts = computed(() => {
    const n = suggestions.value.length;
    const params = { n, size: formatBytes(suggestionsBytes.value) };

    return props.tier === 'bursts'
        ? {
              button: t('duplicates.apply.bursts.button'),
              title: t('duplicates.apply.bursts.title'),
              message: t('duplicates.apply.bursts.message', params, n),
              confirm: t('duplicates.apply.bursts.confirm'),
          }
        : {
              button: t('duplicates.apply.button'),
              title: t('duplicates.apply.title'),
              message: t('duplicates.apply.message', params, n),
              confirm: t('duplicates.apply.confirm'),
          };
});

const applyOpen = ref(false);

function applySuggestions(): void {
    applyOpen.value = false;

    if (suggestions.value.length) {
        request(suggestions.value);
    }
}

/** Asks first when a shared copy would go; sends otherwise. */
function request(resolutions: Resolution[]): void {
    if (busy.value) {
        return;
    }

    const shared = sharedAmong(resolutions);

    if (shared.length) {
        pending.value = { resolutions, shared };

        return;
    }

    send(resolutions, false);
}

function confirmPending(): void {
    if (pending.value) {
        send(pending.value.resolutions, true);
    }
}

function send(resolutions: Resolution[], confirmShared: boolean): void {
    if (busy.value) {
        return;
    }

    busy.value = true;

    router.post(
        '/duplicates/resolve',
        { tier: props.tier, resolutions, confirm_shared: confirmShared },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                pending.value = null;

                const flashed = (
                    page.flash as Record<string, unknown> | undefined
                )?.duplicatesResolved as
                    | { ids?: string[]; count?: number; bytes?: number }
                    | undefined;
                const ids = flashed?.ids ?? [];

                if (!ids.length) {
                    toast.info(t('duplicates.nothingMoved'));

                    return;
                }

                toast.success(
                    t(
                        'duplicates.resolved',
                        {
                            n: ids.length,
                            size: formatBytes(flashed?.bytes ?? 0),
                        },
                        ids.length,
                    ),
                    {
                        action: {
                            label: t('duplicates.undo'),
                            onClick: () => restore(ids),
                        },
                    },
                );
            },
            onError: (errors) => {
                const bag = errors as Record<string, string | undefined>;

                // A copy became shared after the page was loaded: ask now.
                if (bag.code === 'shared' && !confirmShared) {
                    pending.value = {
                        resolutions,
                        shared: sharedAmong(resolutions),
                        message: bag.confirm_shared,
                    };

                    return;
                }

                pending.value = null;
                toast.error(
                    bag.resolutions ??
                        Object.entries(bag).find(
                            ([key, value]) => key !== 'code' && value,
                        )?.[1] ??
                        t('duplicates.errors.generic'),
                );
            },
            onFinish: () => {
                busy.value = false;
            },
        },
    );
}

function restore(ids: string[]): void {
    router.post(
        '/files/bulk',
        { action: 'restore', ids },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => toast.success(t('duplicates.restored')),
            onError: () => toast.error(t('duplicates.restoreFailed')),
        },
    );
}

const confirmMessage = computed(() => {
    const target = pending.value;

    if (!target) {
        return '';
    }

    const count = Math.max(target.shared.length, 1);
    const names = target.shared.map((member) => member.name);
    const listed =
        names.length > 5
            ? `${names.slice(0, 5).join(', ')}, …`
            : names.join(', ');
    const base =
        target.message ?? t('duplicates.confirm.message', { n: count }, count);

    return listed ? `${base} ${t('duplicates.confirm.list')} ${listed}` : base;
});

// ── Missing checksums and fingerprints ──────────────────────────────────────
const computing = ref(false);
const computedOnce = ref(false);

/** Files without a checksum that the button can still hash (up to 1 GB). */
const hashable = computed(() =>
    props.unchecked ? props.unchecked.total - props.unchecked.large : 0,
);

function computeChecksums(): void {
    if (computing.value) {
        return;
    }

    computing.value = true;

    router.post(
        '/duplicates/checksums',
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                computedOnce.value = true;

                const flashed = (
                    page.flash as Record<string, unknown> | undefined
                )?.duplicateChecksums as
                    | {
                          hashed?: number;
                          failed?: number;
                          remaining?: number;
                          large?: number;
                          busy?: boolean;
                          unavailable?: boolean;
                      }
                    | undefined;

                if (!flashed) {
                    return;
                }

                if (flashed.busy) {
                    toast.info(t('duplicates.unchecked.busy'));

                    return;
                }

                if (flashed.unavailable) {
                    toast.error(t('duplicates.unchecked.unavailable'));

                    return;
                }

                const hashed = flashed.hashed ?? 0;
                const failed = flashed.failed ?? 0;
                const left = (flashed.remaining ?? 0) - (flashed.large ?? 0);

                if (failed > 0) {
                    toast.warning(
                        t('duplicates.unchecked.failed', { n: failed }, failed),
                    );
                } else if (left > 0) {
                    toast.info(
                        t('duplicates.unchecked.partial', {
                            hashed,
                            remaining: left,
                        }),
                    );
                } else {
                    toast.success(
                        t('duplicates.unchecked.done', { n: hashed }, hashed),
                    );
                }
            },
            onError: () => toast.error(t('duplicates.unchecked.error')),
            onFinish: () => {
                computing.value = false;
            },
        },
    );
}

const analysing = ref(false);

function analyse(): void {
    if (analysing.value) {
        return;
    }

    analysing.value = true;

    router.post(
        '/duplicates/fingerprints',
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                const flashed = (
                    page.flash as Record<string, unknown> | undefined
                )?.duplicateFingerprints as
                    | {
                          done?: number;
                          failed?: number;
                          remaining?: number;
                          busy?: boolean;
                      }
                    | undefined;

                if (flashed?.busy) {
                    toast.info(t('duplicates.unprinted.busy'));

                    return;
                }

                const done = flashed?.done ?? 0;
                const remaining = flashed?.remaining ?? 0;

                if (remaining > 0) {
                    toast.info(
                        t('duplicates.unprinted.partial', { done, remaining }),
                    );
                } else {
                    toast.success(
                        t('duplicates.unprinted.done', { n: done }, done),
                    );
                }
            },
            onError: () => toast.error(t('duplicates.unprinted.error')),
            onFinish: () => {
                analysing.value = false;
            },
        },
    );
}

// ── Tabs, filter and pages ──────────────────────────────────────────────────
function query(tier: Tier, page: number, min: number): Record<string, string> {
    const params: Record<string, string> = {};

    if (tier !== 'identical') {
        params.tier = tier;
    }

    if (min > 0) {
        params.min = String(min);
    }

    if (page > 1) {
        params.page = String(page);
    }

    return params;
}

function url(tier: Tier, page: number): string {
    const params = new URLSearchParams(
        query(tier, page, props.minSize),
    ).toString();

    return params ? `/duplicates?${params}` : '/duplicates';
}

function onMinChange(value: AcceptableValue): void {
    const min = Number(value) || 0;

    router.get('/duplicates', query(props.tier, 1, min));
}

function minLabel(size: number): string {
    return size > 0
        ? t('duplicates.filter.atLeast', { size: formatBytes(size) })
        : t('duplicates.filter.any');
}

const retentionHint = computed(() =>
    props.trashRetentionDays > 0
        ? t('duplicates.summary.trashHint', { days: props.trashRetentionDays })
        : t('duplicates.summary.trashHintNoRetention'),
);

const emptyHint = computed(() => {
    if (props.minSize > 0) {
        return t('duplicates.empty.hintFiltered');
    }

    return t(`duplicates.empty.tiers.${props.tier}`);
});
</script>

<template>
    <Head :title="t('duplicates.title')" />

    <div class="p-4 sm:p-6 md:p-8" data-page="duplicates">
        <!-- Header -->
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div class="min-w-0">
                <h1 class="type-headline-medium text-on-surface">
                    {{ t('duplicates.title') }}
                </h1>
                <p class="type-body-medium text-on-surface-variant">
                    {{ t('duplicates.subtitle') }}
                </p>
            </div>
            <div class="flex items-center gap-2">
                <span
                    id="duplicates-min-size-label"
                    class="type-label-large text-on-surface-variant"
                    >{{ t('duplicates.filter.label') }}</span
                >
                <Select
                    :model-value="String(minSize)"
                    @update:model-value="onMinChange"
                >
                    <SelectTrigger
                        variant="chip"
                        :active="minSize > 0"
                        aria-labelledby="duplicates-min-size-label"
                        data-filter="min-size"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent align="end">
                        <SelectItem
                            v-for="size in minSizes"
                            :key="size"
                            :value="String(size)"
                        >
                            {{ minLabel(size) }}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </div>
        </div>

        <!-- Summary -->
        <section
            v-if="summary.groups > 0"
            class="mb-4 flex flex-wrap items-center gap-x-8 gap-y-4 rounded-3xl bg-surface-container-low px-6 py-5"
            data-summary="duplicates"
        >
            <div>
                <p class="type-label-large text-on-surface-variant">
                    {{ t('duplicates.summary.reclaimable') }}
                </p>
                <p
                    class="type-display-small text-primary"
                    data-summary-value="reclaimable"
                >
                    {{ formatBytes(summary.reclaimable) }}
                </p>
                <p class="type-body-medium text-on-surface-variant">
                    {{
                        t(
                            'duplicates.summary.groups',
                            { n: summary.groups },
                            summary.groups,
                        )
                    }}
                    ·
                    {{
                        t(
                            'duplicates.summary.files',
                            { n: summary.files },
                            summary.files,
                        )
                    }}
                </p>
            </div>
            <p
                class="flex min-w-[16rem] flex-1 gap-2 type-body-small text-on-surface-variant"
            >
                <Icon name="info" :size="16" class="mt-px shrink-0" />
                <span>{{ retentionHint }}</span>
            </p>
            <Button
                v-if="suggestions.length > 0 && tier !== 'similar'"
                :disabled="busy"
                data-action="apply-suggestions"
                @click="applyOpen = true"
            >
                <Icon name="auto_fix_high" />
                {{ applyTexts.button }}
            </Button>
        </section>

        <!-- Files without a checksum -->
        <div
            v-if="unchecked && unchecked.total > 0"
            class="mb-3 flex flex-wrap items-center gap-3 rounded-3xl bg-surface-container-low py-3 ps-4 pe-3"
            data-notice="unchecked"
        >
            <span
                class="flex size-10 shrink-0 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
            >
                <Icon name="fingerprint" :size="20" />
            </span>
            <div class="min-w-[14rem] flex-1 type-body-medium">
                <p class="text-on-surface">
                    {{
                        t(
                            'duplicates.unchecked.title',
                            { n: unchecked.total },
                            unchecked.total,
                        )
                    }}
                </p>
                <p class="type-body-small text-on-surface-variant">
                    {{ t('duplicates.unchecked.hint') }}
                    <template v-if="unchecked.large > 0">
                        {{
                            t(
                                'duplicates.unchecked.large',
                                { n: unchecked.large },
                                unchecked.large,
                            )
                        }}
                    </template>
                </p>
            </div>
            <Button
                v-if="hashable > 0"
                variant="tonal"
                :disabled="computing"
                data-action="compute-checksums"
                @click="computeChecksums"
            >
                <Icon
                    :name="computing ? 'progress_activity' : 'calculate'"
                    :class="{ 'animate-spin': computing }"
                />
                {{
                    computing
                        ? t('duplicates.unchecked.computing')
                        : computedOnce
                          ? t('duplicates.unchecked.continue')
                          : t('duplicates.unchecked.compute')
                }}
            </Button>
        </div>

        <!-- Files not analysed yet for similar copies -->
        <div
            v-if="unprinted && unprinted > 0"
            class="mb-3 flex flex-wrap items-center gap-3 rounded-3xl bg-surface-container-low py-3 ps-4 pe-3"
            data-notice="unprinted"
        >
            <span
                class="flex size-10 shrink-0 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
            >
                <Icon name="image_search" :size="20" />
            </span>
            <div class="min-w-[14rem] flex-1 type-body-medium">
                <p class="text-on-surface">
                    {{
                        t(
                            'duplicates.unprinted.title',
                            { n: unprinted },
                            unprinted,
                        )
                    }}
                </p>
                <p class="type-body-small text-on-surface-variant">
                    {{ t('duplicates.unprinted.hint') }}
                </p>
            </div>
            <Button
                variant="tonal"
                :disabled="analysing"
                data-action="analyse"
                @click="analyse"
            >
                <Icon
                    :name="analysing ? 'progress_activity' : 'image_search'"
                    :class="{ 'animate-spin': analysing }"
                />
                {{
                    analysing
                        ? t('duplicates.unprinted.working')
                        : t('duplicates.unprinted.action')
                }}
            </Button>
        </div>

        <!-- Tiers -->
        <nav
            class="-mx-4 mt-5 mb-4 scrollbar-none flex gap-2 overflow-x-auto px-4 sm:mx-0 sm:flex-wrap sm:px-0"
            :aria-label="t('duplicates.tiers.label')"
            data-tiers
        >
            <Link
                v-for="item in tiers"
                :key="item.key"
                :href="url(item.key, 1)"
                class="flex h-9 shrink-0 items-center gap-2 rounded-full border px-4 type-label-large transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                :class="
                    tier === item.key
                        ? 'border-transparent bg-secondary-container text-on-secondary-container'
                        : 'border-outline-variant text-on-surface-variant hover:bg-on-surface/8 hover:text-on-surface'
                "
                :aria-current="tier === item.key ? 'page' : undefined"
                :data-tier="item.key"
            >
                <Icon :name="TIER_ICONS[item.key]" :size="18" />
                {{ t(`duplicates.tiers.${item.key}`) }}
                <span class="tabular-nums opacity-70">{{ item.groups }}</span>
            </Link>
        </nav>

        <p
            v-if="tier === 'similar' || tier === 'bursts'"
            class="mb-4 flex gap-2 type-body-small text-on-surface-variant"
            :data-notice="tier"
        >
            <Icon name="info" :size="16" class="mt-px shrink-0" />
            <span>{{
                tier === 'bursts'
                    ? t('duplicates.bursts.hint')
                    : t('duplicates.similarHint')
            }}</span>
        </p>

        <!-- Groups -->
        <div v-if="groups.length > 0" class="space-y-4">
            <section
                v-for="group in groups"
                :key="group.key"
                class="rounded-3xl bg-surface-container-low p-3 sm:p-4"
                :data-group="group.key"
            >
                <header
                    v-if="group.tier === 'bursts'"
                    class="mb-3 flex flex-wrap items-center gap-3 px-1"
                >
                    <div class="min-w-[12rem] flex-1">
                        <h2 class="type-title-medium text-on-surface">
                            {{
                                t(
                                    'duplicates.bursts.title',
                                    { n: group.copies },
                                    group.copies,
                                )
                            }}
                            <span
                                v-if="burstWhen(group)"
                                class="text-on-surface-variant tabular-nums"
                            >
                                · {{ burstWhen(group) }}
                            </span>
                        </h2>
                        <p class="type-body-small text-on-surface-variant">
                            <template v-if="burstFolder(group)"
                                >{{ burstFolder(group) }} ·
                            </template>
                            <span class="text-primary" data-group-frees>{{
                                t('duplicates.group.frees', {
                                    size: formatBytes(burstFrees(group)),
                                })
                            }}</span>
                        </p>
                    </div>
                    <Button
                        variant="tonal"
                        size="sm"
                        :disabled="busy"
                        data-action="clean-burst"
                        @click="cleanBurst(group)"
                    >
                        <Icon
                            :name="
                                burstResolution(group) ? 'check' : 'done_all'
                            "
                        />
                        {{ burstLabel(group) }}
                    </Button>
                </header>
                <header
                    v-else
                    class="mb-3 flex flex-wrap items-center gap-3 px-1"
                >
                    <div class="min-w-[12rem] flex-1">
                        <h2
                            class="truncate type-title-medium text-on-surface"
                            :title="groupTitle(group)"
                        >
                            {{ groupTitle(group) }}
                        </h2>
                        <p class="type-body-small text-on-surface-variant">
                            {{
                                t(
                                    'duplicates.group.copies',
                                    { n: group.copies },
                                    group.copies,
                                )
                            }}
                            <template v-if="group.size !== null">
                                ·
                                {{
                                    t('duplicates.group.eachSize', {
                                        size: formatBytes(group.size),
                                    })
                                }}
                            </template>
                            ·
                            <span class="text-primary" data-group-frees>{{
                                t('duplicates.group.frees', {
                                    size: formatBytes(group.reclaimable),
                                })
                            }}</span>
                        </p>
                    </div>
                    <Button
                        v-if="group.tier === 'similar'"
                        variant="text"
                        size="sm"
                        :disabled="busy"
                        :title="t('duplicates.group.keepAllHint')"
                        data-action="keep-all"
                        @click="keepAll(group)"
                    >
                        {{ t('duplicates.group.keepAll') }}
                    </Button>
                    <Button
                        v-if="group.suggested"
                        variant="tonal"
                        size="sm"
                        :disabled="busy"
                        data-action="keep-suggested"
                        @click="keepSuggested(group)"
                    >
                        <Icon name="check" />
                        {{ t('duplicates.group.keepSuggested') }}
                    </Button>
                </header>

                <!-- Bursts: a strip of shots, each one kept or let go -->
                <BurstStrip
                    v-if="group.tier === 'bursts'"
                    :shots="group.members"
                    :suggested="group.suggested"
                    :reasons="group.reasons"
                    :kept="keptIds(group)"
                    :busy="busy"
                    @toggle="(id) => toggleShot(group, id)"
                />

                <!-- Photos and videos: side by side, with a preview -->
                <ul
                    v-else-if="isVisual(group)"
                    class="grid gap-3 sm:grid-cols-2 lg:grid-cols-[repeat(auto-fill,minmax(220px,1fr))]"
                    data-layout="cards"
                >
                    <li
                        v-for="member in ordered(group)"
                        :key="member.id"
                        class="flex min-w-0 flex-col rounded-2xl bg-surface-container p-2"
                        :class="
                            isSuggested(group, member)
                                ? 'ring-2 ring-primary'
                                : ''
                        "
                        :data-member="member.id"
                        :data-suggested="
                            isSuggested(group, member) ? 'true' : undefined
                        "
                    >
                        <!-- Preview -->
                        <div
                            class="relative aspect-video overflow-hidden rounded-xl bg-surface-container-highest"
                        >
                            <img
                                v-if="
                                    member.thumb_url &&
                                    !brokenThumbs.has(member.id)
                                "
                                :src="member.thumb_url"
                                alt=""
                                class="size-full object-cover"
                                loading="lazy"
                                decoding="async"
                                @error="onThumbError(member.id)"
                            />
                            <div
                                v-else
                                class="flex size-full items-center justify-center"
                            >
                                <Icon
                                    :name="fileIcon(iconSource(member))"
                                    :size="48"
                                    :class="iconColor(iconSource(member))"
                                />
                            </div>
                            <span
                                v-if="isSuggested(group, member)"
                                class="absolute top-2 left-2 flex items-center gap-1 rounded-full bg-primary py-0.5 ps-1.5 pe-2.5 type-label-medium text-on-primary shadow-elevation-1"
                            >
                                <Icon name="star" fill :size="14" />
                                {{ t('duplicates.member.suggested') }}
                            </span>
                            <span
                                v-if="member.duration"
                                class="media-chip absolute right-2 bottom-2 pr-2 pl-1"
                            >
                                <Icon name="play_arrow" fill :size="14" />
                                {{ formatDuration(member.duration) }}
                            </span>
                        </div>

                        <!-- Details -->
                        <div class="min-w-0 flex-1 px-1.5 pt-2.5">
                            <p
                                class="truncate type-title-small text-on-surface"
                                :title="member.name"
                            >
                                {{ member.name }}
                            </p>
                            <Link
                                :href="locationUrl(member)"
                                class="block truncate type-body-small text-on-surface-variant hover:text-primary hover:underline"
                                :title="location(member)"
                            >
                                {{ location(member) }}
                            </Link>
                            <p
                                class="type-body-small text-on-surface-variant tabular-nums"
                            >
                                {{ facts(member) }}
                                <template v-if="member.modified_at">
                                    ·
                                    {{ formatDate(member.modified_at) }}
                                </template>
                            </p>

                            <DuplicateChips
                                class="mt-2"
                                :reasons="
                                    isSuggested(group, member)
                                        ? group.reasons
                                        : null
                                "
                                :notes="member.notes"
                                :shared="isShared(member)"
                                :shared-via="member.shared_via"
                                :quality="member.quality?.score ?? null"
                            />
                        </div>

                        <!-- Actions -->
                        <div class="mt-2 flex items-center gap-0.5 px-0.5">
                            <Button
                                v-if="!isSuggested(group, member)"
                                variant="outlined"
                                size="sm"
                                class="me-auto"
                                :disabled="busy"
                                :title="t('duplicates.member.keepHint')"
                                data-action="keep"
                                @click="keepThis(group, member)"
                            >
                                {{ t('duplicates.member.keep') }}
                            </Button>
                            <span v-else class="me-auto"></span>
                            <Button
                                v-if="member.download_url"
                                as="a"
                                :href="member.download_url"
                                variant="ghost"
                                size="icon-sm"
                                :title="t('duplicates.member.download')"
                                :aria-label="t('duplicates.member.download')"
                            >
                                <Icon name="download" :size="20" />
                            </Button>
                            <Button
                                variant="ghost"
                                size="icon-sm"
                                class="hover:text-error"
                                :disabled="busy"
                                :title="t('duplicates.member.trashOne')"
                                :aria-label="t('duplicates.member.trashOne')"
                                data-action="trash-one"
                                @click="trashOne(group, member)"
                            >
                                <Icon name="delete" :size="20" />
                            </Button>
                        </div>
                    </li>
                </ul>

                <!-- Documents and other files: one row each -->
                <ul
                    v-else
                    class="grid gap-1 rounded-2xl bg-surface-container p-1"
                    data-layout="rows"
                >
                    <li
                        v-for="member in ordered(group)"
                        :key="member.id"
                        class="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-xl p-2 sm:flex-nowrap"
                        :class="
                            isSuggested(group, member)
                                ? 'bg-surface-container-lowest ring-2 ring-primary ring-inset'
                                : ''
                        "
                        :data-member="member.id"
                        :data-suggested="
                            isSuggested(group, member) ? 'true' : undefined
                        "
                    >
                        <span
                            class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-surface-container-highest"
                            aria-hidden="true"
                        >
                            <Icon
                                :name="fileIcon(iconSource(member))"
                                :size="26"
                                :class="iconColor(iconSource(member))"
                            />
                        </span>
                        <div
                            class="grid min-w-0 flex-1 gap-0.5 max-sm:basis-[calc(100%-3.75rem)]"
                        >
                            <p class="flex min-w-0 items-center gap-2">
                                <span
                                    class="truncate type-title-small text-on-surface"
                                    :title="member.name"
                                >
                                    {{ member.name }}
                                </span>
                                <span
                                    v-if="isSuggested(group, member)"
                                    class="flex shrink-0 items-center gap-1 rounded-full bg-primary py-0.5 ps-1.5 pe-2.5 type-label-medium text-on-primary"
                                >
                                    <Icon name="star" fill :size="14" />
                                    {{ t('duplicates.member.suggested') }}
                                </span>
                            </p>
                            <p
                                class="flex min-w-0 flex-wrap gap-x-1 type-body-small text-on-surface-variant"
                            >
                                <Link
                                    :href="locationUrl(member)"
                                    class="truncate hover:text-primary hover:underline"
                                    :title="location(member)"
                                >
                                    {{ location(member) }}
                                </Link>
                                <span class="tabular-nums">
                                    · {{ facts(member) }}
                                    <template v-if="member.modified_at">
                                        ·
                                        {{ formatDate(member.modified_at) }}
                                    </template>
                                </span>
                            </p>
                            <DuplicateChips
                                class="mt-1"
                                :reasons="
                                    isSuggested(group, member)
                                        ? group.reasons
                                        : null
                                "
                                :notes="member.notes"
                                :shared="isShared(member)"
                                :shared-via="member.shared_via"
                            />
                        </div>
                        <div class="ms-auto flex shrink-0 items-center gap-0.5">
                            <Button
                                v-if="!isSuggested(group, member)"
                                variant="outlined"
                                size="sm"
                                class="me-1"
                                :disabled="busy"
                                :title="t('duplicates.member.keepHint')"
                                data-action="keep"
                                @click="keepThis(group, member)"
                            >
                                {{ t('duplicates.member.keep') }}
                            </Button>
                            <Button
                                v-if="member.download_url"
                                as="a"
                                :href="member.download_url"
                                variant="ghost"
                                size="icon-sm"
                                :title="t('duplicates.member.download')"
                                :aria-label="t('duplicates.member.download')"
                            >
                                <Icon name="download" :size="20" />
                            </Button>
                            <Button
                                variant="ghost"
                                size="icon-sm"
                                class="hover:text-error"
                                :disabled="busy"
                                :title="t('duplicates.member.trashOne')"
                                :aria-label="t('duplicates.member.trashOne')"
                                data-action="trash-one"
                                @click="trashOne(group, member)"
                            >
                                <Icon name="delete" :size="20" />
                            </Button>
                        </div>
                    </li>
                </ul>

                <p
                    v-if="group.copies > group.members.length"
                    class="mt-3 px-1 type-body-small text-on-surface-variant"
                >
                    {{
                        t('duplicates.group.more', {
                            shown: group.members.length,
                            total: group.copies,
                        })
                    }}
                </p>
            </section>
        </div>

        <!-- Empty -->
        <div
            v-else
            class="flex flex-col items-center justify-center rounded-3xl bg-surface-container-low p-10 text-center sm:p-16"
            data-empty="duplicates"
        >
            <div
                class="mb-4 flex size-16 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
            >
                <Icon :name="TIER_ICONS[tier]" :size="32" />
            </div>
            <h3 class="mb-2 type-title-large text-on-surface">
                {{ t('duplicates.empty.title') }}
            </h3>
            <p class="max-w-md type-body-medium text-on-surface-variant">
                {{ emptyHint }}
            </p>
        </div>

        <!-- Pages -->
        <nav
            v-if="pagination.lastPage > 1"
            class="mt-6 flex items-center justify-center gap-2"
            :aria-label="t('duplicates.pagination.label')"
        >
            <Button
                v-if="pagination.page > 1"
                as-child
                variant="ghost"
                size="icon"
            >
                <Link
                    :href="url(tier, pagination.page - 1)"
                    :title="t('duplicates.pagination.previous')"
                    :aria-label="t('duplicates.pagination.previous')"
                >
                    <Icon name="chevron_left" />
                </Link>
            </Button>
            <span class="type-label-large text-on-surface-variant">
                {{
                    t('duplicates.pagination.page', {
                        page: pagination.page,
                        last: pagination.lastPage,
                    })
                }}
            </span>
            <Button
                v-if="pagination.page < pagination.lastPage"
                as-child
                variant="ghost"
                size="icon"
            >
                <Link
                    :href="url(tier, pagination.page + 1)"
                    :title="t('duplicates.pagination.next')"
                    :aria-label="t('duplicates.pagination.next')"
                >
                    <Icon name="chevron_right" />
                </Link>
            </Button>
        </nav>

        <ConfirmDialog
            v-model:open="applyOpen"
            icon="auto_fix_high"
            :title="applyTexts.title"
            :description="applyTexts.message"
            :confirm-label="applyTexts.confirm"
            @confirm="applySuggestions"
        />

        <ConfirmDialog
            v-model:open="pendingOpen"
            destructive
            icon="delete"
            :busy="busy"
            :title="t('duplicates.confirm.title')"
            :description="confirmMessage"
            :confirm-label="t('duplicates.confirm.confirm')"
            @confirm="confirmPending"
        />
    </div>
</template>
