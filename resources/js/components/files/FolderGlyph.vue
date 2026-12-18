<script setup lang="ts">
import { computed } from 'vue';
import Icon from '@/components/Icon.vue';
import { folderIcon, folderTextClass } from '@/lib/folderAppearance';

/**
 * A folder as a glyph: the filled folder in the folder's colour, with its
 * icon (if it has one) cut out of the body, in the lowest surface colour so
 * it reads on both themes.
 */
const props = withDefaults(
    defineProps<{
        color?: string | null;
        icon?: string | null;
        /** Glyph size in CSS pixels. */
        size?: number;
    }>(),
    { color: null, icon: null, size: 24 },
);

const symbol = computed(() => folderIcon(props.icon));
</script>

<template>
    <span
        class="relative inline-flex shrink-0 items-center justify-center"
        :class="folderTextClass(color)"
        :style="{ width: `${size}px`, height: `${size}px` }"
        data-folder-glyph
        :data-folder-color="color ?? undefined"
        :data-folder-icon="symbol ?? undefined"
    >
        <Icon name="folder" fill :size="size" />
        <Icon
            v-if="symbol"
            :name="symbol"
            fill
            :size="Math.round(size * 0.42)"
            class="absolute top-[54%] left-1/2 -translate-1/2 text-surface-container-lowest"
        />
    </span>
</template>
