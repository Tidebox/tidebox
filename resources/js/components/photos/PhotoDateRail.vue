<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

/**
 * The date rail beside the gallery: every month that has photos, grouped
 * by year, newest first. The month on screen is marked; a click asks the
 * page to show a month (scrolling to it, or opening the gallery there
 * when it is not loaded yet). Months come from the server
 * (PhotoTimeline::months), so the rail spans the whole library.
 */
export type RailMonth = { month: string; count: number; cursor: string };

const props = defineProps<{
    months: RailMonth[];
    /** "2026-12": the month at the top of the screen. */
    current: string | null;
}>();

const emit = defineEmits<{ jump: [month: RailMonth] }>();

const { locale, t } = useI18n();

const years = computed(() => {
    const short = new Intl.DateTimeFormat(locale.value, { month: 'short' });
    const long = new Intl.DateTimeFormat(locale.value, {
        month: 'long',
        year: 'numeric',
    });
    const out: {
        year: string;
        months: (RailMonth & { short: string; long: string })[];
    }[] = [];

    for (const month of props.months) {
        const [year, number] = month.month.split('-');
        const date = new Date(Number(year), Number(number) - 1, 15);
        let group = out.at(-1);

        if (!group || group.year !== year) {
            group = { year, months: [] };
            out.push(group);
        }

        group.months.push({
            ...month,
            short: short.format(date).replace('.', ''),
            long: long.format(date),
        });
    }

    return out;
});

const currentYear = computed(() => props.current?.split('-')[0] ?? null);
</script>

<template>
    <nav
        class="cs-rail flex max-h-full flex-col items-end gap-3 overflow-y-auto py-1 pe-1"
        :aria-label="t('photos.rail.label')"
        data-photos-rail
    >
        <div
            v-for="year in years"
            :key="year.year"
            class="flex flex-col items-end gap-0.5"
        >
            <button
                type="button"
                class="rounded-full px-2.5 py-1 type-label-large transition-colors hover:bg-on-surface/8 focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                :class="
                    currentYear === year.year
                        ? 'text-primary'
                        : 'text-on-surface-variant'
                "
                :data-rail-year="year.year"
                @click="emit('jump', year.months[0])"
            >
                {{ year.year }}
            </button>
            <button
                v-for="month in year.months"
                :key="month.month"
                type="button"
                class="rounded-full px-2.5 py-0.5 type-label-medium capitalize transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                :class="
                    current === month.month
                        ? 'bg-secondary-container text-on-secondary-container'
                        : 'text-on-surface-variant/80 hover:bg-on-surface/8 hover:text-on-surface'
                "
                :title="
                    t(
                        'photos.rail.month',
                        { month: month.long, n: month.count },
                        month.count,
                    )
                "
                :aria-current="current === month.month ? 'date' : undefined"
                :data-rail-month="month.month"
                @click="emit('jump', month)"
            >
                {{ month.short }}
            </button>
        </div>
    </nav>
</template>

<style scoped>
.cs-rail {
    scrollbar-width: none;
}

.cs-rail::-webkit-scrollbar {
    display: none;
}
</style>
