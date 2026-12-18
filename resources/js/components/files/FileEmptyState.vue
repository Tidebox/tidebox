<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFileContext } from '@/components/files/context';
import Icon from '@/components/Icon.vue';

const { t } = useI18n();
const files = useFileContext();

const content = computed(() => {
    switch (files.view.value) {
        case 'shared':
            return {
                icon: 'folder_shared',
                title: t('sharedWithMe.emptyTitle'),
                hint: t('sharedWithMe.emptyHint'),
            };
        case 'starred':
            return {
                icon: 'star',
                title: t('files.noStarredTitle'),
                hint: t('files.noStarredHint'),
            };
        case 'search':
            // Filters or sort only, no words typed.
            if (!files.query.value) {
                return {
                    icon: 'search_off',
                    title: t('search.noMatchesTitle'),
                    hint: t('search.noMatchesHint'),
                };
            }

            return {
                icon: 'search_off',
                title: t('files.noResultsTitle', { q: files.query.value }),
                hint: t('files.noResultsHint'),
            };
        default:
            if (!files.canWrite.value) {
                return {
                    icon: 'folder_open',
                    title: t('files.emptyTitle'),
                    hint: t('sharedWithMe.emptyFolderHint'),
                };
            }

            return {
                icon: 'cloud_upload',
                title: t('files.emptyTitle'),
                hint: t('files.emptyHint'),
            };
    }
});

function onPick(event: Event) {
    const input = event.target as HTMLInputElement;
    const picked = Array.from(input.files ?? []);

    input.value = '';

    if (picked.length) {
        files.upload(picked);
    }
}
</script>

<template>
    <div
        class="flex flex-col items-center justify-center rounded-2xl border-2 border-dashed border-outline-variant bg-surface-container-low/50 px-6 py-12 text-center sm:p-16"
        data-files-empty
    >
        <div
            class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-surface-container-highest text-primary"
        >
            <Icon :name="content.icon" :size="32" />
        </div>
        <h3 class="mb-2 text-[18px] font-semibold text-on-surface">
            {{ content.title }}
        </h3>
        <p class="mb-6 text-[14px] text-on-surface-variant">
            {{ content.hint }}
        </p>
        <label
            v-if="files.canWrite.value"
            class="cursor-pointer rounded-full bg-primary px-6 py-2 text-[14px] font-medium text-on-primary transition-colors focus-within:ring-2 focus-within:ring-primary/40 hover:bg-primary-hover"
        >
            {{ t('files.selectFiles') }}
            <input type="file" multiple class="sr-only" @change="onPick" />
        </label>
    </div>
</template>
