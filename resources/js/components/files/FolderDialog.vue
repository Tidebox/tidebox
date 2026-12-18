<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { RadioGroupItem, RadioGroupRoot } from 'reka-ui';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFileContext } from '@/components/files/context';
import FolderGlyph from '@/components/files/FolderGlyph.vue';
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
import { Switch } from '@/components/ui/switch';
import {
    FOLDER_COLORS,
    FOLDER_ICONS,
    folderColor,
    folderFillClass,
    folderIcon,
    folderTintClass,
    suggestAppearance,
} from '@/lib/folderAppearance';

/**
 * New folder (from "+ New") and Customize (from a folder's menu): name,
 * colour and icon, with a live preview. A new folder can be opened right
 * after it is made. Colour and icon are names the server validates
 * (App\Support\FolderAppearance); "default" sends null.
 */
const { t } = useI18n();
const files = useFileContext();

/** Radio values: an empty string stands for the default (null). */
const DEFAULT = '';

const name = ref('');
const color = ref<string>(DEFAULT);
const icon = ref<string>(DEFAULT);
const openAfter = ref(false);
/**
 * Set once the owner picks a colour or icon by hand: from then on the
 * name no longer changes them. Customizing a folder starts touched, so
 * renaming it never overrides what it already has.
 */
const colorTouched = ref(false);
const iconTouched = ref(false);
const error = ref<string | null>(null);
const busy = ref(false);
const field = ref<{ $el: HTMLInputElement } | null>(null);

const editing = computed(() => files.customizingFolder.value);
const creating = computed(() => files.newFolderOpen.value && !editing.value);

const open = computed({
    get: () => creating.value || editing.value !== null,
    set: (value: boolean) => {
        if (!value && !busy.value) {
            files.newFolderOpen.value = false;
            files.customizingFolder.value = null;
        }
    },
});

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    const folder = editing.value;
    name.value = folder?.name ?? '';
    color.value = folderColor(folder?.color) ?? DEFAULT;
    icon.value = folderIcon(folder?.icon) ?? DEFAULT;
    colorTouched.value = folder !== null;
    iconTouched.value = folder !== null;
    error.value = null;
});

/** What the name suggests (lib/folderAppearance.ts, suggestAppearance). */
const suggestion = computed(() => suggestAppearance(name.value));

// Automatic classification: while the owner types, the colour and icon
// follow the name, until they choose one themselves.
watch(suggestion, (next) => {
    if (!colorTouched.value) {
        color.value = next?.color ?? DEFAULT;
    }

    if (!iconTouched.value) {
        icon.value = next?.icon ?? DEFAULT;
    }
});

/** True while what is shown is the automatic choice. */
const automatic = computed(
    () =>
        suggestion.value !== null &&
        !(colorTouched.value && iconTouched.value) &&
        (color.value === suggestion.value.color ||
            icon.value === suggestion.value.icon),
);

function pickColor(value: unknown) {
    colorTouched.value = true;
    color.value = typeof value === 'string' ? value : DEFAULT;
}

function pickIcon(value: unknown) {
    iconTouched.value = true;
    icon.value = typeof value === 'string' ? value : DEFAULT;
}

const title = computed(() =>
    editing.value
        ? t('files.folderDialog.editTitle')
        : t('files.folderDialog.createTitle'),
);

const previewColor = computed(() => color.value || null);
const previewIcon = computed(() => icon.value || null);

function focusName() {
    const input = field.value?.$el;

    if (input) {
        input.focus();
        input.select();
    }
}

function onOpenAutoFocus(event: Event) {
    event.preventDefault();
    focusName();
}

function close() {
    busy.value = false;
    open.value = false;
}

function submit() {
    const value = name.value.trim();

    if (!value || busy.value) {
        return;
    }

    const appearance = {
        color: color.value || null,
        icon: icon.value || null,
    };
    const options = {
        preserveScroll: true,
        onSuccess: close,
        onError: (errors: Record<string, string>) => {
            error.value =
                errors.name ??
                errors.color ??
                errors.icon ??
                errors.parent_id ??
                t('common.error');
            focusName();
        },
        onFinish: () => {
            busy.value = false;
        },
    };

    busy.value = true;
    const folder = editing.value;

    if (folder) {
        router.patch(
            `/files/${folder.id}`,
            {
                ...(value !== folder.name ? { name: value } : {}),
                ...appearance,
            },
            options,
        );

        return;
    }

    router.post(
        '/files/folder',
        {
            name: value,
            parent_id: files.folder.value?.id ?? null,
            open: openAfter.value,
            ...appearance,
        },
        // Opening it is a visit to the new folder: no scroll to keep.
        { ...options, preserveScroll: !openAfter.value },
    );
}

const swatchClass =
    'relative flex size-9 cursor-pointer items-center justify-center rounded-full outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 focus-visible:ring-offset-surface-container-high data-[state=checked]:ring-2 data-[state=checked]:ring-on-surface data-[state=checked]:ring-offset-2 data-[state=checked]:ring-offset-surface-container-high';

const iconClass =
    'state-layer flex size-11 cursor-pointer items-center justify-center rounded-xl text-on-surface-variant outline-none focus-visible:ring-2 focus-visible:ring-primary data-[state=checked]:bg-secondary-container data-[state=checked]:text-on-secondary-container';
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="sm:max-w-[34rem]"
            data-folder-dialog
            :data-mode="editing ? 'edit' : 'create'"
            @open-auto-focus="onOpenAutoFocus"
            @keydown="keepKeysInDialog"
        >
            <form class="grid gap-6" @submit.prevent="submit">
                <DialogHeader class="flex-row items-center gap-4 text-start">
                    <span
                        class="flex size-16 shrink-0 items-center justify-center rounded-2xl transition-colors duration-(--cs-duration-short4) ease-standard"
                        :class="folderTintClass(previewColor)"
                        aria-hidden="true"
                    >
                        <FolderGlyph
                            :color="previewColor"
                            :icon="previewIcon"
                            :size="44"
                        />
                    </span>
                    <div class="grid min-w-0 gap-1">
                        <DialogTitle>{{ title }}</DialogTitle>
                        <DialogDescription>
                            {{ t('files.folderDialog.description') }}
                        </DialogDescription>
                        <p
                            v-if="automatic"
                            class="flex items-center gap-1 type-label-medium text-primary"
                            data-folder-automatic
                        >
                            <Icon name="auto_awesome" :size="16" />
                            {{ t('files.folderDialog.automatic') }}
                        </p>
                    </div>
                </DialogHeader>

                <div class="grid gap-2">
                    <Label for="folder-dialog-name">
                        {{ t('files.folderDialog.name') }}
                    </Label>
                    <Input
                        id="folder-dialog-name"
                        ref="field"
                        v-model="name"
                        type="text"
                        maxlength="255"
                        autocomplete="off"
                        :placeholder="t('files.folderName')"
                        :aria-invalid="error ? 'true' : undefined"
                        :aria-describedby="
                            error ? 'folder-dialog-error' : undefined
                        "
                        data-folder-name
                        @input="error = null"
                    />
                    <InputError
                        id="folder-dialog-error"
                        role="alert"
                        :message="error ?? undefined"
                    />
                </div>

                <div class="grid gap-3">
                    <span
                        id="folder-dialog-color"
                        class="type-label-large text-on-surface"
                    >
                        {{ t('files.folderDialog.color') }}
                    </span>
                    <RadioGroupRoot
                        :model-value="color"
                        orientation="horizontal"
                        loop
                        class="flex flex-wrap gap-2 px-0.5"
                        aria-labelledby="folder-dialog-color"
                        @update:model-value="pickColor"
                    >
                        <RadioGroupItem
                            :value="DEFAULT"
                            :class="[swatchClass, folderFillClass(null)]"
                            :title="t('files.folderDialog.default')"
                            :aria-label="t('files.folderDialog.default')"
                            data-folder-color-option="default"
                        >
                            <Icon
                                v-if="color === DEFAULT"
                                name="check"
                                :size="20"
                                class="text-surface-container-lowest"
                            />
                        </RadioGroupItem>
                        <RadioGroupItem
                            v-for="option in FOLDER_COLORS"
                            :key="option"
                            :value="option"
                            :class="[swatchClass, folderFillClass(option)]"
                            :title="t(`files.folderDialog.colors.${option}`)"
                            :aria-label="
                                t(`files.folderDialog.colors.${option}`)
                            "
                            :data-folder-color-option="option"
                        >
                            <Icon
                                v-if="color === option"
                                name="check"
                                :size="20"
                                class="text-surface-container-lowest"
                            />
                        </RadioGroupItem>
                    </RadioGroupRoot>
                </div>

                <div class="grid gap-3">
                    <span
                        id="folder-dialog-icon"
                        class="type-label-large text-on-surface"
                    >
                        {{ t('files.folderDialog.icon') }}
                    </span>
                    <RadioGroupRoot
                        :model-value="icon"
                        loop
                        class="grid grid-cols-[repeat(auto-fill,minmax(2.75rem,1fr))] gap-1"
                        aria-labelledby="folder-dialog-icon"
                        @update:model-value="pickIcon"
                    >
                        <RadioGroupItem
                            :value="DEFAULT"
                            :class="iconClass"
                            :title="t('files.folderDialog.noIcon')"
                            :aria-label="t('files.folderDialog.noIcon')"
                            data-folder-icon-option="none"
                        >
                            <Icon name="block" :size="22" />
                        </RadioGroupItem>
                        <RadioGroupItem
                            v-for="option in FOLDER_ICONS"
                            :key="option"
                            :value="option"
                            :class="iconClass"
                            :title="t(`files.folderDialog.icons.${option}`)"
                            :aria-label="
                                t(`files.folderDialog.icons.${option}`)
                            "
                            :data-folder-icon-option="option"
                        >
                            <Icon :name="option" :size="22" />
                        </RadioGroupItem>
                    </RadioGroupRoot>
                </div>

                <label
                    v-if="!editing"
                    class="flex cursor-pointer items-center justify-between gap-4 rounded-2xl bg-surface-container px-4 py-3"
                >
                    <span class="type-body-large text-on-surface">
                        {{ t('files.folderDialog.openAfter') }}
                    </span>
                    <Switch v-model="openAfter" data-folder-open-after />
                </label>

                <DialogFooter>
                    <DialogClose as-child>
                        <Button type="button" variant="text" :disabled="busy">
                            {{ t('common.cancel') }}
                        </Button>
                    </DialogClose>
                    <Button
                        type="submit"
                        :disabled="busy || !name.trim()"
                        data-action="save-folder"
                    >
                        <Icon
                            v-if="busy"
                            name="progress_activity"
                            :size="18"
                            class="animate-spin"
                        />
                        {{ editing ? t('common.save') : t('common.create') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
