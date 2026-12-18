<script lang="ts">
// eslint-disable-next-line import/order -- the meta block comes first (files/registry.ts)
import type { ExtensionMeta } from '@/files/registry';

export const meta: ExtensionMeta = {
    order: 50,
};
</script>

<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import Icon from '@/components/Icon.vue';
import {
    COPY_QUEUED_EVENT,
    copyErrorText,
    copySummaryText,
    dismissCopyJob,
    listCopyJobs,
} from '@/composables/useFileTransfer';
import type { CopyJob } from '@/composables/useFileTransfer';

/**
 * Copies too large for one request run as a background job
 * (POST /files/copy answered 202). This notice says that one is waiting or
 * running, checks on it every few seconds, and when it ends tells the
 * owner how it went and refreshes the listing. A copy that finished while
 * nobody was looking is reported on the next visit.
 */
const { t } = useI18n();

const POLL_MS = 4000;

const jobs = ref<CopyJob[]>([]);
/** Finished jobs already reported in this page (dismissing is async). */
const reported = new Set<string>();
let timer: ReturnType<typeof setTimeout> | null = null;
let alive = true;
let fetching = false;

const active = computed(() =>
    jobs.value.filter(
        (job) => job.state === 'queued' || job.state === 'running',
    ),
);

function targetName(job: CopyJob): string {
    return job.target_name ?? t('files.myFiles');
}

function report(job: CopyJob): boolean {
    if (reported.has(job.id)) {
        return false;
    }

    reported.add(job.id);
    void dismissCopyJob(job.id);

    if (job.state === 'done') {
        toast.success(
            t('copy.background.done', {
                name: targetName(job),
                summary: job.summary ? copySummaryText(job.summary) : '',
            }),
        );

        return true;
    }

    toast.error(
        t('copy.background.failed', {
            name: targetName(job),
            reason: copyErrorText({ code: job.code ?? 'copy_failed' }),
        }),
        { duration: 15000 },
    );

    return false;
}

async function refresh(): Promise<void> {
    if (fetching || !alive) {
        return;
    }

    fetching = true;

    const list = await listCopyJobs();

    fetching = false;

    if (!alive) {
        return;
    }

    if (list !== null) {
        jobs.value = list;

        let changed = false;

        for (const job of list) {
            if (job.state === 'done' || job.state === 'failed') {
                changed = report(job) || changed;
            }
        }

        if (changed) {
            router.reload({ only: ['items', 'storage'] });
        }
    }

    schedule(list === null);
}

/** Poll while a copy is waiting or running (slower after a failed check). */
function schedule(failed = false): void {
    if (timer !== null) {
        clearTimeout(timer);
        timer = null;
    }

    if (alive && (active.value.length > 0 || failed)) {
        timer = setTimeout(
            () => void refresh(),
            failed ? POLL_MS * 4 : POLL_MS,
        );
    }
}

function onQueued(): void {
    void refresh();
}

onMounted(() => {
    window.addEventListener(COPY_QUEUED_EVENT, onQueued);
    void refresh();
});

onUnmounted(() => {
    alive = false;
    window.removeEventListener(COPY_QUEUED_EVENT, onQueued);

    if (timer !== null) {
        clearTimeout(timer);
    }
});
</script>

<template>
    <div
        v-if="active.length"
        class="mb-4 space-y-2 rounded-xl border border-outline-variant bg-surface-container-low px-4 py-3"
        role="status"
        aria-live="polite"
        data-banner="copy-jobs"
    >
        <div
            v-for="job in active"
            :key="job.id"
            class="flex items-start gap-3"
            :data-copy-job="job.id"
            :data-state="job.state"
        >
            <Icon
                :name="
                    job.state === 'running' ? 'progress_activity' : 'schedule'
                "
                :size="20"
                class="mt-0.5 shrink-0 text-primary"
                :class="{ 'animate-spin': job.state === 'running' }"
            />
            <div class="min-w-0">
                <p class="text-[14px] font-medium break-words text-on-surface">
                    {{
                        t(
                            `copy.background.${job.state}`,
                            { n: job.items, name: targetName(job) },
                            job.items,
                        )
                    }}
                </p>
                <p
                    v-if="job.state === 'queued'"
                    class="mt-0.5 text-[13px] text-on-surface-variant"
                >
                    {{ t('copy.background.waitingHint') }}
                </p>
            </div>
        </div>
    </div>
</template>
