<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { useForwardProps } from "reka-ui"
import { computed } from "vue"
import { useVueOTPContext } from "vue-input-otp"
import { cn } from "@/lib/utils"

const props = defineProps<{ index: number, class?: HTMLAttributes["class"] }>()

const delegatedProps = reactiveOmit(props, "class")

const forwarded = useForwardProps(delegatedProps)

const context = useVueOTPContext()

const slot = computed(() => context?.value.slots[props.index])
</script>

<template>
  <div
    v-bind="forwarded"
    data-slot="input-otp-slot"
    :data-active="slot?.isActive"
    :class="cn('relative flex h-12 w-11 items-center justify-center border-y border-e border-outline type-title-large text-on-surface transition-[border-color,box-shadow] duration-(--cs-duration-short3) outline-none first:rounded-s-sm first:border-s last:rounded-e-sm aria-invalid:border-error data-[active=true]:z-10 data-[active=true]:border-primary data-[active=true]:ring-1 data-[active=true]:ring-inset data-[active=true]:ring-primary data-[active=true]:aria-invalid:border-error data-[active=true]:aria-invalid:ring-error', props.class)"
  >
    {{ slot?.char }}
    <div v-if="slot?.hasFakeCaret" class="pointer-events-none absolute inset-0 flex items-center justify-center">
      <div class="animate-caret-blink h-5 w-px bg-primary duration-1000" />
    </div>
  </div>
</template>
