import { useEffect, useState } from "react";
import { formatDateInput, parseIndianDate } from "../utils/indianFormat";

/**
 * Text-based date control that displays DD/MM/YYYY while keeping the existing
 * YYYY-MM-DD string in application state, so every API contract is unchanged.
 * min/max are YYYY-MM-DD values, matching the native inputs this replaces.
 */
export default function IndianDateInput({ value, onChange, min, max, ...rest }) {
  const [text, setText] = useState(() => formatDateInput(value));

  useEffect(() => {
    setText(formatDateInput(value));
  }, [value]);

  function commit(next) {
    const iso = parseIndianDate(next);
    if (!iso) return;
    if (min && iso < min) return;
    if (max && iso > max) return;
    onChange(iso);
  }

  return (
    <input
      {...rest}
      type="text"
      inputMode="numeric"
      autoComplete="off"
      placeholder="DD/MM/YYYY"
      maxLength={10}
      value={text}
      onChange={(event) => {
        const next = event.target.value;
        setText(next);
        commit(next);
      }}
      onBlur={() => setText(formatDateInput(value))}
    />
  );
}
