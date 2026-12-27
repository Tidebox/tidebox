<script setup lang="ts">
import { computed, useTemplateRef } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useCopyText } from '@/composables/useCopyText';
import { formatDateTime } from '@/composables/useFormat';
import type { CreatedAccountLink } from '@/types/users';

/**
 * Shows a fresh invite or password reset link, the only time it can be
 * read, with a Copy button, and whether it was sent by e-mail; if it was
 * not, the admin sends it themselves. The dialog does not close on a click
 * outside it, so the link is not lost by accident.
 */
const props = defineProps<{ created: CreatedAccountLink | null }>();

const isOpen = defineModel<boolean>('open', { default: false });

const { t } = useI18n();
const { copyText, copiedKey, failedKey } = useCopyText();

// The fallback copy needs an element inside the dialog (focus stays there).
const body = useTemplateRef<HTMLElement>('body');

const isInvite = computed(() => props.created?.kind === 'invite');

const who = computed(() => {
    const link = props.created;

    if (!link) {
        return '';
    }

    return link.name || link.email || t('users.link.someone');
});

const text = computed(() => {
    if (!props.created) {
        return '';
    }

    const values = {
        who: who.value,
        date: formatDateTime(props.created.expires_at),
    };

    const about = isInvite.value
        ? t('users.link.inviteText', values)
        : props.created.devices_signed_out
          ? t('users.link.resetTextSignedOut', values)
          : t('users.link.resetText', values);

    // Once it went out by e-mail there is nothing left to send.
    return props.created.mail === 'sent'
        ? about
        : `${t('users.link.sendIt', values)} ${about}`;
});

function copy(): void {
    if (props.created) {
        void copyText('link', props.created.url, body.value);
    }
}
</script>

<template>
    <Dialog v-model:open="isOpen">
        <DialogContent
            class="sm:max-w-lg"
            data-dialog="account-link"
            @pointer-down-outside.prevent
            @interact-outside.prevent
        >
            <DialogHeader class="flex-row items-center gap-4 text-start">
                <span
                    class="flex size-12 shrink-0 items-center justify-center rounded-2xl bg-secondary-container text-on-secondary-container"
                    aria-hidden="true"
                >
                    <Icon :name="isInvite ? 'person_add' : 'key'" :size="24" />
                </span>
                <div class="grid min-w-0 gap-1">
                    <DialogTitle>
                        {{
                            isInvite
                                ? t('users.link.inviteTitle')
                                : t('users.link.resetTitle')
                        }}
                    </DialogTitle>
                    <DialogDescription class="break-words">
                        {{ text }}
                    </DialogDescription>
                </div>
            </DialogHeader>

            <div v-if="created" ref="body" class="grid min-w-0 gap-3">
                <p
                    v-if="created.mail"
                    class="flex items-start gap-2 rounded-2xl px-4 py-3 type-body-medium"
                    :class="
                        created.mail === 'sent'
                            ? 'bg-secondary-container text-on-secondary-container'
                            : 'bg-error-container text-on-error-container'
                    "
                    :role="created.mail === 'failed' ? 'alert' : undefined"
                    :data-account-link-mail="created.mail"
                >
                    <Icon
                        :name="
                            created.mail === 'sent'
                                ? 'mark_email_read'
                                : 'error'
                        "
                        :size="20"
                        class="mt-0.5 shrink-0"
                    />
                    <span class="min-w-0 break-words">{{
                        created.mail === 'sent'
                            ? t('users.link.mailSent', {
                                  address: created.email ?? '',
                              })
                            : t('users.link.mailFailed', {
                                  address: created.email ?? '',
                              })
                    }}</span>
                </p>
                <div
                    class="flex flex-col gap-3 rounded-2xl bg-surface-container-highest p-3 sm:flex-row sm:items-center"
                >
                    <code
                        class="min-w-0 flex-1 type-body-medium font-mono break-all text-on-surface select-all"
                        data-account-link-url
                        >{{ created.url }}</code
                    >
                    <Button
                        type="button"
                        variant="tonal"
                        size="sm"
                        class="shrink-0"
                        data-account-link-copy
                        @click="copy"
                    >
                        <Icon
                            :name="
                                copiedKey === 'link' ? 'check' : 'content_copy'
                            "
                            :size="18"
                        />
                        {{
                            copiedKey === 'link'
                                ? t('users.link.copied')
                                : t('users.link.copy')
                        }}
                    </Button>
                </div>
                <p class="flex gap-2 type-body-small text-on-surface-variant">
                    <Icon name="info" :size="16" class="mt-px shrink-0" />
                    <span>{{ t('users.link.once') }}</span>
                </p>
                <p
                    v-if="failedKey"
                    class="type-body-small text-error"
                    role="alert"
                >
                    {{ t('users.link.copyFailed') }}
                </p>
                <p class="sr-only" aria-live="polite">
                    {{ copiedKey ? t('users.link.copied') : '' }}
                </p>
            </div>

            <DialogFooter>
                <Button type="button" @click="isOpen = false">
                    {{ t('users.link.done') }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
