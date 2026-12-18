<script lang="ts">
// eslint-disable-next-line import/order -- the meta block comes first (files/registry.ts)
import type { ExtensionMeta } from '@/files/registry';

export const meta: ExtensionMeta = {
    order: 20,
    views: ['files'],
};
</script>

<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { locationHref } from '@/files/actions/location';

/**
 * Says that what is in this folder can be seen by people outside: the
 * folder, or one of the folders above it, has an active public link (links
 * that only collect uploads do not count, their visitors see nothing). The
 * server sends the nearest such folder as `shared_via`.
 */
interface SharedVia {
    id: string;
    name: string;
    parent_id: string | null;
    is_current: boolean;
}

const { t } = useI18n();
const page = usePage();

const via = computed<SharedVia | null>(() => {
    if (page.props.inside_shared !== true) {
        return null;
    }

    const value = page.props.shared_via as
        | Partial<SharedVia>
        | null
        | undefined;

    if (!value || typeof value.id !== 'string') {
        return null;
    }

    return {
        id: value.id,
        name: typeof value.name === 'string' ? value.name : '',
        parent_id: typeof value.parent_id === 'string' ? value.parent_id : null,
        is_current: value.is_current === true,
    };
});
</script>

<template>
    <div
        v-if="via"
        class="mb-4 flex flex-wrap items-start gap-3 rounded-xl border border-outline-variant bg-surface-container-low px-4 py-3"
        role="note"
        data-banner="inside-shared"
        :data-shared-folder="via.id"
    >
        <Icon name="link" :size="20" class="mt-0.5 shrink-0 text-primary" />
        <div class="min-w-0 flex-1">
            <p class="text-[14px] font-medium text-on-surface">
                {{
                    via.is_current
                        ? t('search.shared.currentTitle')
                        : t('search.shared.insideTitle', { name: via.name })
                }}
            </p>
            <p class="mt-0.5 text-[13px] text-on-surface-variant">
                {{ t('search.shared.hint') }}
            </p>
        </div>
        <div class="flex shrink-0 flex-wrap items-center gap-1">
            <Link
                v-if="!via.is_current"
                :href="locationHref(via)"
                class="rounded-lg px-3 py-1.5 text-[13px] font-medium text-primary transition-colors hover:bg-surface-container focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none"
                data-action="show-shared-folder"
            >
                {{ t('search.shared.showFolder') }}
            </Link>
            <Link
                href="/sharing"
                class="rounded-lg px-3 py-1.5 text-[13px] font-medium text-primary transition-colors hover:bg-surface-container focus-visible:ring-2 focus-visible:ring-primary/40 focus-visible:outline-none"
                data-action="manage-links"
            >
                {{ t('search.shared.manage') }}
            </Link>
        </div>
    </div>
</template>
