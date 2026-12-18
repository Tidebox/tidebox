<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import type { Photo } from '@/components/photos/types';
import { durationLabel } from './meta';

/**
 * The video on screen, with a small player of the viewer's own: a large
 * play button while it is stopped, and a bar with play / pause, the
 * position, the time, sound and full screen. Nothing plays until asked
 * (the slideshow asks); sound follows `muted`, kept by the viewer for the
 * whole session.
 */
const props = defineProps<{
    photo: Photo;
    /** Start playing on mount (slideshow). */
    autoplay: boolean;
    /** The viewer's controls are visible: the bar shows with them. */
    chromeVisible: boolean;
    /** Distance of the bar from the bottom edge, in px. */
    controlsBottom: number;
}>();

const muted = defineModel<boolean>('muted', { required: true });

const emit = defineEmits<{
    ended: [];
    failed: [];
    /** Playing (true) or stopped (false). */
    playing: [playing: boolean];
}>();

const { t } = useI18n();

const root = useTemplateRef<HTMLElement>('root');
const video = useTemplateRef<HTMLVideoElement>('video');

const paused = ref(true);
const started = ref(false);
const waiting = ref(false);
const failed = ref(false);
const current = ref(0);
const duration = ref(0);
const buffered = ref(0);
/** The position is being dragged: timeupdate does not move it meanwhile. */
const seeking = ref(false);

const progress = computed(() =>
    duration.value > 0
        ? Math.min(100, (current.value / duration.value) * 100)
        : 0,
);
const bufferedPercent = computed(() =>
    duration.value > 0
        ? Math.min(100, (buffered.value / duration.value) * 100)
        : 0,
);

const timeLabel = computed(() => durationLabel(current.value));
const durationText = computed(() => durationLabel(duration.value));

const fullscreenSupported =
    typeof document !== 'undefined' &&
    (document.fullscreenEnabled ||
        // iOS Safari: only the video element itself can go full screen.
        typeof (
            HTMLVideoElement.prototype as unknown as Record<string, unknown>
        ).webkitEnterFullscreen === 'function');

function play(): void {
    const element = video.value;

    if (!element) {
        return;
    }

    element.muted = muted.value;
    void element.play().catch((error: unknown) => {
        const refused =
            error instanceof DOMException && error.name === 'NotAllowedError';

        if (!refused || element.muted || failed.value) {
            paused.value = true;

            return;
        }

        // Playing with sound without a click is refused (slideshow): play
        // muted instead, and say so on the sound button.
        muted.value = true;
        element.muted = true;
        void element.play().catch(() => {
            paused.value = true;
        });
    });
}

function togglePlay(): void {
    const element = video.value;

    if (!element) {
        return;
    }

    if (element.paused || element.ended) {
        play();
    } else {
        element.pause();
    }
}

function toggleMute(): void {
    muted.value = !muted.value;

    if (video.value) {
        video.value.muted = muted.value;
    }
}

async function toggleFullscreen(): Promise<void> {
    const element = video.value as
        | (HTMLVideoElement & { webkitEnterFullscreen?: () => void })
        | null;

    if (document.fullscreenElement) {
        await document.exitFullscreen().catch(() => undefined);

        return;
    }

    if (root.value && document.fullscreenEnabled) {
        await root.value.requestFullscreen().catch(() => undefined);
    } else {
        element?.webkitEnterFullscreen?.();
    }
}

function onSeekInput(event: Event): void {
    const value = Number((event.target as HTMLInputElement).value);

    seeking.value = true;
    current.value = value;

    if (video.value) {
        video.value.currentTime = value;
    }
}

function onSeekChange(): void {
    seeking.value = false;
}

function onTimeUpdate(): void {
    const element = video.value;

    if (!element || seeking.value) {
        return;
    }

    current.value = element.currentTime;
}

function onProgress(): void {
    const element = video.value;

    if (!element || element.buffered.length === 0) {
        return;
    }

    buffered.value = element.buffered.end(element.buffered.length - 1);
}

function onDuration(): void {
    const value = video.value?.duration ?? 0;

    duration.value = Number.isFinite(value) ? value : 0;
}

function onPlay(): void {
    paused.value = false;
    started.value = true;
    emit('playing', true);
}

function onPause(): void {
    paused.value = true;
    emit('playing', false);
}

function onEnded(): void {
    paused.value = true;
    emit('playing', false);
    emit('ended');
}

function onError(): void {
    failed.value = true;
    emit('failed');
}

/** Keys of the position bar stay there (not photo navigation). */
function onSeekKeydown(event: KeyboardEvent): void {
    if (
        [
            'ArrowLeft',
            'ArrowRight',
            'Home',
            'End',
            'PageUp',
            'PageDown',
        ].includes(event.key)
    ) {
        event.stopPropagation();
    }
}

onMounted(() => {
    if (video.value) {
        video.value.muted = muted.value;
    }

    if (props.autoplay) {
        play();
    }
});

onBeforeUnmount(() => {
    video.value?.pause();
});

const barVisible = computed(() => props.chromeVisible || paused.value);

defineExpose({ play, togglePlay, toggleMute });

const buttonClass =
    'flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-white transition-colors hover:bg-white/12 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none';
</script>

<template>
    <div
        ref="root"
        class="absolute inset-0 flex items-center justify-center bg-black/0"
    >
        <!-- Cannot be played here -->
        <div
            v-if="failed || !photo.url"
            class="flex max-w-sm flex-col items-center gap-3 px-6 text-center text-white"
            role="status"
        >
            <span
                class="flex h-16 w-16 items-center justify-center rounded-full bg-white/8 ring-1 ring-white/10"
            >
                <Icon name="videocam_off" :size="32" />
            </span>
            <p class="text-[15px] font-medium">
                {{ t('photos.videoFailed') }}
            </p>
            <p class="text-[13px] leading-relaxed text-white/65">
                {{ t('photos.videoFailedHint') }}
            </p>
        </div>

        <template v-else>
            <video
                ref="video"
                :src="photo.url"
                :poster="photo.thumb_url ?? undefined"
                class="max-h-full max-w-full"
                playsinline
                preload="metadata"
                data-lightbox-video
                @play="onPlay"
                @pause="onPause"
                @ended="onEnded"
                @error="onError"
                @timeupdate="onTimeUpdate"
                @durationchange="onDuration"
                @loadedmetadata="onDuration"
                @progress="onProgress"
                @waiting="waiting = true"
                @playing="waiting = false"
                @canplay="waiting = false"
            ></video>

            <!-- Big play button while stopped -->
            <button
                v-if="paused"
                type="button"
                class="absolute flex h-[72px] w-[72px] items-center justify-center rounded-full bg-black/45 text-white ring-1 ring-white/20 transition-transform hover:scale-105 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                :aria-label="t('photoViewer.video.play')"
                data-viewer-control
                @click="togglePlay"
            >
                <Icon name="play_arrow" fill :size="44" />
            </button>

            <span
                v-else-if="waiting"
                class="viewer-spinner pointer-events-none absolute h-10 w-10 rounded-full border-2 border-white/20 border-t-white/90"
            ></span>

            <!-- Control bar -->
            <div
                class="absolute left-1/2 flex w-[min(640px,calc(100%-24px))] -translate-x-1/2 items-center gap-1 rounded-full bg-black/60 py-1 pr-2 pl-1 text-white ring-1 ring-white/10 transition-opacity duration-200 sm:gap-2"
                :class="
                    barVisible ? 'opacity-100' : 'pointer-events-none opacity-0'
                "
                :style="{ bottom: `${controlsBottom}px` }"
                data-viewer-control
                data-chrome
            >
                <button
                    type="button"
                    :class="buttonClass"
                    :aria-label="
                        paused
                            ? t('photoViewer.video.play')
                            : t('photoViewer.video.pause')
                    "
                    :title="
                        paused
                            ? t('photoViewer.video.play')
                            : t('photoViewer.video.pause')
                    "
                    @click="togglePlay"
                >
                    <Icon :name="paused ? 'play_arrow' : 'pause'" fill />
                </button>
                <span
                    class="w-11 shrink-0 text-right text-[12px] text-white/85 tabular-nums"
                    >{{ timeLabel }}</span
                >
                <div class="relative flex h-9 min-w-0 flex-1 items-center">
                    <div
                        class="pointer-events-none absolute inset-x-0 top-1/2 h-1 -translate-y-1/2 rounded-full bg-white/20"
                    >
                        <div
                            class="absolute inset-y-0 left-0 rounded-full bg-white/30"
                            :style="{ width: `${bufferedPercent}%` }"
                        ></div>
                        <div
                            class="absolute inset-y-0 left-0 rounded-full bg-primary"
                            :style="{ width: `${progress}%` }"
                        ></div>
                    </div>
                    <input
                        type="range"
                        class="viewer-range relative w-full"
                        min="0"
                        :max="duration || 0"
                        step="0.1"
                        :value="current"
                        :aria-label="t('photoViewer.video.position')"
                        :aria-valuetext="`${timeLabel} / ${durationText}`"
                        @input="onSeekInput"
                        @change="onSeekChange"
                        @keydown="onSeekKeydown"
                    />
                </div>
                <span
                    class="w-11 shrink-0 text-[12px] text-white/60 tabular-nums"
                    >{{ durationText }}</span
                >
                <button
                    type="button"
                    :class="buttonClass"
                    :aria-label="
                        muted
                            ? t('photoViewer.video.unmute')
                            : t('photoViewer.video.mute')
                    "
                    :title="
                        muted
                            ? t('photoViewer.video.unmute')
                            : t('photoViewer.video.mute')
                    "
                    :aria-pressed="muted"
                    @click="toggleMute"
                >
                    <Icon
                        :name="muted ? 'volume_off' : 'volume_up'"
                        :size="22"
                    />
                </button>
                <button
                    v-if="fullscreenSupported"
                    type="button"
                    :class="[buttonClass, 'hidden sm:flex']"
                    :aria-label="t('photoViewer.video.fullscreen')"
                    :title="t('photoViewer.video.fullscreen')"
                    @click="toggleFullscreen"
                >
                    <Icon name="fullscreen" :size="22" />
                </button>
            </div>
        </template>
    </div>
</template>
