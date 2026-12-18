/*
 * The Material 3 dialog, shared by Dialog, AlertDialog and Sheet
 * (docs/design-system.md, "Dialogs").
 *
 * Container: surface-container-high, 28 px corners, elevation 3, 24 px
 * padding, 280-560 px wide. Scrim: bg-scrim-modal (black at 32 % in light, 56 % in dark). It opens on
 * the Expressive fast spatial curve (a small overshoot as it grows in) and
 * leaves faster on the emphasized accelerate curve; reduced motion turns
 * both into a cut (app.css).
 */

export const dialogOverlayClass = [
  "fixed inset-0 z-50 bg-scrim-modal",
  "data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=open]:duration-(--cs-duration-medium1) data-[state=open]:ease-effects",
  "data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=closed]:duration-(--cs-duration-short3) data-[state=closed]:ease-emphasized-accelerate",
].join(" ")

export const dialogSurfaceClass =
  "grid gap-4 rounded-dialog bg-surface-container-high p-6 text-on-surface shadow-elevation-3 outline-none"

export const dialogMotionClass = [
  "data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=open]:zoom-in-90 data-[state=open]:duration-(--cs-duration-medium2) data-[state=open]:ease-spatial-fast",
  "data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=closed]:zoom-out-95 data-[state=closed]:duration-(--cs-duration-short3) data-[state=closed]:ease-emphasized-accelerate",
].join(" ")

export const dialogContentClass = [
  "fixed top-1/2 left-1/2 z-50 -translate-x-1/2 -translate-y-1/2",
  "w-full max-w-[calc(100%-2rem)] min-w-[min(17.5rem,calc(100%-2rem))] sm:max-w-[35rem]",
  "max-h-[calc(100dvh-2rem)] overflow-y-auto overscroll-contain",
  dialogSurfaceClass,
  dialogMotionClass,
].join(" ")

export const dialogHeaderClass = "flex flex-col gap-4 text-left"

export const dialogTitleClass = "type-headline-small text-on-surface"

export const dialogDescriptionClass = "type-body-medium text-on-surface-variant"

/* Actions sit at the end, 8 px apart, 8 px below the content (24 px with
   the grid gap): the confirming action last, Cancel (a text button) before it. */
export const dialogFooterClass = "flex flex-wrap items-center justify-end gap-2 pt-2"

export const dialogCloseClass =
  "state-layer focus-ring absolute top-3 right-3 inline-flex size-10 cursor-pointer items-center justify-center rounded-full text-on-surface-variant disabled:pointer-events-none [&_svg]:size-5"
