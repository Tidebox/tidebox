<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';

/**
 * Settings > Intelligence: photos analysed over time, one bar per task in
 * each hour (last 24 hours) or day (last 7 or 30 days), in the browser's
 * time zone. The server sends hourly counts in UTC for 30 days.
 */
export type HistoryPoint = { at: string; task: string; n: number };

const props = defineProps<{
    history: HistoryPoint[];
    /** The tasks to draw, in order, with their title. */
    tasks: { key: string; title: string }[];
}>();

const { t, n, locale } = useI18n();

type Range = 'day' | 'week' | 'month';
const RANGES: Range[] = ['day', 'week', 'month'];
const range = ref<Range>('day');

/** Fill of each task's bars: theme roles, the same in both themes. */
const FILLS = ['fill-primary', 'fill-tertiary', 'fill-secondary'];

type Bucket = { start: Date; counts: Record<string, number> };

function startOfHour(date: Date): Date {
    const d = new Date(date);
    d.setMinutes(0, 0, 0);

    return d;
}

function startOfDay(date: Date): Date {
    const d = new Date(date);
    d.setHours(0, 0, 0, 0);

    return d;
}

const buckets = computed<Bucket[]>(() => {
    const hourly = range.value === 'day';
    const size = hourly ? 24 : range.value === 'week' ? 7 : 30;
    const now = new Date();
    const last = hourly ? startOfHour(now) : startOfDay(now);
    const list: Bucket[] = [];

    for (let i = size - 1; i >= 0; i--) {
        const start = new Date(last);

        if (hourly) {
            start.setHours(start.getHours() - i);
        } else {
            start.setDate(start.getDate() - i);
        }

        list.push({ start, counts: {} });
    }

    const index = new Map(list.map((b, i) => [b.start.getTime(), i]));

    for (const point of props.history) {
        const at = new Date(point.at);
        const key = (hourly ? startOfHour(at) : startOfDay(at)).getTime();
        const i = index.get(key);

        if (i !== undefined) {
            const counts = list[i].counts;
            counts[point.task] = (counts[point.task] ?? 0) + point.n;
        }
    }

    return list;
});

const max = computed(() =>
    Math.max(
        0,
        ...buckets.value.flatMap((b) =>
            props.tasks.map((task) => b.counts[task.key] ?? 0),
        ),
    ),
);

const total = computed(() =>
    buckets.value.reduce(
        (sum, b) =>
            sum +
            props.tasks.reduce((s, task) => s + (b.counts[task.key] ?? 0), 0),
        0,
    ),
);

// Geometry, in the units of the viewBox.
const WIDTH = 600;
const HEIGHT = 140;
const TOP = 16;
const BASE = 118;

const slot = computed(() => WIDTH / buckets.value.length);
const barWidth = computed(() =>
    Math.max(1.5, (slot.value * 0.7) / Math.max(1, props.tasks.length)),
);

function barHeight(value: number): number {
    if (value <= 0 || max.value <= 0) {
        return 0;
    }

    return Math.max(2, (value / max.value) * (BASE - TOP));
}

function barX(bucket: number, task: number): number {
    const group = barWidth.value * props.tasks.length;

    return (
        bucket * slot.value + (slot.value - group) / 2 + task * barWidth.value
    );
}

const hourFormat = computed(
    () =>
        new Intl.DateTimeFormat(locale.value, {
            hour: '2-digit',
            minute: '2-digit',
        }),
);
const dayFormat = computed(
    () =>
        new Intl.DateTimeFormat(locale.value, {
            weekday: range.value === 'week' ? 'short' : undefined,
            day: 'numeric',
            month: 'short',
        }),
);

function when(bucket: Bucket): string {
    return range.value === 'day'
        ? hourFormat.value.format(bucket.start)
        : dayFormat.value.format(bucket.start);
}

/** Labels under the axis: a few, evenly spaced, the last one included. */
const labels = computed(() => {
    const count = buckets.value.length;
    const every = range.value === 'day' ? 6 : range.value === 'week' ? 1 : 7;

    return buckets.value
        .map((bucket, i) => ({ i, text: when(bucket) }))
        .filter(({ i }) => (count - 1 - i) % every === 0);
});

function tooltip(bucket: Bucket): string {
    const parts = props.tasks.map(
        (task) => `${task.title}: ${n(bucket.counts[task.key] ?? 0)}`,
    );

    return `${when(bucket)} · ${parts.join(' · ')}`;
}
</script>

<template>
    <div class="grid gap-3" data-ml-history>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="type-title-small text-on-surface">
                {{ t('intelligence.history.title') }}
            </h3>
            <div
                class="flex gap-1.5"
                role="radiogroup"
                :aria-label="t('intelligence.history.title')"
            >
                <button
                    v-for="option in RANGES"
                    :key="option"
                    type="button"
                    role="radio"
                    :aria-checked="range === option"
                    class="flex h-8 items-center rounded-full border px-3 type-label-large transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                    :class="
                        range === option
                            ? 'border-transparent bg-secondary-container text-on-secondary-container'
                            : 'border-outline-variant text-on-surface-variant hover:bg-on-surface/8 hover:text-on-surface'
                    "
                    :data-range="option"
                    @click="range = option"
                >
                    {{ t(`intelligence.history.ranges.${option}`) }}
                </button>
            </div>
        </div>

        <div class="relative">
            <svg
                :viewBox="`0 0 ${WIDTH} ${HEIGHT}`"
                class="h-36 w-full overflow-visible"
                preserveAspectRatio="none"
                role="img"
                :aria-label="
                    t('intelligence.history.summary', { n: n(total) }, total)
                "
            >
                <line
                    :x1="0"
                    :x2="WIDTH"
                    :y1="BASE + 0.5"
                    :y2="BASE + 0.5"
                    class="stroke-outline-variant"
                    vector-effect="non-scaling-stroke"
                />
                <g
                    v-for="(bucket, b) in buckets"
                    :key="bucket.start.getTime()"
                    class="group/bucket"
                >
                    <title>{{ tooltip(bucket) }}</title>
                    <rect
                        :x="b * slot"
                        :y="0"
                        :width="slot"
                        :height="BASE"
                        class="fill-on-surface/0 group-hover/bucket:fill-on-surface/5"
                    />
                    <rect
                        v-for="(task, i) in tasks"
                        :key="task.key"
                        :x="barX(b, i)"
                        :y="BASE - barHeight(bucket.counts[task.key] ?? 0)"
                        :width="barWidth"
                        :height="barHeight(bucket.counts[task.key] ?? 0)"
                        rx="1.5"
                        :class="FILLS[i % FILLS.length]"
                    />
                </g>
            </svg>
            <!-- Scale and axis labels in HTML: the SVG is stretched -->
            <span
                v-if="max > 0"
                class="pointer-events-none absolute top-0 left-0 type-label-small text-on-surface-variant"
                >{{ n(max) }}</span
            >
            <p
                v-else
                class="pointer-events-none absolute inset-x-0 top-1/3 text-center type-body-small text-on-surface-variant"
            >
                {{ t('intelligence.history.empty') }}
            </p>
            <div
                class="relative mt-1 h-4 type-label-small text-on-surface-variant"
                aria-hidden="true"
            >
                <span
                    v-for="label in labels"
                    :key="label.i"
                    class="absolute whitespace-nowrap"
                    :class="
                        label.i === buckets.length - 1
                            ? '-translate-x-full'
                            : '-translate-x-1/2'
                    "
                    :style="{
                        left:
                            label.i === buckets.length - 1
                                ? '100%'
                                : `${((label.i + 0.5) / buckets.length) * 100}%`,
                    }"
                    >{{ label.text }}</span
                >
            </div>
        </div>

        <div
            class="flex flex-wrap gap-x-4 gap-y-1 type-body-small text-on-surface-variant"
        >
            <span
                v-for="(task, i) in tasks"
                :key="task.key"
                class="flex items-center gap-1.5"
            >
                <svg viewBox="0 0 10 10" class="size-2.5" aria-hidden="true">
                    <rect
                        width="10"
                        height="10"
                        rx="2"
                        :class="FILLS[i % FILLS.length]"
                    />
                </svg>
                {{ task.title }}
            </span>
        </div>
    </div>
</template>
