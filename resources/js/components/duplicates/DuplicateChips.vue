<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';

/**
 * The small labels under a copy on the Duplicates page: why it is the
 * suggested one (`reasons`, only for that copy), what it lacks next to it
 * (`notes`), whether it is shared and, for a photo, its measured quality
 * (0..100). Notes about the picture itself (blurry, dark...) stand out.
 * Used by the preview cards, the burst shots and the rows.
 */
const props = defineProps<{
    /** Set only for the suggested copy. */
    reasons: string[] | null;
    notes: string[];
    shared: boolean;
    sharedVia: string | null;
    /** Measured quality of a photo, 0..100. */
    quality?: number | null;
}>();

const { t } = useI18n();

/** Notes about how the picture looks, rather than about the file. */
const PICTURE_NOTES = new Set(['blurry', 'less_sharp', 'dark', 'bright']);
</script>

<template>
    <ul
        v-if="
            (reasons && reasons.length) ||
            notes.length ||
            shared ||
            quality != null
        "
        class="flex flex-wrap gap-1"
        :aria-label="reasons ? t('duplicates.member.why') : undefined"
    >
        <li
            v-for="reason in reasons ?? []"
            :key="reason"
            class="rounded-lg bg-primary-container px-2 py-0.5 type-label-medium text-on-primary-container"
            :data-reason="reason"
        >
            {{ t(`duplicates.reasons.${reason}`) }}
        </li>
        <li
            v-for="note in notes"
            :key="note"
            class="rounded-lg px-2 py-0.5 type-label-medium"
            :class="
                PICTURE_NOTES.has(note)
                    ? 'bg-tertiary-container text-on-tertiary-container'
                    : 'bg-surface-container-highest text-on-surface-variant'
            "
            :data-note="note"
        >
            {{ t(`duplicates.notes.${note}`) }}
        </li>
        <li
            v-if="shared && !(props.reasons ?? []).includes('shared')"
            class="flex items-center gap-1 rounded-lg bg-surface-container-highest px-2 py-0.5 type-label-medium text-on-surface-variant"
            :title="
                sharedVia
                    ? t('duplicates.member.sharedVia', { name: sharedVia })
                    : undefined
            "
        >
            <Icon name="link" :size="14" />
            {{ t('duplicates.member.shared') }}
        </li>
        <li
            v-if="quality != null"
            class="rounded-lg bg-surface-container-highest px-2 py-0.5 type-label-medium text-on-surface-variant tabular-nums"
            :title="t('duplicates.member.qualityHint')"
            data-quality
        >
            {{ t('duplicates.member.quality', { n: quality }) }}
        </li>
    </ul>
</template>
