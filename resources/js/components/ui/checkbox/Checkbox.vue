<script setup lang="ts">
import type { CheckboxRootEmits, CheckboxRootProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { Check, Minus } from "lucide-vue-next"
import { CheckboxIndicator, CheckboxRoot, useForwardPropsEmits } from "reka-ui"
import { cn } from "@/lib/utils"

const props = defineProps<CheckboxRootProps & { class?: HTMLAttributes["class"] }>()
const emits = defineEmits<CheckboxRootEmits>()

const delegatedProps = reactiveOmit(props, "class")

const forwarded = useForwardPropsEmits(delegatedProps, emits)
</script>

<!--
  Material 3 checkbox: an 18 px box with a 2 px on-surface-variant border;
  checked / indeterminate fill it with primary. The state layer is a 40 px
  circle around the box (a spread shadow, so the hit area stays the box
  plus its label).
-->
<template>
  <CheckboxRoot
    v-slot="slotProps"
    data-slot="checkbox"
    v-bind="forwarded"
    :class="
      cn(
        'peer focus-ring grid size-[1.125rem] shrink-0 cursor-pointer place-content-center rounded-[2px] border-2 border-on-surface-variant text-on-primary',
        'transition-[background-color,border-color,box-shadow] duration-(--cs-duration-short3) ease-standard',
        'hover:shadow-[0_0_0_11px_color-mix(in_srgb,var(--cs-on-surface)_8%,transparent)]',
        'data-[state=checked]:border-primary data-[state=checked]:bg-primary data-[state=indeterminate]:border-primary data-[state=indeterminate]:bg-primary',
        'data-[state=checked]:hover:shadow-[0_0_0_11px_color-mix(in_srgb,var(--cs-primary)_8%,transparent)]',
        'aria-invalid:border-error data-[state=checked]:aria-invalid:border-error data-[state=checked]:aria-invalid:bg-error',
        'disabled:cursor-default disabled:border-on-surface/38 disabled:shadow-none data-[state=checked]:disabled:border-transparent data-[state=checked]:disabled:bg-on-surface/38',
        props.class,
      )"
  >
    <CheckboxIndicator
      data-slot="checkbox-indicator"
      class="grid place-content-center text-current"
    >
      <slot v-bind="slotProps">
        <Minus v-if="slotProps.state === 'indeterminate'" class="size-3.5" :stroke-width="3" />
        <Check v-else class="size-3.5" :stroke-width="3" />
      </slot>
    </CheckboxIndicator>
  </CheckboxRoot>
</template>
