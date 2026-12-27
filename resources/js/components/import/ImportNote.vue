<script setup lang="ts">
import Icon from '@/components/Icon.vue';

/** A line that stands out: something went wrong, or needs a decision. */
withDefaults(defineProps<{ tone?: 'error' | 'warning' }>(), {
    tone: 'error',
});
</script>

<template>
    <div
        :role="tone === 'error' ? 'alert' : 'status'"
        class="flex items-start gap-3 rounded-2xl px-4 py-3 type-body-medium"
        :class="
            tone === 'error'
                ? 'bg-error-container text-on-error-container'
                : 'bg-tertiary-container text-on-tertiary-container'
        "
        data-import-note
    >
        <Icon
            :name="tone === 'error' ? 'error' : 'info'"
            :size="20"
            class="mt-0.5 shrink-0"
        />
        <div class="min-w-0 flex-1 wrap-anywhere"><slot /></div>
        <slot name="action" />
    </div>
</template>
