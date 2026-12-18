<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import { dialogHeaderClass } from "@/components/ui/dialog/styles"
import { cn } from "@/lib/utils"

const props = defineProps<{ class?: HTMLAttributes["class"] }>()
</script>

<template>
  <div data-slot="alert-dialog-header" :class="cn(dialogHeaderClass, props.class)">
    <slot />
  </div>
</template>
