<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { RadioGroupItem, RadioGroupRoot } from 'reka-ui';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import UserAvatar from '@/components/account/UserAvatar.vue';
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
} from '@/components/ui/dialog';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { AVATAR_ICONS, avatarIcon, initialOf } from '@/lib/avatar';
import {
    FOLDER_COLORS,
    folderColor,
    folderFillClass,
} from '@/lib/folderAppearance';
import type { AvatarLook } from '@/types/auth';

/**
 * The avatar picker: an icon (or the initial) on a colour, an uploaded
 * picture, or one of the owner's photos. Saving goes to
 * Settings\AvatarController; the shared auth.avatar then redraws every
 * avatar on the page.
 */
const open = defineModel<boolean>('open', { required: true });

const { t } = useI18n();
const page = usePage();

type Tab = 'icon' | 'upload' | 'photos';

const DEFAULT = 'default';

const tab = ref<Tab>('icon');
const icon = ref<string>(DEFAULT);
const color = ref<string>(DEFAULT);
const busy = ref(false);
const error = ref<string | undefined>();

// ── Upload ──────────────────────────────────────────────────────────────────
const picked = ref<Blob | null>(null);
const pickedUrl = ref<string | null>(null);
const fileInput = ref<HTMLInputElement | null>(null);

// ── Photos ──────────────────────────────────────────────────────────────────
type Photo = { id: string; name: string; thumb: string };
const photos = ref<Photo[]>([]);
const nextPage = ref<number | null>(1);
const loadingPhotos = ref(false);
const photo = ref<Photo | null>(null);

const name = computed(() => page.props.auth?.user?.name ?? '');

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    const saved = page.props.auth?.avatar;
    tab.value = saved?.image ? 'upload' : 'icon';
    icon.value = avatarIcon(saved?.icon) ?? DEFAULT;
    color.value = folderColor(saved?.color) ?? DEFAULT;
    error.value = undefined;
    photo.value = null;
    setPicked(null);
});

watch(tab, (value) => {
    error.value = undefined;

    if (value === 'photos' && photos.value.length === 0) {
        loadPhotos();
    }
});

/** What the avatar would look like with the choice on screen. */
const preview = computed<AvatarLook>(() => {
    if (tab.value === 'upload' && pickedUrl.value) {
        return { icon: null, color: null, image: pickedUrl.value };
    }

    if (tab.value === 'photos' && photo.value) {
        return { icon: null, color: null, image: photo.value.thumb };
    }

    if (tab.value !== 'icon' && page.props.auth?.avatar?.image) {
        return page.props.auth.avatar;
    }

    return {
        icon: icon.value === DEFAULT ? null : icon.value,
        color: color.value === DEFAULT ? null : color.value,
        image: null,
    };
});

const canSave = computed(() => {
    if (busy.value) {
        return false;
    }

    if (tab.value === 'upload') {
        return picked.value !== null;
    }

    if (tab.value === 'photos') {
        return photo.value !== null;
    }

    return true;
});

function setPicked(blob: Blob | null): void {
    if (pickedUrl.value) {
        URL.revokeObjectURL(pickedUrl.value);
    }

    picked.value = blob;
    pickedUrl.value = blob ? URL.createObjectURL(blob) : null;
}

onBeforeUnmount(() => setPicked(null));

/**
 * The centre square of the picture, at most 512 px, as WebP: a phone photo
 * of several megabytes goes up as a few kilobytes. The server crops and
 * re-encodes it again. A picture the browser cannot decode (HEIC outside
 * Safari) goes up as it is, for the server to accept or refuse.
 */
async function shrink(file: File): Promise<Blob> {
    try {
        const bitmap = await createImageBitmap(file, {
            imageOrientation: 'from-image',
        });
        const side = Math.min(bitmap.width, bitmap.height);
        const edge = Math.min(512, side);
        const canvas = document.createElement('canvas');
        canvas.width = edge;
        canvas.height = edge;
        canvas
            .getContext('2d')
            ?.drawImage(
                bitmap,
                (bitmap.width - side) / 2,
                (bitmap.height - side) / 2,
                side,
                side,
                0,
                0,
                edge,
                edge,
            );
        bitmap.close();

        const blob = await new Promise<Blob | null>((resolve) =>
            canvas.toBlob(resolve, 'image/webp', 0.9),
        );

        return blob ?? file;
    } catch {
        return file;
    }
}

async function onFile(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';

    if (!file) {
        return;
    }

    error.value = undefined;
    setPicked(await shrink(file));
}

function onDrop(event: DragEvent): void {
    const file = event.dataTransfer?.files?.[0];

    if (file && file.type.startsWith('image/')) {
        error.value = undefined;
        void shrink(file).then(setPicked);
    }
}

async function loadPhotos(): Promise<void> {
    if (loadingPhotos.value || nextPage.value === null) {
        return;
    }

    loadingPhotos.value = true;

    try {
        const response = await fetch(
            `/settings/avatar/photos?page=${nextPage.value}`,
            {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            },
        );

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        const data = (await response.json()) as {
            items: Photo[];
            next: number | null;
        };
        photos.value.push(...data.items);
        nextPage.value = data.next;
    } catch {
        error.value = t('shell.avatar.photosFailed');
    } finally {
        loadingPhotos.value = false;
    }
}

function save(): void {
    if (!canSave.value) {
        return;
    }

    busy.value = true;
    error.value = undefined;

    const options = {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => (open.value = false),
        onError: (errors: Record<string, string>) =>
            (error.value =
                errors.image ??
                errors.file ??
                errors.icon ??
                errors.color ??
                t('shell.avatar.failed')),
        onFinish: () => (busy.value = false),
    };

    if (tab.value === 'upload' && picked.value) {
        const type = picked.value.type || 'image/webp';
        const file = new File([picked.value], 'avatar', { type });
        router.post(
            '/settings/avatar/image',
            { image: file },
            { ...options, forceFormData: true },
        );

        return;
    }

    if (tab.value === 'photos' && photo.value) {
        router.post(
            '/settings/avatar/from-file',
            { file: photo.value.id },
            options,
        );

        return;
    }

    router.put(
        '/settings/avatar',
        {
            icon: icon.value === DEFAULT ? null : icon.value,
            color: color.value === DEFAULT ? null : color.value,
        },
        options,
    );
}

const swatchClass =
    'relative flex size-9 cursor-pointer items-center justify-center rounded-full outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 focus-visible:ring-offset-surface-container-high data-[state=checked]:ring-2 data-[state=checked]:ring-on-surface data-[state=checked]:ring-offset-2 data-[state=checked]:ring-offset-surface-container-high';

const iconClass =
    'state-layer flex size-11 cursor-pointer items-center justify-center rounded-xl text-on-surface-variant outline-none focus-visible:ring-2 focus-visible:ring-primary data-[state=checked]:bg-secondary-container data-[state=checked]:text-on-secondary-container';
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-[34rem]" data-dialog="avatar">
            <form class="grid gap-5" @submit.prevent="save">
                <DialogHeader class="flex-row items-center gap-4 text-start">
                    <UserAvatar :size="64" :look="preview" :name="name" />
                    <div class="grid min-w-0 gap-1">
                        <DialogTitle>{{ t('shell.avatar.title') }}</DialogTitle>
                        <DialogDescription>
                            {{ t('shell.avatar.description') }}
                        </DialogDescription>
                    </div>
                </DialogHeader>

                <Tabs v-model="tab">
                    <TabsList>
                        <TabsTrigger value="icon" data-avatar-tab="icon">
                            {{ t('shell.avatar.tabs.icon') }}
                        </TabsTrigger>
                        <TabsTrigger value="upload" data-avatar-tab="upload">
                            {{ t('shell.avatar.tabs.upload') }}
                        </TabsTrigger>
                        <TabsTrigger value="photos" data-avatar-tab="photos">
                            {{ t('shell.avatar.tabs.photos') }}
                        </TabsTrigger>
                    </TabsList>

                    <!-- Icon and colour -->
                    <TabsContent value="icon" class="grid gap-5 pt-4">
                        <div class="grid gap-3">
                            <span
                                id="avatar-color"
                                class="type-label-large text-on-surface"
                                >{{ t('shell.avatar.color') }}</span
                            >
                            <RadioGroupRoot
                                v-model="color"
                                orientation="horizontal"
                                loop
                                class="flex flex-wrap gap-2 px-0.5"
                                aria-labelledby="avatar-color"
                            >
                                <RadioGroupItem
                                    :value="DEFAULT"
                                    :class="[swatchClass, 'bg-primary']"
                                    :title="t('shell.avatar.defaultColor')"
                                    :aria-label="t('shell.avatar.defaultColor')"
                                >
                                    <Icon
                                        v-if="color === DEFAULT"
                                        name="check"
                                        :size="20"
                                        class="text-on-primary"
                                    />
                                </RadioGroupItem>
                                <RadioGroupItem
                                    v-for="option in FOLDER_COLORS"
                                    :key="option"
                                    :value="option"
                                    :class="[
                                        swatchClass,
                                        folderFillClass(option),
                                    ]"
                                    :title="
                                        t(`files.folderDialog.colors.${option}`)
                                    "
                                    :aria-label="
                                        t(`files.folderDialog.colors.${option}`)
                                    "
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
                                id="avatar-icon"
                                class="type-label-large text-on-surface"
                                >{{ t('shell.avatar.icon') }}</span
                            >
                            <RadioGroupRoot
                                v-model="icon"
                                loop
                                class="grid grid-cols-[repeat(auto-fill,minmax(2.75rem,1fr))] gap-1"
                                aria-labelledby="avatar-icon"
                            >
                                <RadioGroupItem
                                    :value="DEFAULT"
                                    :class="[
                                        iconClass,
                                        'type-title-medium font-display',
                                    ]"
                                    :title="t('shell.avatar.initial')"
                                    :aria-label="t('shell.avatar.initial')"
                                >
                                    {{ initialOf(name) }}
                                </RadioGroupItem>
                                <RadioGroupItem
                                    v-for="option in AVATAR_ICONS"
                                    :key="option"
                                    :value="option"
                                    :class="iconClass"
                                    :data-avatar-icon="option"
                                >
                                    <Icon :name="option" :size="22" />
                                </RadioGroupItem>
                            </RadioGroupRoot>
                        </div>
                    </TabsContent>

                    <!-- Upload -->
                    <TabsContent value="upload" class="pt-4">
                        <button
                            type="button"
                            class="flex w-full flex-col items-center justify-center gap-2 rounded-2xl border-2 border-dashed border-outline-variant px-4 py-8 text-center transition-colors hover:border-primary hover:bg-primary/5 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                            data-action="avatar-upload"
                            @click="fileInput?.click()"
                            @dragover.prevent
                            @drop.prevent="onDrop"
                        >
                            <Icon
                                :name="
                                    picked
                                        ? 'check_circle'
                                        : 'add_photo_alternate'
                                "
                                :size="32"
                                class="text-primary"
                            />
                            <span class="type-title-small text-on-surface">{{
                                picked
                                    ? t('shell.avatar.uploadAnother')
                                    : t('shell.avatar.uploadPick')
                            }}</span>
                            <span
                                class="type-body-small text-on-surface-variant"
                                >{{ t('shell.avatar.uploadHint') }}</span
                            >
                        </button>
                        <input
                            ref="fileInput"
                            type="file"
                            accept="image/*"
                            class="hidden"
                            @change="onFile"
                        />
                    </TabsContent>

                    <!-- Photos -->
                    <TabsContent value="photos" class="pt-4">
                        <RadioGroupRoot
                            v-if="photos.length"
                            :model-value="photo?.id"
                            class="grid max-h-72 grid-cols-[repeat(auto-fill,minmax(5rem,1fr))] gap-1.5 overflow-y-auto rounded-xl"
                            :aria-label="t('shell.avatar.tabs.photos')"
                            @update:model-value="
                                (id) =>
                                    (photo =
                                        photos.find((p) => p.id === id) ?? null)
                            "
                        >
                            <RadioGroupItem
                                v-for="item in photos"
                                :key="item.id"
                                :value="item.id"
                                class="relative aspect-square cursor-pointer overflow-hidden rounded-xl bg-surface-container outline-none focus-visible:ring-2 focus-visible:ring-primary data-[state=checked]:ring-3 data-[state=checked]:ring-primary data-[state=checked]:ring-inset"
                                :title="item.name"
                                :aria-label="item.name"
                                data-avatar-photo
                            >
                                <img
                                    :src="item.thumb"
                                    alt=""
                                    loading="lazy"
                                    decoding="async"
                                    draggable="false"
                                    class="size-full object-cover"
                                />
                                <span
                                    v-if="photo?.id === item.id"
                                    class="absolute end-1 top-1 flex size-6 items-center justify-center rounded-full bg-primary text-on-primary"
                                >
                                    <Icon name="check" :size="16" />
                                </span>
                            </RadioGroupItem>
                        </RadioGroupRoot>
                        <p
                            v-else-if="!loadingPhotos"
                            class="rounded-2xl bg-surface-container px-4 py-8 text-center type-body-medium text-on-surface-variant"
                        >
                            {{ t('shell.avatar.noPhotos') }}
                        </p>
                        <div class="mt-2 flex justify-center">
                            <Button
                                v-if="nextPage !== null && photos.length"
                                type="button"
                                variant="text"
                                :disabled="loadingPhotos"
                                @click="loadPhotos"
                            >
                                {{ t('shell.avatar.morePhotos') }}
                            </Button>
                            <Icon
                                v-else-if="loadingPhotos"
                                name="progress_activity"
                                :size="24"
                                class="animate-spin text-on-surface-variant"
                            />
                        </div>
                    </TabsContent>
                </Tabs>

                <InputError :message="error" />

                <DialogFooter>
                    <DialogClose as-child>
                        <Button type="button" variant="text" :disabled="busy">
                            {{ t('common.cancel') }}
                        </Button>
                    </DialogClose>
                    <Button
                        type="submit"
                        :disabled="!canSave"
                        data-action="save-avatar"
                    >
                        <Icon
                            v-if="busy"
                            name="progress_activity"
                            :size="18"
                            class="animate-spin"
                        />
                        {{ t('common.save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
