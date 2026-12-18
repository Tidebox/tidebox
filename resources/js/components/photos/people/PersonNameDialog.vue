<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import type { Person } from '@/components/photos/types';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    keepKeysInDialog,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import PersonAvatar from './PersonAvatar.vue';

/**
 * Asks for the name of a person. When the name typed is already the name
 * of another person, offers to merge with that person instead (the same
 * person, found twice). The page does the request and closes the dialog.
 */
const props = defineProps<{
    /** The person's picture, shown in the header. */
    coverUrl: string | null;
    initial?: string | null;
    busy?: boolean;
    /** The other people, to notice a name already in use. */
    others?: Person[];
}>();

const emit = defineEmits<{
    submit: [name: string];
    merge: [person: Person];
    close: [];
}>();

/** As MlFaces::NAME_MAX on the server. */
const PERSON_NAME_MAX = 120;

const { t } = useI18n();

const name = ref(props.initial ?? '');
const field = useTemplateRef<{ $el: HTMLInputElement }>('field');

const cleaned = computed(() => name.value.replace(/\s+/g, ' ').trim());
const valid = computed(
    () =>
        cleaned.value.length > 0 &&
        cleaned.value.length <= PERSON_NAME_MAX &&
        cleaned.value !== (props.initial ?? '').trim(),
);

/** Another person with this very name (case and accents ignored). */
const sameName = computed<Person | null>(() => {
    const wanted = fold(cleaned.value);

    if (wanted === '') {
        return null;
    }

    return (
        (props.others ?? []).find((p) => p.name && fold(p.name) === wanted) ??
        null
    );
});

function fold(value: string): string {
    return value
        .normalize('NFD')
        .replace(/\p{M}/gu, '')
        .toLocaleLowerCase()
        .trim();
}

function submit(): void {
    if (!props.busy && valid.value) {
        emit('submit', cleaned.value);
    }
}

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
            data-person-name-dialog
            @open-auto-focus="onOpenAutoFocus"
            @keydown="keepKeysInDialog"
        >
            <form class="grid gap-6" @submit.prevent="submit">
                <DialogHeader class="flex-row items-center gap-4 text-start">
                    <span class="w-14 shrink-0" aria-hidden="true">
                        <PersonAvatar :url="coverUrl" :icon-size="28" />
                    </span>
                    <div class="min-w-0">
                        <DialogTitle class="break-words">{{
                            initial
                                ? t('people.person.renameTitle')
                                : t('people.person.nameTitle')
                        }}</DialogTitle>
                        <DialogDescription class="sr-only">{{
                            t('people.person.nameHint')
                        }}</DialogDescription>
                    </div>
                </DialogHeader>

                <div class="grid gap-2">
                    <Label for="person-name">{{
                        t('people.person.name')
                    }}</Label>
                    <Input
                        id="person-name"
                        ref="field"
                        v-model="name"
                        type="text"
                        :maxlength="PERSON_NAME_MAX"
                        :placeholder="t('people.person.namePlaceholder')"
                        :disabled="busy"
                        autocomplete="off"
                        data-person-name
                    />
                    <div
                        v-if="sameName"
                        class="mt-1 flex items-center gap-3 rounded-2xl bg-secondary-container p-3 text-on-secondary-container"
                        data-person-same-name
                    >
                        <span class="w-10 shrink-0" aria-hidden="true">
                            <PersonAvatar
                                :url="sameName.cover_url"
                                :icon-size="20"
                            />
                        </span>
                        <p class="min-w-0 flex-1 type-body-medium">
                            {{
                                t('people.person.sameName', {
                                    name: sameName.name,
                                })
                            }}
                        </p>
                        <Button
                            type="button"
                            variant="text"
                            size="sm"
                            :disabled="busy"
                            @click="emit('merge', sameName)"
                        >
                            {{ t('people.person.mergeInstead') }}
                        </Button>
                    </div>
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="text"
                        :disabled="busy"
                        @click="onOpen(false)"
                    >
                        {{ t('people.cancel') }}
                    </Button>
                    <Button type="submit" :disabled="busy || !valid">
                        <Icon
                            v-if="busy"
                            name="progress_activity"
                            :size="18"
                            class="animate-spin"
                        />
                        {{ t('people.person.save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
