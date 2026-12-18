<script setup lang="ts">
import type { PopoverContentEmits, PopoverContentProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { PopoverContent, PopoverPortal, useForwardPropsEmits } from "reka-ui"
import { menuMotionClass } from "@/components/ui/menu/styles"
import { cn } from "@/lib/utils"

defineOptions({
  inheritAttrs: false,
})

const props = withDefaults(
  defineProps<PopoverContentProps & { class?: HTMLAttributes["class"] }>(),
  { align: "center", sideOffset: 6 },
)
const emits = defineEmits<PopoverContentEmits>()

const delegatedProps = reactiveOmit(props, "class")

const forwarded = useForwardPropsEmits(delegatedProps, emits)
</script>

<!-- A floating panel (Material: surface-container, elevation 2, the medium
     16 px shape). For a list of actions use DropdownMenu instead. z-250
     keeps it above the files view's own overlays (z-210 to z-220). -->
<template>
  <PopoverPortal>
    <PopoverContent
      data-slot="popover-content"
      v-bind="{ ...$attrs, ...forwarded }"
      :class="cn(
        'z-250 w-72 max-w-[calc(100vw-1rem)] origin-(--reka-popover-content-transform-origin) rounded-xl bg-surface-container p-4 text-on-surface shadow-elevation-2 outline-none',
        menuMotionClass,
        props.class,
      )"
    >
      <slot />
    </PopoverContent>
  </PopoverPortal>
</template>
