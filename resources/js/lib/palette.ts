import {
    argbFromHex,
    hexFromArgb,
    Hct,
    MaterialDynamicColors as C,
    SchemeTonalSpot,
} from '@material/material-color-utilities';
import type { DynamicColor } from '@material/material-color-utilities';

/**
 * The colour palette of the whole app. "tide" is the built-in one (the
 * tokens of app.css, the same as the Android app); every other palette is
 * a Material 3 tonal-spot scheme generated from a seed colour, for the
 * light and the dark theme. Only the colour roles of the seed change:
 * error, success, warning and the folder colours stay as they are.
 *
 * The generated tokens are saved on the account (Settings\PaletteController)
 * and the server writes them into the page head (<style id="tidebox-palette">)
 * so the first paint already has them; applyPalette() swaps them live.
 * The token list is the same as App\Support\Palette::TOKENS.
 */

export const PALETTE_PRESETS = [
    { name: 'tide', seed: '#006a71' },
    { name: 'ocean', seed: '#2f6fdb' },
    { name: 'forest', seed: '#3d8b40' },
    { name: 'lavender', seed: '#7c5cc4' },
    { name: 'rose', seed: '#c2416b' },
    { name: 'amber', seed: '#b8860b' },
] as const;

export type PaletteName = (typeof PALETTE_PRESETS)[number]['name'] | 'custom';

/** CSS variable (without --cs-) → the Material role it takes. */
const ROLES: Record<string, DynamicColor> = {
    primary: C.primary,
    'on-primary': C.onPrimary,
    'primary-container': C.primaryContainer,
    'on-primary-container': C.onPrimaryContainer,
    'inverse-primary': C.inversePrimary,
    'surface-tint': C.surfaceTint,
    'primary-fixed': C.primaryFixed,
    'primary-fixed-dim': C.primaryFixedDim,
    'on-primary-fixed': C.onPrimaryFixed,
    'on-primary-fixed-variant': C.onPrimaryFixedVariant,
    secondary: C.secondary,
    'on-secondary': C.onSecondary,
    'secondary-container': C.secondaryContainer,
    'on-secondary-container': C.onSecondaryContainer,
    'secondary-fixed': C.secondaryFixed,
    'secondary-fixed-dim': C.secondaryFixedDim,
    'on-secondary-fixed': C.onSecondaryFixed,
    'on-secondary-fixed-variant': C.onSecondaryFixedVariant,
    tertiary: C.tertiary,
    'on-tertiary': C.onTertiary,
    'tertiary-container': C.tertiaryContainer,
    'on-tertiary-container': C.onTertiaryContainer,
    'tertiary-fixed': C.tertiaryFixed,
    'tertiary-fixed-dim': C.tertiaryFixedDim,
    'on-tertiary-fixed': C.onTertiaryFixed,
    'on-tertiary-fixed-variant': C.onTertiaryFixedVariant,
    background: C.background,
    'on-background': C.onBackground,
    surface: C.surface,
    'surface-dim': C.surfaceDim,
    'surface-bright': C.surfaceBright,
    'surface-variant': C.surfaceVariant,
    'on-surface': C.onSurface,
    'on-surface-variant': C.onSurfaceVariant,
    'surface-container-lowest': C.surfaceContainerLowest,
    'surface-container-low': C.surfaceContainerLow,
    'surface-container': C.surfaceContainer,
    'surface-container-high': C.surfaceContainerHigh,
    'surface-container-highest': C.surfaceContainerHighest,
    'inverse-surface': C.inverseSurface,
    'inverse-on-surface': C.inverseOnSurface,
    outline: C.outline,
    'outline-variant': C.outlineVariant,
};

export type PaletteTokens = Record<string, string>;

export type SavedPalette = {
    name: PaletteName;
    seed: string;
    light: PaletteTokens;
    dark: PaletteTokens;
};

/** The shared palette of the account: null is the built-in "tide". */
export type PaletteChoice = { name: PaletteName; seed: string } | null;

function tokens(seed: string, dark: boolean): PaletteTokens {
    const scheme = new SchemeTonalSpot(Hct.fromInt(argbFromHex(seed)), dark, 0);
    const out: PaletteTokens = {};

    for (const [token, role] of Object.entries(ROLES)) {
        out[token] = hexFromArgb(role.getArgb(scheme));
    }

    return out;
}

/** The light and dark tokens of a seed colour. */
export function generatePalette(name: PaletteName, seed: string): SavedPalette {
    return {
        name,
        seed,
        light: tokens(seed, false),
        dark: tokens(seed, true),
    };
}

/** Three colours to draw a palette's swatch: primary, secondary, tertiary. */
export function swatchColors(
    seed: string,
    dark: boolean,
): [string, string, string] {
    const t = tokens(seed, dark);

    return [t.primary, t.secondary, t.tertiary];
}

/** The <style> text of a palette (empty for the built-in one). */
export function paletteCss(palette: SavedPalette | null): string {
    if (!palette) {
        return '';
    }

    const block = (values: PaletteTokens) =>
        Object.entries(values)
            .map(([token, value]) => `--cs-${token}:${value};`)
            .join('');

    return `:root{${block(palette.light)}}.dark{${block(palette.dark)}}`;
}

/** Puts a palette on the page now (null: back to the built-in one). */
export function applyPalette(palette: SavedPalette | null): void {
    let style = document.getElementById('tidebox-palette');

    if (!style) {
        style = document.createElement('style');
        style.id = 'tidebox-palette';
        document.head.appendChild(style);
    }

    style.textContent = paletteCss(palette);
}
