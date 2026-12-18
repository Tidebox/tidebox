<script lang="ts">
// eslint-disable-next-line import/order -- the meta block comes first (files/registry.ts)
import type { ExtensionMeta } from '@/files/registry';

export const meta: ExtensionMeta = {
    order: 15,
    views: ['files'],
};
</script>

<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import type { SharedFolderInfo } from '@/lib/files';

/**
 * Inside a folder another account shared with the user: whose it is and
 * what the user may do. Changes count against the owner's storage and
 * deleted items go to the owner's trash.
 */
const { t } = useI18n();
const page = usePage();

const shared = computed<SharedFolderInfo | null>(() => {
    const value = page.props.shared as SharedFolderInfo | null | undefined;

    return value && typeof value.owner_name === 'string' ? value : null;
});
</script>

<template>
    <div
        v-if="shared"
        class="mb-4 flex items-start gap-3 rounded-xl border border-outline-variant bg-surface-container-low px-4 py-3"
        role="note"
        data-banner="shared-with-me"
        :data-permission="shared.permission"
    >
        <Icon
            name="folder_shared"
            :size="20"
            class="mt-0.5 shrink-0 text-primary"
        />
        <div class="min-w-0 flex-1">
            <p class="text-[14px] font-medium text-on-surface">
                {{
                    t('sharedWithMe.bannerTitle', {
                        name: shared.owner_name,
                    })
                }}
                ·
                {{ t(`sharedWithMe.permissions.${shared.permission}`) }}
            </p>
            <p class="mt-0.5 text-[13px] text-on-surface-variant">
                {{
                    shared.permission === 'edit'
                        ? t('sharedWithMe.bannerEditHint', {
                              name: shared.owner_name,
                          })
                        : t('sharedWithMe.bannerViewHint')
                }}
            </p>
        </div>
    </div>
</template>
