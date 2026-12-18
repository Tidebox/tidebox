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
import type { CreatedAppPassword, DavConnection } from '@/types/auth';

/**
 * Shows a freshly created app password, the only time it can be read. The
 * dialog does not close on a click outside it, so the secret is not lost
 * by accident.
 */
const props = defineProps<{
    created: CreatedAppPassword | null;
    dav: DavConnection;
}>();

const isOpen = defineModel<boolean>('open', { default: false });

const { t } = useI18n();
const { copyText, copiedKey, failedKey } = useCopyText();

// The fallback copy needs an element inside the dialog (focus stays there).
const body = useTemplateRef<HTMLElement>('body');

// What the client asks for next to the password.
const rows = computed(() => [
    {
        key: 'username',
        label: t('connections.created.username'),
        copyLabel: t('connections.created.copyUsername'),
        value: props.dav.username,
    },
    {
        key: 'url',
        label: t('connections.created.url'),
        copyLabel: t('connections.created.copyUrl'),
        value: props.dav.url,
    },
]);

function copy(key: string, value: string) {
    void copyText(key, value, body.value);
}
</script>

<template>
    <Dialog v-model:open="isOpen">
        <DialogContent
            class="sm:max-w-md"
            data-test="app-password-created"
            @pointer-down-outside.prevent
            @interact-outside.prevent
        >
            <DialogHeader>
                <DialogTitle>{{ t('connections.created.title') }}</DialogTitle>
                <DialogDescription class="break-words">
                    {{
                        t('connections.created.description', {
                            name: created?.name ?? '',
                        })
                    }}
                </DialogDescription>
            </DialogHeader>

            <div v-if="created" ref="body" class="min-w-0 space-y-4">
                <div class="space-y-2">
                    <p class="text-sm font-medium">
                        {{ t('connections.created.secret') }}
                    </p>
                    <div
                        class="flex flex-col gap-3 rounded-lg border border-border bg-muted/50 p-3 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <code
                            class="min-w-0 font-mono text-base font-semibold tracking-wide break-all select-all sm:text-lg"
                            data-test="app-password-secret"
                            >{{ created.secret }}</code
                        >
                        <Button
                            type="button"
                            size="sm"
                            class="shrink-0"
                            :aria-label="t('connections.created.copySecret')"
                            data-test="app-password-copy"
                            @click="copy('secret', created.secret)"
                        >
                            <Icon
                                v-if="copiedKey === 'secret'"
                                name="check"
                                :size="16"
                            />
                            <Icon v-else name="content_copy" :size="16" />
                            {{
                                copiedKey === 'secret'
                                    ? t('connections.created.copied')
                                    : t('connections.created.copy')
                            }}
                        </Button>
                    </div>
                    <p class="text-xs text-muted-foreground">
                        {{ t('connections.created.format') }}
                    </p>
                </div>

                <dl class="space-y-3 text-sm">
                    <div
                        v-for="row in rows"
                        :key="row.key"
                        class="flex items-start justify-between gap-3"
                    >
                        <div class="min-w-0">
                            <dt class="text-xs text-muted-foreground">
                                {{ row.label }}
                            </dt>
                            <dd class="font-mono text-[13px] break-all">
                                {{ row.value }}
                            </dd>
                        </div>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            class="shrink-0"
                            :aria-label="row.copyLabel"
                            :title="row.copyLabel"
                            @click="copy(row.key, row.value)"
                        >
                            <Icon
                                v-if="copiedKey === row.key"
                                name="check"
                                :size="16"
                            />
                            <Icon v-else name="content_copy" :size="16" />
                        </Button>
                    </div>
                </dl>

                <p v-if="failedKey" class="text-sm text-error" role="alert">
                    {{ t('connections.created.copyFailed') }}
                </p>
                <p class="sr-only" aria-live="polite">
                    {{ copiedKey ? t('connections.created.copied') : '' }}
                </p>
            </div>

            <DialogFooter>
                <Button
                    type="button"
                    data-test="app-password-done"
                    @click="isOpen = false"
                >
                    {{ t('connections.created.done') }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
