<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import {
    computed,
    nextTick,
    onMounted,
    onUnmounted,
    ref,
    shallowRef,
} from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import { useFileContext } from '@/components/files/context';
import FolderTree from '@/components/files/FolderTree.vue';
import type { TreeNode } from '@/components/files/treeContext';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import {
    dialogDescriptionClass,
    dialogOverlayClass,
    dialogTitleClass,
} from '@/components/ui/dialog/styles';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { chipClass } from '@/components/ui/select/styles';
import {
    announceCopy,
    announceMove,
    copyErrorText,
    copyItems,
    createFolder,
    moveItems,
    transferErrorText,
} from '@/composables/useFileTransfer';
import type {
    ConflictPolicy,
    CopySummary,
    FileConflictPolicy,
    MoveConflict,
    MoveSummary,
    TransferError,
} from '@/composables/useFileTransfer';
import { useFileUi } from '@/composables/useFileUi';
import { formatBytes, formatDateTime } from '@/composables/useFormat';
import { fileIcon, iconColor } from '@/lib/files';
import type { Breadcrumb, FileItem, SharedFolderInfo } from '@/lib/files';
import { cn } from '@/lib/utils';

/**
 * ui.open('move-copy', { ids, mode }): move (default) or copy ('copy')
 * items of the listing to another folder. Two steps: pick the destination
 * in the folder tree; then, only when names are already taken there,
 * decide per item (keep both, replace, merge, skip). Copying into the
 * folder the items are in makes duplicates ("name (2)").
 *
 * With `target` and `conflicts` (a drop onto a folder that found names
 * taken, see composables/useFileDrag.ts) the dialog opens on the second
 * step for that folder; Back still leads to the tree.
 */
const props = defineProps<{
    payload: {
        ids?: string[];
        mode?: 'move' | 'copy';
        target?: { id: string | null; name: string };
        conflicts?: MoveConflict[];
    };
}>();

const emit = defineEmits<{
    close: [];
}>();

const NAME = 'move-copy';

const { t } = useI18n();
const page = usePage();
const files = useFileContext();
const ui = useFileUi();

/** Fixed for the life of the dialog. */
const copying = props.payload.mode === 'copy';

// A snapshot: the dialog keeps working while the listing reloads under it.
const wanted = new Set(props.payload.ids ?? []);
const items = shallowRef<FileItem[]>(
    files.items.value.filter((item) => wanted.has(item.id)),
);
const ids = computed(() => items.value.map((item) => item.id));

const title = computed(() => {
    const prefix = copying ? 'copy' : 'transfer';

    return items.value.length === 1
        ? t(`${prefix}.titleOne`, { name: items.value[0].name })
        : t(`${prefix}.titleMany`, { n: items.value.length });
});

// ── Step 1: destination ─────────────────────────────────────────────────────
const tree = ref<InstanceType<typeof FolderTree>>();
const destination = shallowRef<TreeNode | null>(null);
const busy = ref(false);

/** Folders that are being moved or copied cannot receive themselves. */
const movedFolderIds = computed(() =>
    items.value.filter((item) => item.type === 'folder').map((item) => item.id),
);

/**
 * The folder all the items are in (null = root), undefined when they come
 * from several folders or the listing does not say.
 */
const currentParent = computed<string | null | undefined>(() => {
    if (files.isFilesView.value) {
        return files.folder.value?.id ?? null;
    }

    const parents = new Set<string | null>();

    for (const item of items.value) {
        if (item.parent_id === undefined) {
            return undefined;
        }

        parents.add(item.parent_id);
    }

    return parents.size === 1 ? [...parents][0] : undefined;
});

/**
 * A move inside a folder someone shared with the user: the tree starts at
 * that folder, items cannot leave it. A copy goes to the user's own files.
 */
const sharedRoot = computed<{ id: string; name: string } | null>(() => {
    const shared = page.props.shared as SharedFolderInfo | null | undefined;

    if (copying || !files.isFilesView.value || !shared?.root_id) {
        return null;
    }

    return { id: shared.root_id, name: shared.root_name };
});

/** Open the tree along the folder on screen. */
const expandPath = computed(() => {
    if (!files.isFilesView.value) {
        return [];
    }

    // A copy out of a shared folder: the user's tree has nothing of it.
    if (files.folder.value?.can && !sharedRoot.value) {
        return [];
    }

    const crumbs = (page.props.breadcrumbs ?? []) as Breadcrumb[];
    const ids = crumbs.flatMap((crumb) => (crumb.id ? [crumb.id] : []));

    // Below the shared folder, which is the top of the tree.
    return sharedRoot.value
        ? ids.slice(ids.indexOf(sharedRoot.value.id) + 1)
        : ids;
});

const alreadyThere = computed(
    () =>
        destination.value !== null &&
        currentParent.value !== undefined &&
        destination.value.id === currentParent.value,
);
/** A copy into the items' own folder is a duplicate: allowed. */
const canMove = computed(
    () =>
        destination.value !== null &&
        (copying || !alreadyThere.value) &&
        !busy.value,
);

// ── New folder inside the chosen destination ───────────────────────────────
const creating = ref(false);
const newName = ref('');
/** The Input component; its root element is the <input>. */
const newInputField = ref<{ $el: HTMLInputElement }>();

function focusNewInput() {
    newInputField.value?.$el.focus();
}
const createBusy = ref(false);

/** Where a new folder goes: the chosen folder, or the root. */
const createParent = computed<TreeNode | null>(
    () => destination.value ?? tree.value?.root ?? null,
);

async function startCreating() {
    creating.value = true;
    newName.value = '';
    await nextTick();
    focusNewInput();
}

function stopCreating() {
    creating.value = false;
    newName.value = '';
}

async function submitNewFolder() {
    const name = newName.value.trim();
    const parent = createParent.value;

    if (!name || !parent || createBusy.value) {
        return;
    }

    createBusy.value = true;

    const outcome = await createFolder(parent.id, name);

    createBusy.value = false;

    if (outcome.status === 'error') {
        toast.error(transferErrorText(outcome));
        focusNewInput();

        return;
    }

    stopCreating();
    await tree.value?.reveal(parent, outcome.id);

    // The folder may have been created in the folder on screen.
    if (files.isFilesView.value && parent.id === currentParent.value) {
        router.reload({ only: ['items'] });
    }
}

// ── Recent destinations and the chosen path ─────────────────────────────────
interface RecentFolder {
    id: string;
    name: string;
    /** The folders above it, below "My Files", outermost first. */
    path: { id: string; name: string }[];
}

const RECENT_KEY = 'tidebox.move.recent';
const RECENT_KEEP = 6;
const RECENT_SHOWN = 3;

function readRecents(): RecentFolder[] {
    try {
        const stored: unknown = JSON.parse(
            window.localStorage.getItem(RECENT_KEY) ?? '[]',
        );

        return Array.isArray(stored)
            ? stored.filter(
                  (entry): entry is RecentFolder =>
                      typeof entry?.id === 'string' &&
                      typeof entry?.name === 'string' &&
                      Array.isArray(entry?.path),
              )
            : [];
    } catch {
        return [];
    }
}

function writeRecents(list: RecentFolder[]): void {
    recents.value = list;

    try {
        window.localStorage.setItem(RECENT_KEY, JSON.stringify(list));
    } catch {
        // Private mode or a full storage: the list just is not kept.
    }
}

const recents = ref<RecentFolder[]>(readRecents());

/** Recent folders that can take these items (not inside a moved folder). */
const shownRecents = computed(() =>
    recents.value
        .filter(
            (recent) =>
                ![recent.id, ...recent.path.map((step) => step.id)].some((id) =>
                    movedFolderIds.value.includes(id),
                ),
        )
        .slice(0, RECENT_SHOWN),
);

function remember(target: TreeNode): void {
    if (target.id === null) {
        return;
    }

    const chain = tree.value?.pathOf(target) ?? [];

    // Only a folder seen in the tree has a known path.
    if (chain.length < 2 || chain[0].id !== null) {
        return;
    }

    const entry: RecentFolder = {
        id: target.id,
        name: target.name,
        path: chain
            .slice(1, -1)
            .map((node) => ({ id: node.id as string, name: node.name })),
    };

    writeRecents(
        [
            entry,
            ...recents.value.filter((recent) => recent.id !== entry.id),
        ].slice(0, RECENT_KEEP),
    );
}

async function pickRecent(recent: RecentFolder): Promise<void> {
    const opened = await tree.value?.openPath([
        ...recent.path.map((step) => step.id),
        recent.id,
    ]);

    if (!opened) {
        // Deleted, moved or renamed since: forget it.
        writeRecents(recents.value.filter((entry) => entry.id !== recent.id));
        toast.error(t('transfer.recentGone', { name: recent.name }));
    }
}

/** "My Files › … › Parent › Chosen" for the line above the buttons. */
const destinationPath = computed<string[]>(() => {
    const target = destination.value;

    if (!target) {
        return [];
    }

    const names = (tree.value?.pathOf(target) ?? [target]).map(
        (node) => node.name,
    );

    return names.length > 3 ? [names[0], '…', ...names.slice(-2)] : names;
});

// ── Step 2: names that are taken ────────────────────────────────────────────
const conflicts = shallowRef<MoveConflict[]>([]);
const choices = ref<Record<string, ConflictPolicy>>({});
/** Decisions of earlier rounds (a second round is rare: a race). */
const settled = ref<Record<string, ConflictPolicy>>({});
const nestedPolicy = ref<FileConflictPolicy>('keep_both');

/** Namespace of the texts that differ between moving and copying. */
const hintPrefix = copying ? 'copy' : 'transfer';

const FILE_OPTIONS: ConflictPolicy[] = ['replace', 'keep_both', 'skip'];
const FOLDER_OPTIONS: ConflictPolicy[] = ['merge', 'keep_both', 'skip'];
const MIXED_OPTIONS: ConflictPolicy[] = ['keep_both', 'skip'];
const NESTED_OPTIONS: FileConflictPolicy[] = ['keep_both', 'replace', 'skip'];

function optionsFor(conflict: MoveConflict): ConflictPolicy[] {
    if (conflict.type !== conflict.existing.type) {
        return MIXED_OPTIONS;
    }

    return conflict.type === 'folder' ? FOLDER_OPTIONS : FILE_OPTIONS;
}

const fileConflicts = computed(() =>
    conflicts.value.filter(
        (conflict) =>
            conflict.type === 'file' && conflict.existing.type === 'file',
    ),
);
const folderConflicts = computed(() =>
    conflicts.value.filter(
        (conflict) =>
            conflict.type === 'folder' && conflict.existing.type === 'folder',
    ),
);
const merging = computed(() => Object.values(choices.value).includes('merge'));
const replacing = computed(
    () =>
        Object.values(choices.value).includes('replace') ||
        (merging.value && nestedPolicy.value === 'replace'),
);

function applyToAll(list: MoveConflict[], policy: ConflictPolicy) {
    const next = { ...choices.value };

    for (const conflict of list) {
        next[conflict.id] = policy;
    }

    choices.value = next;
}

function allAre(list: MoveConflict[], policy: ConflictPolicy): boolean {
    return list.every((conflict) => choices.value[conflict.id] === policy);
}

/** Which side of a file clash was changed last: 'incoming', 'existing' or null. */
function newerSide(conflict: MoveConflict): 'incoming' | 'existing' | null {
    const incoming = conflict.modified_at
        ? Date.parse(conflict.modified_at)
        : NaN;
    const existing = conflict.existing.modified_at
        ? Date.parse(conflict.existing.modified_at)
        : NaN;

    if (
        Number.isNaN(incoming) ||
        Number.isNaN(existing) ||
        incoming === existing
    ) {
        return null;
    }

    return incoming > existing ? 'incoming' : 'existing';
}

/** The two sides of a file clash, for the side-by-side comparison. */
function sides(conflict: MoveConflict) {
    const newer = newerSide(conflict);

    return [
        {
            key: 'incoming' as const,
            label: t('transfer.compare.incoming'),
            size: conflict.size,
            date: conflict.modified_at,
            newer: newer === 'incoming',
        },
        {
            key: 'existing' as const,
            label: t('transfer.compare.existing'),
            size: conflict.existing.size,
            date: conflict.existing.modified_at,
            newer: newer === 'existing',
        },
    ];
}

function conflictIcon(conflict: MoveConflict): string {
    return fileIcon({
        type: conflict.type,
        name: conflict.name,
        mime_type: null,
        is_image: false,
    });
}

function conflictColor(conflict: MoveConflict): string {
    return iconColor({
        type: conflict.type,
        name: conflict.name,
        mime_type: null,
        is_image: false,
    });
}

// Opened by a drop that found names taken: start on the second step.
if (
    props.payload.target &&
    Array.isArray(props.payload.conflicts) &&
    props.payload.conflicts.length
) {
    const target = props.payload.target;

    destination.value = {
        id: target.id,
        name: target.id === null ? t('files.myFiles') : target.name,
        hasChildren: false,
        hasShare: false,
        children: null,
        expanded: false,
        loading: false,
        failed: false,
    };
    conflicts.value = props.payload.conflicts.filter((conflict) =>
        wanted.has(conflict.id),
    );
    choices.value = Object.fromEntries(
        conflicts.value.map((conflict) => [conflict.id, 'keep_both']),
    );
}

function backToTree() {
    conflicts.value = [];
    choices.value = {};
    settled.value = {};
}

// ── Move ────────────────────────────────────────────────────────────────────
/** Clear the selection, reload the listing, then close. */
function done() {
    files.selection.clear();

    // Reload first, close afterwards: the dialog owns a history entry, and
    // going back while a visit is on its way would fight over the URL.
    router.reload({
        only: ['items', 'storage'],
        onFinish: () => {
            busy.value = false;
            emit('close');
        },
    });
}

function finish(summary: MoveSummary) {
    announceMove(summary);
    done();
}

function finishCopy(summary: CopySummary) {
    announceCopy(summary);
    done();
}

/** The copy went to a background job: say so and close. */
function finishQueued() {
    toast.info(t('copy.queued'));
    files.selection.clear();
    busy.value = false;
    emit('close');
}

function errorText(outcome: TransferError): string {
    return copying ? copyErrorText(outcome) : transferErrorText(outcome);
}

async function submit() {
    const target = destination.value;

    if (!target || busy.value || !ids.value.length) {
        return;
    }

    busy.value = true;

    const resolutions = { ...settled.value, ...choices.value };
    const options = {
        onConflict: 'fail' as const,
        onFileConflict: nestedPolicy.value,
        resolutions,
    };

    let outcome:
        | { status: 'conflict'; conflicts: MoveConflict[] }
        | TransferError;

    if (copying) {
        const copied = await copyItems(ids.value, target.id, options);

        if (copied.status === 'done' || copied.status === 'queued') {
            remember(target);
        }

        if (copied.status === 'done') {
            finishCopy(copied.summary);

            return;
        }

        if (copied.status === 'queued') {
            finishQueued();

            return;
        }

        outcome = copied;
    } else {
        const moved = await moveItems(ids.value, target.id, options);

        if (moved.status === 'done') {
            remember(target);
            finish(moved.summary);

            return;
        }

        outcome = moved;
    }

    busy.value = false;

    if (outcome.status === 'conflict') {
        // Nothing was moved or copied. Ask, with the safe choice preselected.
        settled.value = resolutions;
        conflicts.value = outcome.conflicts;
        choices.value = Object.fromEntries(
            outcome.conflicts.map((conflict) => [conflict.id, 'keep_both']),
        );

        return;
    }

    toast.error(errorText(outcome));

    // The listing or the tree is out of date: an item or the destination
    // is gone. Show the current state.
    if (outcome.code === 'source_invalid') {
        router.reload({
            only: ['items', 'storage'],
            onFinish: () => emit('close'),
        });
    } else if (outcome.code === 'parent_invalid') {
        destination.value = null;
        backToTree();
    }
}

// Closing in the middle of a request would leave the listing stale.
onMounted(() => {
    if (!items.value.length) {
        // Reopened from the browser history after the items left.
        void ui.close({ force: true });

        return;
    }

    ui.setCloseGuard(() => !busy.value, NAME);
});

onUnmounted(() => {
    ui.setCloseGuard(null, NAME);
});
</script>

<!-- Visually the shared dialog (components/ui/dialog), built inline like
     ShareConfirmModal: the overlays of the files view track each other
     through data-overlay and the page's own Escape handling, so this cannot
     be a portalled reka dialog. Full screen on a phone (Material's
     full-screen dialog), a basic dialog from sm up. -->
<template>
    <div v-if="!items.length" hidden></div>
    <div
        v-else
        :class="
            cn(
                dialogOverlayClass,
                'z-210 flex items-center justify-center sm:p-4',
            )
        "
        :data-overlay="NAME"
        @click.self="emit('close')"
    >
        <div
            class="flex h-full w-full flex-col bg-surface-container-high text-on-surface sm:h-[min(42rem,100%)] sm:max-w-[35rem] sm:rounded-dialog sm:shadow-elevation-3"
            role="dialog"
            aria-modal="true"
            :aria-label="title"
        >
            <!-- Header -->
            <div
                class="flex shrink-0 items-center gap-3 px-4 pt-5 pb-4 sm:px-6 sm:pt-6"
            >
                <span
                    class="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-secondary-container text-on-secondary-container"
                >
                    <Icon
                        :name="copying ? 'file_copy' : 'drive_file_move'"
                        :size="22"
                    />
                </span>
                <div class="min-w-0 flex-1">
                    <h2
                        :class="
                            cn(dialogTitleClass, 'line-clamp-2 break-words')
                        "
                    >
                        {{ title }}
                    </h2>
                    <p
                        :class="
                            cn(
                                dialogDescriptionClass,
                                'line-clamp-2 break-words',
                            )
                        "
                    >
                        {{
                            conflicts.length
                                ? t(
                                      'transfer.conflictsSubtitle',
                                      { name: destination?.name ?? '' },
                                      conflicts.length,
                                  )
                                : t('transfer.chooseDestination')
                        }}
                    </p>
                </div>
                <Button
                    variant="ghost"
                    size="icon"
                    class="shrink-0"
                    :title="t('common.close')"
                    :aria-label="t('common.close')"
                    data-action="close"
                    @click="emit('close')"
                >
                    <Icon name="close" :size="22" />
                </Button>
            </div>

            <!-- Step 2: names that are taken -->
            <div
                v-if="conflicts.length"
                class="flex min-h-0 flex-1 flex-col"
                data-move-step="conflicts"
            >
                <div
                    class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-4 pb-4 sm:px-6"
                    data-move-conflicts
                >
                    <!-- One choice for all -->
                    <div
                        v-if="conflicts.length > 1"
                        class="mb-4 space-y-3 rounded-3xl bg-surface-container-highest px-4 py-3"
                    >
                        <div
                            v-if="fileConflicts.length > 1"
                            class="flex flex-wrap items-center gap-2"
                        >
                            <span
                                class="me-auto type-title-small text-on-surface"
                                >{{
                                    t('transfer.allFiles', {
                                        n: fileConflicts.length,
                                    })
                                }}</span
                            >
                            <button
                                v-for="policy in FILE_OPTIONS"
                                :key="policy"
                                type="button"
                                :class="
                                    chipClass(allAre(fileConflicts, policy))
                                "
                                :aria-pressed="allAre(fileConflicts, policy)"
                                :data-all-files="policy"
                                @click="applyToAll(fileConflicts, policy)"
                            >
                                <Icon
                                    v-if="allAre(fileConflicts, policy)"
                                    name="check"
                                    :size="18"
                                />
                                {{ t(`transfer.policy.${policy}`) }}
                            </button>
                        </div>
                        <div
                            v-if="folderConflicts.length > 1"
                            class="flex flex-wrap items-center gap-2"
                        >
                            <span
                                class="me-auto type-title-small text-on-surface"
                                >{{
                                    t('transfer.allFolders', {
                                        n: folderConflicts.length,
                                    })
                                }}</span
                            >
                            <button
                                v-for="policy in FOLDER_OPTIONS"
                                :key="policy"
                                type="button"
                                :class="
                                    chipClass(allAre(folderConflicts, policy))
                                "
                                :aria-pressed="allAre(folderConflicts, policy)"
                                :data-all-folders="policy"
                                @click="applyToAll(folderConflicts, policy)"
                            >
                                <Icon
                                    v-if="allAre(folderConflicts, policy)"
                                    name="check"
                                    :size="18"
                                />
                                {{ t(`transfer.policy.${policy}`) }}
                            </button>
                        </div>
                        <div
                            v-if="
                                fileConflicts.length < 2 &&
                                folderConflicts.length < 2
                            "
                            class="flex flex-wrap items-center gap-2"
                        >
                            <span
                                class="me-auto type-title-small text-on-surface"
                                >{{
                                    t('transfer.allItems', {
                                        n: conflicts.length,
                                    })
                                }}</span
                            >
                            <button
                                v-for="policy in MIXED_OPTIONS"
                                :key="policy"
                                type="button"
                                :class="chipClass(allAre(conflicts, policy))"
                                :aria-pressed="allAre(conflicts, policy)"
                                :data-all-items="policy"
                                @click="applyToAll(conflicts, policy)"
                            >
                                <Icon
                                    v-if="allAre(conflicts, policy)"
                                    name="check"
                                    :size="18"
                                />
                                {{ t(`transfer.policy.${policy}`) }}
                            </button>
                        </div>
                    </div>

                    <!-- One card per name -->
                    <ul class="space-y-3">
                        <li
                            v-for="conflict in conflicts"
                            :key="conflict.id"
                            class="rounded-3xl bg-surface-container-low p-4"
                            :data-conflict="conflict.id"
                        >
                            <div class="flex items-center gap-3">
                                <Icon
                                    :name="conflictIcon(conflict)"
                                    :size="22"
                                    class="shrink-0"
                                    :class="conflictColor(conflict)"
                                />
                                <p
                                    class="min-w-0 flex-1 type-title-small break-words text-on-surface"
                                >
                                    {{ conflict.name }}
                                </p>
                            </div>

                            <p
                                v-if="conflict.type !== conflict.existing.type"
                                class="mt-1 ps-[34px] type-body-small text-on-surface-variant"
                            >
                                {{
                                    conflict.existing.type === 'folder'
                                        ? t('transfer.folderInTheWay')
                                        : t('transfer.fileInTheWay')
                                }}
                            </p>
                            <div
                                v-else-if="conflict.type === 'file'"
                                class="mt-3 grid grid-cols-2 gap-2"
                                data-compare
                            >
                                <div
                                    v-for="side in sides(conflict)"
                                    :key="side.key"
                                    class="min-w-0 rounded-2xl bg-surface-container px-3 py-2"
                                    :data-side="side.key"
                                >
                                    <p
                                        class="flex flex-wrap items-center gap-x-1.5 type-label-medium"
                                        :class="
                                            side.newer
                                                ? 'text-primary'
                                                : 'text-on-surface-variant'
                                        "
                                    >
                                        {{ side.label }}
                                        <span
                                            v-if="side.newer"
                                            class="type-label-small"
                                            data-newer
                                            >·
                                            {{
                                                t('transfer.compare.newer')
                                            }}</span
                                        >
                                    </p>
                                    <p class="type-body-medium text-on-surface">
                                        {{
                                            side.size === null
                                                ? '—'
                                                : formatBytes(side.size)
                                        }}
                                    </p>
                                    <p
                                        class="truncate type-body-small text-on-surface-variant"
                                    >
                                        {{ formatDateTime(side.date) }}
                                    </p>
                                </div>
                            </div>
                            <p
                                v-else
                                class="mt-1 ps-[34px] type-body-small text-on-surface-variant"
                            >
                                {{ t('transfer.folderExists') }}
                            </p>

                            <!-- Segmented button: one choice per name -->
                            <div
                                class="mt-3 flex flex-col overflow-hidden rounded-3xl border border-outline sm:flex-row sm:rounded-full"
                                role="radiogroup"
                                :aria-label="conflict.name"
                            >
                                <button
                                    v-for="policy in optionsFor(conflict)"
                                    :key="policy"
                                    type="button"
                                    role="radio"
                                    class="flex min-h-10 min-w-0 flex-1 items-center justify-center gap-1.5 px-3 py-1.5 text-center type-label-large transition-colors not-last:border-b not-last:border-outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary sm:flex-auto sm:px-3 sm:whitespace-nowrap sm:not-last:border-e sm:not-last:border-b-0"
                                    :class="
                                        choices[conflict.id] === policy
                                            ? 'bg-secondary-container text-on-secondary-container'
                                            : 'text-on-surface hover:bg-on-surface/8'
                                    "
                                    :aria-checked="
                                        choices[conflict.id] === policy
                                    "
                                    :data-policy="policy"
                                    @click="choices[conflict.id] = policy"
                                >
                                    <Icon
                                        v-if="choices[conflict.id] === policy"
                                        name="check"
                                        :size="18"
                                        class="shrink-0"
                                    />
                                    <span class="min-w-0">{{
                                        t(`transfer.policy.${policy}`)
                                    }}</span>
                                </button>
                            </div>
                        </li>
                    </ul>

                    <!-- Files inside merged folders -->
                    <div v-if="merging" class="mt-4 space-y-2">
                        <Label for="move-nested-policy">
                            {{ t('transfer.nestedFiles') }}
                        </Label>
                        <Select v-model="nestedPolicy">
                            <SelectTrigger
                                id="move-nested-policy"
                                class="w-full"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem
                                    v-for="policy in NESTED_OPTIONS"
                                    :key="policy"
                                    :value="policy"
                                >
                                    {{ t(`transfer.policy.${policy}`) }}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                    </div>

                    <!-- What the choices mean -->
                    <ul
                        class="mt-4 space-y-1 type-body-small text-on-surface-variant"
                    >
                        <li>{{ t(`${hintPrefix}.hint.keep_both`) }}</li>
                        <li v-if="replacing">
                            {{ t(`${hintPrefix}.hint.replace`) }}
                        </li>
                        <li v-if="merging">
                            {{ t(`${hintPrefix}.hint.merge`) }}
                        </li>
                    </ul>
                </div>

                <div
                    class="flex shrink-0 flex-wrap items-center justify-end gap-2 px-4 pt-2 pb-5 sm:px-6 sm:pb-6"
                >
                    <Button
                        variant="text"
                        :disabled="busy"
                        data-action="conflicts-back"
                        @click="backToTree"
                    >
                        {{ t('common.back') }}
                    </Button>
                    <Button
                        :disabled="busy"
                        data-action="conflicts-continue"
                        @click="submit"
                    >
                        <Icon
                            v-if="busy"
                            name="progress_activity"
                            :size="18"
                            class="animate-spin"
                        />
                        {{ t('transfer.continue') }}
                    </Button>
                </div>
            </div>

            <!-- Step 1: destination. Hidden, not removed, during step 2, so
                 the tree is as the user left it when they come back. -->
            <div
                v-show="!conflicts.length"
                class="flex min-h-0 flex-1 flex-col"
                data-move-step="destination"
            >
                <!-- Folders used last -->
                <div
                    v-if="shownRecents.length && !sharedRoot"
                    class="flex shrink-0 flex-wrap items-center gap-2 px-4 pb-3 sm:px-6"
                    data-move-recent
                >
                    <span class="type-label-large text-on-surface-variant">{{
                        t('transfer.recent')
                    }}</span>
                    <button
                        v-for="recent in shownRecents"
                        :key="recent.id"
                        type="button"
                        :class="
                            cn(
                                chipClass(destination?.id === recent.id),
                                'max-w-48',
                            )
                        "
                        :aria-pressed="destination?.id === recent.id"
                        :title="
                            [
                                t('files.myFiles'),
                                ...recent.path.map((step) => step.name),
                                recent.name,
                            ].join(' › ')
                        "
                        :data-recent-folder="recent.id"
                        @click="pickRecent(recent)"
                    >
                        <Icon
                            :name="
                                destination?.id === recent.id
                                    ? 'check'
                                    : 'folder'
                            "
                            :size="18"
                        />
                        <span class="truncate">{{ recent.name }}</span>
                    </button>
                </div>

                <div
                    class="mx-4 min-h-0 flex-1 overflow-y-auto overscroll-contain rounded-3xl bg-surface-container-low p-2 sm:mx-6"
                >
                    <FolderTree
                        ref="tree"
                        v-model:selected="destination"
                        :disabled-ids="movedFolderIds"
                        :marked-id="currentParent"
                        :expand-path="expandPath"
                        :root-folder="sharedRoot"
                        :disabled-label="
                            copying ? t('copy.beingCopied') : undefined
                        "
                    />
                </div>

                <!-- Notices about the chosen folder -->
                <p
                    v-if="alreadyThere"
                    class="mx-4 mt-3 flex shrink-0 items-start gap-2 rounded-2xl bg-surface-container px-4 py-3 type-body-small text-on-surface-variant sm:mx-6"
                    role="status"
                    :data-duplicate-notice="copying ? '' : undefined"
                >
                    <Icon name="info" :size="18" class="shrink-0" />
                    <span>{{
                        copying
                            ? t('copy.duplicateNotice', items.length)
                            : t('transfer.alreadyThere', items.length)
                    }}</span>
                </p>
                <p
                    v-else-if="destination?.hasShare"
                    class="mx-4 mt-3 flex shrink-0 items-start gap-2 rounded-2xl bg-primary-container px-4 py-3 type-body-small text-on-primary-container sm:mx-6"
                    role="status"
                    data-shared-notice
                >
                    <Icon name="link" :size="18" class="shrink-0" />
                    <span>{{
                        t(`${hintPrefix}.sharedNotice`, {
                            name: destination.name,
                        })
                    }}</span>
                </p>

                <!-- New folder -->
                <form
                    v-if="creating"
                    class="mx-4 mt-3 flex shrink-0 flex-wrap items-center gap-2 sm:mx-6"
                    data-move-new-folder
                    @submit.prevent="submitNewFolder"
                    @keydown.esc.stop.prevent="stopCreating"
                >
                    <Input
                        ref="newInputField"
                        v-model="newName"
                        type="text"
                        maxlength="255"
                        :placeholder="
                            t('transfer.newFolderIn', {
                                name: createParent?.name ?? '',
                            })
                        "
                        :aria-label="
                            t('transfer.newFolderIn', {
                                name: createParent?.name ?? '',
                            })
                        "
                        class="min-w-40 flex-1"
                    />
                    <div class="flex gap-2">
                        <Button
                            type="button"
                            variant="text"
                            @click="stopCreating"
                        >
                            {{ t('common.cancel') }}
                        </Button>
                        <Button
                            type="submit"
                            variant="tonal"
                            :disabled="!newName.trim() || createBusy"
                        >
                            {{ t('common.create') }}
                        </Button>
                    </div>
                </form>

                <!-- Where the items will go -->
                <p
                    class="flex shrink-0 items-center gap-1.5 px-4 pt-3 type-body-medium sm:px-6"
                    data-move-destination
                >
                    <Icon
                        name="subdirectory_arrow_right"
                        :size="18"
                        class="shrink-0 text-on-surface-variant"
                    />
                    <span
                        v-if="destinationPath.length"
                        class="flex min-w-0 items-center gap-1"
                    >
                        <template
                            v-for="(step, index) in destinationPath"
                            :key="index"
                        >
                            <span
                                v-if="index"
                                class="shrink-0 text-on-surface-variant"
                                aria-hidden="true"
                                >›</span
                            >
                            <span
                                class="truncate"
                                :class="
                                    index === destinationPath.length - 1
                                        ? 'font-medium text-primary'
                                        : 'text-on-surface-variant'
                                "
                                >{{ step }}</span
                            >
                        </template>
                    </span>
                    <span v-else class="text-on-surface-variant">{{
                        t('transfer.noDestination')
                    }}</span>
                </p>
                <p
                    v-if="files.isFilesView.value"
                    class="hidden shrink-0 items-start gap-2 px-4 pt-2 type-body-small text-on-surface-variant sm:px-6 pointer-fine:flex"
                    data-drag-hint
                >
                    <Icon name="drag_pan" :size="16" class="mt-px shrink-0" />
                    <span>{{ t('transfer.drag.hint') }}</span>
                </p>

                <div
                    class="flex shrink-0 flex-wrap items-center justify-end gap-2 px-4 pt-3 pb-5 sm:px-6 sm:pb-6"
                >
                    <Button
                        variant="text"
                        class="-ms-3 me-auto"
                        :disabled="creating || busy || !createParent"
                        data-action="move-new-folder"
                        @click="startCreating"
                    >
                        <Icon name="create_new_folder" :size="18" />
                        {{ t('files.newFolder') }}
                    </Button>
                    <Button variant="text" @click="emit('close')">
                        {{ t('common.cancel') }}
                    </Button>
                    <Button
                        :disabled="!canMove"
                        data-action="move-here"
                        @click="submit"
                    >
                        <Icon
                            v-if="busy"
                            name="progress_activity"
                            :size="18"
                            class="animate-spin"
                        />
                        {{
                            copying
                                ? t('copy.copyHere')
                                : t('transfer.moveHere')
                        }}
                    </Button>
                </div>
            </div>
        </div>
    </div>
</template>
