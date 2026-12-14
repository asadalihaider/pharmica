// Counter messages (LOC-2; Q-157, Q-158): when the counter refuses an action because of one
// field, that field is marked (aria-invalid, a red border from styles.css), a short message under
// it is linked by aria-describedby, and focus moves to it. The mark stays until the field is
// edited. Error toasts hide by themselves after ERROR_TOAST_MS, or when the field at fault is
// edited (the screens clear them through `clear`).
import { useCallback, useEffect, useId, useRef, useState } from "react";

/** How long an error toast stays up (LOC-2). */
export const ERROR_TOAST_MS = 6_000;

type Fault<K extends string> = { field: K; message: string; n: number };

/** What a marked field takes: its ref, aria-invalid and aria-describedby. */
export type FieldMarks = {
  ref: (el: HTMLElement | null) => void;
  "aria-invalid": true | undefined;
  "aria-describedby": string | undefined;
};

export function useFieldFault<K extends string>() {
  const [fault, setFault] = useState<Fault<K> | null>(null);
  const elements = useRef(new Map<K, HTMLElement>());
  const count = useRef(0);
  const base = useId();

  // Focus moves to the field at fault on every refusal, even the same one again.
  useEffect(() => {
    if (fault !== null) elements.current.get(fault.field)?.focus();
  }, [fault]);

  const refuse = useCallback((field: K, message: string) => {
    count.current += 1;
    setFault({ field, message, n: count.current });
  }, []);

  /** Clears the mark: of `field` only, or any mark when no field is named. */
  const clear = useCallback((field?: K) => {
    setFault((current) => (current !== null && (field === undefined || current.field === field) ? null : current));
  }, []);

  const messageId = (field: K) => `${base}-${field}-error`;

  function marks(field: K): FieldMarks {
    const on = fault?.field === field;
    return {
      ref: (el) => {
        if (el) elements.current.set(field, el);
        else elements.current.delete(field);
      },
      "aria-invalid": on ? true : undefined,
      "aria-describedby": on ? messageId(field) : undefined,
    };
  }

  /** The short message under the field at fault; nothing for other fields. */
  function message(field: K) {
    if (fault?.field !== field) return null;
    return (
      <span id={messageId(field)} className="field-error">
        {fault.message}
      </span>
    );
  }

  return { fault: fault?.field ?? null, refuse, clear, marks, message };
}
