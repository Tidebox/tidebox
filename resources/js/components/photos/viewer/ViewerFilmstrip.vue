<script setup lang="ts">
import { useResizeObserver } from '@vueuse/core';
import { computed, nextTick, onMounted, ref, useTemplateRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import type { Photo } from '@/components/photos/types';

/**
 * The row of thumbnails under the photo, centred on the one on screen.
 * It scrolls freely (wheel, drag, swipe) and a click jumps to a photo.
 * Only the thumbnails in view are in the DOM, so a gallery of thousands
 * of loaded photos costs the same as one of fifty.
 *
 * One thumbnail is in the tab order (the current one); the arrow keys of
 * the viewer move between photos and the focus follows.
 */
const props = defineProps<{
    items: Photo[];
    index: number;
    hasMore: boolean;
    reducedMotion: boolean;
}>();

const emit = defineEmits<{
    select: [index: number];
    'need-more': [];
}>();

const { t } = useI18n();

/** Thumbnail width and the step between two thumbnails, in px. */
const THUMB = 42;
const STEP = 48;
/** Extra thumbnails rendered on each side of the visible ones. */
const OVERSCAN = 8;

const scroller = useTemplateRef<HTMLElement>('scroller');
const width = ref(0);
const scrollLeft = ref(0);

useResizeObserver(scroller, (entries) => {
    width.value = entries[0]?.contentRect.width ?? 0;
});

/** Side padding so the first and last thumbnails can be centred. */
const pad = computed(() => Math.max(0, width.value / 2 - THUMB / 2));

const innerWidth = computed(
    () => pad.value * 2 + Math.max(0, props.items.length - 1) * STEP + THUMB,
);

const range = computed(() => {
    const first = Math.floor((scrollLeft.value - pad.value) / STEP) - OVERSCAN;
    const last =
        Math.ceil((scrollLeft.value + width.value - pad.value) / STEP) +
        OVERSCAN;

    return {
        first: Math.max(0, first),
        last: Math.min(props.items.length - 1, last),
    };
});

const visible = computed(() => {
    const list: { photo: Photo; i: number }[] = [];

    for (let i = range.value.first; i <= range.value.last; i++) {
        const photo = props.items[i];

        if (photo) {
            list.push({ photo, i });
        }
    }

    return list;
});

let frame = 0;

function onScroll(): void {
    if (frame) {
        return;
    }

    frame = requestAnimationFrame(() => {
        frame = 0;
        scrollLeft.value = scroller.value?.scrollLeft ?? 0;

        if (
            props.hasMore &&
            range.value.last >= props.items.length - OVERSCAN
        ) {
            emit('need-more');
        }
    });
}

/** Vertical wheel scrolls the row sideways. */
function onWheel(event: WheelEvent): void {
    const element = scroller.value;

    if (
        !element ||
        event.ctrlKey ||
        Math.abs(event.deltaX) > Math.abs(event.deltaY)
    ) {
        return;
    }

    event.preventDefault();
    element.scrollLeft += event.deltaY * (event.deltaMode === 1 ? 16 : 1);
}

function centre(smooth: boolean): void {
    const element = scroller.value;

    if (!element || props.index < 0) {
        return;
    }

    const left = props.index * STEP;

    if (Math.abs(element.scrollLeft - left) < 1) {
        return;
    }

    element.scrollTo({
        left,
        behavior: smooth && !props.reducedMotion ? 'smooth' : 'auto',
    });
}

watch(
    () => props.index,
    (index, before) => {
        // A jump of many photos scrolls at once; a step glides.
        centre(before !== undefined && Math.abs(index - before) <= 12);

        // The focus follows the current thumbnail when it was in the row.
        if (scroller.value?.contains(document.activeElement)) {
            void nextTick(() => {
                scroller.value
                    ?.querySelector<HTMLElement>('[aria-current="true"]')
                    ?.focus({ preventScroll: true });
            });
        }
    },
);

watch(width, () => centre(false));

onMounted(() => {
    void nextTick(() => {
        centre(false);
        scrollLeft.value = scroller.value?.scrollLeft ?? 0;
    });
});
</script>

<template>
    <div
        ref="scroller"
        class="viewer-strip overflow-x-auto overflow-y-hidden"
        role="toolbar"
        :aria-label="t('photoViewer.filmstrip')"
        aria-orientation="horizontal"
        data-viewer-filmstrip
        @scroll.passive="onScroll"
        @wheel="onWheel"
    >
        <div class="relative h-[58px]" :style="{ width: `${innerWidth}px` }">
            <button
                v-for="{ photo, i } in visible"
                :key="photo.id"
                type="button"
                class="group absolute top-[8px] h-[42px] overflow-hidden rounded-lg bg-surface-container-highest transition-[opacity,transform] duration-200 focus-visible:outline-none"
                :class="
                    i === index
                        ? 'z-10 scale-110 opacity-100 ring-2 ring-primary ring-offset-2 ring-offset-surface-container focus-visible:ring-on-surface'
                        : 'opacity-55 hover:opacity-90 focus-visible:opacity-100 focus-visible:ring-2 focus-visible:ring-primary'
                "
                :style="{ left: `${pad + i * STEP}px`, width: `${THUMB}px` }"
                :tabindex="i === index ? 0 : -1"
                :aria-current="i === index ? 'true' : undefined"
                :aria-label="
                    t('photoViewer.filmstripItem', {
                        name: photo.name,
                        position: i + 1,
                    })
                "
                @click="emit('select', i)"
            >
                <img
                    v-if="photo.thumb_url"
                    :src="photo.thumb_url"
                    alt=""
                    class="h-full w-full object-cover"
                    loading="lazy"
                    decoding="async"
                    draggable="false"
                />
                <span
                    v-else
                    class="flex h-full w-full items-center justify-center text-on-surface-variant"
                >
                    <Icon
                        :name="photo.kind === 'video' ? 'movie' : 'image'"
                        :size="18"
                    />
                </span>
                <span
                    v-if="photo.kind === 'video'"
                    class="pointer-events-none absolute right-0.5 bottom-0.5 flex h-3.5 w-3.5 items-center justify-center rounded-full bg-black/60 text-white"
                >
                    <Icon name="play_arrow" fill :size="11" />
                </span>
            </button>
        </div>
    </div>
</template>
