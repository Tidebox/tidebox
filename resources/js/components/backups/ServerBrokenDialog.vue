<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import CopyLine from './CopyLine.vue';

/** How to bring the whole server back on another computer (docs/backups.md). */
const open = defineModel<boolean>('open', { required: true });

const { t } = useI18n();
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="max-h-[92dvh] overflow-y-auto sm:max-w-[36rem]"
            data-backup-dialog="broken"
        >
            <div class="grid gap-6">
                <DialogHeader class="flex-row items-center gap-4 text-start">
                    <span
                        class="flex size-12 shrink-0 items-center justify-center rounded-full bg-secondary-container text-on-secondary-container"
                        aria-hidden="true"
                    >
                        <Icon name="healing" :size="24" />
                    </span>
                    <div class="grid min-w-0 gap-1">
                        <DialogTitle>{{
                            t('backup.broken.title')
                        }}</DialogTitle>
                        <DialogDescription>
                            {{ t('backup.broken.description') }}
                        </DialogDescription>
                    </div>
                </DialogHeader>
                <ol
                    class="grid list-decimal gap-4 ps-5 type-body-medium text-on-surface marker:text-on-surface-variant"
                >
                    <li>{{ t('backup.broken.step1') }}</li>
                    <li>
                        <div class="grid gap-2">
                            {{ t('backup.broken.step2') }}
                            <CopyLine
                                text="curl -fsSL https://tidebox.dev/install.sh | sh -s -- restore"
                            />
                        </div>
                    </li>
                    <li>{{ t('backup.broken.step3') }}</li>
                </ol>
                <p
                    class="flex items-start gap-3 rounded-2xl bg-tertiary-container px-4 py-3 type-body-medium text-on-tertiary-container"
                >
                    <Icon name="key" :size="20" class="mt-0.5 shrink-0" />
                    <span>{{ t('backup.broken.key') }}</span>
                </p>
                <DialogFooter>
                    <DialogClose as-child>
                        <Button type="button">{{ t('backup.close') }}</Button>
                    </DialogClose>
                </DialogFooter>
            </div>
        </DialogContent>
    </Dialog>
</template>
