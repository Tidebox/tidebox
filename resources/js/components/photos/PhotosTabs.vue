<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { index as albumsIndex } from '@/actions/App/Http/Controllers/AlbumsController';
import { index as autoIndex } from '@/actions/App/Http/Controllers/Photos/AutoAlbumsController';
import { index as peopleIndex } from '@/actions/App/Http/Controllers/Photos/PeopleController';
import { index as mapIndex } from '@/actions/App/Http/Controllers/Photos/PhotoMapController';
import { index as placesIndex } from '@/actions/App/Http/Controllers/Photos/PhotoPlacesController';
import { index as photosIndex } from '@/actions/App/Http/Controllers/PhotosController';
import Icon from '@/components/Icon.vue';

/**
 * The tabs of the Photos page: the timeline, the map, the places, the
 * people (when the owner switched faces on, shared prop peopleTab), the
 * automatic albums and the albums the owner made.
 */
export type PhotosTab =
    | 'photos'
    | 'map'
    | 'places'
    | 'people'
    | 'auto'
    | 'albums';

const { t } = useI18n();
const page = usePage();

const all = [
    {
        key: 'photos',
        href: photosIndex.url(),
        icon: 'photo_library',
        labelKey: 'gallery.tabs.timeline',
    },
    {
        key: 'map',
        href: mapIndex.url(),
        icon: 'map',
        labelKey: 'gallery.tabs.map',
    },
    {
        key: 'places',
        href: placesIndex.url(),
        icon: 'location_on',
        labelKey: 'gallery.tabs.places',
    },
    {
        key: 'people',
        href: peopleIndex.url(),
        icon: 'face',
        labelKey: 'gallery.tabs.people',
    },
    {
        key: 'auto',
        href: autoIndex.url(),
        icon: 'auto_awesome',
        labelKey: 'gallery.tabs.auto',
    },
    {
        key: 'albums',
        href: albumsIndex.url(),
        icon: 'photo_album',
        labelKey: 'gallery.tabs.albums',
    },
] as const;

const props = defineProps<{
    active: PhotosTab;
}>();

const tabs = computed(() =>
    all.filter(
        (tab) =>
            tab.key !== 'people' ||
            page.props.peopleTab === true ||
            props.active === 'people',
    ),
);
</script>

<template>
    <nav
        class="-mx-4 mb-6 scrollbar-none overflow-x-auto px-4 sm:mx-0 sm:px-0"
        :aria-label="t('albums.tabsLabel')"
        data-photos-tabs
    >
        <div class="flex min-w-max gap-1 border-b border-outline-variant">
            <Link
                v-for="tab in tabs"
                :key="tab.key"
                :href="tab.href"
                class="-mb-px flex items-center gap-1.5 border-b-2 px-3 py-2 text-[14px] font-medium whitespace-nowrap transition-colors"
                :class="
                    active === tab.key
                        ? 'border-primary text-primary'
                        : 'border-transparent text-on-surface-variant hover:text-on-surface'
                "
                :aria-current="active === tab.key ? 'page' : undefined"
                :data-tab="tab.key"
            >
                <Icon :name="tab.icon" :size="18" :fill="active === tab.key" />
                {{ t(tab.labelKey) }}
            </Link>
        </div>
    </nav>
</template>
