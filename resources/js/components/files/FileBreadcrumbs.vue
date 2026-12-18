<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useFileContext } from '@/components/files/context';
import { folderUrl } from '@/lib/files';
import type { Breadcrumb } from '@/lib/files';

const props = defineProps<{
    breadcrumbs: Breadcrumb[];
}>();

const { t } = useI18n();
const files = useFileContext();

function label(crumb: Breadcrumb): string {
    if (crumb.key) {
        return t(crumb.key, crumb.params ?? {});
    }

    // A root without a key (older payloads): name it after the listing.
    if (crumb.id === null) {
        if (files.view.value === 'starred') {
            return t('files.starredTitle');
        }

        if (files.view.value === 'search') {
            return t('files.resultsFor', { q: files.query.value });
        }

        return t('files.myFiles');
    }

    return crumb.name ?? '';
}

function isCurrent(index: number): boolean {
    return index === props.breadcrumbs.length - 1;
}
</script>

<template>
    <nav
        class="scrollbar-none flex min-w-0 items-center gap-1 overflow-x-auto text-[14px] whitespace-nowrap"
        :aria-label="t('files.breadcrumb')"
    >
        <template v-for="(crumb, i) in breadcrumbs" :key="crumb.id ?? 'root'">
            <span
                v-if="i > 0"
                class="text-on-surface-variant/50"
                aria-hidden="true"
                >›</span
            >
            <span
                v-if="isCurrent(i)"
                class="max-w-[60vw] truncate rounded px-1 py-0.5 font-medium text-on-surface sm:max-w-80"
                aria-current="page"
                >{{ label(crumb) }}</span
            >
            <Link
                v-else
                :href="crumb.href ?? folderUrl(crumb.id)"
                class="max-w-40 truncate rounded px-1 py-0.5 font-medium text-on-surface-variant transition-colors hover:bg-surface-container hover:text-primary data-[drop-over]:bg-primary/15 data-[drop-over]:text-primary data-[drop-over]:ring-2 data-[drop-over]:ring-primary data-[drop-over]:ring-inset"
                v-bind="
                    crumb.href
                        ? {}
                        : files.dropTargetProps({
                              id: crumb.id,
                              kind: 'breadcrumb',
                          })
                "
                >{{ label(crumb) }}</Link
            >
        </template>
    </nav>
</template>
