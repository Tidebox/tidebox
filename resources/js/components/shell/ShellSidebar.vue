<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { useEventListener, useMediaQuery } from '@vueuse/core';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import { index as backups } from '@/actions/App/Http/Controllers/Settings/BackupsController';
import AvatarDialog from '@/components/account/AvatarDialog.vue';
import UserAvatar from '@/components/account/UserAvatar.vue';
import FolderGlyph from '@/components/files/FolderGlyph.vue';
import Icon from '@/components/Icon.vue';
import StorageIndicator from '@/components/shell/StorageIndicator.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuSub,
    DropdownMenuSubContent,
    DropdownMenuSubTrigger,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useUpload } from '@/composables/useUpload';
import {
    sourcesFromPicker,
    supportsFolderPicker,
    withoutOsJunk,
} from '@/lib/dropEntries';
import {
    NEW_FILE_EVENT,
    NEW_FOLDER_EVENT,
    OPEN_AVATAR_EVENT,
} from '@/shell/events';
import { isNavEntryActive, shellNavEntries } from '@/shell/navigation';
import type { QuickAccessFolder } from '@/types/shared';

/** Open state of the off-canvas sidebar; ignored from `lg` up. */
const open = defineModel<boolean>('open', { required: true });

const { t } = useI18n();
const page = usePage();

// ── Navigation ───────────────────────────────────────────────────────────────
// A folder reached through a share (its trail starts at "Shared with me")
// belongs to "Shared with me", not to Files.
const navUrl = computed(() => {
    const crumbs = page.props.breadcrumbs as { href?: string }[] | undefined;

    return crumbs?.[0]?.href === '/shared' ? '/shared' : page.url;
});

const entries = computed(() =>
    shellNavEntries.map((entry) => ({
        ...entry,
        active: isNavEntryActive(entry, navUrl.value),
    })),
);

type NavItem = (typeof entries.value)[number];

// ── Layout of the entries ────────────────────────────────────────────────────
// Without starred folders the entries come in labelled groups; with them the
// four main entries stay on top, the folders follow as "Quick access" and
// Trash, Duplicates and Settings become a row of icons at the bottom.
// Entries of other packages (shell/nav) join the main group.
const quickAccess = computed(
    () => (page.props.quickAccess as QuickAccessFolder[] | undefined) ?? [],
);
const hasQuickAccess = computed(() => quickAccess.value.length > 0);

/** Names that more than one quick-access folder has: they show their parent. */
const repeatedNames = computed(() => {
    const seen = new Set<string>();
    const repeated = new Set<string>();

    for (const folder of quickAccess.value) {
        (seen.has(folder.name) ? repeated : seen).add(folder.name);
    }

    return repeated;
});

function quickAccessHint(folder: QuickAccessFolder): string | null {
    return repeatedNames.value.has(folder.name)
        ? (folder.parent ?? t('files.myFiles'))
        : null;
}

const KNOWN = new Set([
    'files',
    'recent',
    'starred',
    'photos',
    'sharing',
    'duplicates',
    'trash',
    'settings',
]);

function pick(keys: string[]): NavItem[] {
    return keys
        .map((key) => entries.value.find((entry) => entry.key === key))
        .filter((entry): entry is NavItem => entry !== undefined);
}

const extras = computed(() =>
    entries.value.filter((entry) => !KNOWN.has(entry.key)),
);

const sections = computed<
    { key: string; titleKey?: string; entries: NavItem[] }[]
>(() =>
    hasQuickAccess.value
        ? [
              {
                  key: 'main',
                  entries: [
                      ...pick(['files', 'recent', 'photos', 'sharing']),
                      ...extras.value,
                  ],
              },
          ]
        : [
              {
                  key: 'main',
                  entries: [
                      ...pick(['files', 'recent', 'starred']),
                      ...extras.value,
                  ],
              },
              {
                  key: 'collections',
                  titleKey: 'shell.sidebar.collections',
                  entries: pick(['photos', 'sharing']),
              },
              {
                  key: 'cleanup',
                  titleKey: 'shell.sidebar.cleanup',
                  entries: pick(['duplicates', 'trash']),
              },
          ],
);

const footerIcons = computed(() =>
    hasQuickAccess.value ? pick(['trash', 'duplicates']) : [],
);
// Settings is the gear of the account row, in both layouts.
const settingsEntry = computed(() => pick(['settings'])[0] ?? null);

// ── Account ──────────────────────────────────────────────────────────────────
const user = computed(() => page.props.auth?.user);
const avatarOpen = ref(false);

useEventListener(window, OPEN_AVATAR_EVENT, () => {
    close();
    avatarOpen.value = true;
});

function logout(): void {
    router.post('/logout');
}
const starredActive = computed(() => pick(['starred'])[0]?.active ?? false);

// ── Backup warning ───────────────────────────────────────────────────────────
// Shared by the server for the owner only: null, 'failed' or 'stale'.
const backupAlert = computed(() => {
    const value = page.props.backupAlert;

    return value === 'failed' || value === 'stale' ? value : null;
});

// ── Off-canvas behaviour (below lg) ──────────────────────────────────────────
// Same breakpoint as the `lg:` classes in the template.
const isDesktop = useMediaQuery('(min-width: 64rem)');
// Closed and off screen: keep it out of the tab order and the a11y tree.
const hidden = computed(() => !isDesktop.value && !open.value);

const sidebar = useTemplateRef<HTMLElement>('sidebar');

function close(): void {
    open.value = false;
}

watch(() => page.url, close);
watch(isDesktop, close);

// Opening moves the keyboard into the panel; Escape closes it and hands the
// focus back to the button that opened it.
watch(open, async (isOpen) => {
    if (!isOpen || isDesktop.value) {
        return;
    }

    await nextTick();
    sidebar.value
        ?.querySelector<HTMLElement>('nav a')
        ?.focus({ preventScroll: true });
});

useEventListener(document, 'keydown', (event: KeyboardEvent) => {
    if (event.key !== 'Escape' || !open.value || isDesktop.value) {
        return;
    }

    close();
    document
        .querySelector<HTMLElement>('[aria-controls="shell-sidebar"]')
        ?.focus();
});

// ── Upload ───────────────────────────────────────────────────────────────────
// Files go into the application's upload queue (its panel shows them).
const uploads = useUpload();

// Fixed for the life of the page: it depends on the browser only. Most
// phones have no folder picker; plain Upload still works there.
const folderPickerSupported = supportsFolderPicker();

// Nothing can be added on "Shared with me" (no folder of its own) nor in a
// folder someone shared without "Can edit": "+ New" says so instead of
// sending files somewhere the user did not mean.
const newBlocked = computed<'shared' | 'view-only' | null>(() => {
    if (/^\/shared(\/|\?|$)/i.test(page.url)) {
        return 'shared';
    }

    const folder = page.props.folder as
        | { can?: { edit?: boolean } | null }
        | null
        | undefined;

    return folder?.can?.edit === false ? 'view-only' : null;
});

// Uploads go to the folder on screen, or to the root from any other page.
const parentId = computed(() => {
    const match = page.url.match(/^\/files\/([0-9a-f-]{36})/i);

    return match ? match[1].toLowerCase() : null;
});

// "+ New" offers a new folder only on a folder listing (not search,
// starred or recent): the files page opens its dialog on this event.
const onFolderListing = computed(() =>
    /^\/files(\/[0-9a-f-]{36})?(\?|$)/i.test(page.url),
);

const fileInput = ref<HTMLInputElement>();
const folderInput = ref<HTMLInputElement>();

function newFolder(): void {
    close();
    window.dispatchEvent(new CustomEvent(NEW_FOLDER_EVENT));
}

const NEW_FILES = [
    { kind: 'text', icon: 'description', labelKey: 'editor.new.textFile' },
    { kind: 'markdown', icon: 'article', labelKey: 'editor.new.markdownFile' },
] as const;

function newFile(kind: (typeof NEW_FILES)[number]['kind']): void {
    close();
    window.dispatchEvent(new CustomEvent(NEW_FILE_EVENT, { detail: kind }));
}

function handleUpload(event: Event): void {
    const input = event.target as HTMLInputElement;
    const files = Array.from(input.files ?? []);

    // Clear right away so choosing the same file again fires `change`.
    input.value = '';

    if (files.length) {
        uploads.enqueue(files, parentId.value);
    }
}

/**
 * A folder chosen with the folder picker: every file comes with its path
 * inside the chosen folder ("Holiday/day 1/a.jpg"), which is recreated
 * under the target. Empty folders are not reported by the browser (only a
 * drag-and-drop keeps them). OS junk files (.DS_Store, Thumbs.db,
 * desktop.ini) are skipped with a notice, as in the toolbar button.
 */
function handleFolderUpload(event: Event): void {
    const input = event.target as HTMLInputElement;
    const files = Array.from(input.files ?? []);

    input.value = '';

    // Read now: the user may open another folder while files are queued.
    const target = parentId.value;

    if (!files.length) {
        toast.info(t('folderUpload.pickedEmpty'));

        return;
    }

    const { kept, skipped } = withoutOsJunk(sourcesFromPicker(files));

    if (skipped > 0) {
        toast.info(t('folderUpload.junkSkipped', skipped));
    }

    if (!kept.length) {
        toast.info(t('folderUpload.pickedEmpty'));

        return;
    }

    uploads.enqueue(kept, target);
}

const navLink =
    'flex h-11 items-center gap-3 rounded-full px-4 type-label-large transition-colors duration-(--cs-duration-short3) focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none';
const navActive = 'bg-secondary-container text-on-secondary-container';
const navIdle =
    'text-on-surface-variant hover:bg-on-surface/8 hover:text-on-surface';
</script>

<template>
    <!-- Backdrop of the off-canvas sidebar -->
    <div
        v-if="open"
        class="fixed inset-0 z-40 bg-scrim-modal lg:hidden"
        aria-hidden="true"
        data-shell="sidebar-backdrop"
        @click="close"
    ></div>

    <!-- From lg up a floating card on the shell's frame, like the details
         card on the other side of the listing; below lg an off-canvas
         sheet. -->
    <aside
        id="shell-sidebar"
        ref="sidebar"
        class="fixed top-0 left-0 z-50 flex h-dvh w-68 max-w-[85vw] shrink-0 flex-col rounded-e-3xl bg-surface-container-low pt-[env(safe-area-inset-top)] pb-[env(safe-area-inset-bottom)] transition-transform duration-(--cs-duration-medium2) ease-emphasized-decelerate max-lg:pl-[env(safe-area-inset-left)] lg:static lg:my-3 lg:ms-3 lg:h-auto lg:w-64 lg:max-w-none lg:translate-x-0 lg:rounded-3xl lg:pt-0 lg:pb-0"
        :class="open ? 'translate-x-0' : '-translate-x-full'"
        :aria-label="t('shell.sidebar.label')"
        :inert="hidden"
    >
        <!-- Brand -->
        <Link
            href="/files"
            class="mx-3 mt-3 flex items-center gap-3 rounded-2xl px-3 py-3 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
            :aria-label="t('shell.brand.home')"
            @click="close"
        >
            <!-- The app icon (resources/brand/icon.svg), as installed. -->
            <img
                src="/favicon.svg"
                alt=""
                width="32"
                height="32"
                class="size-8 shrink-0"
                aria-hidden="true"
                draggable="false"
            />
            <span class="type-title-large text-on-surface">Tidebox</span>
        </Link>

        <!-- "+ New": upload files or a folder, or a new folder here -->
        <div class="px-4 pt-2 pb-4">
            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <Button
                        size="lg"
                        class="w-full justify-start gap-3 rounded-2xl ps-5"
                        data-shell="new"
                    >
                        <Icon name="add" :size="22" />
                        {{ t('files.new') }}
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start" class="w-60">
                    <p
                        v-if="newBlocked"
                        class="flex gap-2 px-3 py-2 type-body-small text-on-surface-variant"
                        data-shell="new-blocked"
                    >
                        <Icon name="info" :size="18" class="shrink-0" />
                        {{
                            newBlocked === 'shared'
                                ? t('sharedWithMe.newHintList')
                                : t('sharedWithMe.newHintViewOnly')
                        }}
                    </p>
                    <template v-else-if="onFolderListing">
                        <DropdownMenuItem
                            data-shell="new-folder"
                            @select="newFolder"
                        >
                            <Icon name="create_new_folder" :size="20" />
                            {{ t('files.newFolder') }}
                        </DropdownMenuItem>
                        <DropdownMenuSub>
                            <DropdownMenuSubTrigger data-shell="new-file">
                                <Icon name="note_add" :size="20" />
                                {{ t('editor.new.menu') }}
                            </DropdownMenuSubTrigger>
                            <DropdownMenuSubContent class="min-w-52">
                                <DropdownMenuItem
                                    v-for="entry in NEW_FILES"
                                    :key="entry.kind"
                                    :data-new-file="entry.kind"
                                    @select="newFile(entry.kind)"
                                >
                                    <Icon :name="entry.icon" :size="20" />
                                    {{ t(entry.labelKey) }}
                                </DropdownMenuItem>
                            </DropdownMenuSubContent>
                        </DropdownMenuSub>
                        <DropdownMenuSeparator />
                    </template>
                    <template v-if="!newBlocked">
                        <DropdownMenuItem
                            data-shell="upload"
                            @select="fileInput?.click()"
                        >
                            <Icon name="upload_file" :size="20" />
                            {{ t('shell.upload.button') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            v-if="folderPickerSupported"
                            data-shell="upload-folder"
                            @select="folderInput?.click()"
                        >
                            <Icon name="drive_folder_upload" :size="20" />
                            {{ t('upload.folderButton') }}
                        </DropdownMenuItem>
                    </template>
                </DropdownMenuContent>
            </DropdownMenu>
            <input
                ref="fileInput"
                type="file"
                multiple
                class="sr-only"
                tabindex="-1"
                aria-hidden="true"
                @change="handleUpload"
            />
            <input
                v-if="folderPickerSupported"
                ref="folderInput"
                type="file"
                multiple
                webkitdirectory
                class="sr-only"
                tabindex="-1"
                aria-hidden="true"
                @change="handleFolderUpload"
            />
        </div>

        <!-- Navigation, from resources/js/shell/nav/*.ts -->
        <nav
            class="flex-1 overflow-y-auto px-3 py-1"
            :aria-label="t('nav.primary')"
        >
            <template v-for="section in sections" :key="section.key">
                <p
                    v-if="section.titleKey && section.entries.length"
                    class="px-4 pt-4 pb-1 type-label-medium text-on-surface-variant"
                >
                    {{ t(section.titleKey) }}
                </p>
                <Link
                    v-for="entry in section.entries"
                    :key="entry.key"
                    :href="entry.href"
                    :class="[navLink, entry.active ? navActive : navIdle]"
                    :aria-current="entry.active ? 'page' : undefined"
                    :data-nav="entry.key"
                    @click="close"
                >
                    <Icon :name="entry.icon" :fill="entry.active" :size="22" />
                    <span class="min-w-0 truncate">{{
                        t(entry.labelKey)
                    }}</span>
                </Link>
            </template>

            <!-- Quick access: the starred folders -->
            <template v-if="hasQuickAccess">
                <div class="flex items-center ps-4 pe-1 pt-4 pb-1">
                    <p class="flex-1 type-label-medium text-on-surface-variant">
                        {{ t('shell.sidebar.quickAccess') }}
                    </p>
                    <Link
                        href="/starred"
                        class="flex size-8 items-center justify-center rounded-full transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                        :class="
                            starredActive
                                ? 'bg-secondary-container text-on-secondary-container'
                                : 'text-on-surface-variant hover:bg-on-surface/8'
                        "
                        :title="t('shell.sidebar.allStarred')"
                        :aria-label="t('shell.sidebar.allStarred')"
                        :aria-current="starredActive ? 'page' : undefined"
                        data-nav="starred"
                        @click="close"
                    >
                        <Icon name="star" :fill="starredActive" :size="18" />
                    </Link>
                </div>
                <Link
                    v-for="folder in quickAccess"
                    :key="folder.id"
                    :href="`/files/${folder.id}`"
                    :class="[
                        navLink,
                        parentId === folder.id ? navActive : navIdle,
                    ]"
                    :aria-current="parentId === folder.id ? 'page' : undefined"
                    :title="folder.name"
                    data-quick-access
                    @click="close"
                >
                    <FolderGlyph
                        :color="folder.color"
                        :icon="folder.icon"
                        :size="22"
                    />
                    <span class="min-w-0 truncate">{{ folder.name }}</span>
                    <span
                        v-if="quickAccessHint(folder)"
                        class="ms-auto max-w-24 shrink-0 truncate type-label-small text-on-surface-variant"
                    >
                        {{ quickAccessHint(folder) }}
                    </span>
                </Link>
            </template>
        </nav>

        <!-- Storage (with the backup warning), then the account -->
        <div class="p-3">
            <div class="rounded-2xl bg-surface-container px-4 py-3">
                <Link
                    v-if="backupAlert"
                    :href="backups()"
                    class="-mx-2 mb-2 flex items-center gap-2 rounded-xl px-2 py-1.5 type-label-large transition-colors hover:bg-on-surface/8 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                    :class="
                        backupAlert === 'failed'
                            ? 'text-error'
                            : 'text-tertiary'
                    "
                    role="status"
                    data-shell="backup-alert"
                    :data-alert="backupAlert"
                    @click="close"
                >
                    <Icon
                        :name="backupAlert === 'failed' ? 'error' : 'schedule'"
                        :size="18"
                        class="shrink-0"
                    />
                    <span class="min-w-0 truncate">
                        {{
                            backupAlert === 'failed'
                                ? t('backup.alert.chipFailed')
                                : t('backup.alert.chipStale')
                        }}
                    </span>
                    <Icon
                        name="chevron_right"
                        :size="18"
                        class="ml-auto shrink-0"
                    />
                </Link>
                <StorageIndicator />
            </div>

            <div
                v-if="footerIcons.length"
                class="mt-2 flex items-center justify-around"
            >
                <Link
                    v-for="entry in footerIcons"
                    :key="entry.key"
                    :href="entry.href"
                    class="flex size-11 items-center justify-center rounded-full transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                    :class="
                        entry.active
                            ? 'bg-secondary-container text-on-secondary-container'
                            : 'text-on-surface-variant hover:bg-on-surface/8 hover:text-on-surface'
                    "
                    :title="t(entry.labelKey)"
                    :aria-label="t(entry.labelKey)"
                    :aria-current="entry.active ? 'page' : undefined"
                    :data-nav="entry.key"
                    @click="close"
                >
                    <Icon :name="entry.icon" :fill="entry.active" :size="22" />
                </Link>
            </div>

            <!-- Account: avatar and name open the account menu; the gear
                 is Settings. -->
            <div class="mt-2 flex items-center gap-1">
                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <button
                            type="button"
                            class="flex h-12 min-w-0 flex-1 items-center gap-3 rounded-full ps-1.5 pe-3 text-start transition-colors hover:bg-on-surface/8 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none data-[state=open]:bg-on-surface/8"
                            :aria-label="t('shell.account.menu')"
                            data-shell="account"
                        >
                            <UserAvatar :size="36" />
                            <span
                                class="min-w-0 flex-1 truncate type-label-large text-on-surface"
                                >{{ user?.name }}</span
                            >
                            <Icon
                                name="unfold_more"
                                :size="18"
                                class="shrink-0 text-on-surface-variant"
                            />
                        </button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        side="top"
                        align="start"
                        :side-offset="8"
                        class="w-64"
                    >
                        <DropdownMenuLabel class="flex items-center gap-3 py-2">
                            <UserAvatar :size="40" />
                            <span class="min-w-0">
                                <span
                                    class="block truncate type-title-small text-on-surface"
                                    >{{ user?.name }}</span
                                >
                                <span
                                    class="block truncate type-body-small font-normal text-on-surface-variant"
                                    >{{ user?.email }}</span
                                >
                            </span>
                        </DropdownMenuLabel>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            data-shell="change-avatar"
                            @select="avatarOpen = true"
                        >
                            <Icon name="face" :size="20" />
                            {{ t('shell.account.changeAvatar') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem as-child>
                            <Link
                                href="/settings/profile"
                                data-shell="settings"
                                @click="close"
                            >
                                <Icon name="manage_accounts" :size="20" />
                                {{ t('shell.account.settings') }}
                            </Link>
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            variant="destructive"
                            data-shell="logout"
                            @select="logout"
                        >
                            <Icon name="logout" :size="20" />
                            {{ t('shell.account.logout') }}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>

                <Link
                    v-if="settingsEntry"
                    :href="settingsEntry.href"
                    class="flex size-11 shrink-0 items-center justify-center rounded-full transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                    :class="
                        settingsEntry.active
                            ? 'bg-secondary-container text-on-secondary-container'
                            : 'text-on-surface-variant hover:bg-on-surface/8 hover:text-on-surface'
                    "
                    :title="t(settingsEntry.labelKey)"
                    :aria-label="t(settingsEntry.labelKey)"
                    :aria-current="settingsEntry.active ? 'page' : undefined"
                    :data-nav="settingsEntry.key"
                    @click="close"
                >
                    <Icon
                        :name="settingsEntry.icon"
                        :fill="settingsEntry.active"
                        :size="22"
                    />
                </Link>
            </div>
        </div>

        <AvatarDialog v-model:open="avatarOpen" />
    </aside>
</template>
