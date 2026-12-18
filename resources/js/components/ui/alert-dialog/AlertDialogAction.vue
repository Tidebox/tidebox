<script setup lang="ts">
import type { AlertDialogActionProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import type { ButtonVariants } from "@/components/ui/button"
import { reactiveOmit } from "@vueuse/core"
import { AlertDialogAction } from "reka-ui"
import { buttonVariants } from "@/components/ui/button"
import { cn } from "@/lib/utils"

/**
 * Confirms and closes the dialog at once. For an action that takes time and
 * should keep the dialog open until it is done, use a plain <Button> (see
 * ConfirmDialog).
 */
const props = withDefaults(
  defineProps<AlertDialogActionProps & { class?: HTMLAttributes["class"], variant?: ButtonVariants["variant"] }>(),
  { variant: "default" },
)

const delegatedProps = reactiveOmit(props, "class", "variant")
</script>

<template>
  <AlertDialogAction
    data-slot="alert-dialog-action"
    v-bind="delegatedProps"
    :class="cn(buttonVariants({ variant }), props.class)"
  >
    <slot />
  </AlertDialogAction>
</template>
