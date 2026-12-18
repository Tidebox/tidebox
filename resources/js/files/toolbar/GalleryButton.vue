<script lang="ts">
// eslint-disable-next-line import/order -- the meta block comes first (files/registry.ts)
import type { ExtensionMeta } from '@/files/registry';

// The first control on the right, before the sort menu (700), in folder
// listings only.
export const meta: ExtensionMeta = {
    order: 600,
    views: ['files'],
};
</script>

<script setup lang="ts">
import { computed } from 'vue';
import { useFileContext } from '@/components/files/context';
import FolderModeSwitch from '@/components/files/FolderModeSwitch.vue';

/**
 * Files | Gallery in the toolbar of a folder that holds photos or videos:
 * the gallery is the current folder in the Photos page. Shown inside a
 * folder only (the root gallery is the Photos page itself).
 */
const files = useFileContext();

const MEDIA = /^(image|video)\//i;

// The gallery is part of the user's own Photos: not for a shared folder.
const visible = computed(
    () =>
        files.folder.value !== null &&
        !files.folder.value.can &&
        files.items.value.some(
            (item) => item.type === 'file' && MEDIA.test(item.mime_type ?? ''),
        ),
);
</script>

<template>
    <FolderModeSwitch
        v-if="visible && files.folder.value"
        :folder-id="files.folder.value.id"
        active="files"
        data-toolbar="gallery"
    />
</template>
