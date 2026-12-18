<script setup lang="ts">
import type { DialogContentEmits, DialogContentProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { X } from "lucide-vue-next"
import {
  DialogClose,
  DialogContent,
  DialogOverlay,
  DialogPortal,
  useForwardPropsEmits,
} from "reka-ui"
import { useI18n } from "vue-i18n"
import { cn } from "@/lib/utils"
import { dialogCloseClass, dialogMotionClass, dialogOverlayClass, dialogSurfaceClass } from "./styles"

defineOptions({
  inheritAttrs: false,
})

const props = defineProps<DialogContentProps & { class?: HTMLAttributes["class"] }>()
const emits = defineEmits<DialogContentEmits>()

const delegatedProps = reactiveOmit(props, "class")

const forwarded = useForwardPropsEmits(delegatedProps, emits)

const { t } = useI18n()
</script>

<template>
  <DialogPortal>
    <DialogOverlay
      :class="cn(dialogOverlayClass, 'grid place-items-center overflow-y-auto')"
    >
      <DialogContent
        :class="
          cn(
            'relative z-50 my-8 w-full max-w-[calc(100%-2rem)] sm:max-w-[35rem]',
            dialogSurfaceClass,
            dialogMotionClass,
            props.class,
          )
        "
        v-bind="{ ...$attrs, ...forwarded }"
        @pointer-down-outside="(event) => {
          const originalEvent = event.detail.originalEvent;
          const target = originalEvent.target as HTMLElement;
          if (originalEvent.offsetX > target.clientWidth || originalEvent.offsetY > target.clientHeight) {
            event.preventDefault();
          }
        }"
      >
        <slot />

        <DialogClose
          :class="dialogCloseClass"
        >
          <X />
          <span class="sr-only">{{ t("common.close") }}</span>
        </DialogClose>
      </DialogContent>
    </DialogOverlay>
  </DialogPortal>
</template>
