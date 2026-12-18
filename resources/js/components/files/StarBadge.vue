<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';

/**
 * The "starred" mark: a small round tertiary badge with a star. Floating,
 * it sits on the bottom-end corner of an item's glyph (the parent must be
 * positioned) with a ring in the colour of what is behind it, like a
 * notification badge on an app icon; inline, it sits in a row of text.
 */
withDefaults(
    defineProps<{
        inline?: boolean;
        /** Ring around the floating badge: the background it sits on. */
        ringClass?: string;
    }>(),
    { inline: false, ringClass: 'ring-surface-container-low' },
);

const { t } = useI18n();
</script>

<template>
    <span
        class="pointer-events-none flex size-4 shrink-0 items-center justify-center rounded-full bg-tertiary text-on-tertiary"
        :class="
            inline
                ? ''
                : ['absolute -end-1.5 -bottom-1 z-[1] ring-2', ringClass]
        "
        role="img"
        :aria-label="t('files.starredTitle')"
        :title="t('files.starredTitle')"
        data-badge="starred"
    >
        <Icon name="star" fill :size="11" />
    </span>
</template>
