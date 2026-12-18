<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import DuplicateChips from '@/components/duplicates/DuplicateChips.vue';
import Icon from '@/components/Icon.vue';
import { formatBytes, formatDate } from '@/composables/useFormat';
import { fileIcon, folderUrl, iconColor } from '@/lib/files';

/**
 * The shots of a burst, in the order they were taken. Each shot is a
 * toggle: kept (ring, check) or let go (dimmed, trash mark). The suggested
 * shot carries the "Best" badge and the reasons; every shot shows its
 * measured quality and what is wrong with it (blurry, dark...).
 */
export interface BurstShot {
    id: string;
    name: string;
    size: number;
    width: number | null;
    height: number | null;
    parent_id: string | null;
    parent_path: string;
    mime_type: string | null;
    is_image: boolean;
    thumb_url: string | null;
    taken_at: string | null;
    shares_count: number;
    shared_via: string | null;
    quality: { score: number; sharpness: number; flags: string[] } | null;
    notes: string[];
}

defineProps<{
    shots: BurstShot[];
    suggested: string | null;
    reasons: string[];
    kept: string[];
    busy: boolean;
}>();

const emit = defineEmits<{ toggle: [id: string] }>();

const { t } = useI18n();

const broken = ref(new Set<string>());

function time(shot: BurstShot): string {
    return shot.taken_at
        ? formatDate(shot.taken_at, {
              hour: '2-digit',
              minute: '2-digit',
              second: '2-digit',
          })
        : '';
}

function iconSource(shot: BurstShot) {
    return {
        type: 'file' as const,
        mime_type: shot.mime_type,
        name: shot.name,
        is_image: shot.is_image,
    };
}
</script>

<template>
    <ul
        class="grid grid-cols-2 gap-2 sm:grid-cols-[repeat(auto-fill,minmax(160px,1fr))]"
        data-layout="burst"
    >
        <li
            v-for="shot in shots"
            :key="shot.id"
            class="flex min-w-0 flex-col rounded-2xl bg-surface-container p-1.5 transition-shadow"
            :class="kept.includes(shot.id) ? 'ring-2 ring-primary' : ''"
            :data-member="shot.id"
            :data-kept="kept.includes(shot.id) ? 'true' : 'false'"
            :data-suggested="suggested === shot.id ? 'true' : undefined"
        >
            <button
                type="button"
                class="relative block aspect-[4/3] w-full overflow-hidden rounded-xl bg-surface-container-highest focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none disabled:cursor-wait"
                :aria-pressed="kept.includes(shot.id)"
                :aria-label="`${t('duplicates.bursts.keep')}: ${shot.name}`"
                :disabled="busy"
                data-action="toggle-shot"
                @click="emit('toggle', shot.id)"
            >
                <img
                    v-if="shot.thumb_url && !broken.has(shot.id)"
                    :src="shot.thumb_url"
                    alt=""
                    class="size-full object-cover transition-opacity"
                    :class="kept.includes(shot.id) ? '' : 'opacity-45'"
                    loading="lazy"
                    decoding="async"
                    @error="broken = new Set(broken).add(shot.id)"
                />
                <span v-else class="flex size-full items-center justify-center">
                    <Icon
                        :name="fileIcon(iconSource(shot))"
                        :size="40"
                        :class="iconColor(iconSource(shot))"
                    />
                </span>
                <span
                    v-if="suggested === shot.id"
                    class="absolute top-1.5 left-1.5 flex items-center gap-1 rounded-full bg-primary py-0.5 ps-1.5 pe-2.5 type-label-medium text-on-primary shadow-elevation-1"
                >
                    <Icon name="star" fill :size="14" />
                    {{ t('duplicates.bursts.best') }}
                </span>
                <span
                    class="absolute top-1.5 right-1.5 flex size-7 items-center justify-center rounded-full shadow-elevation-1"
                    :class="
                        kept.includes(shot.id)
                            ? 'bg-primary text-on-primary'
                            : 'bg-error-container text-on-error-container'
                    "
                    :title="
                        kept.includes(shot.id)
                            ? t('duplicates.bursts.kept')
                            : t('duplicates.bursts.trashed')
                    "
                >
                    <Icon
                        :name="kept.includes(shot.id) ? 'check' : 'delete'"
                        :size="16"
                    />
                </span>
            </button>

            <div class="min-w-0 px-1 pt-1.5">
                <Link
                    :href="`${folderUrl(shot.parent_id)}?preview=${encodeURIComponent(shot.id)}`"
                    class="block truncate type-label-large text-on-surface hover:text-primary hover:underline"
                    :title="shot.name"
                >
                    {{ shot.name }}
                </Link>
                <p
                    class="truncate type-body-small text-on-surface-variant tabular-nums"
                >
                    <template v-if="time(shot)">{{ time(shot) }} · </template
                    >{{ formatBytes(shot.size) }}
                </p>
                <DuplicateChips
                    class="mt-1.5"
                    :reasons="suggested === shot.id ? reasons : null"
                    :notes="shot.notes"
                    :shared="shot.shares_count > 0 || shot.shared_via !== null"
                    :shared-via="shot.shared_via"
                    :quality="shot.quality?.score ?? null"
                />
            </div>
        </li>
    </ul>
</template>
