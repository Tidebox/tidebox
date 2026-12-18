<script setup lang="ts">
import type { TabsListProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { TabsIndicator, TabsList } from "reka-ui"
import { cn } from "@/lib/utils"

const props = defineProps<TabsListProps & { class?: HTMLAttributes["class"] }>()

const delegatedProps = reactiveOmit(props, "class")
</script>

<!-- Material 3 primary tabs: a row of labels over an outline-variant
     divider; the active one is primary with a 3 px rounded indicator that
     slides to it (Expressive spatial curve). -->
<template>
  <TabsList
    data-slot="tabs-list"
    v-bind="delegatedProps"
    :class="cn('relative flex w-full items-stretch scrollbar-none overflow-x-auto border-b border-outline-variant', props.class)"
  >
    <slot />
    <TabsIndicator
      data-slot="tabs-indicator"
      class="absolute bottom-0 left-0 h-[3px] w-(--reka-tabs-indicator-size) translate-x-(--reka-tabs-indicator-position) rounded-t-[3px] bg-primary transition-[width,translate] duration-(--cs-duration-medium2) ease-spatial"
    />
  </TabsList>
</template>
