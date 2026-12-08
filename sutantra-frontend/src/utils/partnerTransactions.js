// Shared presentation helpers for the Partner Transactions module.

export const TYPE_LABELS = {
  CONTRIBUTION: "Contribution",
  WITHDRAWAL: "Withdrawal",
  REIMBURSEMENT: "Reimbursement",
};

export const STATUS_LABELS = {
  PENDING: "Pending",
  APPROVED: "Approved",
  REJECTED: "Rejected",
  PARTIALLY_PAID: "Partially paid",
  COMPLETED: "Completed",
  CANCELLED: "Cancelled",
};

export const PAYMENT_METHODS = ["CASH", "BANK", "UPI", "CARD", "OTHER"];

export function typeLabel(value) {
  return TYPE_LABELS[value] || String(value || "").replace(/_/g, " ").toLowerCase();
}

export function statusLabel(value) {
  return STATUS_LABELS[value] || String(value || "").replace(/_/g, " ").toLowerCase();
}

export function statusClass(value) {
  return `ptx-badge ptx-badge-${String(value || "").toLowerCase()}`;
}

export function errorPayload(error) {
  return error?.payload || error?.response?.data || null;
}

export function messageOf(error, fallback) {
  const payload = errorPayload(error);
  const errors = payload?.errors;
  if (errors && typeof errors === "object") {
    const first = Object.values(errors).find((messages) => Array.isArray(messages) && messages.length);
    if (first?.length) return first[0];
  }
  return payload?.message || error?.message || fallback;
}

export function fieldErrorsOf(error, keyMap) {
  const errors = errorPayload(error)?.errors;
  if (!errors || typeof errors !== "object") return {};
  return Object.entries(keyMap).reduce((result, [formKey, keys]) => {
    const key = keys.find((candidate) => errors[candidate]);
    if (key) result[formKey] = errors[key][0] || errors[key];
    return result;
  }, {});
}

export function amountToMinor(value) {
  const parsed = Number.parseFloat(String(value ?? "").replace(/,/g, ""));
  return Number.isFinite(parsed) && parsed > 0 ? Math.round(parsed * 100) : 0;
}
