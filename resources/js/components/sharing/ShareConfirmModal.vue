<script setup lang="ts">
import { nextTick, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import {
    dialogDescriptionClass,
    dialogFooterClass,
    dialogHeaderClass,
    dialogOverlayClass,
    dialogSurfaceClass,
    dialogTitleClass,
} from '@/components/ui/dialog/styles';
import { cn } from '@/lib/utils';

/**
 * A small confirmation in front of everything else (also in front of the
 * share dialog). Escape cancels it and goes no further: the key is caught
 * on the way down, so the dialog or page behind it stays open.
 */
const props = withDefaults(
    defineProps<{
        title: string;
        message?: string;
        confirmLabel: string;
        icon?: string;
        busy?: boolean;
    }>(),
    { message: '', icon: 'link_off', busy: false },
);

const emit = defineEmits<{
    confirm: [];
    cancel: [];
}>();

const { t } = useI18n();
const confirmButton = ref<{ $el: HTMLButtonElement } | null>(null);

function onKeydown(event: KeyboardEvent) {
    if (event.key !== 'Escape') {
        return;
    }

    event.preventDefault();
    event.stopPropagation();

    if (!props.busy) {
        emit('cancel');
    }
}

onMounted(() => {
    document.addEventListener('keydown', onKeydown, true);
    void nextTick(() => confirmButton.value?.$el.focus());
});

onUnmounted(() => {
    document.removeEventListener('keydown', onKeydown, true);
});
</script>

<!-- Visually the shared confirmation dialog (components/ui/alert-dialog,
     ConfirmDialog), built inline: it opens over the overlays of the files
     view, which track each other through data-overlay and their own
     Escape handling, so it cannot be a portalled reka dialog. -->
<template>
    <div
        :class="
            cn(
                dialogOverlayClass,
                'z-220 flex items-center justify-center p-4 animate-in fade-in-0',
            )
        "
        data-overlay="share-confirm"
        @click.self="!busy && emit('cancel')"
    >
        <div
            :class="
                cn(
                    dialogSurfaceClass,
                    'w-full max-w-[28rem] animate-in fade-in-0 zoom-in-90 duration-(--cs-duration-medium2) ease-spatial-fast',
                )
            "
            role="alertdialog"
            aria-modal="true"
            :aria-label="title"
        >
            <div :class="cn(dialogHeaderClass, 'items-center text-center')">
                <Icon :name="icon" :size="24" class="text-error" />
                <h2 :class="cn(dialogTitleClass, 'break-words')">
                    {{ title }}
                </h2>
                <p
                    v-if="message"
                    :class="cn(dialogDescriptionClass, 'break-words')"
                >
                    {{ message }}
                </p>
            </div>
            <div :class="dialogFooterClass">
                <Button
                    variant="text"
                    :disabled="busy"
                    data-action="cancel"
                    @click="emit('cancel')"
                >
                    {{ t('common.cancel') }}
                </Button>
                <Button
                    ref="confirmButton"
                    variant="destructive"
                    :disabled="busy"
                    data-action="confirm"
                    @click="emit('confirm')"
                >
                    <Icon
                        v-if="busy"
                        name="progress_activity"
                        :size="18"
                        class="animate-spin"
                    />
                    {{ confirmLabel }}
                </Button>
            </div>
        </div>
    </div>
</template>
