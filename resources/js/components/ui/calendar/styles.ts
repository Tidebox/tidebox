/*
 * Material 3 date picker, shared by Calendar and RangeCalendar
 * (docs/design-system.md). 40 px day cells (fits a 320 px phone), the
 * selected day a primary circle, today outlined in primary, days outside
 * the month or out of range at 38 % on-surface. In a range the days in
 * between sit on a secondary-container band that runs under the start
 * and end circles.
 */
import { getLocalTimeZone, parseDate, today } from "@internationalized/date"
import type { CalendarDate } from "@internationalized/date"
import { i18n } from "@/i18n"

export const calendarHeaderClass = "flex items-center justify-between gap-2 pb-2"

export const calendarHeadingClass = "type-title-small text-on-surface first-letter:uppercase"

export const calendarNavClass = [
  "state-layer inline-flex size-10 cursor-pointer items-center justify-center rounded-full text-on-surface-variant outline-none",
  "focus-visible:ring-2 focus-visible:ring-primary disabled:pointer-events-none disabled:opacity-38",
].join(" ")

export const calendarGridClass = "w-full border-collapse select-none"

export const calendarHeadCellClass = "size-10 p-0 text-center type-body-small font-normal text-on-surface-variant"

export const calendarCellClass = "relative size-10 p-0 text-center"

const dayBaseClass = [
  "relative inline-flex size-10 cursor-pointer items-center justify-center rounded-full type-body-medium text-on-surface outline-none transition-colors",
  "hover:bg-on-surface/8 focus-visible:ring-2 focus-visible:ring-primary",
  "data-[outside-view]:text-on-surface/38",
  "data-[disabled]:pointer-events-none data-[disabled]:text-on-surface/38 data-[unavailable]:pointer-events-none data-[unavailable]:text-on-surface/38 data-[unavailable]:line-through",
].join(" ")

export const calendarDayClass = [
  dayBaseClass,
  "data-[today]:not-data-[selected]:text-primary data-[today]:not-data-[selected]:ring-1 data-[today]:not-data-[selected]:ring-inset data-[today]:not-data-[selected]:ring-primary",
  "data-[selected]:bg-primary data-[selected]:text-on-primary data-[selected]:hover:bg-primary",
].join(" ")

/* Range: the band lives on the cell, the circle on the day button. */
export const rangeCellClass = [
  calendarCellClass,
  "has-[[data-selected]:not([data-selection-start]):not([data-selection-end])]:bg-secondary-container has-[[data-highlighted]:not([data-selection-start])]:bg-secondary-container",
  "has-[[data-selection-start]]:bg-linear-to-r has-[[data-selection-start]]:from-transparent has-[[data-selection-start]]:from-50% has-[[data-selection-start]]:to-secondary-container has-[[data-selection-start]]:to-50%",
  "has-[[data-selection-end]]:bg-linear-to-l has-[[data-selection-end]]:from-transparent has-[[data-selection-end]]:from-50% has-[[data-selection-end]]:to-secondary-container has-[[data-selection-end]]:to-50%",
  "has-[[data-selection-start][data-selection-end]]:bg-none",
  "first:rounded-s-full last:rounded-e-full",
].join(" ")

export const rangeDayClass = [
  dayBaseClass,
  "data-[today]:not-data-[selection-start]:not-data-[selection-end]:text-primary data-[today]:not-data-[selection-start]:not-data-[selection-end]:ring-1 data-[today]:not-data-[selection-start]:not-data-[selection-end]:ring-inset data-[today]:not-data-[selection-start]:not-data-[selection-end]:ring-primary",
  "data-[selection-start]:bg-primary data-[selection-start]:text-on-primary data-[selection-start]:hover:bg-primary",
  "data-[selection-end]:bg-primary data-[selection-end]:text-on-primary data-[selection-end]:hover:bg-primary",
].join(" ")

/* Locale tag and first weekday follow the app language, not the browser. */
export function calendarLocale(): string {
  return i18n.global.locale.value === "it" ? "it-IT" : "en-US"
}

export function calendarWeekStart(): 0 | 1 {
  return i18n.global.locale.value === "it" ? 1 : 0
}

/* "YYYY-MM-DD" <-> CalendarDate; anything unparsable is no date. */
export function toCalendarDate(value: string | null | undefined): CalendarDate | undefined {
  if (!value) {
    return undefined
  }

  try {
    return parseDate(value.slice(0, 10))
  }
  catch {
    return undefined
  }
}

export function todayDate(): CalendarDate {
  return today(getLocalTimeZone())
}
