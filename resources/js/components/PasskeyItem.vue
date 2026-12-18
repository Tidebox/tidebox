<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { ConfirmDialog } from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { useFormat } from '@/composables/useFormat';
import type { Passkey } from '@/types/auth';

const props = defineProps<{
    passkey: Passkey;
}>();

const emit = defineEmits<{
    remove: [id: number, onError: () => void];
}>();

const { t } = useI18n();
const { formatRelative, formatDateTime } = useFormat();

const isDeleting = ref(false);
const isOpen = ref(false);

// Dates come as ISO 8601 and are worded in the reader's language; the
// server's English "3 days ago" is only a fallback.
const added = computed(
    () =>
        formatRelative(props.passkey.created_at) ||
        props.passkey.created_at_diff ||
        '',
);
const lastUsed = computed(
    () =>
        formatRelative(props.passkey.last_used_at) ||
        props.passkey.last_used_at_diff ||
        '',
);

const handleDelete = () => {
    isDeleting.value = true;
    emit('remove', props.passkey.id, () => {
        isDeleting.value = false;
    });
};
</script>

<template>
    <div
        class="flex min-h-14 items-center justify-between gap-3 px-5 py-3"
        data-settings-row
    >
        <div class="flex min-w-0 items-center gap-4">
            <Icon
                name="passkey"
                :size="22"
                class="shrink-0 text-on-surface-variant"
            />
            <div class="grid min-w-0 gap-0.5">
                <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1">
                    <p class="truncate type-body-large text-on-surface">
                        {{ passkey.name }}
                    </p>
                    <span
                        v-if="passkey.authenticator"
                        class="inline-flex items-center rounded-full bg-secondary-container px-2 py-0.5 type-label-small text-on-secondary-container"
                    >
                        {{ passkey.authenticator }}
                    </span>
                </div>
                <p class="type-body-medium text-on-surface-variant">
                    <span
                        v-if="added"
                        :title="formatDateTime(passkey.created_at) || undefined"
                        >{{ t('auth.passkeys.added', { when: added }) }}</span
                    >
                    <template v-if="lastUsed">
                        <span
                            v-if="added"
                            class="mx-1 text-outline"
                            aria-hidden="true"
                            >/</span
                        >
                        <span
                            :title="
                                formatDateTime(passkey.last_used_at) ||
                                undefined
                            "
                            >{{
                                t('auth.passkeys.lastUsed', { when: lastUsed })
                            }}</span
                        >
                    </template>
                </p>
            </div>
        </div>

        <ConfirmDialog
            v-model:open="isOpen"
            destructive
            :busy="isDeleting"
            :title="t('auth.passkeys.removeTitle')"
            :description="
                t('auth.passkeys.removeConfirm', { name: passkey.name })
            "
            :cancel-label="t('auth.passkeys.cancel')"
            :confirm-label="
                isDeleting
                    ? t('auth.passkeys.removing')
                    : t('auth.passkeys.removeSubmit')
            "
            @confirm="handleDelete"
        >
            <template #trigger>
                <Button
                    variant="ghost"
                    size="icon"
                    class="shrink-0 text-error"
                    :title="t('auth.passkeys.remove')"
                    :aria-label="
                        t('auth.passkeys.removeNamed', { name: passkey.name })
                    "
                >
                    <Icon name="delete" :size="20" />
                </Button>
            </template>
        </ConfirmDialog>
    </div>
</template>
