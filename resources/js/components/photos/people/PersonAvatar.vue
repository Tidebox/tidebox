<script setup lang="ts">
import { ref, watch } from 'vue';
import Icon from '@/components/Icon.vue';

/**
 * The round picture of a person: the small picture of one of its faces,
 * or a face icon while there is none (or it failed to load).
 */
const props = defineProps<{
    url: string | null;
    /** Icon size when there is no picture. */
    iconSize?: number;
}>();

const failed = ref(false);

watch(
    () => props.url,
    () => (failed.value = false),
);
</script>

<template>
    <span
        class="relative block aspect-square w-full overflow-hidden rounded-full bg-surface-container-high"
    >
        <img
            v-if="url && !failed"
            :src="url"
            alt=""
            class="absolute inset-0 h-full w-full object-cover"
            loading="lazy"
            decoding="async"
            draggable="false"
            @error="failed = true"
        />
        <span
            v-else
            class="absolute inset-0 flex items-center justify-center text-on-surface-variant"
        >
            <Icon name="face" :size="iconSize ?? 32" />
        </span>
    </span>
</template>
