<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, nextTick, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import { useFileContext } from '@/components/files/context';
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    keepKeysInDialog,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { FileItem } from '@/lib/files';

/**
 * New > Text file / Markdown file: asks for a name (prefilled with a free
 * "untitled.txt" / "untitled.md"), creates the empty file in the folder
 * shown, and opens it in the editor.
 */
export type NewFileKind = 'text' | 'markdown';

const props = defineProps<{
    /** The kind to create; null keeps the dialog closed. */
    kind: NewFileKind | null;
}>();

const emit = defineEmits<{
    'update:kind': [kind: NewFileKind | null];
}>();

const EXTENSIONS: Record<NewFileKind, string> = {
    text: 'txt',
    markdown: 'md',
};

const { t } = useI18n();
const files = useFileContext();

const name = ref('');
const error = ref<string | null>(null);
const busy = ref(false);
const field = ref<{ $el: HTMLInputElement } | null>(null);

const open = computed({
    get: () => props.kind !== null,
    set: (value: boolean) => {
        if (!value && !busy.value) {
            emit('update:kind', null);
        }
    },
});

const title = computed(() =>
    props.kind === 'markdown'
        ? t('editor.new.markdownTitle')
        : t('editor.new.textTitle'),
);

/** "untitled.txt", or "untitled (2).txt" when that is taken here. */
function freeName(ext: string): string {
    const taken = new Set(
        files.items.value.map((item) => item.name.normalize('NFC')),
    );
    const base = t('editor.new.untitled');

    for (let n = 1; n < 1000; n++) {
        const candidate = n === 1 ? `${base}.${ext}` : `${base} (${n}).${ext}`;

        if (!taken.has(candidate)) {
            return candidate;
        }
    }

    return `${base} ${Date.now()}.${ext}`;
}

watch(
    () => props.kind,
    (kind) => {
        if (kind) {
            name.value = freeName(EXTENSIONS[kind]);
            error.value = null;
        }
    },
    { immediate: true },
);

/** The name without its extension is selected, ready to be typed over. */
function selectBaseName(event: Event) {
    event.preventDefault();

    const input = field.value?.$el;

    if (!input) {
        return;
    }

    const dot = name.value.lastIndexOf('.');

    input.focus();
    input.setSelectionRange(0, dot > 0 ? dot : name.value.length);
}

function messageOf(err: unknown): string {
    if (!axios.isAxiosError(err) || !err.response) {
        return t('editor.errors.network');
    }

    const data = err.response.data as
        | { errors?: Record<string, string[]>; message?: string }
        | undefined;
    const first = data?.errors?.name?.[0] ?? data?.errors?.parent_id?.[0];

    if (first) {
        return first;
    }

    return err.response.status === 419 || err.response.status === 401
        ? t('editor.new.sessionExpired')
        : t('editor.new.failed');
}

async function create() {
    const value = name.value.trim();

    if (!value || busy.value) {
        return;
    }

    busy.value = true;
    error.value = null;

    try {
        const response = await axios.post<{ file: FileItem }>('/files/text', {
            name: value,
            parent_id: files.folder.value?.id ?? null,
        });
        const created = response.data.file;

        busy.value = false;
        emit('update:kind', null);

        // The listing gets the file first: the preview opens files of the
        // listing only.
        router.reload({
            only: ['items', 'storage'],
            onSuccess: () => {
                if (files.files.value.some((item) => item.id === created.id)) {
                    files.ui.open('preview', {
                        fileId: created.id,
                        edit: true,
                    });
                } else {
                    toast.success(
                        t('editor.new.created', { name: created.name }),
                    );
                }
            },
        });
    } catch (err) {
        busy.value = false;
        error.value = messageOf(err);
        await nextTick();
        field.value?.$el.focus();
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="sm:max-w-[28rem]"
            data-new-file-dialog
            @open-auto-focus="selectBaseName"
            @keydown="keepKeysInDialog"
        >
            <form class="grid gap-6" @submit.prevent="create">
                <DialogHeader>
                    <Icon name="note_add" :size="24" class="text-secondary" />
                    <DialogTitle>{{ title }}</DialogTitle>
                    <DialogDescription class="sr-only">
                        {{ t('editor.new.nameLabel') }}
                    </DialogDescription>
                </DialogHeader>

                <div class="grid gap-2">
                    <Label for="new-file-name">
                        {{ t('editor.new.nameLabel') }}
                    </Label>
                    <Input
                        id="new-file-name"
                        ref="field"
                        v-model="name"
                        type="text"
                        maxlength="255"
                        autocomplete="off"
                        spellcheck="false"
                        :aria-invalid="error ? 'true' : undefined"
                        :aria-describedby="error ? 'new-file-error' : undefined"
                        data-new-file-name
                        @input="error = null"
                    />
                    <InputError
                        id="new-file-error"
                        role="alert"
                        :message="error ?? undefined"
                        data-new-file-error
                    />
                </div>

                <DialogFooter>
                    <DialogClose as-child>
                        <Button type="button" variant="text" :disabled="busy">
                            {{ t('common.cancel') }}
                        </Button>
                    </DialogClose>
                    <Button
                        type="submit"
                        :disabled="busy || !name.trim()"
                        data-action="create-file"
                    >
                        <Icon
                            v-if="busy"
                            name="progress_activity"
                            :size="18"
                            class="animate-spin"
                        />
                        {{ t('common.create') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
