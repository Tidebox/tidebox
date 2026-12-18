export { default as Input } from "./Input.vue"

/*
 * Material 3 outlined field, shared by Input, Textarea and SelectTrigger
 * (docs/design-system.md, "Text fields"). The label is a separate <Label>
 * above the field (not floating). 1 px outline border; on hover the border
 * darkens to on-surface; on focus it turns primary and 2 px thick (the
 * extra pixel is an inset ring, so nothing moves); invalid (aria-invalid)
 * is error; disabled is on-surface at 12 % / 38 %.
 */
export const fieldClass = [
  "w-full min-w-0 rounded-sm border border-outline bg-transparent px-4 type-body-large text-on-surface",
  "placeholder:text-on-surface-variant/80 selection:bg-primary/30",
  "transition-[border-color,box-shadow] duration-(--cs-duration-short3) ease-standard outline-none",
  "hover:border-on-surface",
  "focus-visible:border-primary focus-visible:ring-1 focus-visible:ring-inset focus-visible:ring-primary focus-visible:hover:border-primary",
  "aria-invalid:border-error aria-invalid:hover:border-error aria-invalid:focus-visible:border-error aria-invalid:focus-visible:ring-error",
  "disabled:cursor-not-allowed disabled:border-on-surface/12 disabled:text-on-surface/38 disabled:placeholder:text-on-surface/38",
].join(" ")
