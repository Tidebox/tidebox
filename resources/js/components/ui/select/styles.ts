/*
 * Material 3 filter chip, shared by the chip Select trigger and the other
 * toolbar chips that open a picker (date range, ...). Same look as the
 * chips of the Places page: 36 px, fully rounded, outlined at rest and
 * filled with secondary-container while the filter is on.
 */
export const chipBaseClass = [
  "inline-flex h-9 max-w-full shrink-0 cursor-pointer items-center gap-1.5 rounded-full border ps-3.5 pe-2.5 type-label-large whitespace-nowrap",
  "outline-none transition-colors duration-(--cs-duration-short3) ease-standard focus-visible:ring-2 focus-visible:ring-primary",
  "disabled:cursor-not-allowed disabled:opacity-38",
].join(" ")

export const chipIdleClass =
  "border-outline-variant bg-transparent text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface data-[state=open]:bg-surface-container-low data-[state=open]:text-on-surface"

export const chipActiveClass =
  "border-transparent bg-secondary-container text-on-secondary-container"

export function chipClass(active: boolean): string {
  return `${chipBaseClass} ${active ? chipActiveClass : chipIdleClass}`
}
