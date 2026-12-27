<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { reasonKey } from './errors';

/** What went wrong in a backup dialog: the reason in words, then the detail. */
defineProps<{ code: string; message?: string | null }>();

const { t } = useI18n();
</script>

<template>
    <div
        role="alert"
        class="grid gap-2 rounded-2xl bg-error-container px-4 py-3 text-on-error-container"
        data-backup-error
        :data-code="code"
    >
        <p class="flex items-start gap-2 type-body-medium">
            <Icon name="error" :size="20" class="mt-0.5 shrink-0" />
            <span class="min-w-0">{{ t(reasonKey(code)) }}</span>
        </p>
        <p
            v-if="message"
            class="max-h-28 overflow-y-auto rounded-xl bg-surface-container-lowest/70 px-2.5 py-2 type-body-small font-mono break-all text-on-surface"
        >
            {{ message }}
        </p>
    </div>
</template>
