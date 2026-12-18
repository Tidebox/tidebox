<script lang="ts">
// eslint-disable-next-line import/order -- the meta block comes first (files/registry.ts)
import type { ExtensionMeta } from '@/files/registry';

// The first control of the toolbar, in folder listings only: starred and
// search results have no folder to create or upload into. From lg up the
// sidebar's "+ New" takes its place: the button hides, but the component
// stays mounted for its New file dialog and upload inputs (the sidebar and
// the right-click menu use them).
export const meta: ExtensionMeta = {
    order: 100,
    views: ['files'],
};
</script>

<script setup lang="ts">
import { useEventListener } from '@vueuse/core';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import { useFileContext } from '@/components/files/context';
import NewFileDialog from '@/components/files/NewFileDialog.vue';
import type { NewFileKind } from '@/components/files/NewFileDialog.vue';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuSub,
    DropdownMenuSubContent,
    DropdownMenuSubTrigger,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useUpload } from '@/composables/useUpload';
import {
    sourcesFromPicker,
    supportsFolderPicker,
    withoutOsJunk,
} from '@/lib/dropEntries';
import { NEW_FILE_EVENT } from '@/shell/events';

/**
 * "+ New": everything that adds something to the folder on screen, in one
 * menu. New folder, New file (text, Markdown), then Upload files and
 * Upload folder (the browser's folder picker, hidden where there is none:
 * most phones).
 */
const { t } = useI18n();
const files = useFileContext();
const uploads = useUpload();

// Fixed for the life of the page: it depends on the browser only.
const folderPicker = supportsFolderPicker();

const fileInput = ref<HTMLInputElement>();
const folderInput = ref<HTMLInputElement>();
const newFile = ref<NewFileKind | null>(null);

/** Set while an item opens a dialog: the menu must not take focus back. */
let handingOff = false;

const NEW_FILES: { kind: NewFileKind; icon: string; labelKey: string }[] = [
    { kind: 'text', icon: 'description', labelKey: 'editor.new.textFile' },
    {
        kind: 'markdown',
        icon: 'article',
        labelKey: 'editor.new.markdownFile',
    },
];

function newFolder() {
    handingOff = true;
    files.newFolderOpen.value = true;
}

function startNewFile(kind: NewFileKind) {
    handingOff = true;
    newFile.value = kind;
}

useEventListener(window, NEW_FILE_EVENT, (event: Event) => {
    const kind = (event as CustomEvent<NewFileKind>).detail;

    if (
        files.canWrite.value &&
        NEW_FILES.some((entry) => entry.kind === kind)
    ) {
        newFile.value = kind;
    }
});

function onMenuCloseFocus(event: Event) {
    if (handingOff) {
        event.preventDefault();
        handingOff = false;
    }
}

function onPickFiles(event: Event) {
    const input = event.target as HTMLInputElement;
    const picked = Array.from(input.files ?? []);

    // Clear right away so choosing the same files again fires `change`.
    input.value = '';

    if (picked.length) {
        files.upload(picked);
    }
}

/**
 * A folder chosen with the folder picker: recreated inside the folder on
 * screen with its subfolders (empty ones only by dragging, the picker
 * lists files only); uploading it again merges into it.
 */
function onPickFolder(event: Event) {
    const input = event.target as HTMLInputElement;
    const picked = Array.from(input.files ?? []);

    input.value = '';

    // Read now: the user may open another folder while files are queued.
    const target = files.folder.value?.id ?? null;

    if (!picked.length) {
        toast.info(t('folderUpload.pickedEmpty'));

        return;
    }

    const { kept, skipped } = withoutOsJunk(sourcesFromPicker(picked));

    if (skipped > 0) {
        toast.info(t('folderUpload.junkSkipped', skipped));
    }

    if (!kept.length) {
        toast.info(t('folderUpload.pickedEmpty'));

        return;
    }

    uploads.enqueue(kept, target);
}
</script>

<template>
    <!-- Not in a folder someone shared with "Can view" only. -->
    <DropdownMenu v-if="files.canWrite.value">
        <DropdownMenuTrigger as-child>
            <Button class="ps-4 lg:hidden" data-action="new">
                <Icon name="add" :size="20" />
                {{ t('files.new') }}
            </Button>
        </DropdownMenuTrigger>

        <DropdownMenuContent
            align="start"
            class="min-w-60"
            data-new-menu
            @close-auto-focus="onMenuCloseFocus"
        >
            <DropdownMenuItem data-action="new-folder" @select="newFolder">
                <Icon name="create_new_folder" :size="20" />
                {{ t('files.newFolder') }}
            </DropdownMenuItem>

            <DropdownMenuSub>
                <DropdownMenuSubTrigger data-action="new-file">
                    <Icon name="note_add" :size="20" />
                    {{ t('editor.new.menu') }}
                </DropdownMenuSubTrigger>
                <DropdownMenuSubContent class="min-w-52" data-new-file-menu>
                    <DropdownMenuItem
                        v-for="entry in NEW_FILES"
                        :key="entry.kind"
                        :data-new-file="entry.kind"
                        @select="startNewFile(entry.kind)"
                    >
                        <Icon :name="entry.icon" :size="20" />
                        {{ t(entry.labelKey) }}
                    </DropdownMenuItem>
                </DropdownMenuSubContent>
            </DropdownMenuSub>

            <DropdownMenuSeparator />

            <DropdownMenuItem data-action="upload" @select="fileInput?.click()">
                <Icon name="upload_file" :size="20" />
                {{ t('files.uploadFiles') }}
            </DropdownMenuItem>
            <DropdownMenuItem
                v-if="folderPicker"
                :title="t('folderUpload.hint')"
                data-action="upload-folder"
                @select="folderInput?.click()"
            >
                <Icon name="drive_folder_upload" :size="20" />
                {{ t('folderUpload.button') }}
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>

    <input
        ref="fileInput"
        type="file"
        multiple
        class="sr-only"
        tabindex="-1"
        aria-hidden="true"
        data-upload-input
        @change="onPickFiles"
    />
    <input
        v-if="folderPicker"
        ref="folderInput"
        type="file"
        multiple
        webkitdirectory
        class="sr-only"
        tabindex="-1"
        aria-hidden="true"
        data-upload-folder-input
        @change="onPickFolder"
    />

    <NewFileDialog v-model:kind="newFile" />
</template>
