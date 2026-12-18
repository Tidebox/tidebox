<script setup lang="ts">
import type { ContextMenuItemEmits, ContextMenuItemProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { ContextMenuItem, useForwardPropsEmits } from "reka-ui"
import { menuDestructiveItemClass, menuItemClass } from "@/components/ui/menu/styles"
import { cn } from "@/lib/utils"

const props = defineProps<ContextMenuItemProps & {
  class?: HTMLAttributes["class"]
  variant?: "default" | "destructive"
}>()
const emits = defineEmits<ContextMenuItemEmits>()

const delegatedProps = reactiveOmit(props, "class", "variant")

const forwarded = useForwardPropsEmits(delegatedProps, emits)
</script>

<template>
  <ContextMenuItem
    data-slot="context-menu-item"
    :data-variant="variant"
    v-bind="forwarded"
    :class="cn(menuItemClass, variant === 'destructive' && menuDestructiveItemClass, props.class)"
  >
    <slot />
  </ContextMenuItem>
</template>
