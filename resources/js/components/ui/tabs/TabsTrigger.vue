<script setup lang="ts">
import type { TabsTriggerProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { TabsTrigger, useForwardProps } from "reka-ui"
import { cn } from "@/lib/utils"

const props = defineProps<TabsTriggerProps & { class?: HTMLAttributes["class"] }>()

const delegatedProps = reactiveOmit(props, "class")

const forwardedProps = useForwardProps(delegatedProps)
</script>

<template>
  <TabsTrigger
    data-slot="tabs-trigger"
    v-bind="forwardedProps"
    :class="cn(
      'state-layer focus-ring inline-flex h-12 shrink-0 cursor-pointer items-center justify-center gap-2 px-4 type-title-small whitespace-nowrap text-on-surface-variant',
      'transition-colors duration-(--cs-duration-short3) ease-standard focus-visible:outline-offset-[-2px]',
      'data-[state=active]:text-primary',
      'disabled:pointer-events-none disabled:text-on-surface/38',
      '[&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*=\'size-\'])]:size-5',
      props.class,
    )"
  >
    <slot />
  </TabsTrigger>
</template>
