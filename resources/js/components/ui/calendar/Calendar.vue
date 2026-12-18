<script setup lang="ts">
import type { DateValue } from "@internationalized/date"
import { ChevronLeft, ChevronRight } from "lucide-vue-next"
import {
  CalendarCell,
  CalendarCellTrigger,
  CalendarGrid,
  CalendarGridBody,
  CalendarGridHead,
  CalendarGridRow,
  CalendarHeadCell,
  CalendarHeader,
  CalendarHeading,
  CalendarNext,
  CalendarPrev,
  CalendarRoot,
} from "reka-ui"
import { computed } from "vue"
import {
  calendarCellClass,
  calendarDayClass,
  calendarGridClass,
  calendarHeadCellClass,
  calendarHeaderClass,
  calendarHeadingClass,
  calendarLocale,
  calendarNavClass,
  calendarWeekStart,
  toCalendarDate,
} from "./styles"

/*
 * One-month date picker (Material 3, docked). Works on plain
 * "YYYY-MM-DD" strings so callers never touch date objects; `min` / `max`
 * use the same format.
 */
const props = defineProps<{
  modelValue: string | null
  min?: string | null
  max?: string | null
  label?: string
}>()

const emit = defineEmits<{
  "update:modelValue": [value: string | null]
}>()

const value = computed(() => toCalendarDate(props.modelValue))

function onUpdate(next: DateValue | undefined): void {
  emit("update:modelValue", next ? next.toString().slice(0, 10) : null)
}
</script>

<template>
  <CalendarRoot
    v-slot="{ grid, weekDays }"
    :model-value="value"
    :min-value="toCalendarDate(min)"
    :max-value="toCalendarDate(max)"
    :locale="calendarLocale()"
    :week-starts-on="calendarWeekStart()"
    :calendar-label="label"
    weekday-format="narrow"
    fixed-weeks
    data-slot="calendar"
    class="w-fit"
    @update:model-value="onUpdate"
  >
    <CalendarHeader :class="calendarHeaderClass">
      <CalendarPrev :class="calendarNavClass">
        <ChevronLeft class="size-5" />
      </CalendarPrev>
      <CalendarHeading :class="calendarHeadingClass" />
      <CalendarNext :class="calendarNavClass">
        <ChevronRight class="size-5" />
      </CalendarNext>
    </CalendarHeader>

    <CalendarGrid
      v-for="month in grid"
      :key="month.value.toString()"
      :class="calendarGridClass"
    >
      <CalendarGridHead>
        <CalendarGridRow>
          <CalendarHeadCell
            v-for="(day, dayIndex) in weekDays"
            :key="dayIndex"
            :class="calendarHeadCellClass"
          >
            {{ day }}
          </CalendarHeadCell>
        </CalendarGridRow>
      </CalendarGridHead>
      <CalendarGridBody>
        <CalendarGridRow
          v-for="(week, index) in month.rows"
          :key="`week-${index}`"
        >
          <CalendarCell
            v-for="day in week"
            :key="day.toString()"
            :date="day"
            :class="calendarCellClass"
          >
            <CalendarCellTrigger
              :day="day"
              :month="month.value"
              :class="calendarDayClass"
            />
          </CalendarCell>
        </CalendarGridRow>
      </CalendarGridBody>
    </CalendarGrid>
  </CalendarRoot>
</template>
