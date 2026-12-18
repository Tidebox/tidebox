<script setup lang="ts">
import { computed, onMounted } from 'vue';
import { useFileContext } from '@/components/files/context';
import AddToAlbumDialog from '@/components/photos/AddToAlbumDialog.vue';

/**
 * ui.open('add-to-album', { ids }): the "Add to album" dialog of the
 * Photos page, for photos and videos picked in a listing (action
 * files/actions/album.ts). Opened from the address alone (a reload keeps
 * ?overlay= but not the ids) it closes again at once.
 */
const props = defineProps<{
    payload: { ids?: string[] };
}>();

const emit = defineEmits<{
    close: [];
}>();

const files = useFileContext();

const ids = computed(() =>
    Array.isArray(props.payload.ids)
        ? props.payload.ids.filter((id) => typeof id === 'string')
        : [],
);

function done(): void {
    // The items were bulk-selected: the job is done, start afresh.
    if (files.selection.selected.value.size > 1) {
        files.selection.clear();
    }
}

onMounted(() => {
    if (ids.value.length === 0) {
        emit('close');
    }
});
</script>

<template>
    <div data-overlay="add-to-album">
        <AddToAlbumDialog
            v-if="ids.length"
            :ids="ids"
            @done="done"
            @close="emit('close')"
        />
    </div>
</template>
