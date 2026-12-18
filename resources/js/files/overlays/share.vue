<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, shallowRef, watch } from 'vue';
import { useFileContext } from '@/components/files/context';
import ShareDialog from '@/components/sharing/ShareDialog.vue';
import { useFileUi } from '@/composables/useFileUi';

/**
 * ui.open('share', { fileId, tab? }): public links and people of a file
 * or folder; `tab: 'people'` opens on the people it is shared with.
 */
const props = defineProps<{
    payload: { fileId?: string; tab?: 'link' | 'people' };
}>();

const emit = defineEmits<{
    close: [];
}>();

const files = useFileContext();
const ui = useFileUi();

const item = computed(
    () =>
        files.items.value.find(
            (candidate) => candidate.id === props.payload.fileId,
        ) ?? null,
);
const isTop = computed(() => ui.top.value?.name === 'share');

// Kept while the dialog fades out, and when a reload reorders the listing.
const shown = shallowRef(item.value);

watch(
    [item, isTop],
    ([current, top]) => {
        if (current) {
            shown.value = current;
        } else if (top) {
            // The item left the listing: nothing to share any more.
            void ui.close({ force: true });
        }
    },
    { immediate: true },
);

// Creating or revoking a link changes the item's shared badge.
function refreshListing() {
    router.reload({ only: ['items'] });
}
</script>

<template>
    <ShareDialog
        v-if="shown"
        :file="shown"
        :initial-tab="payload.tab === 'people' ? 'people' : 'link'"
        @close="emit('close')"
        @changed="refreshListing"
    />
    <div v-else hidden></div>
</template>
