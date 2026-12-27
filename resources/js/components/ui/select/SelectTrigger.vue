<script setup lang="ts">
import type { SelectTriggerProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { ChevronDown } from "lucide-vue-next"
import { SelectIcon, SelectTrigger, useForwardProps } from "reka-ui"
import { fieldClass } from "@/components/ui/input"
import { chipClass } from "@/components/ui/select/styles"
import { cn } from "@/lib/utils"

/*
 * Two looks: "field" (an outlined text field, for forms) and "chip" (a
 * Material 3 filter chip for toolbars: outlined at rest, filled with
 * secondary-container while `active`, i.e. while it narrows the list).
 */
const props = withDefaults(
  defineProps<SelectTriggerProps & {
    class?: HTMLAttributes["class"]
    size?: "sm" | "default"
    variant?: "field" | "chip"
    active?: boolean
  }>(),
  { size: "default", variant: "field", active: false },
)

const delegatedProps = reactiveOmit(props, "class", "size", "variant", "active")
const forwardedProps = useForwardProps(delegatedProps)
</script>

<template>
  <SelectTrigger
    data-slot="select-trigger"
    :data-size="size"
    :data-variant="variant"
    v-bind="forwardedProps"
    :class="cn(
      variant === 'chip'
        ? chipClass(active)
        : [
          fieldClass,
          'flex w-fit cursor-pointer items-center justify-between gap-2 pe-3 whitespace-nowrap data-[placeholder]:text-on-surface-variant data-[size=default]:h-12 data-[size=sm]:h-10 data-[state=open]:border-primary data-[state=open]:ring-1 data-[state=open]:ring-inset data-[state=open]:ring-primary',
        ],
      '*:data-[slot=select-value]:line-clamp-1 *:data-[slot=select-value]:flex *:data-[slot=select-value]:items-center *:data-[slot=select-value]:gap-2 [&_svg]:pointer-events-none [&_svg]:shrink-0',
      variant === 'chip'
        ? '[&_svg:not([class*=\'size-\'])]:size-[18px]'
        : '[&_svg:not([class*=\'size-\'])]:size-5 [&_svg:not([class*=\'text-\'])]:text-on-surface-variant',
      props.class,
    )"
  >
    <slot />
    <SelectIcon as-child>
      <ChevronDown class="transition-transform duration-(--cs-duration-short4) ease-standard [[data-slot=select-trigger][data-state=open]>&]:rotate-180" />
    </SelectIcon>
  </SelectTrigger>
</template>
