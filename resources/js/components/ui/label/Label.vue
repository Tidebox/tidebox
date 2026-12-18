<script setup lang="ts">
import type { LabelProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { Label } from "reka-ui"
import { cn } from "@/lib/utils"

const props = defineProps<LabelProps & { class?: HTMLAttributes["class"] }>()

const delegatedProps = reactiveOmit(props, "class")
</script>

<template>
  <Label
    data-slot="label"
    v-bind="delegatedProps"
    :class="
      cn(
        'flex items-center gap-2 type-label-large text-on-surface select-none group-data-[disabled=true]:pointer-events-none group-data-[disabled=true]:text-on-surface/38 peer-disabled:cursor-not-allowed peer-disabled:text-on-surface/38',
        props.class,
      )
    "
  >
    <slot />
  </Label>
</template>
