<script setup lang="ts">
import {
    computed,
    defineAsyncComponent,
    defineComponent,
    h,
    ref,
    watch,
} from 'vue';
import type { Component } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import TextViewer from '@/components/preview/TextViewer.vue';
import VideoPlayer from '@/components/preview/VideoPlayer.vue';
import { formatBytes } from '@/composables/useFormat';
import {
    isDelimitedText,
    previewKind,
    previewLimit,
    TEXT_MAX,
} from '@/lib/fileKinds';
import type { PreviewKind } from '@/lib/fileKinds';

/**
 * The content area of a preview: picks the viewer for a file and draws the
 * states they share (no preview, too large, failed). It knows nothing about
 * the modal around it, so the public share page can use it as it is.
 *
 * Image, video, audio and PDF are streamed by the browser from `src`. The
 * other kinds are loaded into memory by a viewer component from VIEWERS,
 * which receives { name, mime, size, src, editable, maxBytes } plus any
 * extra attribute given to PreviewBody, and emits `too-large` and `error`.
 *
 * The document viewers (Word, spreadsheets, and PDF.js for browsers that
 * have no PDF viewer of their own) are async components: their libraries
 * are downloaded only when such a file is opened. Markdown is rendered by
 * the text viewer.
 */
defineOptions({ inheritAttrs: false });

const props = withDefaults(
    defineProps<{
        name: string;
        mime?: string | null;
        /** Size in bytes when known. */
        size?: number | null;
        /** URL the content is read from (inline, same origin). */
        src: string;
        /** The viewer may offer editing (owner only). */
        editable?: boolean;
        /** Largest text file loaded; the owner's editor passes its own. */
        maxTextBytes?: number;
        /** Download link for the fallback states; none hides the button. */
        downloadUrl?: string | null;
    }>(),
    {
        mime: null,
        size: null,
        editable: false,
        maxTextBytes: TEXT_MAX,
        downloadUrl: null,
    },
);

const { t } = useI18n();

/**
 * Stands in for a viewer whose code could not be downloaded (offline, a
 * deploy replaced the chunk): reports the error like a viewer would, so
 * the failed state offers Retry and Download.
 */
const ChunkFailed = defineComponent({
    emits: ['error'],
    mounted() {
        this.$emit('error');
    },
    render: () => null,
});

/** Shown while a viewer's own code is downloaded (slow connections). */
const ViewerLoading = defineComponent({
    render: () =>
        h(
            'div',
            {
                class: 'flex h-full items-center justify-center',
                role: 'status',
            },
            h(Icon, {
                name: 'progress_activity',
                size: 40,
                class: 'animate-spin text-primary',
            }),
        ),
});

function lazyViewer(loader: () => Promise<{ default: Component }>) {
    return defineAsyncComponent({
        loader: () => loader().catch(() => ({ default: ChunkFailed })),
        loadingComponent: ViewerLoading,
        delay: 150,
    });
}

const DocxViewer = lazyViewer(() => import('./DocxViewer.vue'));
const SheetViewer = lazyViewer(() => import('./SheetViewer.vue'));
const PdfViewer = lazyViewer(() => import('./PdfViewer.vue'));

// Viewers that need the whole file.
const VIEWERS: Partial<Record<PreviewKind, Component>> = {
    text: TextViewer,
    docx: DocxViewer,
    sheet: SheetViewer,
};

const STREAMED: PreviewKind[] = ['image', 'video', 'audio', 'pdf'];

const kind = computed<PreviewKind>(() => {
    const detected = previewKind(props.name, props.mime, props.size);

    if (VIEWERS[detected] || STREAMED.includes(detected)) {
        return detected;
    }

    // No viewer for this kind (yet): CSV and TSV are still readable text.
    return isDelimitedText(props.name) && VIEWERS.text ? 'text' : 'none';
});

const viewer = computed(() => VIEWERS[kind.value] ?? null);
const limit = computed(() => previewLimit(kind.value, props.maxTextBytes));

/** The viewer found out while loading that the file is over the limit. */
const overflow = ref(false);
const failed = ref(false);
const imageLoaded = ref(false);
/** Bumped by Retry to mount the viewer or media element again. */
const attempt = ref(0);

watch(
    () => [props.src, props.name, props.size],
    () => {
        overflow.value = false;
        failed.value = false;
        imageLoaded.value = false;
    },
);

const tooLarge = computed(
    () =>
        overflow.value ||
        (limit.value !== null &&
            typeof props.size === 'number' &&
            props.size > limit.value),
);

/**
 * Chrome on Android (the installed app included) and some embedded
 * browsers have no PDF viewer: an iframe there would only start a
 * download, so PDF.js draws the pages instead. Setting the local storage
 * key `cloudspace.pdfjs` to "1" forces PDF.js on any browser (to try it on
 * a desktop).
 */
function readPdfInline(): boolean {
    if (typeof navigator === 'undefined') {
        return true;
    }

    try {
        if (window.localStorage.getItem('cloudspace.pdfjs') === '1') {
            return false;
        }
    } catch {
        // Storage blocked: the browser decides.
    }

    return navigator.pdfViewerEnabled !== false;
}

const pdfInline = readPdfInline();

type Notice = {
    state: 'none' | 'too-large' | 'error';
    icon: string;
    title: string;
    hint: string;
};

/** The fallback shown instead of a viewer, null when one is shown. */
const notice = computed<Notice | null>(() => {
    if (kind.value === 'none') {
        return {
            state: 'none',
            icon: 'draft',
            title: t('files.previewUnavailable'),
            hint: t('files.previewUnavailableHint'),
        };
    }

    // Decided from the known size alone: nothing is requested.
    if (tooLarge.value) {
        return {
            state: 'too-large',
            icon: 'description',
            title: t('viewer.tooLarge'),
            hint: t('viewer.tooLargeHint', {
                max: formatBytes(limit.value ?? props.maxTextBytes),
            }),
        };
    }

    if (failed.value) {
        return {
            state: 'error',
            icon: 'error',
            title: t('viewer.loadFailed'),
            hint: t('viewer.loadFailedHint'),
        };
    }

    return null;
});

function retry() {
    failed.value = false;
    imageLoaded.value = false;
    attempt.value++;
}
</script>

<template>
    <div
        class="relative h-full min-h-0 overflow-hidden"
        :data-preview-kind="kind"
        :data-preview-state="notice?.state ?? 'ready'"
    >
        <!-- No preview / too large / failed -->
        <div
            v-if="notice"
            class="flex h-full flex-col items-center justify-center gap-5 overflow-auto p-8 text-center"
        >
            <div
                class="flex h-20 w-20 items-center justify-center rounded-2xl bg-surface-container-high"
            >
                <Icon
                    :name="notice.icon"
                    :size="40"
                    class="text-on-surface-variant"
                />
            </div>
            <div>
                <p class="text-[16px] font-semibold text-on-surface">
                    {{ notice.title }}
                </p>
                <p class="mt-1 text-[13px] text-on-surface-variant">
                    {{ notice.hint }}
                </p>
            </div>
            <div class="flex flex-wrap items-center justify-center gap-2">
                <button
                    v-if="notice.state === 'error'"
                    type="button"
                    class="flex items-center gap-2 rounded-xl border border-outline-variant px-5 py-2.5 text-[14px] font-medium text-on-surface transition-colors hover:bg-surface-container-low"
                    data-action="retry"
                    @click="retry"
                >
                    <Icon name="refresh" :size="18" />
                    {{ t('viewer.retry') }}
                </button>
                <a
                    v-if="notice.state === 'error' && kind === 'pdf'"
                    :href="src"
                    target="_blank"
                    rel="noopener"
                    class="flex items-center gap-2 rounded-xl border border-outline-variant px-5 py-2.5 text-[14px] font-medium text-on-surface transition-colors hover:bg-surface-container-low"
                    data-action="open-in-tab"
                >
                    <Icon name="open_in_new" :size="18" />
                    {{ t('viewer.openInNewTab') }}
                </a>
                <a
                    v-if="downloadUrl"
                    :href="downloadUrl"
                    class="flex items-center gap-2 rounded-xl bg-primary px-6 py-2.5 text-[14px] font-medium text-on-primary shadow transition-opacity hover:opacity-90"
                    data-action="download"
                >
                    <Icon name="download" :size="18" />
                    {{ t('files.downloadFile') }}
                </a>
            </div>
        </div>

        <!-- Image -->
        <div
            v-else-if="kind === 'image'"
            class="relative flex h-full items-center justify-center overflow-auto bg-[#0d0d1a] p-2 sm:p-6"
        >
            <Icon
                v-if="!imageLoaded"
                name="progress_activity"
                :size="36"
                class="absolute animate-spin text-white/60"
            />
            <img
                :key="attempt"
                :src="src"
                :alt="name"
                class="relative max-h-full max-w-full rounded-lg object-contain shadow-lg"
                @load="imageLoaded = true"
                @error="failed = true"
            />
        </div>

        <!-- Video -->
        <VideoPlayer
            v-else-if="kind === 'video'"
            :key="`${src}#${attempt}`"
            :src="src"
            @error="failed = true"
        />

        <!-- Audio -->
        <div
            v-else-if="kind === 'audio'"
            class="flex h-full flex-col items-center justify-center gap-6 bg-surface-container-low p-8"
        >
            <div
                class="flex h-28 w-28 items-center justify-center rounded-full bg-secondary-container ring-4 ring-primary/20"
            >
                <Icon name="music_note" fill :size="52" class="text-primary" />
            </div>
            <div class="max-w-full text-center">
                <p
                    class="text-[17px] font-semibold wrap-anywhere text-on-surface"
                >
                    {{ name }}
                </p>
                <p
                    v-if="typeof size === 'number'"
                    class="mt-1 text-[13px] text-on-surface-variant"
                >
                    {{ formatBytes(size) }}
                </p>
            </div>
            <audio
                :key="`${src}#${attempt}`"
                :src="src"
                controls
                preload="metadata"
                class="w-full max-w-sm rounded-xl"
                @error="failed = true"
            ></audio>
        </div>

        <!-- PDF without a browser viewer: drawn by PDF.js -->
        <PdfViewer
            v-else-if="kind === 'pdf' && !pdfInline"
            :key="`${src}#${attempt}`"
            :name="name"
            :src="src"
            :download-url="downloadUrl"
            @error="failed = true"
        />

        <!-- PDF: the browser's own viewer, with a way out when it shows
             nothing (blocked plug-in). -->
        <div v-else-if="kind === 'pdf'" class="flex h-full flex-col">
            <iframe
                :src="src"
                :title="name"
                class="min-h-0 w-full flex-1 border-0 bg-white"
            ></iframe>
            <div
                class="flex shrink-0 justify-center border-t border-outline-variant bg-surface px-4 py-2"
            >
                <a
                    :href="src"
                    target="_blank"
                    rel="noopener"
                    class="flex items-center gap-1.5 rounded-lg px-2 py-1 text-[13px] font-medium text-primary hover:bg-surface-container-low"
                    data-action="open-in-tab"
                >
                    <Icon name="open_in_new" :size="15" />
                    {{ t('viewer.openInNewTab') }}
                </a>
            </div>
        </div>

        <!-- Text and the other in-memory viewers -->
        <component
            :is="viewer"
            v-else-if="viewer"
            :key="`${src}#${attempt}`"
            v-bind="kind === 'sheet' ? { ...$attrs, maxTextBytes } : $attrs"
            :name="name"
            :mime="mime"
            :size="size"
            :src="src"
            :editable="editable"
            :max-bytes="limit ?? undefined"
            @too-large="overflow = true"
            @error="failed = true"
        />
    </div>
</template>
