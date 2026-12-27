<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import { formatBytes, formatNumber } from '@/composables/useFormat';
import { folderUrl } from '@/lib/files';
import { index as photos } from '@/routes/photos';
import { reasonKey } from './errors';
import type { Activity, RecoveryStatus } from './types';

/**
 * The recovery of files going on (with a progress bar and Stop), or how
 * the last one ended, with a link to the folder it made, until it is
 * closed.
 */
const props = defineProps<{
    recovery: RecoveryStatus;
    activity: Activity;
    busy: boolean;
}>();

defineEmits<{ dismiss: [] }>();

const { t } = useI18n();

const active = computed(
    () =>
        props.recovery.state === 'queued' || props.recovery.state === 'running',
);

const percent = computed(() => {
    const { bytes_done, bytes_total, files_done, files_total } = props.recovery;

    if (bytes_total > 0) {
        return Math.min(1, bytes_done / bytes_total);
    }

    return files_total > 0 ? Math.min(1, files_done / files_total) : 0;
});

/** A backup holds the backup service: the recovery comes after it. */
const waiting = computed(
    () =>
        props.recovery.state === 'queued' &&
        props.activity.state === 'running' &&
        props.activity.progress?.kind !== 'recover',
);

const media = computed(() => props.recovery.media ?? 0);
const onlyMedia = computed(
    () => media.value > 0 && media.value >= props.recovery.files_done,
);

const skipped = computed(() => {
    const count = props.recovery.skipped ?? 0;

    if (count === 0) {
        return '';
    }

    const shown = (props.recovery.skipped_names ?? []).slice(0, 5);
    const names = shown.join(', ');
    const rest = count - shown.length;

    return t(
        'backup.recover.done.skipped',
        {
            n: formatNumber(count),
            names:
                rest > 0
                    ? `${names} ${t('backup.recover.done.andMore', { n: formatNumber(rest) })}`
                    : names,
        },
        count,
    );
});

const view = computed(() => {
    const recovery = props.recovery;
    const name = recovery.folder_name ?? '';

    if (active.value) {
        return {
            tone: 'bg-secondary-container text-on-secondary-container',
            icon: recovery.state === 'queued' ? 'schedule' : 'sync',
            title: t(
                recovery.state === 'queued'
                    ? 'backup.recover.running.queued'
                    : 'backup.recover.running.title',
            ),
            lines: [
                waiting.value
                    ? t('backup.recover.running.waiting')
                    : t('backup.recover.running.progress', {
                          done: formatNumber(recovery.files_done),
                          total: formatNumber(recovery.files_total),
                          bytes: formatBytes(recovery.bytes_done),
                          size: formatBytes(recovery.bytes_total),
                      }),
                t('backup.recover.running.leave'),
            ],
        };
    }

    if (recovery.state === 'done') {
        const lines =
            media.value > 0
                ? [
                      t('backup.recover.done.media'),
                      onlyMedia.value
                          ? ''
                          : t('backup.recover.done.mixed', { name }),
                  ]
                : [t('backup.recover.done.folder', { name })];

        return {
            tone: 'bg-primary-container text-on-primary-container',
            icon: 'check_circle',
            title: t(
                'backup.recover.done.title',
                { n: formatNumber(recovery.files_done) },
                recovery.files_done,
            ),
            lines: [...lines, skipped.value].filter((line) => line !== ''),
        };
    }

    const stopped = recovery.code === 'cancelled';

    return {
        tone: stopped
            ? 'bg-surface-container-high text-on-surface'
            : 'bg-error-container text-on-error-container',
        icon: stopped ? 'stop_circle' : 'error',
        title: t(
            stopped
                ? 'backup.recover.failed.stopped'
                : 'backup.recover.failed.title',
        ),
        lines: [
            stopped ? '' : t(reasonKey(recovery.code)),
            recovery.files_done > 0
                ? t(
                      'backup.recover.failed.partly',
                      { n: formatNumber(recovery.files_done), name },
                      recovery.files_done,
                  )
                : '',
        ].filter((line) => line !== ''),
    };
});
</script>

<template>
    <section
        class="grid gap-4 rounded-3xl p-5 sm:p-6"
        :class="view.tone"
        aria-live="polite"
        data-recovery
        :data-state="recovery.state"
        :data-code="recovery.code ?? undefined"
    >
        <div class="flex items-start gap-4">
            <span
                class="flex size-12 shrink-0 items-center justify-center rounded-full bg-surface-container-lowest/70 text-on-surface"
                aria-hidden="true"
            >
                <Icon
                    :name="view.icon"
                    fill
                    :size="26"
                    :class="{ 'animate-spin': view.icon === 'sync' }"
                />
            </span>
            <div class="grid min-w-0 flex-1 gap-1 pt-0.5">
                <h2 class="type-title-large">{{ view.title }}</h2>
                <p
                    v-for="line in view.lines"
                    :key="line"
                    class="type-body-medium wrap-anywhere"
                >
                    {{ line }}
                </p>
                <div
                    v-if="active"
                    class="mt-2 h-2 overflow-hidden rounded-full bg-surface-container-lowest/70"
                    role="progressbar"
                    :aria-valuenow="Math.floor(percent * 100)"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    :aria-label="t('backup.recover.running.label')"
                >
                    <div
                        class="h-full rounded-full bg-primary transition-[width] duration-500"
                        :style="{ width: `${Math.max(2, percent * 100)}%` }"
                    />
                </div>
            </div>
        </div>
        <div class="flex flex-wrap justify-end gap-2">
            <Button
                variant="text"
                class="text-current"
                :disabled="busy"
                :data-action="active ? 'recovery-stop' : 'recovery-close'"
                @click="$emit('dismiss')"
            >
                {{
                    active
                        ? t('backup.recover.running.stop')
                        : t('backup.recover.done.close')
                }}
            </Button>
            <Button
                v-if="!active && recovery.folder_id && !onlyMedia"
                :variant="media > 0 ? 'outline' : 'default'"
                as-child
            >
                <Link
                    :href="folderUrl(recovery.folder_id)"
                    data-action="recovery-folder"
                >
                    <Icon name="folder_open" :size="20" />
                    {{ t('backup.recover.done.open') }}
                </Link>
            </Button>
            <Button v-if="!active && media > 0" as-child>
                <Link :href="photos.url()" data-action="recovery-photos">
                    <Icon name="photo_library" :size="20" />
                    {{ t('backup.recover.done.photos') }}
                </Link>
            </Button>
        </div>
    </section>
</template>
