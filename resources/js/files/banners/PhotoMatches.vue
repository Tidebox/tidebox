<script lang="ts">
// eslint-disable-next-line import/order -- the meta block comes first (files/registry.ts)
import type { ExtensionMeta } from '@/files/registry';

export const meta: ExtensionMeta = {
    order: 60,
    views: ['search'],
};
</script>

<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import {
    index as searchAction,
    quick as quickAction,
} from '@/actions/App/Http/Controllers/Photos/PhotoSearchController';
import Icon from '@/components/Icon.vue';

/**
 * Above the file search results: a row of photos that show the words
 * searched for (ML task "clip"), and a link to every match in the
 * gallery. Loaded after the page, so the file results never wait for it;
 * hidden when the service is off or nothing matches.
 */
interface QuickItem {
    id: string;
    name: string;
    thumb_url: string | null;
}

const { t } = useI18n();
const page = usePage();

const q = computed(() => {
    try {
        return (
            new URL(page.url, 'http://localhost').searchParams.get('q') ?? ''
        ).trim();
    } catch {
        return '';
    }
});

const items = ref<QuickItem[]>([]);
const total = ref(0);
let request = 0;

watch(
    q,
    async (text) => {
        const mine = ++request;

        items.value = [];
        total.value = 0;

        if (text === '') {
            return;
        }

        try {
            const response = await axios.get<{
                state: string;
                total: number;
                items: QuickItem[];
            }>(quickAction.url({ query: { q: text } }));

            if (mine === request && response.data.state === 'ok') {
                items.value = response.data.items;
                total.value = response.data.total;
            }
        } catch {
            // The row is a bonus: without it the file results still work.
        }
    },
    { immediate: true },
);

function photoHref(id: string): string {
    return searchAction.url({ query: { q: q.value, photo: id } });
}
</script>

<template>
    <section
        v-if="items.length > 0"
        class="mb-4 rounded-3xl bg-surface-container-low p-3 sm:p-4"
        data-photo-matches
    >
        <header class="mb-3 flex items-center gap-2 px-1">
            <Icon name="image_search" :size="20" class="text-primary" />
            <h2
                class="min-w-0 flex-1 truncate type-title-small text-on-surface"
            >
                {{ t('gallery.search.matches', { q }) }}
            </h2>
            <Link
                :href="searchAction.url({ query: { q } })"
                class="flex h-9 shrink-0 items-center gap-1 rounded-full px-3 type-label-large text-primary transition-colors hover:bg-primary/8"
            >
                {{ t('gallery.search.seeAll', { n: total }) }}
                <Icon name="arrow_forward" :size="18" />
            </Link>
        </header>
        <div class="grid grid-cols-4 gap-1 sm:grid-cols-8">
            <Link
                v-for="item in items"
                :key="item.id"
                :href="photoHref(item.id)"
                class="relative aspect-square overflow-hidden rounded-xl bg-surface-container-high focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                :aria-label="item.name"
            >
                <img
                    v-if="item.thumb_url"
                    :src="item.thumb_url"
                    alt=""
                    loading="lazy"
                    class="size-full object-cover"
                />
            </Link>
        </div>
    </section>
</template>
