<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { galleryHref } from '@/files/actions/gallery';
import { folderUrl } from '@/lib/files';

/**
 * A folder as files or as a gallery: a two-segment switch (Material
 * segmented button) in the files toolbar and on the folder's gallery page,
 * so either view leads back to the other. Each segment is a link.
 */
const props = defineProps<{
    folderId: string;
    active: 'files' | 'gallery';
    /** On the gallery page: keep "include subfolders" when coming back. */
    subfolders?: boolean;
}>();

const { t } = useI18n();

const segments = computed(() => [
    {
        key: 'files' as const,
        icon: 'folder_open',
        label: t('photos.switch.files'),
        href: folderUrl(props.folderId),
    },
    {
        key: 'gallery' as const,
        icon: 'photo_library',
        label: t('photos.gallery'),
        href: galleryHref({ id: props.folderId }, props.subfolders),
    },
]);
</script>

<template>
    <nav
        class="flex h-10 shrink-0 overflow-hidden rounded-full border border-outline"
        :aria-label="t('photos.switch.label')"
        data-folder-mode-switch
    >
        <Link
            v-for="(segment, index) in segments"
            :key="segment.key"
            :href="segment.href"
            class="flex items-center gap-1.5 px-3.5 type-label-large transition-colors focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary max-sm:px-3"
            :class="[
                index > 0 ? 'border-s border-outline' : '',
                segment.key === active
                    ? 'bg-secondary-container text-on-secondary-container'
                    : 'text-on-surface-variant hover:bg-on-surface/8 hover:text-on-surface',
            ]"
            :aria-current="segment.key === active ? 'page' : undefined"
            :title="segment.label"
            :data-folder-mode="segment.key"
        >
            <Icon
                :name="segment.key === active ? 'check' : segment.icon"
                :size="18"
            />
            <span class="max-sm:sr-only">{{ segment.label }}</span>
        </Link>
    </nav>
</template>
