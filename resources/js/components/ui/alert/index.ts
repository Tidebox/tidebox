import type { VariantProps } from "class-variance-authority"
import { cva } from "class-variance-authority"

export { default as Alert } from "./Alert.vue"
export { default as AlertDescription } from "./AlertDescription.vue"
export { default as AlertTitle } from "./AlertTitle.vue"

/*
 * An inline message box. The container roles carry the meaning; text is
 * always the matching on-container colour (contrast table in
 * docs/design-system.md). The icon column is reserved for an <svg> or a
 * Material Symbols <span> as first child.
 */
export const alertVariants = cva(
  "relative grid w-full grid-cols-[0_1fr] items-start gap-y-0.5 rounded-xl px-4 py-3 type-body-medium has-[>svg]:grid-cols-[1.25rem_1fr] has-[>.material-symbols-outlined]:grid-cols-[1.25rem_1fr] has-[>svg]:gap-x-3 has-[>.material-symbols-outlined]:gap-x-3 [&>svg]:size-5 [&>svg]:text-current",
  {
    variants: {
      variant: {
        default: "bg-surface-container-high text-on-surface",
        info: "bg-primary-container text-on-primary-container",
        success: "bg-success-container text-on-success-container",
        warning: "bg-warning-container text-on-warning-container",
        destructive: "bg-error-container text-on-error-container",
      },
    },
    defaultVariants: {
      variant: "default",
    },
  },
)

export type AlertVariants = VariantProps<typeof alertVariants>
