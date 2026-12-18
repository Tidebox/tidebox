<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import { dialogFooterClass } from "@/components/ui/dialog/styles"
import { cn } from "@/lib/utils"

const props = defineProps<{ class?: HTMLAttributes["class"] }>()
</script>

<template>
  <div data-slot="alert-dialog-footer" :class="cn(dialogFooterClass, props.class)">
    <slot />
  </div>
</template>
