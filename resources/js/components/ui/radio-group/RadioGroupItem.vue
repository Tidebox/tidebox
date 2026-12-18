<script setup lang="ts">
import type { RadioGroupItemProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { RadioGroupIndicator, RadioGroupItem, useForwardProps } from "reka-ui"
import { cn } from "@/lib/utils"

const props = defineProps<RadioGroupItemProps & { class?: HTMLAttributes["class"] }>()

const delegatedProps = reactiveOmit(props, "class")

const forwardedProps = useForwardProps(delegatedProps)
</script>

<!-- Material 3 radio button: a 20 px ring (2 px, on-surface-variant; primary
     when selected) with a 10 px primary dot; 40 px state-layer circle. -->
<template>
  <RadioGroupItem
    data-slot="radio-group-item"
    v-bind="forwardedProps"
    :class="cn(
      'peer focus-ring grid size-5 shrink-0 cursor-pointer place-content-center rounded-full border-2 border-on-surface-variant',
      'transition-[border-color,box-shadow] duration-(--cs-duration-short3) ease-standard',
      'hover:shadow-[0_0_0_10px_color-mix(in_srgb,var(--cs-on-surface)_8%,transparent)]',
      'data-[state=checked]:border-primary data-[state=checked]:hover:shadow-[0_0_0_10px_color-mix(in_srgb,var(--cs-primary)_8%,transparent)]',
      'disabled:cursor-default disabled:border-on-surface/38 disabled:shadow-none',
      props.class,
    )"
  >
    <RadioGroupIndicator
      data-slot="radio-group-indicator"
      class="size-2.5 rounded-full bg-primary in-disabled:bg-on-surface/38 data-[state=checked]:animate-in data-[state=checked]:zoom-in-0 data-[state=checked]:duration-(--cs-duration-short4) data-[state=checked]:ease-spatial-fast"
    />
  </RadioGroupItem>
</template>
