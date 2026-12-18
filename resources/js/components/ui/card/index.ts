export { default as Card } from "./Card.vue"
export { default as CardAction } from "./CardAction.vue"
export { default as CardContent } from "./CardContent.vue"
export { default as CardDescription } from "./CardDescription.vue"
export { default as CardFooter } from "./CardFooter.vue"
export { default as CardHeader } from "./CardHeader.vue"
export { default as CardTitle } from "./CardTitle.vue"

import type { VariantProps } from "class-variance-authority"
import { cva } from "class-variance-authority"

/*
 * Material 3 cards, 16 px corners (the Android medium shape):
 *   outlined (default)  transparent on its surface, outline-variant border
 *   filled              surface-container-highest, no border
 *   elevated            surface-container-low with elevation 1
 */
export const cardVariants = cva(
  "flex flex-col gap-6 rounded-xl py-6 text-on-surface",
  {
    variants: {
      variant: {
        outlined: "border border-outline-variant bg-transparent",
        filled: "bg-surface-container-highest",
        elevated: "bg-surface-container-low shadow-elevation-1",
      },
    },
    defaultVariants: {
      variant: "outlined",
    },
  },
)
export type CardVariants = VariantProps<typeof cardVariants>
