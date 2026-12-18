<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, provide, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import type { ResolvedAction } from '@/components/files/context';
import Icon from '@/components/Icon.vue';
import PreviewBody from '@/components/preview/PreviewBody.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { closeGuardKey } from '@/composables/useFileUi';
import type { CloseGuard } from '@/composables/useFileUi';
import { isEditableText, previewKind, TEXT_MAX } from '@/lib/fileKinds';
import {
    canDo,
    downloadUrl,
    fileExtension,
    fileIcon,
    iconColor,
    previewImageUrl,
    sizeLabel,
    streamUrl,
} from '@/lib/files';
import type { FileItem } from '@/lib/files';

/**
 * The full-screen viewer around a previewed file of the owner: a top bar
 * (back, name, size and position, star, share, Download, a menu with the
 * other actions), the content, and previous / next at its sides (under it
 * on a phone).
 *
 * It only asks: `close`, `previous` and `next` are requests, and whoever
 * renders it decides (after the close guard) and passes the new `file`.
 * Escape and the browser Back button are handled by the overlay stack
 * (useFileUi), which owns the order in which stacked dialogs close.
 *
 * Close guard hook: a viewer inside calls useCloseGuard()(guard) to be asked
 * before the file goes away (Close, Escape, Back, previous / next), and
 * useCloseGuard()(null) to stop being asked. The shell forwards it with the
 * `guard` event.
 */
const props = withDefaults(
    defineProps<{
        file: FileItem;
        /** Position of the file among the listing's files, from 0. */
        index: number;
        total: number;
        /** Registered actions with placement 'preview'. */
        actions?: ResolvedAction[];
        /** False while another dialog is in front: keys are ignored. */
        active?: boolean;
        /** Open the file ready for editing (when a viewer supports it). */
        edit?: boolean;
        maxTextBytes?: number;
    }>(),
    { actions: () => [], active: true, edit: false, maxTextBytes: undefined },
);

const emit = defineEmits<{
    close: [];
    previous: [];
    next: [];
    guard: [guard: CloseGuard | null];
}>();

const { t } = useI18n();

const dialog = ref<HTMLElement | null>(null);
const hasPrevious = computed(() => props.index > 0);
const hasNext = computed(
    () => props.index >= 0 && props.index < props.total - 1,
);
const stepping = computed(() => props.total > 1 && props.index >= 0);

/** Shown as buttons in the bar; every other action is in the menu. */
const BAR_ACTIONS = ['star', 'share'];
const barActions = computed(() =>
    props.actions.filter((action) => BAR_ACTIONS.includes(action.key)),
);
const menuActions = computed(() =>
    props.actions.filter((action) => !BAR_ACTIONS.includes(action.key)),
);
const extension = computed(() => {
    const ext = fileExtension(props.file.name);

    return ext.length > 0 && ext.length <= 5 ? ext : '';
});

const page = usePage();

// A file someone shared "Can view" only opens read-only.
const editable = computed(
    () =>
        canDo(props.file, 'edit') &&
        isEditableText(
            props.file.name,
            props.file.mime_type,
            props.file.size_raw,
        ),
);

// Everything the owner can edit can also be opened: text loads up to the
// editor's limit here (read-only previews elsewhere stop at TEXT_MAX).
const textLimit = computed(
    () =>
        props.maxTextBytes ??
        (page.props as { limits?: { editorMaxBytes?: number } }).limits
            ?.editorMaxBytes ??
        TEXT_MAX,
);

function bareTag(etag: string | null | undefined): string {
    return (etag ?? '').replace(/^W\//, '').replace(/"/g, '');
}

// Images are shown from their mid-size rendition when the server has made
// one (large photos), with the content version in the URL. Everything else
// streams the original, made unique per content so no cache serves old bytes
// (after a version restore, for example).
const freshUrl = computed(() => {
    if (
        previewKind(
            props.file.name,
            props.file.mime_type,
            props.file.size_raw,
        ) === 'image'
    ) {
        return previewImageUrl(props.file);
    }

    const url = streamUrl(props.file);
    const tag = bareTag(props.file.etag);

    return tag ? `${url}?v=${encodeURIComponent(tag)}` : url;
});

// The editor must not be reloaded under the owner's hands. A new URL means
// a new viewer (PreviewBody keys on it), so:
//  - while the editor has unsaved changes the URL stays what it was, even
//    when the listing learns of a newer version (a save then meets the
//    conflict dialog instead of the text being thrown away);
//  - content the editor saved itself keeps the URL the editor was opened
//    with: the editor already holds those bytes. That covers the listing
//    as it was when the save went out (still naming the old version until
//    it is reloaded) and every version the editor stored.
const editorDirty = ref(false);
const ownSave = ref<{
    fileId: string;
    /** The version the editor stored last. */
    latest: string;
    /** Versions shown with `url`: `latest` and the stale listing's one. */
    tags: ReadonlySet<string>;
    url: string;
} | null>(null);
let shownUrl = '';

const contentUrl = computed(() => {
    let url = freshUrl.value;

    if (
        ownSave.value &&
        ownSave.value.fileId === props.file.id &&
        ownSave.value.tags.has(bareTag(props.file.etag))
    ) {
        url = ownSave.value.url;
    }

    if (editorDirty.value && shownUrl !== '') {
        url = shownUrl;
    }

    shownUrl = url;

    return url;
});

function onSaved(saved: FileItem) {
    if (saved.id !== props.file.id) {
        return;
    }

    ownSave.value = {
        fileId: saved.id,
        latest: bareTag(saved.etag),
        tags: new Set([bareTag(props.file.etag), bareTag(saved.etag)]),
        url: contentUrl.value,
    };

    // The listing (size, date, version) and the storage figure follow.
    router.reload({ only: ['items', 'storage'] });
}

// Once the listing names the saved version, the one before it is just an
// old version again (a version restore may bring it back: then it loads).
watch(
    () => bareTag(props.file.etag),
    (tag) => {
        const own = ownSave.value;

        if (own && tag === own.latest && own.tags.size > 1) {
            ownSave.value = { ...own, tags: new Set([tag]) };
        }
    },
);

function onDirty(value: boolean) {
    editorDirty.value = value;
}

provide(closeGuardKey, (guard) => emit('guard', guard));

// A guard belongs to the file it was set for.
watch(
    () => props.file.id,
    () => {
        emit('guard', null);
        editorDirty.value = false;
        ownSave.value = null;
    },
);

function isTyping(target: EventTarget | null): boolean {
    return (
        target instanceof HTMLElement &&
        (target.isContentEditable ||
            ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))
    );
}

/**
 * A media element with native controls seeks with the arrow keys while it
 * has the focus (the audio player): those keys are not previous / next.
 */
function isMedia(target: EventTarget | null): boolean {
    return (
        target instanceof HTMLMediaElement ||
        (target instanceof Element && target.closest('audio, video') !== null)
    );
}

function onKeydown(event: KeyboardEvent) {
    if (
        !props.active ||
        event.defaultPrevented ||
        event.isComposing ||
        event.altKey ||
        event.ctrlKey ||
        event.metaKey ||
        event.shiftKey ||
        isTyping(event.target) ||
        isMedia(event.target)
    ) {
        return;
    }

    if (event.key === 'ArrowLeft' && hasPrevious.value) {
        event.preventDefault();
        emit('previous');
    } else if (event.key === 'ArrowRight' && hasNext.value) {
        event.preventDefault();
        emit('next');
    }
}

onMounted(() => {
    document.addEventListener('keydown', onKeydown);
    // Keys reach the page (and not a control behind the dialog).
    dialog.value?.focus({ preventScroll: true });
});

onUnmounted(() => document.removeEventListener('keydown', onKeydown));
</script>

<template>
    <div
        ref="dialog"
        class="fixed inset-0 z-200 flex animate-in flex-col bg-surface-container duration-(--cs-duration-medium2) ease-spatial-fast fade-in-0 outline-none"
        data-overlay="preview"
        role="dialog"
        aria-modal="true"
        :aria-label="file.name"
        tabindex="-1"
        :data-file-id="file.id"
    >
        <!-- Top bar: back, name, the main actions, the rest in a menu -->
        <header
            class="flex shrink-0 items-center gap-1 px-2 py-2 sm:gap-2 sm:px-4"
        >
            <Button
                variant="ghost"
                size="icon"
                :title="t('common.close')"
                :aria-label="t('common.close')"
                data-action="close"
                @click="emit('close')"
            >
                <Icon name="arrow_back" :size="22" />
            </Button>
            <div
                class="hidden size-10 shrink-0 items-center justify-center rounded-xl bg-surface-container-highest sm:flex"
            >
                <Icon
                    :name="fileIcon(file)"
                    fill
                    :size="22"
                    :class="iconColor(file)"
                />
            </div>
            <div class="min-w-0 flex-1 ps-1">
                <p
                    class="flex min-w-0 items-center gap-1.5 type-title-medium text-on-surface"
                    :title="file.name"
                    data-preview-name
                >
                    <span class="truncate">{{ file.name }}</span>
                    <span
                        v-if="editorDirty"
                        class="size-2 shrink-0 rounded-full bg-primary"
                        :title="t('editor.unsavedChanges')"
                        :aria-label="t('editor.unsavedChanges')"
                        role="img"
                        data-preview-dirty
                    ></span>
                </p>
                <p class="truncate type-body-small text-on-surface-variant">
                    <template v-if="extension"
                        >{{ extension.toUpperCase() }} ·
                    </template>
                    {{ sizeLabel(file) }}
                    <template v-if="total > 1 && index >= 0">
                        ·
                        <span class="tabular-nums" data-preview-counter>{{
                            t('preview.counter', { i: index + 1, n: total })
                        }}</span>
                    </template>
                </p>
            </div>

            <!-- Registered actions shown in the bar (star, share) -->
            <template v-for="action in barActions" :key="action.key">
                <Button
                    :as="action.href ? 'a' : 'button'"
                    :href="action.href ?? undefined"
                    variant="ghost"
                    size="icon"
                    :class="action.danger ? 'text-error' : ''"
                    :title="action.label"
                    :aria-label="action.label"
                    :data-action="action.key"
                    @click="action.href ? undefined : action.run()"
                >
                    <Icon
                        :name="action.icon"
                        :fill="action.iconFill"
                        :size="22"
                    />
                </Button>
            </template>

            <Button
                as="a"
                :href="downloadUrl(file)"
                variant="tonal"
                class="max-sm:size-10 max-sm:rounded-[1.25rem] max-sm:px-0 max-sm:ps-0"
                :title="t('common.download')"
                :aria-label="t('common.download')"
                data-action="download"
            >
                <Icon name="download" :size="20" />
                <span class="max-sm:sr-only">{{ t('common.download') }}</span>
            </Button>

            <DropdownMenu v-if="menuActions.length > 0">
                <DropdownMenuTrigger as-child>
                    <Button
                        variant="ghost"
                        size="icon"
                        :title="t('preview.more')"
                        :aria-label="t('preview.more')"
                        data-action="preview-menu"
                    >
                        <Icon name="more_vert" :size="22" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" class="z-230 min-w-56">
                    <template v-for="action in menuActions" :key="action.key">
                        <DropdownMenuItem v-if="action.href" as-child>
                            <a :href="action.href" :data-action="action.key">
                                <Icon
                                    :name="action.icon"
                                    :fill="action.iconFill"
                                    :size="20"
                                />
                                {{ action.label }}
                            </a>
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            v-else
                            :variant="action.danger ? 'destructive' : 'default'"
                            :data-action="action.key"
                            @select="action.run()"
                        >
                            <Icon
                                :name="action.icon"
                                :fill="action.iconFill"
                                :size="20"
                            />
                            {{ action.label }}
                        </DropdownMenuItem>
                    </template>
                </DropdownMenuContent>
            </DropdownMenu>
        </header>

        <!-- Content, with previous / next at its sides from sm up -->
        <div
            class="flex min-h-0 flex-1 items-stretch"
            :class="stepping ? '' : 'sm:px-4'"
        >
            <div
                v-if="stepping"
                class="hidden w-18 shrink-0 items-center justify-center sm:flex"
            >
                <Button
                    variant="tonal"
                    size="icon-lg"
                    :disabled="!hasPrevious"
                    :title="t('preview.previous')"
                    :aria-label="t('preview.previous')"
                    data-action="previous"
                    @click="emit('previous')"
                >
                    <Icon name="chevron_left" :size="26" />
                </Button>
            </div>

            <!-- `edit`, the save and state URLs, the etag and the two
                 listeners are not PreviewBody props: they travel on to the
                 viewer, like any extra attribute. -->
            <div
                class="min-h-0 min-w-0 flex-1 overflow-hidden bg-surface-container-lowest sm:mb-4 sm:rounded-3xl"
            >
                <!-- Addressed by the content's etag as well, so a restored
                     version or a new upload is loaded at once instead of
                     what the viewer (or the browser's cache) still holds. -->
                <PreviewBody
                    :key="file.id"
                    :name="file.name"
                    :mime="file.mime_type"
                    :size="file.size_raw"
                    :src="contentUrl"
                    :download-url="downloadUrl(file)"
                    :editable="editable"
                    :max-text-bytes="textLimit"
                    :edit="edit"
                    :save-url="editable ? `/files/${file.id}/content` : null"
                    :state-url="`/files/${file.id}/content/state`"
                    :etag="file.etag ?? null"
                    @saved="onSaved"
                    @dirty="onDirty"
                />
            </div>

            <div
                v-if="stepping"
                class="hidden w-18 shrink-0 items-center justify-center sm:flex"
            >
                <Button
                    variant="tonal"
                    size="icon-lg"
                    :disabled="!hasNext"
                    :title="t('preview.next')"
                    :aria-label="t('preview.next')"
                    data-action="next"
                    @click="emit('next')"
                >
                    <Icon name="chevron_right" :size="26" />
                </Button>
            </div>
        </div>

        <!-- Phone: previous / next under the content -->
        <div
            v-if="stepping"
            class="flex shrink-0 items-center justify-center gap-6 py-2 sm:hidden"
        >
            <Button
                variant="ghost"
                size="icon"
                :disabled="!hasPrevious"
                :title="t('preview.previous')"
                :aria-label="t('preview.previous')"
                data-action="previous-phone"
                @click="emit('previous')"
            >
                <Icon name="chevron_left" :size="24" />
            </Button>
            <span
                class="min-w-14 text-center type-label-large text-on-surface-variant tabular-nums"
            >
                {{ t('preview.counter', { i: index + 1, n: total }) }}
            </span>
            <Button
                variant="ghost"
                size="icon"
                :disabled="!hasNext"
                :title="t('preview.next')"
                :aria-label="t('preview.next')"
                data-action="next-phone"
                @click="emit('next')"
            >
                <Icon name="chevron_right" :size="24" />
            </Button>
        </div>
    </div>
</template>
