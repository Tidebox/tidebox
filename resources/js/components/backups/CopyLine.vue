<script setup lang="ts">
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import { useCopyText } from '@/composables/useCopyText';

/** A command or a key to copy: monospace, with a copy button. */
const props = defineProps<{ text: string; label?: string }>();

const { t } = useI18n();
const { copyText, copiedKey } = useCopyText();
const root = ref<HTMLElement | null>(null);

function copy(): void {
    // Inside a dialog the fallback copy needs an element of the dialog.
    void copyText('line', props.text, root.value);
}
</script>

<template>
    <div
        ref="root"
        class="flex items-start gap-1 rounded-2xl bg-surface-container-highest py-1 ps-4 pe-1"
        data-copy-line
    >
        <code
            class="min-w-0 flex-1 py-2 type-body-small font-mono break-all text-on-surface"
            :aria-label="label"
            >{{ text }}</code
        >
        <Button
            type="button"
            variant="ghost"
            size="icon"
            class="shrink-0"
            :title="t('backup.copy')"
            :aria-label="t('backup.copy')"
            @click="copy"
        >
            <Icon
                :name="copiedKey === 'line' ? 'check' : 'content_copy'"
                :size="20"
            />
            <span class="sr-only" aria-live="polite">
                {{ copiedKey === 'line' ? t('backup.copied') : '' }}
            </span>
        </Button>
    </div>
</template>
