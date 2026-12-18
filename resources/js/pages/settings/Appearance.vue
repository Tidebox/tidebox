<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/components/Icon.vue';
import SettingsHeader from '@/components/settings/SettingsHeader.vue';
import SettingsRow from '@/components/settings/SettingsRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { Button } from '@/components/ui/button';
import { ColorPicker } from '@/components/ui/color-picker';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { useAppearance } from '@/composables/useAppearance';
import { setLocale, supportedLocales } from '@/i18n';
import type { Locale } from '@/i18n';
import {
    applyPalette,
    generatePalette,
    PALETTE_PRESETS,
    swatchColors,
} from '@/lib/palette';
import type { PaletteChoice, PaletteName } from '@/lib/palette';
import type { Appearance } from '@/types';

const { t, locale } = useI18n();
const { appearance, resolvedAppearance, updateAppearance } = useAppearance();
const page = usePage();

// The themes as three small previews of the app (sidebar, bar, tiles):
// light, dark, and half and half for the system setting.
const themes: { value: Appearance; icon: string; labelKey: string }[] = [
    { value: 'light', icon: 'light_mode', labelKey: 'settings.themeLight' },
    { value: 'dark', icon: 'dark_mode', labelKey: 'settings.themeDark' },
    { value: 'system', icon: 'contrast', labelKey: 'settings.themeSystem' },
];

// ── Colours ─────────────────────────────────────────────────────────────────
// The palette of the whole app, on the account: a preset or any colour.
// Picking one shows it at once, then saves it (Settings\PaletteController).
const current = computed(
    () => (page.props.palette as PaletteChoice | undefined) ?? null,
);
const selected = ref<PaletteName>(
    (current.value?.name as PaletteName | undefined) ?? 'tide',
);
const customSeed = ref(
    current.value?.name === 'custom' ? current.value.seed : '#8b5cf6',
);
const saving = ref(false);

const swatches = computed(() =>
    PALETTE_PRESETS.map((preset) => ({
        ...preset,
        colors: swatchColors(preset.seed, resolvedAppearance.value === 'dark'),
    })),
);
const customColors = computed(() =>
    swatchColors(customSeed.value, resolvedAppearance.value === 'dark'),
);

function choosePalette(name: PaletteName, seed: string): void {
    selected.value = name;
    const palette = name === 'tide' ? null : generatePalette(name, seed);
    applyPalette(palette);
    saving.value = true;
    router.put(
        '/settings/palette',
        { palette },
        {
            preserveScroll: true,
            preserveState: true,
            onFinish: () => (saving.value = false),
        },
    );
}

// The picker previews on its swatch while it is open; the palette is
// applied and saved once, when it closes (as the native picker did).
const customOpen = ref(false);
const appliedSeed = ref(customSeed.value);

function onCustomOpen(open: boolean): void {
    customOpen.value = open;

    if (!open && customSeed.value !== appliedSeed.value) {
        appliedSeed.value = customSeed.value;
        choosePalette('custom', customSeed.value);
    }
}

function changeLocale(value: Locale) {
    setLocale(value);
}
</script>

<template>
    <Head :title="t('settings.appearanceSettings')" />

    <SettingsHeader
        :title="t('settings.appearance')"
        :description="t('settings.appearanceDescription')"
    />

    <SettingsSection
        :title="t('settings.theme')"
        :description="t('settings.themeHint')"
        padded
    >
        <div
            class="grid grid-cols-3 gap-3"
            role="radiogroup"
            :aria-label="t('settings.theme')"
        >
            <button
                v-for="option in themes"
                :key="option.value"
                type="button"
                role="radio"
                :aria-checked="appearance === option.value"
                class="group grid gap-2 rounded-2xl p-2 text-start transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                :class="
                    appearance === option.value
                        ? 'bg-secondary-container'
                        : 'hover:bg-on-surface/8'
                "
                :data-theme-option="option.value"
                @click="updateAppearance(option.value)"
            >
                <!-- A tiny app, in the theme's own colours -->
                <span
                    class="relative flex aspect-[4/3] overflow-hidden rounded-xl ring-1 ring-outline-variant"
                    aria-hidden="true"
                >
                    <span
                        v-for="half in option.value === 'system'
                            ? ['light', 'dark']
                            : [option.value]"
                        :key="half"
                        class="flex flex-1 gap-1 p-1.5"
                        :class="
                            half === 'light'
                                ? 'bg-(--cs-theme-preview-light-bg)'
                                : 'bg-(--cs-theme-preview-dark-bg)'
                        "
                        :data-preview="half"
                    >
                        <span
                            class="w-1/4 rounded-md"
                            :class="
                                half === 'light'
                                    ? 'bg-(--cs-theme-preview-light-card)'
                                    : 'bg-(--cs-theme-preview-dark-card)'
                            "
                        />
                        <span class="grid flex-1 content-start gap-1">
                            <span
                                class="h-2 rounded-full"
                                :class="
                                    half === 'light'
                                        ? 'bg-(--cs-theme-preview-light-card)'
                                        : 'bg-(--cs-theme-preview-dark-card)'
                                "
                            />
                            <span class="grid grid-cols-2 gap-1">
                                <span
                                    v-for="n in 4"
                                    :key="n"
                                    class="h-3 rounded"
                                    :class="
                                        half === 'light'
                                            ? 'bg-(--cs-theme-preview-light-card)'
                                            : 'bg-(--cs-theme-preview-dark-card)'
                                    "
                                />
                            </span>
                        </span>
                    </span>
                </span>
                <span
                    class="flex items-center gap-1.5 px-1 type-label-large"
                    :class="
                        appearance === option.value
                            ? 'text-on-secondary-container'
                            : 'text-on-surface'
                    "
                >
                    <Icon
                        :name="
                            appearance === option.value ? 'check' : option.icon
                        "
                        :size="18"
                    />
                    {{ t(option.labelKey) }}
                </span>
            </button>
        </div>
    </SettingsSection>

    <SettingsSection
        :title="t('settings.colors.title')"
        :description="t('settings.colors.hint')"
        padded
    >
        <div
            class="flex flex-wrap gap-2"
            role="radiogroup"
            :aria-label="t('settings.colors.title')"
            :aria-busy="saving"
        >
            <button
                v-for="preset in swatches"
                :key="preset.name"
                type="button"
                role="radio"
                :aria-checked="selected === preset.name"
                class="grid w-20 justify-items-center gap-1.5 rounded-2xl p-2 transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                :class="
                    selected === preset.name
                        ? 'bg-secondary-container text-on-secondary-container'
                        : 'text-on-surface-variant hover:bg-on-surface/8'
                "
                :data-palette-option="preset.name"
                @click="choosePalette(preset.name, preset.seed)"
            >
                <span
                    class="relative grid size-12 grid-cols-2 grid-rows-2 overflow-hidden rounded-full ring-1 ring-outline-variant"
                    aria-hidden="true"
                >
                    <span
                        class="col-span-2"
                        :style="{ background: preset.colors[0] }"
                    />
                    <span :style="{ background: preset.colors[1] }" />
                    <span :style="{ background: preset.colors[2] }" />
                    <span
                        v-if="selected === preset.name"
                        class="absolute inset-0 m-auto flex size-6 items-center justify-center rounded-full bg-surface-container-lowest text-on-surface"
                    >
                        <Icon name="check" :size="16" />
                    </span>
                </span>
                <span class="max-w-full truncate type-label-medium">{{
                    t(`settings.colors.presets.${preset.name}`)
                }}</span>
            </button>

            <!-- Any colour: a picker in a popover, under a swatch like the others -->
            <Popover :open="customOpen" @update:open="onCustomOpen">
                <PopoverTrigger as-child>
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="selected === 'custom'"
                        class="grid w-20 cursor-pointer justify-items-center gap-1.5 rounded-2xl p-2 transition-colors focus-visible:ring-2 focus-visible:ring-primary focus-visible:outline-none"
                        :class="
                            selected === 'custom' || customOpen
                                ? 'bg-secondary-container text-on-secondary-container'
                                : 'text-on-surface-variant hover:bg-on-surface/8'
                        "
                        data-palette-option="custom"
                    >
                        <span
                            class="relative grid size-12 grid-cols-2 grid-rows-2 overflow-hidden rounded-full ring-1 ring-outline-variant"
                            aria-hidden="true"
                        >
                            <template
                                v-if="selected === 'custom' || customOpen"
                            >
                                <span
                                    class="col-span-2"
                                    :style="{ background: customColors[0] }"
                                />
                                <span
                                    :style="{ background: customColors[1] }"
                                />
                                <span
                                    :style="{ background: customColors[2] }"
                                />
                            </template>
                            <span
                                class="absolute inset-0 m-auto flex size-7 items-center justify-center rounded-full"
                                :class="
                                    selected === 'custom' || customOpen
                                        ? 'bg-surface-container-lowest text-on-surface'
                                        : 'text-on-surface-variant'
                                "
                            >
                                <Icon name="colorize" :size="18" />
                            </span>
                        </span>
                        <span class="max-w-full truncate type-label-medium">{{
                            t('settings.colors.custom')
                        }}</span>
                    </button>
                </PopoverTrigger>
                <PopoverContent align="start" class="w-auto p-4">
                    <ColorPicker
                        v-model="customSeed"
                        :hex-label="t('settings.colors.hex')"
                    />
                    <div class="flex justify-end pt-3">
                        <Button
                            variant="text"
                            size="sm"
                            @click="onCustomOpen(false)"
                        >
                            {{ t('common.done') }}
                        </Button>
                    </div>
                </PopoverContent>
            </Popover>
        </div>
    </SettingsSection>

    <SettingsSection
        :title="t('settings.language')"
        :description="t('settings.languageHint')"
    >
        <div
            role="radiogroup"
            :aria-label="t('settings.language')"
            class="grid [&>[data-settings-row]+[data-settings-row]]:border-t [&>[data-settings-row]+[data-settings-row]]:border-outline-variant/60"
        >
            <SettingsRow
                v-for="option in supportedLocales"
                :key="option.value"
                clickable
                icon="language"
                :label="option.label"
                role="radio"
                :aria-checked="locale === option.value"
                :lang="option.value"
                :data-locale-option="option.value"
                @click="changeLocale(option.value)"
            >
                <Icon
                    :name="
                        locale === option.value
                            ? 'radio_button_checked'
                            : 'radio_button_unchecked'
                    "
                    :size="22"
                    :class="
                        locale === option.value
                            ? 'text-primary'
                            : 'text-on-surface-variant'
                    "
                />
            </SettingsRow>
        </div>
    </SettingsSection>
</template>
