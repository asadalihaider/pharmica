// Closing popovers and dialogs the way people expect: Esc closes, and so does a click outside a
// popover or on a dialog's backdrop (Q-139 owner request, slice 9).
import { type RefObject, useEffect } from "react";

/** Calls `close` when Esc is pressed while `open`. */
export function useEscape(open: boolean, close: () => void) {
  useEffect(() => {
    if (!open) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") close();
    };
    document.addEventListener("keydown", onKey);
    return () => document.removeEventListener("keydown", onKey);
  }, [open, close]);
}

/** Calls `close` on Esc or on a click outside `ref` (the popover and its trigger) while `open`. */
export function usePopoverDismiss(open: boolean, ref: RefObject<HTMLElement | null>, close: () => void) {
  useEscape(open, close);
  useEffect(() => {
    if (!open) return;
    const onClick = (e: MouseEvent) => {
      if (ref.current && !ref.current.contains(e.target as Node)) close();
    };
    document.addEventListener("click", onClick);
    return () => document.removeEventListener("click", onClick);
  }, [open, ref, close]);
}

/** Props for a dialog's backdrop: a click on the backdrop itself (not the dialog) closes it. */
export function backdropClose(close: () => void) {
  return {
    onClick: (e: { target: unknown; currentTarget: unknown }) => {
      if (e.target === e.currentTarget) close();
    },
  };
}
