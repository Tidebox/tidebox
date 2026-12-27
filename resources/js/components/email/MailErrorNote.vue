<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { mailReasonKey } from './errors';

/**
 * Why an e-mail did not go out: an optional title, the reason in words,
 * then what the mail server answered.
 */
defineProps<{ code: string; message?: string | null; title?: string }>();

const { t } = useI18n();
</script>

<template>
    <div
        role="alert"
        class="grid gap-2 rounded-2xl bg-error-container px-4 py-3 text-on-error-container"
        data-mail-error
        :data-code="code"
    >
        <div class="flex items-start gap-2 type-body-medium">
            <Icon name="error" :size="20" class="mt-0.5 shrink-0" />
            <div class="grid min-w-0 gap-0.5">
                <p v-if="title" class="type-title-small">{{ title }}</p>
                <p>{{ t(mailReasonKey(code)) }}</p>
            </div>
        </div>
        <p
            v-if="message"
            class="max-h-28 overflow-y-auto rounded-xl bg-surface-container-lowest/70 px-2.5 py-2 type-body-small font-mono break-words text-on-surface"
        >
            {{ message }}
        </p>
    </div>
</template>
