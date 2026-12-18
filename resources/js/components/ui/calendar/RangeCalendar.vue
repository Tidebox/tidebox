<script setup lang="ts">
import type { DateValue } from "@internationalized/date"
import { ChevronLeft, ChevronRight } from "lucide-vue-next"
import type { DateRange } from "reka-ui"
import {
  RangeCalendarCell,
  RangeCalendarCellTrigger,
  RangeCalendarGrid,
  RangeCalendarGridBody,
  RangeCalendarGridHead,
  RangeCalendarGridRow,
  RangeCalendarHeadCell,
  RangeCalendarHeader,
  RangeCalendarHeading,
  RangeCalendarNext,
  RangeCalendarPrev,
  RangeCalendarRoot,
} from "reka-ui"
import { computed } from "vue"
import {
  calendarGridClass,
  calendarHeadCellClass,
  calendarHeaderClass,
  calendarHeadingClass,
  calendarLocale,
  calendarNavClass,
  calendarWeekStart,
  rangeCellClass,
  rangeDayClass,
  toCalendarDate,
} from "./styles"

/*
 * Date range picker (Material 3, docked): the first click sets the start,
 * the second the end. Plain "YYYY-MM-DD" strings in and out; `start`
 * fires on the first click so the caller can keep an open-ended range.
 */
const props = defineProps<{
  from: string | null
  to: string | null
  max?: string | null
  label?: string
}>()

const emit = defineEmits<{
  change: [range: { from: string | null, to: string | null }]
  start: [from: string | null]
}>()

function toText(date: DateValue | undefined | null): string | null {
  return date ? date.toString().slice(0, 10) : null
}

const value = computed<DateRange>(() => ({
  start: toCalendarDate(props.from),
  end: toCalendarDate(props.to),
}))

function onUpdate(next: DateRange | null): void {
  emit("change", { from: toText(next?.start), to: toText(next?.end) })
}
</script>

<template>
  <RangeCalendarRoot
    v-slot="{ grid, weekDays }"
    :model-value="value"
    :max-value="toCalendarDate(max)"
    :locale="calendarLocale()"
    :week-starts-on="calendarWeekStart()"
    :calendar-label="label"
    weekday-format="narrow"
    fixed-weeks
    data-slot="range-calendar"
    class="w-fit"
    @update:model-value="onUpdate"
    @update:start-value="(date) => emit('start', toText(date))"
  >
    <RangeCalendarHeader :class="calendarHeaderClass">
      <RangeCalendarPrev :class="calendarNavClass">
        <ChevronLeft class="size-5" />
      </RangeCalendarPrev>
      <RangeCalendarHeading :class="calendarHeadingClass" />
      <RangeCalendarNext :class="calendarNavClass">
        <ChevronRight class="size-5" />
      </RangeCalendarNext>
    </RangeCalendarHeader>

    <RangeCalendarGrid
      v-for="month in grid"
      :key="month.value.toString()"
      :class="calendarGridClass"
    >
      <RangeCalendarGridHead>
        <RangeCalendarGridRow>
          <RangeCalendarHeadCell
            v-for="(day, dayIndex) in weekDays"
            :key="dayIndex"
            :class="calendarHeadCellClass"
          >
            {{ day }}
          </RangeCalendarHeadCell>
        </RangeCalendarGridRow>
      </RangeCalendarGridHead>
      <RangeCalendarGridBody>
        <RangeCalendarGridRow
          v-for="(week, index) in month.rows"
          :key="`week-${index}`"
        >
          <RangeCalendarCell
            v-for="day in week"
            :key="day.toString()"
            :date="day"
            :class="rangeCellClass"
          >
            <RangeCalendarCellTrigger
              :day="day"
              :month="month.value"
              :class="rangeDayClass"
            />
          </RangeCalendarCell>
        </RangeCalendarGridRow>
      </RangeCalendarGridBody>
    </RangeCalendarGrid>
  </RangeCalendarRoot>
</template>
