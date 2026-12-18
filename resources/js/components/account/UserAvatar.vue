<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Icon from '@/components/Icon.vue';
import { avatarIcon, initialOf } from '@/lib/avatar';
import { folderFillClass } from '@/lib/folderAppearance';
import type { AvatarLook } from '@/types/auth';

/**
 * The owner's avatar: their picture, or an icon (or the initial of their
 * name) on a colour. Without `look` it draws the saved avatar of the
 * signed-in user; the picker passes the look being chosen. Decorative: the
 * control around it carries the label.
 */
const props = withDefaults(
    defineProps<{
        /** Side in CSS pixels. */
        size?: number;
        look?: AvatarLook | null;
        name?: string | null;
    }>(),
    { size: 32, look: undefined, name: undefined },
);

const page = usePage();

const current = computed<AvatarLook>(
    () =>
        (props.look === undefined ? page.props.auth?.avatar : props.look) ?? {
            icon: null,
            color: null,
            image: null,
        },
);
const displayName = computed(() =>
    props.name === undefined ? page.props.auth?.user?.name : props.name,
);

// A picture that fails to load falls back to the icon or initial.
const broken = ref(false);
watch(
    () => current.value.image,
    () => (broken.value = false),
);

const icon = computed(() => avatarIcon(current.value.icon));
const showImage = computed(() => !!current.value.image && !broken.value);
</script>

<template>
    <span
        class="relative inline-flex shrink-0 items-center justify-center overflow-hidden rounded-full select-none"
        :class="
            showImage
                ? 'bg-surface-container-highest'
                : current.color
                  ? [
                        folderFillClass(current.color),
                        'text-surface-container-lowest',
                    ]
                  : 'bg-primary text-on-primary'
        "
        :style="{ width: `${size}px`, height: `${size}px` }"
        aria-hidden="true"
        data-avatar
    >
        <img
            v-if="showImage"
            :src="current.image!"
            alt=""
            draggable="false"
            class="size-full object-cover"
            @error="broken = true"
        />
        <Icon
            v-else-if="icon"
            :name="icon"
            fill
            :size="Math.round(size * 0.56)"
        />
        <span
            v-else
            class="font-display leading-none font-medium"
            :style="{ fontSize: `${Math.round(size * 0.44)}px` }"
            >{{ initialOf(displayName) }}</span
        >
    </span>
</template>
