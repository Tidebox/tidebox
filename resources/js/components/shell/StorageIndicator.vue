<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFormat } from '@/composables/useFormat';

/**
 * The shared `storage` prop. `quota` is this account's effective limit
 * (its personal quota or what the server allocation leaves it, whichever
 * is smaller), 0 when neither applies; `free` is what can still be stored
 * (the rest of that limit, capped by the free space of the disk) or null
 * when the server cannot tell.
 */
type StorageProp = {
    used?: number | null;
    quota?: number | null;
    free?: number | null;
};

const { t } = useI18n();
const { formatBytes } = useFormat();
const page = usePage();

function bytes(value: unknown): number | null {
    return typeof value === 'number' && Number.isFinite(value) && value >= 0
        ? value
        : null;
}

const storage = computed(() => (page.props.storage ?? {}) as StorageProp);
const used = computed(() => bytes(storage.value.used) ?? 0);
const quota = computed(() => bytes(storage.value.quota) ?? 0);
const free = computed(() => bytes(storage.value.free));
const hasQuota = computed(() => quota.value > 0);

// With a quota the bar is "used of quota"; without one it is "used of what
// fits on the disk" (used + free), when the free space is known.
const capacity = computed(() => {
    if (hasQuota.value) {
        return quota.value;
    }

    return free.value === null ? null : used.value + free.value;
});

const percent = computed(() => {
    if (capacity.value === null) {
        return null;
    }

    if (capacity.value <= 0) {
        return used.value > 0 ? 100 : 0;
    }

    return Math.min(100, (used.value / capacity.value) * 100);
});

// Keep a sliver visible as soon as anything is stored.
const barWidth = computed(() => {
    if (percent.value === null || used.value === 0) {
        return 0;
    }

    return Math.max(percent.value, 1.5);
});

// What is left: the server's figure, else the rest of the quota.
const remaining = computed(() => {
    if (free.value !== null) {
        return free.value;
    }

    return hasQuota.value ? Math.max(0, quota.value - used.value) : null;
});

const LOW_DISK_BYTES = 1024 ** 3;

const isFull = computed(() => remaining.value !== null && remaining.value <= 0);
// Low: nine tenths used, or (without a quota, where the share of the disk
// this account uses says little) less than 1 GB left on the disk.
const isLow = computed(
    () =>
        isFull.value ||
        (percent.value !== null && percent.value >= 90) ||
        (!hasQuota.value &&
            remaining.value !== null &&
            remaining.value < LOW_DISK_BYTES),
);

const figure = computed(() =>
    hasQuota.value
        ? t('shell.storage.usedOfQuota', {
              used: formatBytes(used.value),
              quota: formatBytes(quota.value),
          })
        : formatBytes(used.value),
);

const detail = computed(() => {
    if (isFull.value) {
        return t('shell.storage.full');
    }

    if (remaining.value === null) {
        return null;
    }

    if (isLow.value) {
        return t('shell.storage.almostFull', {
            free: formatBytes(remaining.value),
        });
    }

    return hasQuota.value
        ? null
        : t('shell.storage.freeOnDisk', { free: formatBytes(remaining.value) });
});

const spoken = computed(() =>
    detail.value ? `${figure.value}, ${detail.value}` : figure.value,
);
</script>

<template>
    <div data-shell="storage">
        <div
            class="mb-1.5 flex items-center justify-between gap-2 text-[12px] text-on-surface-variant"
        >
            <span id="shell-storage-label">{{ t('shell.storage.label') }}</span>
            <span class="truncate font-medium text-on-surface">
                {{ figure }}
            </span>
        </div>
        <div
            v-if="percent !== null"
            class="h-1.5 overflow-hidden rounded-full bg-surface-variant"
            role="progressbar"
            aria-labelledby="shell-storage-label"
            aria-valuemin="0"
            aria-valuemax="100"
            :aria-valuenow="Math.round(percent)"
            :aria-valuetext="spoken"
        >
            <div
                class="h-full rounded-full transition-all"
                :class="isLow ? 'bg-error' : 'bg-primary'"
                :style="{ width: `${barWidth}%` }"
            ></div>
        </div>
        <p
            v-if="detail"
            class="mt-1.5 truncate text-[11px]"
            :class="
                isLow ? 'font-medium text-error' : 'text-on-surface-variant'
            "
        >
            {{ detail }}
        </p>
    </div>
</template>
