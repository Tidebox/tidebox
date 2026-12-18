/**
 * keydown handler for the content of a modal dialog: keys pressed in it
 * stop at the dialog, so the page's own shortcuts (Delete, arrows, Escape
 * on the selection...) do not act behind it.
 *
 * Escape is let through: reka-ui reads it on `window` in the bubbling
 * phase (DismissableLayer), so stopping it here would keep the dialog
 * from closing. Page handlers that see it first already leave it alone
 * while a dialog is open.
 *
 *   <DialogContent @keydown="keepKeysInDialog">
 */
export function keepKeysInDialog(event: KeyboardEvent): void {
  if (event.key !== "Escape") {
    event.stopPropagation()
  }
}
