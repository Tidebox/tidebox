<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { ALBUM_NAME_MAX, cleanAlbumName } from '@/components/photos/albums';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    keepKeysInDialog,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * Asks for an album name: for a new album or to rename one. The page does
 * the request (busy while it runs) and closes the dialog when it is done.
 */
const props = defineProps<{
    title: string;
    submitLabel: string;
    initial?: string;
    busy?: boolean;
    /** The prefilled name may be submitted as it is (a suggestion, not a rename). */
    allowUnchanged?: boolean;
}>();

const emit = defineEmits<{
    submit: [name: string];
    close: [];
}>();

const { t } = useI18n();

const name = ref(props.initial ?? '');
const field = useTemplateRef<{ $el: HTMLInputElement }>('field');

const cleaned = computed(() => cleanAlbumName(name.value));
const valid = computed(
    () =>
        cleaned.value.length > 0 &&
        cleaned.value.length <= ALBUM_NAME_MAX &&
        (props.allowUnchanged ||
            cleaned.value !== (props.initial ?? '').trim()),
);

function submit(): void {
    if (!props.busy && valid.value) {
        emit('submit', cleaned.value);
    }
}

/** The dialog asks to close (Escape, scrim, the close button). */
function onOpen(open: boolean): void {
    if (!open && !props.busy) {
        emit('close');
    }
}

function onOpenAutoFocus(event: Event): void {
    event.preventDefault();

    const input = field.value?.$el;

    input?.focus();
    input?.select();
}
</script>

<template>
    <Dialog :open="true" @update:open="onOpen">
        <DialogContent
            class="sm:max-w-[28rem]"
            data-album-name-dialog
            @open-auto-focus="onOpenAutoFocus"
            @keydown="keepKeysInDialog"
        >
            <form class="grid gap-6" @submit.prevent="submit">
                <DialogHeader class="flex-row items-center gap-4 text-start">
                    <span
                        class="flex size-12 shrink-0 items-center justify-center rounded-2xl bg-secondary-container text-on-secondary-container"
                        aria-hidden="true"
                    >
                        <Icon name="photo_album" :size="24" />
                    </span>
                    <DialogTitle class="min-w-0 break-words">{{
                        title
                    }}</DialogTitle>
                </DialogHeader>

                <div class="grid gap-2">
                    <Label for="album-name">{{ t('albums.name') }}</Label>
                    <Input
                        id="album-name"
                        ref="field"
                        v-model="name"
                        type="text"
                        :maxlength="ALBUM_NAME_MAX"
                        :placeholder="t('albums.namePlaceholder')"
                        :disabled="busy"
                        autocomplete="off"
                        data-album-name
                    />
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="text"
                        :disabled="busy"
                        @click="onOpen(false)"
                    >
                        {{ t('albums.cancel') }}
                    </Button>
                    <Button type="submit" :disabled="busy || !valid">
                        <Icon
                            v-if="busy"
                            name="progress_activity"
                            :size="18"
                            class="animate-spin"
                        />
                        {{ submitLabel }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
