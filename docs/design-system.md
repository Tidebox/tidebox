# Tidebox design system

> **Renamed.** Tidebox was called CloudSpace until December 2026. Some internal
> names keep the old one on purpose: the systemd units, the system user, folders
> such as `/opt/cloudspace` and `/mnt/hdd/cloudspace`, the blob paths
> (`cloudspace/<uid>/...`), the database names, the backup dump names
> (`cloudspace-db-*.dump`) and the Android package `app.cloudspace`. Settings are
> read from `TIDEBOX_*` first and from the old `CLOUDSPACE_*` names as a fallback;
> the old `cloudspace:*` artisan commands still work as hidden aliases.

One design system for the whole web app, the same as the Android app's:
Material 3 Expressive with the Tidebox teal-and-amber palette, rounded
expressive shapes, Outfit for titles. Web and app should read as one product.

Where things live:

| What | Where |
|---|---|
| Tokens (colour roles, elevation, shapes, motion, focus, type scale, state layer) | `resources/css/app.css` (top of the file) |
| Base components | `resources/js/components/ui/*` |
| Shared dialog / menu class lists | `components/ui/dialog/styles.ts`, `components/ui/menu/styles.ts` |
| Confirmation dialog | `components/ui/alert-dialog/ConfirmDialog.vue` |
| Theme switch (light / dark / system) | `resources/views/app.blade.php` (inline script), `composables/useAppearance.ts`, `app/Http/Middleware/HandleAppearance.php` |
| Title font | `resources/fonts/outfit/` (OFL, self-hosted) |
| Source of the palette | `cloudspace-android/app/src/main/java/app/cloudspace/ui/theme/Theme.kt` |

The rule for every page: **use the role utilities and the `components/ui`
components. No hex values, no Tailwind palette colours (`text-red-600`,
`bg-white`, `bg-black/50`), no `dark:` overrides of colours.** A role already
has its dark value; a `dark:` colour override means the wrong role was picked.
(Exceptions: media viewers, which sit on black whatever the theme, the
scrubber of the video player, and the white paper behind QR codes and
document pages.)

## Theme: one mechanism

- The `appearance` cookie (`light`, `dark`, `system`) is the only stored
  preference. `HandleAppearance` validates it and the Blade layout writes it
  to `<html data-appearance="...">`, with `class="dark"` already set for
  `dark`.
- The inline script in `app.blade.php` runs before the first paint: it sets
  the `dark` class from `data-appearance` (for `system`, from
  `prefers-color-scheme`), follows OS changes live, and keeps the
  `theme-color` metas in step. No flash of the wrong theme.
- `useAppearance().updateAppearance(value)` writes the cookie and the
  attribute. The starter kit's copy in `localStorage` is gone (it is per
  origin while the cookie is per host, so the two could disagree and flip
  the theme after load); `initializeTheme()` deletes the old key.
- Everything themed reads only the class: the tokens (`:root` / `.dark` in
  app.css) and the `dark:` variant (`@custom-variant dark (&:where(.dark, .dark *))`).
  Nothing else may read the media query. The class must stay on `<html>`.

## Colour roles

Material 3 roles, the Android fallback scheme (tone 40 / 90 / 10 in light,
80 / 20 / 30 / 90 in dark). Each is a CSS variable `--cs-<role>` and a
Tailwind colour `<role>` (`bg-primary`, `text-on-surface-variant`,
`border-outline-variant`, ...).

| Role | Light | Dark | Use it for |
|---|---|---|---|
| primary / on-primary | `#006a71` / `#ffffff` | `#81d4dc` / `#00363a` | The main action (filled button), links, selected controls, focus ring, progress |
| primary-container / on-primary-container | `#9df0f8` / `#002022` | `#004f54` / `#9df0f8` | Strong highlights that are not actions: an info box, a hero tile |
| secondary / on-secondary | `#4a6365` / `#ffffff` | `#b0ccce` / `#1b3437` | Quiet accents: empty-state icons, secondary text accents |
| secondary-container / on-secondary-container | `#cce8ea` / `#051f21` | `#324b4d` / `#cce8ea` | Tonal buttons, the selected item of a navigation list, chips, avatars |
| tertiary / on-tertiary | `#835414` / `#ffffff` | `#f9ba6e` / `#472a00` | The warm amber accent, sparingly |
| tertiary-container / on-tertiary-container | `#ffddb7` / `#2a1700` | `#653e00` / `#ffddb7` | Amber highlights |
| error / on-error | `#ba1a1a` / `#ffffff` | `#ffb4ab` / `#690005` | Destructive filled buttons, error text, invalid fields |
| error-container / on-error-container | `#ffdad6` / `#93000a` | `#93000a` / `#ffdad6` | Error messages and destructive tonal buttons |
| success (+ container) | `#366a34`, `#b7f1ae` | `#9cd594`, `#1d511f` | Tidebox addition: "done", "healthy" states |
| warning (+ container) | `#835414`, `#ffddb7` | `#f9ba6e`, `#653e00` | Tidebox addition (the tertiary amber): "needs attention" |
| surface / on-surface | `#f4fbfb` / `#161d1d` | `#0e1415` / `#dde4e4` | The app background (sidebar, header); body text |
| on-surface-variant | `#3f4949` | `#bec8c9` | Secondary text, icons, labels |
| surface-container-lowest | `#ffffff` | `#090f10` | The page area (`<main>`) |
| surface-container-low | `#eff5f5` | `#161d1d` | Cards (`Card variant="elevated"`), sheets, quiet sections |
| surface-container | `#e9efef` | `#1a2121` | Menus, popovers, the select list |
| surface-container-high | `#e3e9e9` | `#252b2b` | Dialogs |
| surface-container-highest | `#dde4e4` | `#303636` | Filled cards, input-like wells, skeletons, `muted` |
| surface-dim / surface-bright | `#d5dbdb` / `#f4fbfb` | `#0e1415` / `#343a3b` | Rarely: a dimmed or lifted surface |
| surface-variant | `#dae4e5` | `#3f4949` | Rarely (prefer a container) |
| inverse-surface / inverse-on-surface / inverse-primary | `#2b3232` / `#ecf2f2` / `#81d4dc` | `#dde4e4` / `#2b3232` / `#006a71` | Tooltips |
| outline | `#6f7979` | `#899393` | Borders that carry meaning: text fields, outlined buttons, checkboxes (3:1 against every surface) |
| outline-variant | `#bec8c9` | `#3f4949` | Dividers and decorative borders only |
| scrim | `#000000` | `#000000` | Behind modals: `bg-scrim-modal` (32 % light, 56 % dark) |
| media / on-media | `#000000` / `#ffffff` | `#000000` / `#ffffff` | Only on top of a photo or video frame: labels (`media-chip`), the top shade (`media-shade`), the selection circle and menu button over a thumbnail |
| *-fixed, *-fixed-dim, on-*-fixed(-variant) | | | Same in both themes (Material); for things that must not change with the theme |

Helpers: `bg-primary-hover` is the filled-primary colour with its hover
state already applied, for hand-made buttons that cannot use `state-layer`
(prefer `<Button>`).

### shadcn-vue names

The starter kit's components and some pages use shadcn names. They are
aliases of the roles, both as Tailwind colours and as raw CSS variables
(`--background`, `--card`, ...), so anything written against them follows
the theme:

| shadcn name | Role |
|---|---|
| background / foreground | surface / on-surface |
| card / card-foreground | surface-container-low / on-surface |
| popover / popover-foreground | surface-container / on-surface |
| primary-foreground | on-primary |
| muted / muted-foreground | surface-container-highest / on-surface-variant |
| accent / accent-foreground | surface-container-high / on-surface |
| destructive / destructive-foreground | error / on-error |
| border | outline-variant |
| input | outline |
| ring | primary |
| sidebar-* | surface, on-surface-variant, secondary-container (accent), primary, outline-variant |
| `--secondary` / `--secondary-foreground` (CSS variables only) | secondary-container / on-secondary-container |

`secondary` as a **Tailwind colour** is the Material secondary role (pages
use it that way) and `secondary-foreground` is on-secondary, so the pair
`bg-secondary text-secondary-foreground` is a readable filled secondary.
For the soft look, use `secondary-container`. New code should use the
Material names; the shadcn ones exist for compatibility.

## Contrast (WCAG 2.1)

Every pair below is checked in both themes (ratio, then the level reached:
AA is 4.5:1 for body text, AAA 7:1; component boundaries need 3:1;
outline-variant is for decoration only and must never be the only thing
that shows where a control is). Disabled content (on-surface at 38 %) is
exempt, as WCAG allows. Recompute with the snippet at the end of this file
after changing a colour.

| Foreground | Background | Light | Dark | Use |
|---|---|---|---|---|
| on-surface | surface | 16.32 AAA | 14.42 AAA | text |
| on-surface | surface-container-lowest | 17.11 AAA | 14.98 AAA | text |
| on-surface | surface-container-low | 15.52 AAA | 13.27 AAA | text |
| on-surface | surface-container | 14.71 AAA | 12.69 AAA | text |
| on-surface | surface-container-high | 13.93 AAA | 11.17 AAA | text |
| on-surface | surface-container-highest | 13.27 AAA | 9.55 AAA | text |
| on-surface-variant | surface | 8.86 AAA | 10.88 AAA | text |
| on-surface-variant | surface-container-lowest | 9.29 AAA | 11.31 AAA | text |
| on-surface-variant | surface-container-low | 8.43 AAA | 10.02 AAA | text |
| on-surface-variant | surface-container | 7.99 AAA | 9.58 AAA | text |
| on-surface-variant | surface-container-high | 7.56 AAA | 8.43 AAA | text |
| on-surface-variant | surface-container-highest | 7.21 AAA | 7.20 AAA | text |
| primary | surface | 6.07 AA | 10.96 AAA | text |
| primary | surface-container-lowest | 6.36 AA | 11.39 AAA | text |
| primary | surface-container-low | 5.77 AA | 10.09 AAA | text |
| primary | surface-container | 5.47 AA | 9.65 AAA | text |
| primary | surface-container-high | 5.18 AA | 8.49 AAA | text |
| primary | surface-container-highest | 4.94 AA | 7.26 AAA | text |
| secondary | surface | 6.14 AA | 10.96 AAA | text |
| secondary | surface-container-lowest | 6.43 AA | 11.38 AAA | text |
| secondary | surface-container-low | 5.84 AA | 10.08 AAA | text |
| secondary | surface-container | 5.53 AA | 9.64 AAA | text |
| secondary | surface-container-high | 5.24 AA | 8.48 AAA | text |
| secondary | surface-container-highest | 4.99 AA | 7.25 AAA | text |
| tertiary | surface | 6.18 AA | 10.87 AAA | text |
| tertiary | surface-container-lowest | 6.47 AA | 11.29 AAA | text |
| tertiary | surface-container-low | 5.87 AA | 10.00 AAA | text |
| tertiary | surface-container | 5.57 AA | 9.57 AAA | text |
| tertiary | surface-container-high | 5.27 AA | 8.41 AAA | text |
| tertiary | surface-container-highest | 5.02 AA | 7.19 AAA | text |
| error | surface | 6.16 AA | 10.95 AAA | text |
| error | surface-container-lowest | 6.46 AA | 11.37 AAA | text |
| error | surface-container-low | 5.86 AA | 10.08 AAA | text |
| error | surface-container | 5.56 AA | 9.64 AAA | text |
| error | surface-container-high | 5.26 AA | 8.48 AAA | text |
| error | surface-container-highest | 5.01 AA | 7.25 AAA | text |
| success | surface | 6.13 AA | 10.94 AAA | text |
| success | surface-container-lowest | 6.43 AA | 11.37 AAA | text |
| success | surface-container-low | 5.83 AA | 10.07 AAA | text |
| success | surface-container | 5.53 AA | 9.63 AAA | text |
| success | surface-container-high | 5.23 AA | 8.47 AAA | text |
| success | surface-container-highest | 4.99 AA | 7.24 AAA | text |
| warning | surface | 6.18 AA | 10.87 AAA | text |
| warning | surface-container-lowest | 6.47 AA | 11.29 AAA | text |
| warning | surface-container-low | 5.87 AA | 10.00 AAA | text |
| warning | surface-container | 5.57 AA | 9.57 AAA | text |
| warning | surface-container-high | 5.27 AA | 8.41 AAA | text |
| warning | surface-container-highest | 5.02 AA | 7.19 AAA | text |
| on-primary | primary | 6.36 AA | 7.79 AAA | text |
| on-primary-container | primary-container | 13.22 AAA | 7.24 AAA | text |
| on-secondary | secondary | 6.43 AA | 7.77 AAA | text |
| on-secondary-container | secondary-container | 13.31 AAA | 7.25 AAA | text |
| on-tertiary | tertiary | 6.47 AA | 7.68 AAA | text |
| on-tertiary-container | tertiary-container | 13.33 AAA | 7.26 AAA | text |
| on-error | error | 6.46 AA | 7.72 AAA | text |
| on-error-container | error-container | 7.24 AAA | 7.24 AAA | text |
| on-success | success | 6.43 AA | 7.77 AAA | text |
| on-success-container | success-container | 13.17 AAA | 7.21 AAA | text |
| on-warning | warning | 6.47 AA | 7.68 AAA | text |
| on-warning-container | warning-container | 13.33 AAA | 7.26 AAA | text |
| inverse-on-surface | inverse-surface | 11.56 AAA | 10.15 AAA | text |
| inverse-primary | inverse-surface | 7.72 AAA | 4.94 AA | text |
| primary | secondary-container | 4.94 AA | 5.51 AA | text |
| on-primary-fixed | primary-fixed | 13.22 AAA | 13.22 AAA | text |
| on-primary-fixed-variant | primary-fixed | 7.24 AAA | 7.24 AAA | text |
| on-tertiary-fixed-variant | tertiary-fixed | 7.26 AAA | 7.26 AAA | text |
| outline | surface | 4.28 pass (3:1 UI) | 5.89 pass (3:1 UI) | component boundary |
| outline-variant | surface | 1.63 decorative only | 2.00 decorative only | divider |
| outline | surface-container-lowest | 4.48 pass (3:1 UI) | 6.12 pass (3:1 UI) | component boundary |
| outline-variant | surface-container-lowest | 1.71 decorative only | 2.08 decorative only | divider |
| outline | surface-container-high | 3.65 pass (3:1 UI) | 4.56 pass (3:1 UI) | component boundary |
| outline-variant | surface-container-high | 1.39 decorative only | 1.55 decorative only | divider |

Not allowed: `text-primary` or `text-error` on `primary-container` /
`error-container` (use the on-container colour); `on-surface-variant` text
on `secondary-container` in dark (use on-secondary-container); any text
in `outline-variant`.

## Type

Two faces: **Outfit** (titles, the Android app's display face, self-hosted
from `resources/fonts/outfit`, Latin subset, 35 KB variable woff2) and
**Geist** (everything you read, bundled at build time). `h1`, `h2`, `h3` and
dialog, sheet and card titles get Outfit from the base layer; size and
weight stay with the element.

One utility sets face, size, line height, weight and tracking:

| Utility | Face | Size / line | Weight | Use |
|---|---|---|---|---|
| `type-display-large` / `-medium` / `-small` | Outfit | 57/64, 45/52, 36/44 | 500 | Hero numbers, empty-state headlines (rare) |
| `type-headline-large` / `-medium` / `-small` | Outfit | 32/40, 28/36, 24/32 | 600 | Page titles (medium), dialog titles and section heads (small) |
| `type-title-large` | Outfit | 22/28 | 600 | Card and sheet titles, toolbar titles |
| `type-title-medium` / `-small` | Geist | 16/24, 14/20 | 600, 500 | List item titles, tab labels, small headings |
| `type-body-large` / `-medium` / `-small` | Geist | 16/24, 14/20, 12/16 | 400 | Text fields, body text, captions |
| `type-label-large` / `-medium` / `-small` | Geist | 14/20, 12/16, 11/16 | 600, 500, 500 | Buttons, chips, badges, menu labels |

Sentence case everywhere; no all-caps labels. Avoid `text-[13px]`-style sizes
in new code: pick the role.

## Shape

The Android scale (`Theme.kt` ExpressiveShapes) sits on the Tailwind radius
names, so existing classes keep roughly their size:

| Material shape | px | Utility | Use |
|---|---|---|---|
| extra small | 6 | `rounded-sm` | Text fields, tooltips (4 px: `rounded-xs`) |
| small | 10 | `rounded-md` | Menus, badges, chips, list highlights |
| (between) | 12 | `rounded-lg` | Tiles and rows already using it |
| medium | 16 | `rounded-xl` | Cards, popovers, folder tiles |
| (between) | 20 | `rounded-2xl` | Large tiles |
| large | 24 | `rounded-3xl` | Sheets' inner edge, hero panels |
| dialog | 28 | `rounded-dialog` | Dialogs, bottom sheets |
| extra large | 32 | `rounded-4xl` | Very large containers |
| full | | `rounded-full` | Avatars, icon buttons, the switch |

Buttons are fully round and keep their shape while pressed (`buttonVariants`):
the Expressive shape morph, corners tightening on press, is off by the
owner's choice. Press feedback is the state layer only.

## Elevation

`shadow-elevation-1` ... `shadow-elevation-5` (Material levels). In dark
mode height reads mostly from the container colour, so pick the container
first and the shadow second.

| Level | Used by |
|---|---|
| 0 | Everything flat: pages, outlined cards, text fields |
| 1 | Elevated cards, filled buttons on hover, side sheets |
| 2 | Menus, popovers, select lists |
| 3 | Dialogs, toasts |

## Motion

Durations `--cs-duration-short1` (50 ms) ... `--cs-duration-long2` (500 ms),
used as `duration-(--cs-duration-medium2)`. Easings as utilities:

| Utility | Curve | Use |
|---|---|---|
| `ease-standard` | (0.2, 0, 0, 1) | Colour, small state changes |
| `ease-emphasized-decelerate` | (0.05, 0.7, 0.1, 1) | Something entering (menus, sheets) |
| `ease-emphasized-accelerate` | (0.3, 0, 0.8, 0.15) | Something leaving (always shorter than its entry) |
| `ease-spatial-fast` / `ease-spatial` | (0.42, 1.67, 0.21, 0.9) / (0.38, 1.21, 0.22, 1) | Expressive springs with a small overshoot: a dialog growing in, a button's corners, a tab indicator |
| `ease-effects-fast` / `ease-effects` | no overshoot | Opacity and colour |

Motion answers what the person did (opening, pressing, selecting); nothing
moves on its own. `prefers-reduced-motion: reduce` turns every transition
and animation into a cut (app.css), and the events still fire.

Entrances use emphasized decelerate and are named utilities in app.css:
`animate-menu-in` (menus, scale from 94 %), `animate-panel-in` (side card,
24 px from the right; its page clips `overflow-x` so no scrollbar flashes),
`animate-sheet-in` (phone sheets, from below), `animate-bar-in` (floating
bars). Nothing enters by moving down or out of its box: that stretches the
scroll area for a moment and flashes a scrollbar; entrances grow instead.
Listing items: `data-enter` with `--enter-i` gives the first
`ENTER_LIMIT` items an 18 ms cascade; `data-leaving` shrinks an item away
(trash). `lib/motion.ts` plays the page entrance on navigation to another
path. Hover on tiles is a state layer only: nothing lifts or zooms.

## States and focus

- **State layer** (`state-layer` utility): the component's content colour
  over it at 8 % (hover), 10 % (focus, keyboard highlight, pressed, open).
  It works on any container in both themes; use it instead of picking a
  hover colour. The element becomes `position: relative`.
- **Focus**: `focus-ring` utility, a 2 px primary outline 2 px away. Every
  focusable element without its own gets it from the base layer. Never
  `outline-none` without a visible replacement.
- **Disabled**: container on-surface at 12 %, content at 38 % (built into
  the components). Do not use `opacity-50`: a disabled tonal button must
  not look like an enabled outlined one.
- **Invalid**: `aria-invalid="true"` on a field turns its border error.

## Components

All under `resources/js/components/ui`. Use them; do not rebuild them in a page.

### Buttons (`Button`, `buttonVariants`)

| Variant | Looks | Use |
|---|---|---|
| `default` / `filled` | primary, round | The one main action of a view or dialog |
| `tonal` (`secondary`) | secondary-container | A strong action that is not the main one |
| `outlined` (`outline`) | outline border, primary text | Medium emphasis, next to a filled one |
| `text` | primary text | Cancel in dialogs, inline and low-emphasis actions |
| `ghost` | on-surface-variant text | Toolbars, navigation lists, icon buttons |
| `destructive` | filled error | The confirm button of a destructive dialog only |
| `destructive-tonal` | error-container | A destructive action that is not final (e.g. "Remove from album") |
| `link` | looks like a link | In running text |

Sizes: `sm` (32 px), default (40 px), `lg` (48 px), `icon-sm`, `icon`,
`icon-lg`. An icon-only button needs an `aria-label` (or `sr-only` text).
One filled button per view or dialog.

### Dialogs (`Dialog*`, `AlertDialog*`, `ConfirmDialog`)

Container surface-container-high, 28 px corners, elevation 3, 24 px
padding, 280-560 px wide; scrim `bg-scrim-modal`. Headline
`type-headline-small`, supporting text `type-body-medium` on-surface-variant,
actions at the end of a row: dismissive first (text button), confirming
last (filled; filled error when destructive). It grows in on
`ease-spatial-fast`.

- **Confirmation ("Delete X?", "Revoke Y?")**: always `ConfirmDialog`.
  It keeps itself open while the parent runs the action (`busy`), ignores
  Escape while busy, puts focus on Cancel, stops keys from reaching page
  shortcuts and returns focus where it came from.

  ```vue
  <ConfirmDialog
      v-model:open="open"
      destructive
      :busy="working"
      :title="t('x.deleteTitle', { name })"
      :description="t('x.deleteText')"
      :confirm-label="working ? t('x.deleting') : t('x.delete')"
      @confirm="destroy"
  >
      <template #trigger>
          <Button variant="ghost" size="icon" :aria-label="t('x.delete')">
              <Icon name="delete" :size="20" />
          </Button>
      </template>
  </ConfirmDialog>
  ```

  `icon="delete_forever"` adds a centred hero icon. Over the files view's
  own overlays (which track each other through `data-overlay`), use
  `components/sharing/ShareConfirmModal.vue`: the same look, built inline.
- **Dialogs with a form or content**: `Dialog` + `DialogContent` +
  `DialogHeader` / `DialogTitle` / `DialogDescription` + `DialogFooter`.
  Cancel is `<Button variant="text">` inside `DialogClose`.
- Never hand-roll a `fixed inset-0 bg-black/50` overlay with a
  `role="dialog"` box: focus trapping, scroll locking, Escape and the
  look all come with the component.

### Sheets (`Sheet*`)

Side sheet: surface-container-low, elevation 1, 16 px inner corners; bottom
sheet: 28 px top corners. Same scrim as dialogs.

### Text fields (`Input`, `Textarea`, `SelectTrigger`, `PasswordInput`, `InputOTP`)

Material outlined field with the label above (`<Label>`), 48 px tall, 6 px
corners, body-large text. Border outline, on-surface on hover, primary and
2 px on focus, error when `aria-invalid`. Errors go under the field with
`InputError` (body-small, error). Do not override the border colour.

### Selection controls (`Checkbox`, `Switch`, `RadioGroup` + `RadioGroupItem`)

Material sizes (18 px box, 52 x 32 switch, 20 px radio), primary when on,
a round 40 px state layer, 38 % when disabled. Put a `<Label>` next to each.

### Menus (`DropdownMenu*`, `ContextMenu*`, `Select`)

surface-container, elevation 2, 10 px corners, 8 px vertical padding;
items 40 px, body-medium, icon in on-surface-variant, state layer on hover
and keyboard highlight; `variant="destructive"` items in error. Checked
items of a Select are secondary-container.

Right click is always the app's menu, never the browser's
(`components/shell/AppContextMenu.vue`, `lib/appContextMenu.ts`): a page
adds its own groups with `useContextMenuProvider`; text fields, links,
images and selected text get built-in groups; Back / Forward / Reload is
the fallback. A component that opens its own menu calls `preventDefault`
(the files menu: header with name and kind, a row of quick square buttons,
then the grouped list). Both menus share one look: surface-container-high,
16 px corners, 6 px padding, 40 px rows with 12 px corners,
secondary-container highlight.

### Popover (`Popover*`) and Tooltip (`Tooltip*`)

Popover: a floating panel, surface-container, elevation 2, 16 px corners,
16 px padding. Tooltip: the Material plain tooltip, inverse-surface,
body-small, 4 px corners, no arrow; only for naming an icon, never for
content someone needs to read twice.

### Cards (`Card*`)

`variant="outlined"` (default: outline-variant border, transparent),
`"filled"` (surface-container-highest) or `"elevated"`
(surface-container-low + elevation 1); 16 px corners. Title
`type-title-large`. Do not nest cards; do not wrap every section in one.

### Badges and chips (`Badge`)

24 px, 10 px corners, label-medium. Variants by meaning: `default` /
`tonal` (secondary-container), `primary`, `outline`, `info`
(primary-container), `success`, `warning`, `destructive`.

### Alerts (`Alert`)

Inline message boxes on a container with the matching on-colour:
`default` (surface-container-high), `info`, `success`, `warning`,
`destructive`. First child may be an icon.

### Tabs (`Tabs`, `TabsList`, `TabsTrigger`, `TabsContent`)

Material primary tabs: labels over an outline-variant divider, the active
one primary with a 3 px indicator that slides to it.

### Toasts (vue-sonner, `<Toaster />` in AppLayout)

Floating pills, themed in app.css: surface-container-highest, 28 px
corners, elevation 3, body-medium; the action button is primary text. A
typed toast (`toast.success`, `.error`, `.warning`, `.info`, loading) leads
with a 32 px tinted circle holding a Material Symbol (passed by
`components/ui/sonner`): primary-container, error-container,
tertiary-container, secondary-container. The words still carry the
meaning; use the same verb as the action: "Revoke" -> "Revoked".

### Settings

Settings are a large modal (`layouts/settings/Layout.vue`, a persistent
layout, so moving between pages keeps it open): the entries in a card on
the left with a live summary each, the page on the right. Closing returns
to the last page outside settings (`shell/settingsReturn.ts`). A page is
`SettingsHeader` (its h1) then `SettingsSection`s (title in primary, a
rounded-3xl surface-container-low card) holding `SettingsRow`s (icon,
label, value, control on the right; `href` for a link row) or, with
`padded`, free content such as a form.

### Colour palette

The `--cs-*` colour roles of app.css are the built-in "Tide" palette. The
owner can pick another one in Appearance: `resources/js/lib/palette.ts`
generates a Material 3 tonal-spot scheme from a seed colour (the official
`@material/material-color-utilities`) for light and dark, the server keeps
it on the account (`App\Support\Palette`, only known token names and
`#rrggbb` values) and writes it into `<style id="tidebox-palette">` in the
head. Error, success, warning and the folder colours never change. Pages
keep using the role utilities, so they follow any palette for free; never
hard-code a hue that should follow primary.

### Account and avatar

The account lives at the bottom of the sidebar: the avatar and name open
the account menu (change avatar, account settings, sign out), the gear is
Settings. The top bar has only the search. `components/account/UserAvatar`
draws the avatar anywhere: the picture, or an icon (or the initial) in
`surface-container-lowest` on a folder colour (`bg-primary` by default).
The picker is `AvatarDialog`, opened with the `tidebox:open-avatar` event.

### Others

`Skeleton` (surface-container-highest, pulses; still under reduced
motion), `Separator` (outline-variant), `Spinner` (current colour, labelled
"Loading" in the reader's language), `Avatar` (secondary-container),
`Label` (label-large), `Breadcrumb*` (body-medium on-surface-variant; the
current page title-small on-surface).

## The app shell

`layouts/AppLayout.vue` fills the viewport exactly (`h-dvh`,
`overflow-hidden`) and only `<main id="shell-main">` scrolls. Both are
`position: relative` on purpose: an absolutely positioned descendant with
no positioned ancestor (every `sr-only` label is one) would take the
viewport as its containing block, escape the overflow clipping and stretch
the document by its static position, so the window scrolled into empty
background below the shell (the "infinite scroll" on Settings). Keep pages
free of `h-screen` / `min-h-screen`; a page that needs to fill the area
uses `h-full` / `min-h-full` inside `<main>`.

Background roles in the shell: sidebar and header `surface`, the page area
`surface-container-lowest`, the selected navigation item
`secondary-container`.

## Recomputing the contrast table

```js
// node contrast.mjs  (reads the hex values of :root and .dark in app.css)
const lum = (hex) => { const c = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255)
    .map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]; };
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };
```
