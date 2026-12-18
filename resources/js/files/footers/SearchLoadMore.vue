<script lang="ts">
// eslint-disable-next-line import/order -- the meta block comes first (files/registry.ts)
import type { ExtensionMeta } from '@/files/registry';

export const meta: ExtensionMeta = {
    order: 100,
    views: ['search'],
};
</script>

<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import { useFileContext } from '@/components/files/context';
import Icon from '@/components/Icon.vue';

/**
 * The search sends 100 results at a time. This button asks for the next
 * page and the server appends it to the list (a merge prop). The address
 * bar keeps the URL without page=N, so a reload or a shared link starts
 * from the first page instead of showing page N alone.
 */
const { t, n } = useI18n();
const page = usePage();
const files = useFileContext();

const hasMore = computed(() => page.props.has_more === true);
const current = computed(() => {
    const value = Number(page.props.page ?? 1);

    return Number.isInteger(value) && value > 0 ? value : 1;
});
const shown = computed(() => files.items.value.length);

const loading = ref(false);

function loadMore(): void {
    if (loading.value || !hasMore.value) {
        return;
    }

    router.reload({
        data: { page: current.value + 1 },
        only: ['items', 'has_more', 'page'],
        preserveUrl: true,
        onStart: () => {
            loading.value = true;
        },
        // Server errors get the app's error handling; a lost connection
        // only needs a word and the button again.
        onNetworkError: () => {
            toast.error(t('search.more.failed'));
        },
        onFinish: () => {
            loading.value = false;
        },
    });
}
</script>

<template>
    <div
        v-if="hasMore"
        class="mt-6 flex flex-col items-center gap-2"
        data-footer="search-load-more"
    >
        <p class="text-[13px] text-on-surface-variant">
            {{ t('search.more.shown', { n: n(shown) }, shown) }}
        </p>
        <button
            type="button"
            class="flex items-center gap-1.5 rounded-xl border border-outline-variant px-4 py-2 text-[13px] font-medium text-on-surface-variant transition-colors hover:bg-surface-container-low hover:text-on-surface focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none disabled:opacity-60"
            :disabled="loading"
            :aria-busy="loading"
            data-action="load-more"
            @click="loadMore"
        >
            <Icon
                :name="loading ? 'progress_activity' : 'expand_more'"
                :size="18"
                :class="loading ? 'animate-spin' : ''"
            />
            {{ loading ? t('search.more.loading') : t('search.more.button') }}
        </button>
    </div>
</template>
