<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';

const props = defineProps<{
    src: string;
}>();

const emit = defineEmits<{
    /** The browser cannot play this file (codec, damaged file, 404). */
    error: [];
}>();

const { t } = useI18n();

const root = ref<HTMLElement | null>(null);
const videoEl = ref<HTMLVideoElement | null>(null);
const isPlaying = ref(false);
const videoTime = ref(0);
const videoDuration = ref(0);
const videoVolume = ref(1);
const isMuted = ref(false);
const showCtrl = ref(true);
let ctrlTimer: ReturnType<typeof setTimeout> | null = null;

function fmtTime(seconds: number): string {
    const total = Number.isFinite(seconds) ? Math.max(0, seconds) : 0;
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    const s = String(Math.floor(total % 60)).padStart(2, '0');

    return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${s}` : `${m}:${s}`;
}

function togglePlay() {
    const video = videoEl.value;

    if (!video) {
        return;
    }

    if (video.paused) {
        // Rejected when the source cannot be played; `error` reports it.
        void video.play().catch(() => undefined);
    } else {
        video.pause();
    }
}

function seekVideo(e: Event) {
    const time = Number((e.target as HTMLInputElement).value);

    if (videoEl.value) {
        videoEl.value.currentTime = time;
    }

    videoTime.value = time;
}

function adjustVolume(e: Event) {
    const volume = Number((e.target as HTMLInputElement).value);

    if (videoEl.value) {
        videoEl.value.volume = volume;
        videoEl.value.muted = false;
    }

    videoVolume.value = volume;
    isMuted.value = false;
}

function toggleMute() {
    if (!videoEl.value) {
        return;
    }

    isMuted.value = !isMuted.value;
    videoEl.value.muted = isMuted.value;
}

function toggleFullscreen() {
    if (document.fullscreenElement) {
        void document.exitFullscreen();
    } else {
        void root.value?.requestFullscreen?.();
    }
}

function clearCtrlTimer() {
    if (ctrlTimer) {
        clearTimeout(ctrlTimer);
        ctrlTimer = null;
    }
}

/** Shows the controls and, while playing, hides them again after 3 s. */
function nudgeCtrl() {
    showCtrl.value = true;
    clearCtrlTimer();

    if (isPlaying.value) {
        ctrlTimer = setTimeout(() => {
            showCtrl.value = false;
        }, 3000);
    }
}

function onPlay() {
    isPlaying.value = true;
    nudgeCtrl();
}

function onPause() {
    isPlaying.value = false;
    nudgeCtrl();
}

watch(
    () => props.src,
    () => {
        isPlaying.value = false;
        videoTime.value = 0;
        videoDuration.value = 0;
        showCtrl.value = true;
        clearCtrlTimer();
    },
);

onBeforeUnmount(clearCtrlTimer);
</script>

<template>
    <div
        ref="root"
        class="v-player relative flex h-full items-center justify-center bg-black select-none"
        :style="isPlaying && !showCtrl ? 'cursor:none' : 'cursor:pointer'"
        data-viewer="video"
        @mousemove="nudgeCtrl"
        @click="togglePlay"
    >
        <video
            ref="videoEl"
            :src="src"
            class="max-h-full max-w-full"
            preload="metadata"
            playsinline
            @timeupdate="videoTime = videoEl?.currentTime ?? 0"
            @loadedmetadata="videoDuration = videoEl?.duration ?? 0"
            @durationchange="videoDuration = videoEl?.duration ?? 0"
            @play="onPlay"
            @pause="onPause"
            @ended="onPause"
            @error="emit('error')"
        ></video>

        <!-- Centre play ring (shown when paused) -->
        <Transition name="fade">
            <button
                v-if="!isPlaying"
                type="button"
                class="absolute flex h-16 w-16 items-center justify-center rounded-full bg-white/20 ring-2 ring-white/30 backdrop-blur-md transition-colors hover:bg-white/30"
                :aria-label="t('viewer.play')"
                @click.stop="togglePlay"
            >
                <Icon name="play_arrow" fill :size="38" class="text-white" />
            </button>
        </Transition>

        <!-- Controls overlay -->
        <Transition name="fade">
            <div
                v-show="showCtrl"
                class="absolute inset-x-0 bottom-0 bg-linear-to-t from-black/90 via-black/40 to-transparent px-5 pt-16 pb-5"
                @click.stop
            >
                <!-- Scrubber -->
                <input
                    type="range"
                    step="0.01"
                    :value="videoTime"
                    :max="videoDuration || 1"
                    class="v-scrubber mb-3 w-full"
                    :style="`--p:${videoDuration ? (videoTime / videoDuration) * 100 : 0}%`"
                    :aria-label="t('viewer.seek')"
                    @input="seekVideo"
                />
                <!-- Controls row -->
                <div class="flex items-center gap-3 text-white">
                    <button
                        type="button"
                        class="transition-opacity hover:opacity-70"
                        :aria-label="
                            isPlaying ? t('viewer.pause') : t('viewer.play')
                        "
                        @click="togglePlay"
                    >
                        <Icon
                            :name="isPlaying ? 'pause' : 'play_arrow'"
                            fill
                            :size="28"
                        />
                    </button>
                    <span
                        class="font-mono text-[13px] text-white/80 tabular-nums"
                    >
                        {{ fmtTime(videoTime) }} / {{ fmtTime(videoDuration) }}
                    </span>
                    <div class="flex-1"></div>
                    <div class="flex items-center gap-1.5">
                        <button
                            type="button"
                            class="flex items-center transition-opacity hover:opacity-70"
                            :aria-label="
                                isMuted ? t('viewer.unmute') : t('viewer.mute')
                            "
                            @click="toggleMute"
                        >
                            <Icon
                                :name="
                                    isMuted || videoVolume === 0
                                        ? 'volume_off'
                                        : videoVolume < 0.5
                                          ? 'volume_down'
                                          : 'volume_up'
                                "
                                :size="20"
                            />
                        </button>
                        <input
                            type="range"
                            min="0"
                            max="1"
                            step="0.01"
                            :value="isMuted ? 0 : videoVolume"
                            class="v-scrubber w-20"
                            :style="`--p:${isMuted ? 0 : videoVolume * 100}%`"
                            :aria-label="t('viewer.volume')"
                            @input="adjustVolume"
                        />
                    </div>
                    <button
                        type="button"
                        class="transition-opacity hover:opacity-70"
                        :aria-label="t('viewer.fullscreen')"
                        @click="toggleFullscreen"
                    >
                        <Icon name="fullscreen" :size="20" />
                    </button>
                </div>
            </div>
        </Transition>
    </div>
</template>
