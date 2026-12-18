import type { VariantProps } from "class-variance-authority"
import { cva } from "class-variance-authority"

export { default as Badge } from "./Badge.vue"

/*
 * A small status label (Material: a non-interactive chip). 24 px tall,
 * the Android small shape (10 px), label-medium. Pick the variant by
 * meaning, not by colour: docs/design-system.md, "Badges and chips".
 */
export const badgeVariants = cva(
  "inline-flex h-6 w-fit shrink-0 items-center justify-center gap-1 overflow-hidden rounded-md px-2 type-label-medium whitespace-nowrap [&>svg]:pointer-events-none [&>svg]:size-3.5 focus-ring transition-colors",
  {
    variants: {
      variant: {
        default: "bg-secondary-container text-on-secondary-container",
        tonal: "bg-secondary-container text-on-secondary-container",
        secondary: "bg-secondary-container text-on-secondary-container",
        primary: "bg-primary text-on-primary",
        outline: "border border-outline-variant text-on-surface-variant",
        destructive: "bg-error-container text-on-error-container",
        success: "bg-success-container text-on-success-container",
        warning: "bg-warning-container text-on-warning-container",
        info: "bg-primary-container text-on-primary-container",
      },
    },
    defaultVariants: {
      variant: "default",
    },
  },
)
export type BadgeVariants = VariantProps<typeof badgeVariants>
