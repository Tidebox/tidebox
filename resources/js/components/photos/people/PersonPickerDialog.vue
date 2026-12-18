<script setup lang="ts">
import { computed, ref } from 'vue';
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
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import PersonAvatar from './PersonAvatar.vue';

/**
 * Picks one person in a list, with a search field: the person to merge
 * with, the person to move faces to, the person whose name stays after a
 * merge. With `allowNew`, "A new person" comes first. `people` null: the
 * list is still loading.
 */
const props = defineProps<{
    title: string;
    description: string;
    confirmLabel: string;
    people: Person[] | null;
    busy?: boolean;
    allowNew?: boolean;
    /** Preselected person id. */
    initial?: number | null;
    /** Hide the search field (a short list, e.g. the people selected). */
    noSearch?: boolean;
}>();

const emit = defineEmits<{
    /** The person picked; null for "a new person". */
    pick: [person: Person | null];
    close: [];
}>();

const { t } = useI18n();

const NEW = 'new';
const query = ref('');
const choice = ref<string | undefined>(
    props.initial != null
        ? String(props.initial)
        : props.allowNew
          ? NEW
          : undefined,
);

function fold(value: string): string {
    return value.normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase();
}

const shown = computed<Person[]>(() => {
    const list = props.people ?? [];
    const wanted = fold(query.value.trim());

    if (wanted === '') {
        return list;
    }

    return list.filter((p) =>
        fold(p.name ?? t('people.unnamedOne')).includes(wanted),
    );
});

const picked = computed<Person | null | undefined>(() => {
    if (choice.value === NEW) {
        return null;
    }

    return (props.people ?? []).find((p) => String(p.id) === choice.value);
});

function confirm(): void {
    if (!props.busy && picked.value !== undefined) {
        emit('pick', picked.value);
    }
}

function onOpen(open: boolean): void {
    if (!open && !props.busy) {
        emit('close');
    }
}
</script>

<template>
    <Dialog :open="true" @update:open="onOpen">
        <DialogContent
            class="sm:max-w-[30rem]"
            data-person-picker
            @keydown="keepKeysInDialog"
        >
            <form class="grid gap-5" @submit.prevent="confirm">
                <DialogHeader class="text-start">
                    <DialogTitle class="break-words">{{ title }}</DialogTitle>
                    <DialogDescription>{{ description }}</DialogDescription>
                </DialogHeader>

                <div
                    v-if="!noSearch && (people?.length ?? 0) > 6"
                    class="relative"
                >
                    <Icon
                        name="search"
                        :size="20"
                        class="pointer-events-none absolute start-3 top-1/2 -translate-y-1/2 text-on-surface-variant"
                    />
                    <Input
                        v-model="query"
                        type="search"
                        class="ps-10"
                        :placeholder="t('people.search')"
                        :aria-label="t('people.search')"
                        autocomplete="off"
                    />
                </div>

                <div
                    v-if="people === null"
                    class="flex items-center justify-center py-8 text-on-surface-variant"
                >
                    <Icon
                        name="progress_activity"
                        :size="24"
                        class="animate-spin"
                    />
                </div>

                <RadioGroup
                    v-else
                    v-model="choice"
                    class="-mx-2 grid max-h-[50vh] gap-1 overflow-y-auto px-2"
                    :aria-label="title"
                >
                    <label
                        v-if="allowNew"
                        class="flex cursor-pointer items-center gap-3 rounded-2xl p-2 transition-colors hover:bg-on-surface/8"
                        :class="choice === NEW ? 'bg-secondary-container' : ''"
                    >
                        <span
                            class="flex size-11 shrink-0 items-center justify-center rounded-full bg-tertiary-container text-on-tertiary-container"
                            aria-hidden="true"
                        >
                            <Icon name="person_add" :size="22" />
                        </span>
                        <span
                            class="min-w-0 flex-1 type-title-small text-on-surface"
                        >
                            {{ t('people.newPerson') }}
                        </span>
                        <RadioGroupItem :value="NEW" />
                    </label>

                    <label
                        v-for="p in shown"
                        :key="p.id"
                        class="flex cursor-pointer items-center gap-3 rounded-2xl p-2 transition-colors hover:bg-on-surface/8"
                        :class="
                            choice === String(p.id)
                                ? 'bg-secondary-container'
                                : ''
                        "
                        :data-person-option="p.id"
                    >
                        <span class="w-11 shrink-0" aria-hidden="true">
                            <PersonAvatar :url="p.cover_url" :icon-size="22" />
                        </span>
                        <span class="min-w-0 flex-1">
                            <span
                                class="block truncate type-title-small"
                                :class="
                                    p.name
                                        ? 'text-on-surface'
                                        : 'text-on-surface-variant'
                                "
                                >{{ p.name ?? t('people.unnamedOne') }}</span
                            >
                            <span
                                class="block type-body-small text-on-surface-variant"
                                >{{ t('people.photos', p.photos) }}</span
                            >
                        </span>
                        <RadioGroupItem :value="String(p.id)" />
                    </label>

                    <p
                        v-if="!shown.length && !allowNew"
                        class="py-6 text-center type-body-medium text-on-surface-variant"
                    >
                        {{ query ? t('people.noMatch') : t('people.noOthers') }}
                    </p>
                </RadioGroup>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="text"
                        :disabled="busy"
                        @click="onOpen(false)"
                    >
                        {{ t('people.cancel') }}
                    </Button>
                    <Button
                        type="submit"
                        :disabled="busy || picked === undefined"
                        data-person-picker-confirm
                    >
                        <Icon
                            v-if="busy"
                            name="progress_activity"
                            :size="18"
                            class="animate-spin"
                        />
                        {{ confirmLabel }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
