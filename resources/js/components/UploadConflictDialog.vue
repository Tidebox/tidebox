<script setup lang="ts">
import { computed, useTemplateRef } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useFormat } from '@/composables/useFormat';
import type {
    ConflictChoice,
    ConflictEntry,
    ConflictRequest,
} from '@/composables/useUpload';

/**
 * The question asked once per upload batch when names are taken in the
 * destination folder. Replace is the default (focused) answer: the content
 * that was there stays as an earlier version.
 */
const props = defineProps<{ request: ConflictRequest | null }>();

const emit = defineEmits<{ choose: [choice: ConflictChoice] }>();

const { t } = useI18n();
const { formatBytes, formatDateTime } = useFormat();

/** Names listed in the dialog when several clash. */
const LISTED = 5;

const replaceButton = useTemplateRef<HTMLButtonElement>('replaceButton');

const conflicts = computed<ConflictEntry[]>(
    () => props.request?.conflicts ?? [],
);
const single = computed(() =>
    conflicts.value.length === 1 ? conflicts.value[0] : null,
);
const folderClashes = computed(
    () =>
        conflicts.value.filter((entry) => entry.reason === 'type_conflict')
            .length,
);
const listed = computed(() => conflicts.value.slice(0, LISTED));
const hidden = computed(() => Math.max(0, conflicts.value.length - LISTED));

function displayName(entry: ConflictEntry): string {
    return entry.relativePath
        ? `${entry.relativePath}/${entry.name}`
        : entry.name;
}

function details(size: number | null, date: string | number | null): string {
    return [
        size === null ? '' : formatBytes(size),
        date === null ? '' : formatDateTime(date),
    ]
        .filter((part) => part !== '')
        .join(' · ');
}

const existingDetails = computed(() => {
    const existing = single.value?.existing;

    if (!existing) {
        return null;
    }

    return existing.type === 'folder'
        ? t('conflict.folder')
        : details(existing.size_raw, existing.modified_at);
});

const incomingDetails = computed(() => {
    const entry = single.value;

    return entry
        ? details(
              entry.size,
              entry.lastModified > 0 ? entry.lastModified : null,
          )
        : null;
});

function choose(choice: ConflictChoice): void {
    emit('choose', choice);
}

function onOpenChange(open: boolean): void {
    // Escape: the same as "Cancel upload".
    if (!open) {
        choose('cancel');
    }
}

function focusReplace(event: Event): void {
    event.preventDefault();
    replaceButton.value?.focus();
}
</script>

<template>
    <Dialog :open="request !== null" @update:open="onOpenChange">
        <DialogContent
            class="max-h-[90dvh] overflow-y-auto sm:max-w-lg"
            :show-close-button="false"
            data-upload-conflict
            @interact-outside="(event: Event) => event.preventDefault()"
            @open-auto-focus="focusReplace"
        >
            <DialogHeader>
                <DialogTitle class="break-words">
                    {{
                        single
                            ? t('conflict.titleOne', {
                                  name: displayName(single),
                              })
                            : t('conflict.titleMany', {
                                  n: conflicts.length,
                              })
                    }}
                </DialogTitle>
                <DialogDescription>
                    {{
                        single
                            ? t('conflict.descriptionOne')
                            : t('conflict.descriptionMany', {
                                  n: conflicts.length,
                                  total: request?.total ?? conflicts.length,
                              })
                    }}
                </DialogDescription>
            </DialogHeader>

            <!-- One clash: what is there and what comes -->
            <div
                v-if="single"
                class="space-y-1 rounded-lg border border-outline-variant bg-surface-container-low px-3 py-2 text-[13px] text-on-surface-variant"
            >
                <p v-if="existingDetails">
                    {{ t('conflict.existing', { details: existingDetails }) }}
                </p>
                <p v-if="incomingDetails">
                    {{ t('conflict.incoming', { details: incomingDetails }) }}
                </p>
            </div>

            <!-- Several: the first names -->
            <ul
                v-else
                class="space-y-1 rounded-lg border border-outline-variant bg-surface-container-low px-3 py-2 text-[13px] text-on-surface"
                data-upload-conflict-list
            >
                <li
                    v-for="entry in listed"
                    :key="entry.itemId"
                    class="flex min-w-0 items-center gap-2"
                >
                    <Icon
                        :name="
                            entry.reason === 'type_conflict'
                                ? 'folder'
                                : 'description'
                        "
                        :size="16"
                        class="shrink-0 text-on-surface-variant"
                    />
                    <span class="min-w-0 truncate" :title="displayName(entry)">
                        {{ displayName(entry) }}
                    </span>
                </li>
                <li v-if="hidden > 0" class="text-on-surface-variant">
                    {{ t('conflict.andMore', { n: hidden }) }}
                </li>
            </ul>

            <p
                v-if="folderClashes > 0"
                class="flex gap-2 text-[12px] text-on-surface-variant"
            >
                <Icon name="info" :size="16" class="shrink-0" />
                <span>{{ t('conflict.folderNote', folderClashes) }}</span>
            </p>

            <div class="grid gap-2">
                <button
                    ref="replaceButton"
                    type="button"
                    class="rounded-xl bg-primary px-4 py-2.5 text-left text-on-primary transition-colors hover:bg-primary-hover focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:ring-offset-2 focus-visible:outline-none"
                    data-choice="replace"
                    @click="choose('replace')"
                >
                    <span class="block text-[14px] font-medium">
                        {{ t('conflict.replace') }}
                    </span>
                    <span class="block text-[12px] opacity-90">
                        {{ t('conflict.replaceHint') }}
                    </span>
                </button>
                <button
                    type="button"
                    class="rounded-xl border border-outline-variant px-4 py-2.5 text-left text-on-surface transition-colors hover:bg-surface-container focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                    data-choice="keep_both"
                    @click="choose('keep_both')"
                >
                    <span class="block text-[14px] font-medium">
                        {{ t('conflict.keepBoth') }}
                    </span>
                    <span class="block text-[12px] text-on-surface-variant">
                        {{ t('conflict.keepBothHint') }}
                    </span>
                </button>
                <button
                    type="button"
                    class="rounded-xl border border-outline-variant px-4 py-2.5 text-left text-on-surface transition-colors hover:bg-surface-container focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                    data-choice="skip"
                    @click="choose('skip')"
                >
                    <span class="block text-[14px] font-medium">
                        {{ t('conflict.skip') }}
                    </span>
                    <span class="block text-[12px] text-on-surface-variant">
                        {{ t('conflict.skipHint') }}
                    </span>
                </button>
            </div>

            <DialogFooter>
                <button
                    type="button"
                    class="rounded-lg px-4 py-2 text-[14px] font-medium text-on-surface-variant transition-colors hover:bg-surface-container hover:text-error focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                    :title="t('conflict.cancelHint')"
                    data-choice="cancel"
                    @click="choose('cancel')"
                >
                    {{ t('conflict.cancel') }}
                </button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
