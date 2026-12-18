import type { VariantProps } from "class-variance-authority"
import { cva } from "class-variance-authority"

export { default as Button } from "./Button.vue"

/*
 * Material 3 Expressive buttons (docs/design-system.md, "Buttons").
 *
 * Variants, by emphasis:
 *   default / filled     the one main action of a view or dialog
 *   tonal / secondary    a strong but not main action (secondary container)
 *   outlined / outline   a medium-emphasis action next to a filled one
 *   text                 the lowest emphasis: Cancel in dialogs, inline actions
 *   ghost                neutral (on-surface-variant) for toolbars, nav and icons
 *   destructive          filled error: the confirm button of a destructive dialog
 *   destructive-tonal    error container: a destructive action that is not final
 *   link                 looks like a link
 *
 * States: a state layer of the content colour (hover 8 %, focus / pressed
 * 10 %) and the shared focus ring. The shape stays the same on press (the
 * owner turned the Expressive shape morph off). Disabled is Material's on-surface 12 % container
 * with 38 % content, so it never looks like the tonal or outlined variant.
 */
export const buttonVariants = cva(
  [
    "state-layer focus-ring inline-flex shrink-0 cursor-pointer items-center justify-center gap-2 whitespace-nowrap select-none",
    "type-label-large",
    "transition-[box-shadow,background-color,color,border-color] duration-(--cs-duration-short4) ease-spatial-fast",
    "disabled:pointer-events-none disabled:cursor-default aria-disabled:pointer-events-none",
    "[&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*='size-'])]:size-[1.125rem]",
    "aria-invalid:outline-2 aria-invalid:outline-error",
  ],
  {
    variants: {
      variant: {
        default:
          "bg-primary text-on-primary hover:shadow-elevation-1 disabled:bg-on-surface/12 disabled:text-on-surface/38 disabled:shadow-none",
        filled:
          "bg-primary text-on-primary hover:shadow-elevation-1 disabled:bg-on-surface/12 disabled:text-on-surface/38 disabled:shadow-none",
        tonal:
          "bg-secondary-container text-on-secondary-container hover:shadow-elevation-1 disabled:bg-on-surface/12 disabled:text-on-surface/38 disabled:shadow-none",
        secondary:
          "bg-secondary-container text-on-secondary-container hover:shadow-elevation-1 disabled:bg-on-surface/12 disabled:text-on-surface/38 disabled:shadow-none",
        outlined:
          "border border-outline bg-transparent text-primary disabled:border-on-surface/12 disabled:text-on-surface/38",
        outline:
          "border border-outline bg-transparent text-primary disabled:border-on-surface/12 disabled:text-on-surface/38",
        text:
          "bg-transparent text-primary disabled:text-on-surface/38",
        ghost:
          "bg-transparent text-on-surface-variant disabled:text-on-surface/38",
        destructive:
          "bg-error text-on-error hover:shadow-elevation-1 disabled:bg-on-surface/12 disabled:text-on-surface/38 disabled:shadow-none",
        "destructive-tonal":
          "bg-error-container text-on-error-container hover:shadow-elevation-1 disabled:bg-on-surface/12 disabled:text-on-surface/38 disabled:shadow-none",
        link:
          "h-auto rounded-xs bg-transparent px-0 text-primary underline-offset-4 before:hidden hover:underline disabled:text-on-surface/38",
      },
      size: {
        "default": "h-10 rounded-[1.25rem] px-6 has-[>svg]:ps-4",
        "sm": "h-8 rounded-[1rem] px-4 has-[>svg]:ps-3 [&_svg:not([class*='size-'])]:size-4",
        "lg": "h-12 rounded-[1.5rem] px-8 has-[>svg]:ps-6 [&_svg:not([class*='size-'])]:size-5",
        "icon": "size-10 rounded-[1.25rem] [&_svg:not([class*='size-'])]:size-5",
        "icon-sm": "size-8 rounded-[1rem]",
        "icon-lg": "size-12 rounded-[1.5rem] [&_svg:not([class*='size-'])]:size-6",
      },
    },
    compoundVariants: [
      // A link has no box: keep its height and padding off.
      { variant: "link", size: ["default", "sm", "lg"], class: "h-auto px-0 has-[>svg]:ps-0" },
    ],
    defaultVariants: {
      variant: "default",
      size: "default",
    },
  },
)
export type ButtonVariants = VariantProps<typeof buttonVariants>
