/*
 * Material 3 menus, shared by DropdownMenu, ContextMenu, Select and the
 * menus of Popover-based pickers (docs/design-system.md, "Menus").
 *
 * Container: surface-container, elevation 2, 16 px corners, 6 px padding
 * all round. Items: 40 px tall with 12 px corners, so the hover / keyboard
 * highlight is a rounded pill inside the menu and never touches its edge;
 * body-medium, error text for a destructive item, 38 % on-surface when
 * disabled. Opens fast on the
 * emphasized decelerate curve from the side it is anchored to.
 */

export const menuMotionClass = [
  "data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=open]:zoom-in-95 data-[state=open]:duration-(--cs-duration-short4) data-[state=open]:ease-emphasized-decelerate",
  "data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=closed]:zoom-out-95 data-[state=closed]:duration-(--cs-duration-short2) data-[state=closed]:ease-emphasized-accelerate",
  "data-[side=bottom]:slide-in-from-top-2 data-[side=left]:slide-in-from-right-2 data-[side=right]:slide-in-from-left-2 data-[side=top]:slide-in-from-bottom-2",
].join(" ")

export const menuContentClass = [
  "z-50 min-w-[7rem] max-w-[min(20rem,calc(100vw-1rem))] overflow-x-hidden overflow-y-auto",
  "rounded-2xl bg-surface-container p-1.5 text-on-surface shadow-elevation-2 outline-none",
  menuMotionClass,
].join(" ")

export const menuItemClass = [
  "state-layer relative flex min-h-10 cursor-pointer items-center gap-3 rounded-xl px-3 type-body-medium text-on-surface outline-none select-none",
  "data-[disabled]:pointer-events-none data-[disabled]:text-on-surface/38",
  "[&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*='size-'])]:size-5 [&_svg:not([class*='text-'])]:text-on-surface-variant",
  "[&_.material-symbols-outlined:not([class*='text-'])]:text-on-surface-variant",
].join(" ")

/* The item with a check / radio indicator at its start. */
export const menuIndicatorItemClass = `${menuItemClass} ps-10`

export const menuIndicatorClass =
  "pointer-events-none absolute start-3 flex size-5 items-center justify-center text-primary"

export const menuDestructiveItemClass =
  "text-error [&_svg:not([class*='text-'])]:text-error [&_.material-symbols-outlined:not([class*='text-'])]:text-error"

export const menuLabelClass = "px-3 py-2 type-label-medium text-on-surface-variant"

export const menuSeparatorClass = "mx-1.5 my-1.5 h-px bg-outline-variant"

export const menuShortcutClass = "ms-auto ps-4 type-label-medium text-on-surface-variant"
