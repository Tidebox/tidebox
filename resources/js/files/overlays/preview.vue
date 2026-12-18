<script setup lang="ts">
import { computed, shallowRef, watch } from 'vue';
import { useFileContext } from '@/components/files/context';
import FilePreview from '@/components/preview/FilePreview.vue';
import { useFileUi } from '@/composables/useFileUi';
import type { FileItem } from '@/lib/files';

/**
 * ui.open('preview', { fileId, edit? }): the preview of a file of the
 * listing, with previous / next over the listing's files in render order.
 * While it is open the URL carries ?preview=<fileId>.
 */
const props = defineProps<{
    payload: { fileId?: string; edit?: boolean };
}>();

const emit = defineEmits<{
    close: [];
}>();

const files = useFileContext();
const ui = useFileUi();

const index = computed(() =>
    files.files.value.findIndex((file) => file.id === props.payload.fileId),
);
const file = computed<FileItem | null>(
    () => files.files.value[index.value] ?? null,
);
const isTop = computed(() => ui.top.value?.name === 'preview');

// The last file shown stays on screen while the overlay fades out.
const shown = shallowRef<FileItem | null>(file.value);

watch(
    [file, isTop],
    ([current, top]) => {
        if (current) {
            shown.value = current;
        } else if (top) {
            // The file left the listing (trashed, moved, renamed away).
            void ui.close({ force: true });
        }
    },
    { immediate: true },
);

const actions = computed(() =>
    shown.value ? files.actions('preview', [shown.value]) : [],
);

async function step(delta: number) {
    const target = files.files.value[index.value + delta];

    if (index.value < 0 || !target || !(await ui.canLeave('preview'))) {
        return;
    }

    ui.update({ fileId: target.id }, 'preview');
}
</script>

<template>
    <FilePreview
        v-if="shown"
        :file="shown"
        :index="index"
        :total="files.files.value.length"
        :actions="actions"
        :active="isTop"
        :edit="payload.edit === true"
        @close="emit('close')"
        @previous="step(-1)"
        @next="step(1)"
        @guard="ui.setCloseGuard($event, 'preview')"
    />
    <div v-else hidden></div>
</template>
