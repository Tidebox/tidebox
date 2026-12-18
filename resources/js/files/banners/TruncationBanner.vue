<script lang="ts">
// eslint-disable-next-line import/order -- the meta block comes first (files/registry.ts)
import type { ExtensionMeta } from '@/files/registry';

export const meta: ExtensionMeta = {
    order: 100,
    views: ['files', 'starred'],
};
</script>

<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFileContext } from '@/components/files/context';
import Icon from '@/components/Icon.vue';
import type { ItemsMeta } from '@/lib/files';

/**
 * Shown when the server cut the listing at its limit
 * (tidebox.listing_max): the page then holds the first items by name
 * only, and says so instead of looking complete.
 */
const { t, n } = useI18n();
const page = usePage();
const files = useFileContext();

const meta = computed(
    () => (page.props.itemsMeta as ItemsMeta | null | undefined) ?? null,
);
const shown = computed(() => files.items.value.length);
const visible = computed(
    () => meta.value?.truncated === true && meta.value.total > shown.value,
);
</script>

<template>
    <div
        v-if="visible && meta"
        class="mb-4 flex items-start gap-3 rounded-xl border border-outline-variant bg-surface-container-low px-4 py-3"
        role="status"
        data-banner="truncated"
        :data-total="meta.total"
    >
        <Icon name="info" :size="20" class="mt-0.5 shrink-0 text-primary" />
        <div class="min-w-0">
            <p class="text-[14px] font-medium text-on-surface">
                {{
                    t('sort.truncated.title', {
                        shown: n(shown),
                        total: n(meta.total),
                    })
                }}
            </p>
            <p class="mt-0.5 text-[13px] text-on-surface-variant">
                {{ t('sort.truncated.hint') }}
            </p>
        </div>
    </div>
</template>
