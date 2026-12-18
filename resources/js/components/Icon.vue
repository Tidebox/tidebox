<script setup lang="ts">
import { computed } from 'vue';

type Props = {
    /** Material Symbols ligature name, e.g. "folder" or "delete_forever". */
    name: string;
    /** Draw the filled variant of the glyph. */
    fill?: boolean;
    /**
     * Glyph size: a number is CSS pixels, a string is any CSS length. When
     * omitted the size comes from the surrounding CSS.
     */
    size?: number | string;
};

// The glyph is a font ligature of its name, so the text must reach the
// browser untouched: `translate="no"` keeps page translators from rewriting
// it and `v-text` avoids any whitespace around it. Icons are decorative by
// default; a caller that needs a spoken label passes `aria-hidden="false"`
// together with `role="img"` and `aria-label`.
const props = withDefaults(defineProps<Props>(), {
    fill: false,
    size: undefined,
});

const style = computed(() => {
    if (props.size === undefined || props.size === '') {
        return undefined;
    }

    return {
        fontSize:
            typeof props.size === 'number' ? `${props.size}px` : props.size,
    };
});
</script>

<template>
    <span
        class="material-symbols-outlined notranslate"
        :class="{ fill }"
        :style="style"
        aria-hidden="true"
        translate="no"
        v-text="name"
    />
</template>
