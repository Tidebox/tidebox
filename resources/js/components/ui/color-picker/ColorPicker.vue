<script setup lang="ts">
import type { Color } from "reka-ui"
import {
  ColorAreaArea,
  ColorAreaRoot,
  ColorAreaThumb,
  colorToHex,
  ColorSliderRoot,
  ColorSliderThumb,
  ColorSliderTrack,
  convertToHsb,
  isValidColor,
  parseColor,
} from "reka-ui"
import { ref, watch } from "vue"
import { fieldClass } from "@/components/ui/input"
import { cn } from "@/lib/utils"

/*
 * Any colour, without the browser's picker: a saturation / brightness
 * area, a hue slider and the hex code. `modelValue` is "#rrggbb" and
 * updates while dragging. The colour is kept as HSB inside, so the hue
 * survives a trip through grey or black.
 */
const props = defineProps<{
  modelValue: string
  hexLabel?: string
}>()

const emit = defineEmits<{
  "update:modelValue": [value: string]
}>()

function toHsb(value: string): Color {
  return convertToHsb(parseColor(isValidColor(value) ? value : "#000000"))
}

const color = ref<Color>(toHsb(props.modelValue))
const hex = ref(props.modelValue)

watch(
  () => props.modelValue,
  (value) => {
    if (value.toLowerCase() !== colorToHex(color.value).toLowerCase()) {
      color.value = toHsb(value)
      hex.value = value
    }
  },
)

function onColor(next: Color): void {
  color.value = next
  hex.value = colorToHex(next)
  emit("update:modelValue", hex.value)
}

function onHex(): void {
  const value = hex.value.trim()
  const full = value.startsWith("#") ? value : `#${value}`

  if (/^#[0-9a-f]{6}$/i.test(full)) {
    onColor(toHsb(full))
  }
  else {
    hex.value = colorToHex(color.value)
  }
}

const thumbClass = "block size-5 rounded-full border-2 border-surface-container-lowest shadow-elevation-1 ring-1 ring-on-surface/20 outline-none focus-visible:ring-2 focus-visible:ring-primary"
</script>

<template>
  <div class="grid w-64 max-w-full gap-3" data-slot="color-picker">
    <ColorAreaRoot
      v-slot="{ style }"
      :model-value="color"
      color-space="hsb"
      x-channel="saturation"
      y-channel="brightness"
      @update:color="onColor"
    >
      <ColorAreaArea
        class="relative h-40 w-full cursor-crosshair rounded-xl"
        :style="style"
      >
        <ColorAreaThumb :class="thumbClass" />
      </ColorAreaArea>
    </ColorAreaRoot>

    <ColorSliderRoot
      :model-value="color"
      color-space="hsb"
      channel="hue"
      class="relative flex h-5 w-full touch-none items-center select-none"
      @update:color="onColor"
    >
      <ColorSliderTrack class="relative h-3 w-full grow rounded-full" />
      <ColorSliderThumb :class="thumbClass" />
    </ColorSliderRoot>

    <div class="flex items-center gap-3">
      <span
        class="size-10 shrink-0 rounded-full ring-1 ring-outline-variant"
        :style="{ background: modelValue }"
        aria-hidden="true"
      />
      <input
        v-model="hex"
        type="text"
        maxlength="7"
        spellcheck="false"
        autocomplete="off"
        :aria-label="hexLabel"
        :class="cn(fieldClass, 'h-10 font-mono type-body-medium uppercase')"
        data-field="hex"
        @change="onHex"
        @keydown.enter.prevent="onHex"
      >
    </div>
  </div>
</template>
