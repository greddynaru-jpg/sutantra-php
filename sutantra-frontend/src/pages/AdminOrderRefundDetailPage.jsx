import { useCallback, useEffect, useMemo, useState } from "react";
import { Link, useLocation, useParams } from "react-router-dom";
import AdminLayout from "../components/AdminLayout";
import IndianDateInput from "../components/IndianDateInput";
import { useAuth } from "../contexts/AuthContext";
import { formatCurrency, formatDate, todayIso } from "../utils/indianFormat";
import {
  cancelOrderRefund,
  completeOrderRefund,
  createOrderRefund,
  getOrderRefundOrder,
} from "../services/api";
import "../styles/finance.css";
import "../styles/order-refunds.css";

const REFUND_METHODS = [
  { value: "ORIGINAL_PAYMENT_METHOD", label: "Original Payment Method" },
  { value: "BANK_TRANSFER", label: "Bank Transfer" },
  { value: "CASH", label: "Cash" },
];

const REASONS = [
  { value: "ORDER_CANCELLED", label: "Order Cancelled" },
  { value: "CUSTOMER_REQUEST", label: "Customer Request" },
  { value: "PRODUCT_UNAVAILABLE", label: "Product Unavailable" },
  { value: "OTHER", label: "Other" },
];

const FIELD_ERROR_KEYS = {
  paymentId: ["payment_id", "paymentId"],
  refundDate: ["refund_date", "refundDate"],
  amount: ["amount"],
  refundMethod: ["refund_method", "refundMethod"],
  reference: ["reference"],
  reason: ["reason"],
  notes: ["notes"],
};

function emptyRefundForm(paymentId = "") {
  return {
    paymentId,
    refundDate: todayIso(),
    amount: "",
    refundMethod: "ORIGINAL_PAYMENT_METHOD",
    reference: "",
    reason: "",
    notes: "",
  };
}

function newSubmissionToken() {
  if (typeof crypto !== "undefined" && typeof crypto.randomUUID === "function") {
    return crypto.randomUUID();
  }
  return `${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

function errorPayload(error) {
  return error?.payload || error?.response?.data || null;
}

function messageOf(error, fallback) {
  const payload = errorPayload(error);
  const errors = payload?.errors;
  if (errors && typeof errors === "object") {
    const first = Object.values(errors).find((messages) => Array.isArray(messages) && messages.length);
    if (first?.length) return first[0];
  }
  return payload?.message || error?.message || fallback;
}

function fieldErrorsOf(error) {
  const errors = errorPayload(error)?.errors;
  if (!errors || typeof errors !== "object") return {};
  return Object.entries(FIELD_ERROR_KEYS).reduce((result, [formKey, keys]) => {
    const key = keys.find((candidate) => errors[candidate]);
    if (key) result[formKey] = errors[key][0] || errors[key];
    return result;
  }, {});
}

function moneyToMinor(value) {
  const parsed = Number.parseFloat(String(value ?? "").replace(/,/g, ""));
  return Number.isFinite(parsed) && parsed > 0 ? Math.round(parsed * 100) : 0;
}

function minorToAmount(minor) {
  return Math.max(0, minor) / 100;
}

function enumLabel(value, options) {
  const found = options.find((option) => option.value === value);
  if (found) return found.label;
  return String(value || "")
    .replace(/_/g, " ")
    .toLowerCase()
    .replace(/\b\w/g, (letter) => letter.toUpperCase());
}

function statusClass(status) {
  return `or-badge or-badge-${String(status || "").toLowerCase()}`;
}

function CheckCircleIcon() {
  return (
    <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      <circle cx="12" cy="12" r="9" />
      <path d="m8.5 12.3 2.3 2.2 4.7-4.9" />
    </svg>
  );
}

function XCircleIcon() {
  return (
    <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      <circle cx="12" cy="12" r="9" />
      <path d="m9 9 6 6M15 9l-6 6" />
    </svg>
  );
}

function ReceiptIcon() {
  return (
    <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      <path d="M5 3v18l3-2 4 2 4-2 3 2V3l-3 2-4-2-4 2-3-2Z" />
      <path d="M9 8h6M9 12h6M9 16h4" />
    </svg>
  );
}

export default function AdminOrderRefundDetailPage() {
  const { orderId } = useParams();
  const location = useLocation();
  const { user } = useAuth();
  const isSuperAdmin = user?.role === "SUPER_ADMIN";

  const backTo = useMemo(() => {
    const from = location.state?.fromSearch;
    if (typeof from === "string" && from !== "") return `/admin/order-refunds${from}`;
    return "/admin/order-refunds";
  }, [location.state]);

  const [order, setOrder] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [errorDetail, setErrorDetail] = useState("");
  const [notice, setNotice] = useState("");
  const [form, setForm] = useState(() => emptyRefundForm());
  const [formOpen, setFormOpen] = useState(false);
  const [fieldErrors, setFieldErrors] = useState({});
  const [formDirty, setFormDirty] = useState(false);
  const [saving, setSaving] = useState(false);
  const [actingId, setActingId] = useState(null);
  const [submissionToken, setSubmissionToken] = useState(newSubmissionToken);

  const loadOrder = useCallback(async (quiet = false) => {
    if (!orderId) return;
    if (!quiet) setLoading(true);
    setError("");
    setErrorDetail("");
    try {
      const response = await getOrderRefundOrder(orderId);
      setOrder(response?.data || null);
    } catch (loadError) {
      setOrder(null);
      setError("Could not load the selected order.");
      setErrorDetail(messageOf(loadError, "Please go back and try again."));
    } finally {
      if (!quiet) setLoading(false);
    }
  }, [orderId]);

  useEffect(() => {
    loadOrder();
  }, [loadOrder]);

  useEffect(() => {
    const shouldExpand = location.state?.expandForm === true;
    setFormOpen(shouldExpand);
    if (!shouldExpand) {
      setForm(emptyRefundForm());
      setFieldErrors({});
      setFormDirty(false);
      setSubmissionToken(newSubmissionToken());
    }
  }, [orderId, location.state]);

  const payments = useMemo(
    () => (Array.isArray(order?.payments) ? order.payments : []),
    [order]
  );
  const refunds = useMemo(
    () => (Array.isArray(order?.refunds) ? order.refunds : []),
    [order]
  );

  useEffect(() => {
    if (!order) return;
    setForm((current) => {
      if (current.paymentId) return current;
      const firstEligible = payments.find((payment) => moneyToMinor(payment.availableForRefund) > 0) || payments[0];
      return { ...current, paymentId: firstEligible ? String(firstEligible.id) : "" };
    });
  }, [order, payments]);

  const selectedPayment = useMemo(
    () => payments.find((payment) => String(payment.id) === String(form.paymentId)) || null,
    [payments, form.paymentId]
  );

  const amountMinor = moneyToMinor(form.amount);
  const orderAvailableMinor = moneyToMinor(order?.availableForRefund);
  const paymentAvailableMinor = moneyToMinor(selectedPayment?.availableForRefund);
  const availableMinor = Math.min(orderAvailableMinor, paymentAvailableMinor);

  function updateForm(key, value) {
    setForm((current) => ({ ...current, [key]: value }));
    setFormDirty(true);
    if (fieldErrors[key]) {
      setFieldErrors((current) => ({ ...current, [key]: undefined }));
    }
  }

  function confirmLeave(event) {
    if (formDirty && !window.confirm("Discard unsaved refund details?")) {
      event.preventDefault();
    }
  }

  function toggleForm() {
    if (formOpen) {
      if (formDirty && !window.confirm("Discard unsaved refund details?")) return;
      setFormOpen(false);
      setForm(emptyRefundForm());
      setFieldErrors({});
      setFormDirty(false);
      setSubmissionToken(newSubmissionToken());
      return;
    }
    setFormOpen(true);
  }

  function validateRefund() {
    const errors = {};
    if (!form.paymentId || !selectedPayment) errors.paymentId = "Select a successful payment to refund.";
    if (!form.refundDate) errors.refundDate = "Refund date is required.";
    if (!String(form.amount).trim() || amountMinor <= 0) {
      errors.amount = "Refund amount must be greater than zero.";
    } else if (amountMinor > availableMinor) {
      errors.amount = `Refund amount cannot exceed ${formatCurrency(minorToAmount(availableMinor))}.`;
    }
    if (!form.refundMethod) errors.refundMethod = "Refund method is required.";
    if (form.refundMethod === "BANK_TRANSFER" && !form.reference.trim()) {
      errors.reference = "A reference is required for a bank transfer refund.";
    }
    if (!form.reason) errors.reason = "Refund reason is required.";
    if (form.reference.length > 100) errors.reference = "Reference must be 100 characters or fewer.";
    if (form.notes.length > 2000) errors.notes = "Remarks must be 2000 characters or fewer.";
    return errors;
  }

  async function submitRefund(event) {
    event.preventDefault();
    const errors = validateRefund();
    setFieldErrors(errors);
    if (Object.keys(errors).length || !order) return;

    setSaving(true);
    setError("");
    setErrorDetail("");
    setNotice("");

    try {
      await createOrderRefund({
        order_id: Number(order.id),
        payment_id: Number(form.paymentId),
        refund_date: form.refundDate,
        amount: String(minorToAmount(amountMinor)),
        refund_method: form.refundMethod,
        reference: form.reference.trim() || null,
        reason: form.reason,
        notes: form.notes.trim() || null,
        submission_token: submissionToken,
      });

      setNotice("Refund recorded successfully.");
      setFormOpen(false);
      setFieldErrors({});
      setSubmissionToken(newSubmissionToken());
      setForm(emptyRefundForm());
      setFormDirty(false);
      await loadOrder(true);
    } catch (saveError) {
      setError("Refund could not be recorded. Please try again.");
      const specific = messageOf(saveError, "");
      if (specific) setErrorDetail(specific);
      setFieldErrors(fieldErrorsOf(saveError));
    } finally {
      setSaving(false);
    }
  }

  async function handleRefundAction(refund, action) {
    const isComplete = action === "complete";
    const label = isComplete ? "Complete Refund" : "Cancel Refund";
    if (!window.confirm(`${label} ${refund.refundNumber || ""}?`)) return;

    let reason = "";
    if (!isComplete) {
      reason = window.prompt(`Reason for cancelling refund ${refund.refundNumber}?`) || "";
      if (!reason.trim()) return;
    }

    setActingId(refund.id);
    setError("");
    setErrorDetail("");
    setNotice("");

    try {
      if (isComplete) await completeOrderRefund(refund.id);
      else await cancelOrderRefund(refund.id, reason.trim());
      setNotice(isComplete ? "Refund completed successfully." : "Refund cancelled successfully.");
      await loadOrder(true);
    } catch (actionError) {
      setError(`Refund could not be ${isComplete ? "completed" : "cancelled"}. Please try again.`);
      const specific = messageOf(actionError, "");
      if (specific) setErrorDetail(specific);
    } finally {
      setActingId(null);
    }
  }

  return (
    <AdminLayout
      title="Record Refund"
      subtitle="Record a refund for the selected cancelled order."
    >
      <div className="or-page or-detail-page">
        <div className="or-detail-topbar">
          <Link className="button button-outline" to={backTo} onClick={confirmLeave}>Back to Order Refunds</Link>
        </div>

        {error ? (
          <div className="notice error" role="alert">
            <strong>{error}</strong>
            {errorDetail ? <div style={{ marginTop: 4, fontWeight: 400 }}>{errorDetail}</div> : null}
          </div>
        ) : null}

        {notice ? (
          <div className="notice success" role="status">{notice}</div>
        ) : null}

        {loading ? (
          <section className="admin-panel"><p className="fin-muted">Loading order details…</p></section>
        ) : !order ? (
          <section className="admin-panel"><p className="fin-muted">Order details are not available.</p></section>
        ) : (
          <>
            <section className="admin-panel or-panel or-record-panel">
              <div className="admin-section-head or-section-head">
                <div>
                  <h2>Record Refund</h2>
                  <p className="admin-head-note">Prepare a refund for this cancelled order.</p>
                </div>
                <button
                  type="button"
                  className="or-btn or-btn-primary or-record-trigger"
                  onClick={toggleForm}
                  aria-expanded={formOpen}
                  aria-label={formOpen ? "Collapse Record Refund form" : "Expand Record Refund form"}
                  title={formOpen ? "Collapse Refund Form" : "Record Refund"}
                >
                  <ReceiptIcon />
                  <span>{formOpen ? "Collapse Refund Form" : "Record Refund"}</span>
                </button>
              </div>

              {formOpen ? (
                <form className="admin-form fin-form or-record-form" onSubmit={submitRefund} noValidate>
                  <div className="admin-form-grid">
                <label className="admin-label">Order Number
                  <input type="text" readOnly value={order.orderNumber || "—"} />
                </label>
                <label className="admin-label">Customer
                  <input type="text" readOnly value={order.customerName || "—"} />
                </label>
                <label className="admin-label">Order Amount
                  <input type="text" readOnly value={formatCurrency(order.orderPrice)} />
                </label>
                <label className="admin-label">Eligible Paid Amount
                  <input type="text" readOnly value={formatCurrency(order.eligiblePaidAmount)} />
                </label>
                <label className="admin-label">Remaining Refundable
                  <input type="text" readOnly value={formatCurrency(order.remainingRefundable)} />
                </label>

                {payments.length > 1 ? (
                  <label className="admin-label admin-span-2">Successful Payment
                    <select
                      value={form.paymentId}
                      onChange={(event) => { updateForm("paymentId", event.target.value); setFieldErrors((current) => ({ ...current, amount: undefined })); }}
                      aria-invalid={Boolean(fieldErrors.paymentId)}
                    >
                      <option value="">Select a payment</option>
                      {payments.map((payment) => (
                        <option key={payment.id} value={payment.id}>
                          {payment.paymentNumber || `Payment ${payment.id}`} · {formatCurrency(payment.availableForRefund)} available
                        </option>
                      ))}
                    </select>
                    {fieldErrors.paymentId ? <span className="admin-field-error">{fieldErrors.paymentId}</span> : null}
                  </label>
                ) : null}

                <label className="admin-label">Refund Amount
                  <input
                    type="text"
                    inputMode="decimal"
                    pattern="^\d{1,12}(\.\d{1,2})?$"
                    required
                    value={form.amount}
                    onChange={(event) => updateForm("amount", event.target.value)}
                    placeholder="0.00"
                    aria-invalid={Boolean(fieldErrors.amount)}
                  />
                  {fieldErrors.amount ? <span className="admin-field-error">{fieldErrors.amount}</span> : null}
                </label>

                <label className="admin-label">Refund Date
                  <IndianDateInput
                    required
                    value={form.refundDate}
                    onChange={(value) => updateForm("refundDate", value)}
                    aria-invalid={Boolean(fieldErrors.refundDate)}
                  />
                  {fieldErrors.refundDate ? <span className="admin-field-error">{fieldErrors.refundDate}</span> : null}
                </label>

                <label className="admin-label">Refund Method
                  <select
                    required
                    value={form.refundMethod}
                    onChange={(event) => updateForm("refundMethod", event.target.value)}
                    aria-invalid={Boolean(fieldErrors.refundMethod)}
                  >
                    {REFUND_METHODS.map((method) => (
                      <option key={method.value} value={method.value}>{method.label}</option>
                    ))}
                  </select>
                  {fieldErrors.refundMethod ? <span className="admin-field-error">{fieldErrors.refundMethod}</span> : null}
                </label>

                <label className="admin-label">Refund Reason
                  <select
                    required
                    value={form.reason}
                    onChange={(event) => updateForm("reason", event.target.value)}
                    aria-invalid={Boolean(fieldErrors.reason)}
                  >
                    <option value="">Select a reason</option>
                    {REASONS.map((reason) => (
                      <option key={reason.value} value={reason.value}>{reason.label}</option>
                    ))}
                  </select>
                  {fieldErrors.reason ? <span className="admin-field-error">{fieldErrors.reason}</span> : null}
                </label>

                <label className="admin-label">Transaction Reference{form.refundMethod === "BANK_TRANSFER" ? " *" : ""}
                  <input
                    type="text"
                    maxLength={100}
                    value={form.reference}
                    onChange={(event) => updateForm("reference", event.target.value)}
                    placeholder={form.refundMethod === "BANK_TRANSFER" ? "Bank reference" : "Optional"}
                    aria-invalid={Boolean(fieldErrors.reference)}
                  />
                  {fieldErrors.reference ? <span className="admin-field-error">{fieldErrors.reference}</span> : null}
                </label>

                <label className="admin-label admin-span-2">Remarks
                  <textarea
                    maxLength={2000}
                    rows={3}
                    value={form.notes}
                    onChange={(event) => updateForm("notes", event.target.value)}
                    aria-invalid={Boolean(fieldErrors.notes)}
                  />
                  {fieldErrors.notes ? <span className="admin-field-error">{fieldErrors.notes}</span> : null}
                </label>
              </div>

              <div className="fin-form-actions">
                <button className="button button-primary" type="submit" disabled={saving || orderAvailableMinor <= 0}>
                  {saving ? "Saving…" : "Save Refund"}
                </button>
                <Link className="button button-outline" to={backTo} onClick={confirmLeave}>Cancel</Link>
              </div>
                  {orderAvailableMinor <= 0 ? (
                    <p className="fin-muted" style={{ marginTop: 10 }}>No refundable balance remaining for this order.</p>
                  ) : null}
                </form>
              ) : null}
            </section>

            <section className="admin-panel or-panel">
              <div className="admin-section-head or-section-head">
                <div>
                  <h2>Refund History</h2>
                  <p className="admin-head-note">All refund transactions for this order.</p>
                </div>
              </div>

              {refunds.length ? (
                <div className="or-table-wrap">
                  <table className="admin-table or-table or-history-table">
                    <thead>
                      <tr>
                        <th>Refund Number</th>
                        <th>Refund Date</th>
                        <th className="or-th-right">Refund Amount</th>
                        <th>Refund Method</th>
                        <th>Reference Number</th>
                        <th>Refund Status</th>
                        <th>Recorded By</th>
                        {isSuperAdmin ? <th className="or-th-center">Actions</th> : null}
                      </tr>
                    </thead>
                    <tbody>
                      {refunds.map((refund) => (
                        <tr key={refund.id}>
                          <td className="or-strong">{refund.refundNumber || "—"}</td>
                          <td>{formatDate(refund.refundDate) || "—"}</td>
                          <td className="or-td-right or-amount">{formatCurrency(refund.amount)}</td>
                          <td>{refund.refundMethodLabel || enumLabel(refund.refundMethod, REFUND_METHODS)}</td>
                          <td className="or-cell-truncate">{refund.reference || "—"}</td>
                          <td><span className={statusClass(refund.status)}>{refund.status}</span></td>
                          <td>{refund.recordedBy || refund.createdBy || "—"}</td>
                          {isSuperAdmin ? (
                            <td className="or-td-center">
                              <div className="or-row-actions or-row-actions-center">
                                {refund.canComplete ? (
                                  <button
                                    type="button"
                                    className="or-icon-btn or-icon-complete"
                                    title="Complete Refund"
                                    aria-label={`Complete Refund ${refund.refundNumber || ""}`}
                                    disabled={actingId === refund.id}
                                    onClick={() => handleRefundAction(refund, "complete")}
                                  >
                                    <CheckCircleIcon />
                                  </button>
                                ) : null}
                                {refund.canCancel ? (
                                  <button
                                    type="button"
                                    className="or-icon-btn or-icon-cancel"
                                    title="Cancel Refund"
                                    aria-label={`Cancel Refund ${refund.refundNumber || ""}`}
                                    disabled={actingId === refund.id}
                                    onClick={() => handleRefundAction(refund, "cancel")}
                                  >
                                    <XCircleIcon />
                                  </button>
                                ) : null}
                                {!refund.canComplete && !refund.canCancel ? <span className="or-muted">—</span> : null}
                              </div>
                            </td>
                          ) : null}
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              ) : (
                <p className="or-empty-inline">No refund history available.</p>
              )}
            </section>
          </>
        )}
      </div>
    </AdminLayout>
  );
}
