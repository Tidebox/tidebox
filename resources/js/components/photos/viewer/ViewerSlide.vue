<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import type { Photo } from '@/components/photos/types';
import { fitSize } from './geometry';
import { decodedSize, loadImage } from './loader';
import { originalIsDisplayable, photoMeta } from './meta';
import type { Size } from './types';

/**
 * One photo of the viewer, drawn in three steps: the thumbnail (blurred)
 * at once, the mid-size rendition when it has been decoded, and the
 * original on top once the owner zooms in past what the rendition holds.
 * The neighbours of the photo on screen are slides too (inactive), which
 * is what preloads them.
 *
 * The zoom itself is applied by the viewer to [data-zoom-layer] directly,
 * without a render per frame; `zoom` here is the settled scale, used only
 * to decide when the original is worth loading.
 */
const props = defineProps<{
    photo: Photo;
    active: boolean;
    stage: Size;
    zoom: number;
    /** Slideshow motion: the animation variant, or null for none. */
    kenBurns: number | null;
    /** Duration of the slideshow motion, in ms. */
    kenBurnsMs: number;
    /**
     * The motion runs on the slide on screen only: the next one waits at
     * its first frame, the one leaving holds its last.
     */
    kenBurnsRunning: boolean;
}>();

const emit = defineEmits<{
    /** Natural size of the best image decoded so far. */
    natural: [id: string, size: Size];
    /** The photo is drawn sharp (or could not be drawn at all). */
    ready: [id: string];
}>();

const { t } = useI18n();

const meta = computed(() => photoMeta(props.photo));

const thumbSrc = ref<string | null>(null);
const previewSrc = ref<string | null>(null);
const originalSrc = ref<string | null>(null);
/** The rendition is decoded and fading in over the thumbnail. */
const previewShown = ref(false);
const loadingOriginal = ref(false);
const failed = ref(false);

const thumbSize = ref<Size | null>(null);
const previewSize = ref<Size | null>(null);

/** Size used for the layout: the sharpest decoded image, else the metadata. */
const natural = computed<Size | null>(() => {
    if (previewSize.value) {
        return previewSize.value;
    }

    if (thumbSize.value) {
        return thumbSize.value;
    }

    const { width, height } = meta.value;

    return width && height ? { width, height } : null;
});

const fit = computed(() => fitSize(natural.value, props.stage));

const fitStyle = computed(() => {
    const box = fit.value;

    if (!box) {
        return undefined;
    }

    return {
        width: `${box.width}px`,
        height: `${box.height}px`,
        left: `${Math.round((props.stage.width - box.width) / 2)}px`,
        top: `${Math.round((props.stage.height - box.height) / 2)}px`,
    };
});

function previewCandidates(): string[] {
    const list: string[] = [];

    if (props.photo.preview_url) {
        list.push(props.photo.preview_url);
    }

    if (originalIsDisplayable(props.photo) && props.photo.url) {
        list.push(props.photo.url);
    }

    return list.filter((src, i) => list.indexOf(src) === i);
}

async function loadThumb(): Promise<void> {
    const src = props.photo.thumb_url;

    if (!src) {
        return;
    }

    try {
        const size = await loadImage(src);

        thumbSize.value = size;
        thumbSrc.value = src;

        if (!previewSize.value) {
            emit('natural', props.photo.id, size);
        }
    } catch {
        // The rendition may still work.
    }
}

async function loadPreview(): Promise<void> {
    for (const src of previewCandidates()) {
        try {
            const size = await loadImage(src);

            previewSize.value = size;
            previewSrc.value = src;
            previewShown.value = true;
            emit('natural', props.photo.id, size);
            emit('ready', props.photo.id);

            return;
        } catch {
            // Try the next candidate (the original after the rendition).
        }
    }

    failed.value = true;
    emit('ready', props.photo.id);
}

// Instant when the rendition was decoded before (moving back and forth).
const cached = previewCandidates()
    .map((src) => ({ src, size: decodedSize(src) }))
    .find((entry) => entry.size !== null);

if (cached?.size) {
    previewSrc.value = cached.src;
    previewSize.value = cached.size;
    previewShown.value = true;
} else {
    const thumb = decodedSize(props.photo.thumb_url);

    if (thumb && props.photo.thumb_url) {
        thumbSrc.value = props.photo.thumb_url;
        thumbSize.value = thumb;
    }
}

onMounted(() => {
    if (props.photo.kind !== 'image') {
        return;
    }

    if (previewShown.value && previewSize.value) {
        emit('natural', props.photo.id, previewSize.value);
        emit('ready', props.photo.id);

        return;
    }

    void loadThumb();
    void loadPreview();
});

// ── The original, when zoomed past the rendition ────────────────────────────

const wantsOriginal = computed(() => {
    const photo = props.photo;
    const box = fit.value;
    const preview = previewSize.value;

    if (
        !props.active ||
        props.zoom <= 1.05 ||
        !box ||
        !preview ||
        !photo.url ||
        previewSrc.value === photo.url ||
        !originalIsDisplayable(photo)
    ) {
        return false;
    }

    const previewEdge = Math.max(preview.width, preview.height);
    const metaEdge = Math.max(meta.value.width ?? 0, meta.value.height ?? 0);

    // The original only helps when it has more pixels than the rendition.
    const larger =
        metaEdge > 0 ? metaEdge > previewEdge * 1.1 : previewEdge >= 2000;

    if (!larger) {
        return false;
    }

    const dpr =
        typeof window === 'undefined' ? 1 : window.devicePixelRatio || 1;
    const drawn = box.width * props.zoom * dpr;

    return drawn > preview.width * 1.05;
});

watch(
    wantsOriginal,
    async (want) => {
        const src = props.photo.url;

        if (!want || !src || originalSrc.value || loadingOriginal.value) {
            return;
        }

        loadingOriginal.value = true;

        try {
            await loadImage(src);
            originalSrc.value = src;
        } catch {
            // The rendition stays.
        } finally {
            loadingOriginal.value = false;
        }
    },
    { immediate: true },
);

const kenBurnsStyle = computed(() =>
    props.kenBurns === null
        ? undefined
        : {
              animationDuration: `${props.kenBurnsMs}ms`,
              animationPlayState: props.kenBurnsRunning ? 'running' : 'paused',
          },
);
</script>

<template>
    <div class="absolute inset-0 overflow-hidden" :data-slide-id="photo.id">
        <!-- Could not be drawn -->
        <div
            v-if="failed"
            class="absolute inset-0 flex items-center justify-center p-6"
        >
            <div
                class="flex max-w-sm flex-col items-center gap-3 text-center text-white"
                role="status"
            >
                <span
                    class="flex h-16 w-16 items-center justify-center rounded-full bg-white/8 ring-1 ring-white/10"
                >
                    <Icon name="broken_image" :size="32" />
                </span>
                <p class="text-[15px] font-medium">
                    {{ t('photos.imageFailed') }}
                </p>
                <p class="text-[13px] leading-relaxed text-white/65">
                    {{ t('photos.imageFailedHint') }}
                </p>
            </div>
        </div>

        <template v-else>
            <div
                v-if="fitStyle"
                class="absolute"
                :style="fitStyle"
                data-fit-box
            >
                <div
                    class="h-full w-full"
                    :class="
                        kenBurns !== null
                            ? `viewer-kb viewer-kb-${kenBurns}`
                            : ''
                    "
                    :style="kenBurnsStyle"
                >
                    <div
                        class="viewer-zoom-layer relative h-full w-full"
                        :data-zoom-layer="active ? '' : undefined"
                    >
                        <img
                            v-if="thumbSrc && !previewShown"
                            :src="thumbSrc"
                            alt=""
                            aria-hidden="true"
                            class="absolute inset-0 h-full w-full scale-[1.02] blur-md"
                            draggable="false"
                        />
                        <img
                            v-if="previewSrc"
                            :src="previewSrc"
                            :alt="photo.name"
                            class="viewer-fade-in absolute inset-0 h-full w-full"
                            draggable="false"
                            data-lightbox-image
                        />
                        <img
                            v-if="originalSrc"
                            :src="originalSrc"
                            alt=""
                            aria-hidden="true"
                            class="viewer-fade-in absolute inset-0 h-full w-full"
                            draggable="false"
                        />
                    </div>
                </div>
            </div>

            <!-- Nothing to draw yet -->
            <div
                v-if="!previewShown"
                class="pointer-events-none absolute inset-0 flex items-center justify-center"
            >
                <span
                    class="viewer-spinner h-9 w-9 rounded-full border-2 border-white/20 border-t-white/90"
                    :class="thumbSrc ? 'opacity-70' : ''"
                ></span>
            </div>

            <!-- Full resolution on its way -->
            <div
                v-if="active && loadingOriginal"
                class="pointer-events-none absolute top-[76px] right-4 flex items-center gap-2 rounded-full bg-black/55 px-3 py-1.5 text-[12px] font-medium text-white/90"
                role="status"
            >
                <span
                    class="viewer-spinner h-3.5 w-3.5 rounded-full border-2 border-white/25 border-t-white"
                ></span>
                {{ t('photoViewer.loadingOriginal') }}
            </div>
        </template>
    </div>
</template>
