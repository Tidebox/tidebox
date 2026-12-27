<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { useCopyText } from '@/composables/useCopyText';
import type { RecoveryKeySheet } from './types';

/**
 * The recovery key on screen: right after the first destination (`fresh`:
 * the owner says they saved it before the dialog goes), or shown again
 * after the password.
 */
const open = defineModel<boolean>('open', { required: true });

const props = defineProps<{
    sheet: RecoveryKeySheet | null;
    fresh?: boolean;
}>();

const emit = defineEmits<{ saved: [] }>();

const { t } = useI18n();

const kept = ref(false);
const root = ref<HTMLElement | null>(null);
const { copyText, copiedKey } = useCopyText();

function copy(): void {
    if (props.sheet) {
        void copyText('key', props.sheet.key, root.value);
    }
}

watch(open, (value) => {
    if (value) {
        kept.value = false;
    }
});

const groups = computed(() => props.sheet?.key.split('-') ?? []);

function download(): void {
    if (!props.sheet) {
        return;
    }

    const url = URL.createObjectURL(
        new Blob([props.sheet.sheet], { type: 'text/plain;charset=utf-8' }),
    );
    const link = document.createElement('a');

    link.href = url;
    link.download = props.sheet.filename;
    document.body.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function done(): void {
    emit('saved');
    open.value = false;
}

// A fresh key closes only through "Done", after the box is ticked.
function keepOpen(event: Event): void {
    if (props.fresh) {
        event.preventDefault();
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="max-h-[92dvh] overflow-y-auto sm:max-w-[34rem]"
            :show-close-button="!fresh"
            data-backup-dialog="recovery-key"
            :data-fresh="fresh ? '' : undefined"
            @escape-key-down="keepOpen"
            @pointer-down-outside="keepOpen"
            @interact-outside="keepOpen"
        >
            <div ref="root" class="grid gap-6">
                <DialogHeader class="flex-row items-center gap-4 text-start">
                    <span
                        class="flex size-12 shrink-0 items-center justify-center rounded-full bg-tertiary-container text-on-tertiary-container"
                        aria-hidden="true"
                    >
                        <Icon name="key" :size="24" />
                    </span>
                    <div class="grid min-w-0 gap-1">
                        <DialogTitle>{{
                            fresh
                                ? t('backup.key.freshTitle')
                                : t('backup.key.title')
                        }}</DialogTitle>
                        <DialogDescription>
                            {{ t('backup.key.text') }}
                        </DialogDescription>
                    </div>
                </DialogHeader>

                <div v-if="sheet" class="grid gap-3">
                    <p
                        class="grid grid-cols-5 gap-x-2 gap-y-1 rounded-2xl bg-surface-container-highest px-4 py-4 text-center type-title-medium font-mono tracking-wider text-on-surface select-all max-sm:grid-cols-2"
                        :aria-label="sheet.key"
                        data-recovery-key
                    >
                        <span v-for="(group, index) in groups" :key="index">{{
                            group
                        }}</span>
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            variant="tonal"
                            data-action="download-key"
                            @click="download"
                        >
                            <Icon name="download" :size="18" />
                            {{ t('backup.key.download') }}
                        </Button>
                        <Button
                            type="button"
                            variant="outlined"
                            data-action="copy-key"
                            @click="copy"
                        >
                            <Icon
                                :name="
                                    copiedKey === 'key'
                                        ? 'check'
                                        : 'content_copy'
                                "
                                :size="18"
                            />
                            {{
                                copiedKey === 'key'
                                    ? t('backup.copied')
                                    : t('backup.copy')
                            }}
                        </Button>
                    </div>
                    <p class="type-body-small text-on-surface-variant">
                        {{ t('backup.key.where') }}
                    </p>
                </div>

                <div
                    v-if="fresh"
                    class="flex items-start gap-3 rounded-2xl bg-surface-container-high px-4 py-3"
                >
                    <Checkbox
                        id="recovery-key-kept"
                        class="mt-0.5"
                        :model-value="kept"
                        data-key-kept
                        @update:model-value="(value) => (kept = value === true)"
                    />
                    <Label
                        for="recovery-key-kept"
                        class="cursor-pointer type-body-medium text-on-surface"
                    >
                        {{ t('backup.key.kept') }}
                    </Label>
                </div>

                <DialogFooter>
                    <Button
                        v-if="fresh"
                        type="button"
                        :disabled="!kept"
                        data-action="key-done"
                        @click="done"
                    >
                        {{ t('backup.key.done') }}
                    </Button>
                    <DialogClose v-else as-child>
                        <Button type="button" variant="text">
                            {{ t('backup.close') }}
                        </Button>
                    </DialogClose>
                </DialogFooter>
            </div>
        </DialogContent>
    </Dialog>
</template>
