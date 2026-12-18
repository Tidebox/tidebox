<script setup lang="ts">
import type { SwitchRootEmits, SwitchRootProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { SwitchRoot, SwitchThumb, useForwardPropsEmits } from "reka-ui"
import { cn } from "@/lib/utils"

const props = defineProps<SwitchRootProps & { class?: HTMLAttributes["class"] }>()
const emits = defineEmits<SwitchRootEmits>()

const delegatedProps = reactiveOmit(props, "class")

const forwarded = useForwardPropsEmits(delegatedProps, emits)
</script>

<!--
  Material 3 switch: a 52 x 32 track. Off: surface-container-highest track
  with a 2 px outline border and a 16 px outline-coloured thumb. On: primary
  track, 24 px on-primary thumb. The thumb grows to 28 px while pressed, on
  the Expressive fast spatial curve.
-->
<template>
  <SwitchRoot
    data-slot="switch"
    v-bind="forwarded"
    :class="cn(
      'peer group/switch focus-ring relative inline-flex h-8 w-[3.25rem] shrink-0 cursor-pointer items-center rounded-full border-2 border-outline bg-surface-container-highest',
      'transition-[background-color,border-color] duration-(--cs-duration-short4) ease-standard',
      'data-[state=checked]:border-primary data-[state=checked]:bg-primary',
      'disabled:cursor-default disabled:border-on-surface/12 disabled:bg-on-surface/12 data-[state=checked]:disabled:border-transparent',
      props.class,
    )"
  >
    <SwitchThumb
      data-slot="switch-thumb"
      :class="cn(
        'pointer-events-none block size-4 translate-x-[0.375rem] rounded-full bg-outline',
        'transition-[translate,width,height,background-color] duration-(--cs-duration-medium1) ease-spatial-fast',
        'group-active/switch:size-7 group-active/switch:translate-x-0.5',
        'data-[state=checked]:size-6 data-[state=checked]:translate-x-[1.375rem] data-[state=checked]:bg-on-primary',
        'group-active/switch:data-[state=checked]:size-7 group-active/switch:data-[state=checked]:translate-x-[1.25rem]',
        'group-disabled/switch:bg-on-surface/38 group-disabled/switch:data-[state=checked]:bg-surface',
      )"
    >
      <slot name="thumb" />
    </SwitchThumb>
  </SwitchRoot>
</template>
