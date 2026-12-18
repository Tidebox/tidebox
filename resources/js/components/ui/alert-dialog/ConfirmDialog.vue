<script setup lang="ts">
import { useI18n } from "vue-i18n"
import Icon from "@/components/Icon.vue"
import { Button } from "@/components/ui/button"
import { keepKeysInDialog } from "@/components/ui/dialog/keys"
import AlertDialog from "./AlertDialog.vue"
import AlertDialogCancel from "./AlertDialogCancel.vue"
import AlertDialogContent from "./AlertDialogContent.vue"
import AlertDialogDescription from "./AlertDialogDescription.vue"
import AlertDialogFooter from "./AlertDialogFooter.vue"
import AlertDialogHeader from "./AlertDialogHeader.vue"
import AlertDialogTitle from "./AlertDialogTitle.vue"
import AlertDialogTrigger from "./AlertDialogTrigger.vue"

/**
 * The one confirmation dialog of the app (docs/design-system.md,
 * "Confirmation dialogs"): a Material 3 basic dialog with a headline, a
 * supporting text, Cancel as a text button and the confirming action as a
 * filled button (filled error when `destructive`), right-aligned.
 *
 * The dialog does not close by itself on confirm: the parent runs the
 * action, keeps `busy` true meanwhile (both buttons disabled, Escape
 * ignored) and closes it (v-model:open) when done. Focus starts on Cancel.
 *
 *   <ConfirmDialog v-model:open="open" destructive :busy="working"
 *       :title="..." :description="..." :confirm-label="..." @confirm="run">
 *       <template #trigger><Button variant="ghost">...</Button></template>
 *   </ConfirmDialog>
 */
const props = withDefaults(
  defineProps<{
    title: string
    description?: string
    confirmLabel: string
    cancelLabel?: string
    destructive?: boolean
    busy?: boolean
    /** Keeps the confirm button disabled (e.g. until a typed check matches). */
    confirmDisabled?: boolean
    /** Material Symbols name of a hero icon above a centred headline. */
    icon?: string
    /** Extra attributes for the confirm button (data-test, form, ...). */
    confirmAttrs?: Record<string, string>
    /** Classes for the dialog box and its scrim, e.g. a higher z-index
     *  when it opens over another overlay. */
    contentClass?: string
    overlayClass?: string
  }>(),
  {
    description: undefined,
    cancelLabel: undefined,
    icon: undefined,
    confirmAttrs: () => ({}),
    contentClass: undefined,
    overlayClass: undefined,
  },
)

const emit = defineEmits<{ confirm: [] }>()

const open = defineModel<boolean>("open", { default: false })

const { t } = useI18n()

function onEscape(event: KeyboardEvent) {
  if (props.busy) {
    event.preventDefault()
  }
}
</script>

<template>
  <AlertDialog v-model:open="open">
    <AlertDialogTrigger v-if="$slots.trigger" as-child>
      <slot name="trigger" />
    </AlertDialogTrigger>

    <!-- Keys pressed in the dialog stop here, except Escape (see
         keepKeysInDialog): the page's own shortcuts (Delete, arrows, ...)
         must not act behind a modal. -->
    <AlertDialogContent
      :class="contentClass"
      :overlay-class="overlayClass"
      @escape-key-down="onEscape"
      @keydown="keepKeysInDialog"
    >
      <AlertDialogHeader :class="icon ? 'items-center text-center' : undefined">
        <Icon
          v-if="icon"
          :name="icon"
          :size="24"
          :class="destructive ? 'text-error' : 'text-secondary'"
        />
        <AlertDialogTitle class="break-words">
          {{ title }}
        </AlertDialogTitle>
        <AlertDialogDescription
          v-if="description || $slots.description"
          class="break-words"
        >
          <slot name="description">
            {{ description }}
          </slot>
        </AlertDialogDescription>
      </AlertDialogHeader>

      <slot />

      <AlertDialogFooter>
        <AlertDialogCancel :disabled="busy">
          {{ cancelLabel ?? t("common.cancel") }}
        </AlertDialogCancel>
        <Button
          :variant="destructive ? 'destructive' : 'default'"
          :disabled="busy || confirmDisabled"
          v-bind="confirmAttrs"
          @click="emit('confirm')"
        >
          {{ confirmLabel }}
        </Button>
      </AlertDialogFooter>
    </AlertDialogContent>
  </AlertDialog>
</template>
