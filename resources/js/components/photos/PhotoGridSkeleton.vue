<script setup lang="ts">
import { useElementSize } from '@vueuse/core';
import { computed, onMounted, ref, useTemplateRef } from 'vue';

/**
 * Placeholder tiles shown under the gallery while the next page of photos
 * loads: the same grid and tile size as PhotoGrid, a whole number of rows,
 * so the real tiles take their place without moving anything. The label is
 * for screen readers only.
 */
const props = withDefaults(defineProps<{ rows?: number; label: string }>(), {
    rows: 2,
});

const host = useTemplateRef<HTMLElement>('host');
const { width: observed } = useElementSize(host);

// ResizeObserver answers after the first paint; measuring on mount (before
// it) keeps a one-column frame of huge tiles from flashing.
const mounted = ref(0);

onMounted(() => {
    mounted.value = host.value?.getBoundingClientRect().width ?? 0;
});

const width = computed(() => observed.value || mounted.value);

// The columns PhotoGrid's classes give at this width: 3 under 640 px
// (grid-cols-3), else as many 150 px tracks with a 4 px gap as fit
// (repeat(auto-fill, minmax(150px, 1fr))).
const columns = computed(() => {
    if (typeof window !== 'undefined' && window.innerWidth < 640) {
        return 3;
    }

    return Math.max(1, Math.floor((width.value + 4) / 154));
});

const count = computed(() =>
    width.value > 0 ? columns.value * props.rows : 0,
);
</script>

<template>
    <div ref="host" role="status" data-photos-skeleton>
        <span class="sr-only">{{ label }}</span>
        <div
            class="grid grid-cols-3 gap-1 sm:grid-cols-[repeat(auto-fill,minmax(150px,1fr))]"
            aria-hidden="true"
        >
            <div
                v-for="n in count"
                :key="n"
                class="aspect-square animate-pulse rounded-xl bg-surface-container-high motion-reduce:animate-none"
            />
        </div>
    </div>
</template>
