<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import { cn } from "@/lib/utils"
import { dialogHeaderClass } from "./styles"

const props = defineProps<{
  class?: HTMLAttributes["class"]
}>()
</script>

<template>
  <div
    data-slot="dialog-header"
    :class="cn(dialogHeaderClass, props.class)"
  >
    <slot />
  </div>
</template>
