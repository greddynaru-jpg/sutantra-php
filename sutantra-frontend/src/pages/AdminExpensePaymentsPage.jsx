import { useCallback, useEffect, useRef, useState } from "react";
import { Link, useSearchParams } from "react-router-dom";
import { roleHome, useAuth } from "../contexts/AuthContext";
import AdminLayout from "../components/AdminLayout";
import IndianDateInput from "../components/IndianDateInput";
import { formatCurrency, formatDate, todayIso } from "../utils/indianFormat";
import {
  createExpensePayment,
  getExpensePaymentExpense,
  getExpensePayments,
  getFinanceAccounts,
  getFinancePartners,
  reverseExpensePayment,
} from "../services/api";
import "../styles/expense-payments.css";

const EMPTY_SUMMARY = {
  totalApprovedExpenses: 0,
  totalPaid: "0.00",
  totalOutstanding: "0.00",
  unpaidExpenses: 0,
  partiallyPaidExpenses: 0,
};

const PAYMENT_METHODS = ["CASH", "BANK", "UPI", "CARD", "OTHER"];

const ICONS = {
  expenses: (
    <>
      <path d="M7 3h10a2 2 0 0 1 2 2v16H5V5a2 2 0 0 1 2-2Z" />
      <path d="M9 8h6M9 12h6M9 16h4" />
    </>
  ),
  paid: (
    <>
      <circle cx="12" cy="12" r="9" />
      <path d="m9 12 2 2 4-4" />
    </>
  ),
  outstanding: (
    <>
      <path d="M4 7h13a3 3 0 0 1 0 6H7a3 3 0 0 0 0 6h13" />
      <path d="M17 4v3M17 17v3" />
    </>
  ),
  unpaid: (
    <>
      <circle cx="12" cy="12" r="9" />
      <path d="M12 8v4M12 16h.01" />
    </>
  ),
  partial: (
    <>
      <path d="M12 3a9 9 0 1 0 9 9h-9V3Z" />
      <path d="M15 3.5A9 9 0 0 1 20.5 9H15V3.5Z" />
    </>
  ),
  search: (
    <>
      <circle cx="11" cy="11" r="7" />
      <path d="m20 20-3.5-3.5" />
    </>
  ),
  calendar: (
    <>
      <rect x="3" y="5" width="18" height="16" rx="2" />
      <path d="M8 3v4M16 3v4M3 10h18" />
    </>
  ),
  filter: <path d="M4 5h16M7 12h10M10 19h4" />,
  refresh: (
    <>
      <path d="M20 7v5h-5" />
      <path d="M19 12a7 7 0 1 0-1.5 5" />
    </>
  ),
  eye: (
    <>
      <path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6-10-6-10-6Z" />
      <circle cx="12" cy="12" r="2.5" />
    </>
  ),
  close: <path d="M6 6l12 12M18 6 6 18" />,
  left: <path d="m15 18-6-6 6-6" />,
  right: <path d="m9 18 6-6-6-6" />,
  card: (
    <>
      <rect x="2" y="5" width="20" height="14" rx="2" />
      <path d="M2 10h20M6 15h4" />
    </>
  ),
  history: (
    <>
      <path d="M3 12a9 9 0 1 0 3-6.7L3 8" />
      <path d="M3 3v5h5M12 7v5l3 2" />
    </>
  ),
};

const CARD_TONES = {
  green: { tile: "ep-tile-green", accent: "ep-accent-green" },
  paid: { tile: "ep-tile-paid", accent: "ep-accent-paid" },
  outstanding: { tile: "ep-tile-outstanding", accent: "ep-accent-outstanding" },
  unpaid: { tile: "ep-tile-unpaid", accent: "ep-accent-unpaid" },
  partial: { tile: "ep-tile-partial", accent: "ep-accent-partial" },
};

function Icon({ name, className = "ep-icon" }) {
  return (
    <svg
      className={className}
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.7"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      {ICONS[name] ?? null}
    </svg>
  );
}

function emptyFilters() {
  return {
    search: "",
    from: "",
    to: "",
    expenseType: "",
    partnerId: "",
    paymentStatus: "",
  };
}

function emptyPaymentForm() {
  return {
    paymentDate: todayIso(),
    amount: "",
    paymentMethod: "UPI",
    transactionReference: "",
    paidBy: "PARTNER",
    partnerId: "",
    accountId: "",
    notes: "",
  };
}

// Hidden per-form token. It is never rendered; the backend mixes it into the
// generated idempotency key so retries replay but new identical payments do not.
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

const FIELD_ERROR_KEYS = {
  paymentDate: ["payment_date", "paymentDate"],
  amount: ["amount"],
  paymentMethod: ["payment_method", "paymentMethod"],
  transactionReference: ["transaction_reference", "transactionReference"],
  paidBy: ["paid_by", "paidBy"],
  partnerId: ["partner_id", "partnerId"],
  accountId: ["account_id", "accountId"],
  notes: ["notes"],
};

function fieldErrorsOf(error) {
  const errors = errorPayload(error)?.errors;
  if (!errors || typeof errors !== "object") return {};

  return Object.entries(FIELD_ERROR_KEYS).reduce((result, [formKey, keys]) => {
    const key = keys.find((candidate) => errors[candidate]);
    if (key) result[formKey] = errors[key][0] || errors[key];
    return result;
  }, {});
}

function statusClass(status) {
  if (status === "PAID") return "ep-badge ep-badge-paid";
  if (status === "PARTIAL") return "ep-badge ep-badge-partial";
  return "ep-badge ep-badge-unpaid";
}

function statusDotClass(status) {
  if (status === "PAID") return "ep-badge-dot ep-dot-paid";
  if (status === "PARTIAL") return "ep-badge-dot ep-dot-partial";
  return "ep-badge-dot ep-dot-unpaid";
}

function miniBadgeClass(value) {
  if (value === "APPROVED" || value === "POSTED") {
    return "ep-mini-badge ep-mini-positive";
  }
  if (value === "REJECTED" || value === "FAILED" || value === "REVERSED") {
    return "ep-mini-badge ep-mini-negative";
  }
  return "ep-mini-badge ep-mini-neutral";
}

export default function AdminExpensePaymentsPage() {
  const [filters, setFilters] = useState(emptyFilters);
  const [searchInput, setSearchInput] = useState("");
  const [page, setPage] = useState(1);
  const [rows, setRows] = useState([]);
  const [summary, setSummary] = useState(EMPTY_SUMMARY);
  const [meta, setMeta] = useState({ currentPage: 1, lastPage: 1, total: 0 });
  const [partners, setPartners] = useState([]);
  const [accounts, setAccounts] = useState([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [selected, setSelected] = useState(null);
  const [form, setForm] = useState(emptyPaymentForm);
  const [saving, setSaving] = useState(false);
  const [submissionToken, setSubmissionToken] = useState(newSubmissionToken);
  const [showPaymentForm, setShowPaymentForm] = useState(false);
  const [fieldErrors, setFieldErrors] = useState({});
  const [errorDetail, setErrorDetail] = useState("");
  const [successDetail, setSuccessDetail] = useState(null);
  const { user } = useAuth();
  const dashboardPath = user ? roleHome(user.role) : "/admin";
  const [searchParams, setSearchParams] = useSearchParams();
  const recordId = searchParams.get("record");
  const formMode = searchParams.get("form");
  // Ignore responses from older filter requests so a slow request cannot
  // overwrite newer results when filters change in quick succession.
  const requestIdRef = useRef(0);

  function paymentFormFor(expense) {
    // The partner shown for a PARTNER payment is always the original expense
    // partner (expenses.partner_id), never the authenticated user or the user
    // who recorded the expense.
    const partnerId = expense?.partnerId ? String(expense.partnerId) : "";
    return {
      ...emptyPaymentForm(),
      // Only the payer valid for this expense's submitter is offered.
      paidBy: expense?.isPartnerSubmitted ? "PARTNER" : "BUSINESS",
      partnerId,
    };
  }

  useEffect(() => {
    let active = true;
    Promise.all([
      getFinancePartners({ per_page: 100, status: "ACTIVE" }),
      getFinanceAccounts({ per_page: 100 }),
    ])
      .then(([partnerResponse, accountResponse]) => {
        if (!active) return;
        setPartners(Array.isArray(partnerResponse?.data) ? partnerResponse.data : []);
        setAccounts(Array.isArray(accountResponse?.data) ? accountResponse.data : []);
      })
      .catch(() => {
        // Lookups are optional; the payment form still shows validation errors.
      });

    return () => {
      active = false;
    };
  }, []);

  const load = useCallback(async () => {
    const requestId = ++requestIdRef.current;
    setLoading(true);
    setError("");

    // The API validates snake_case query keys. The form keeps camelCase state,
    // so map here instead of sending keys Laravel silently ignores.
    const params = {
      search: filters.search,
      from: filters.from,
      to: filters.to,
      expense_type: filters.expenseType,
      partner_id: filters.partnerId,
      payment_status: filters.paymentStatus,
      page,
      per_page: 20,
    };
    Object.keys(params).forEach((key) => {
      if (params[key] === "" || params[key] === null || params[key] === undefined) {
        delete params[key];
      }
    });

    try {
      const response = await getExpensePayments(params);
      if (requestId !== requestIdRef.current) return;
      setRows(Array.isArray(response?.data) ? response.data : []);
      setSummary(response?.summary || EMPTY_SUMMARY);
      setMeta(response?.meta || { currentPage: 1, lastPage: 1, total: 0 });
    } catch (loadError) {
      if (requestId !== requestIdRef.current) return;
      setError(messageOf(loadError, "Could not load expense payments."));
    } finally {
      if (requestId === requestIdRef.current) setLoading(false);
    }
  }, [filters, page]);

  useEffect(() => {
    load();
  }, [load]);

  // Debounce only the text search to avoid a request per keystroke while
  // keeping dropdown/date filters immediate.
  useEffect(() => {
    const nextSearch = searchInput.trim();
    if (nextSearch === filters.search) return undefined;

    const timer = window.setTimeout(() => {
      setFilters((current) => (current.search === nextSearch ? current : { ...current, search: nextSearch }));
      setPage(1);
    }, 350);

    return () => window.clearTimeout(timer);
  }, [searchInput, filters.search]);

  function updateFilter(key, value) {
    setFilters((current) => ({ ...current, [key]: value }));
    setPage(1);
  }

  function resetFilters() {
    setSearchInput("");
    setFilters(emptyFilters());
    setPage(1);
  }

  async function openExpense(expenseId, expandForm = false) {
    setError("");
    setNotice("");
    setSelected({ id: expenseId, loading: true });
    setForm(emptyPaymentForm());
    setSubmissionToken(newSubmissionToken());
    setShowPaymentForm(expandForm);
    setFieldErrors({});

    try {
      const response = await getExpensePaymentExpense(expenseId);
      setSelected({ ...response.data, loading: false });
      setForm(paymentFormFor(response.data));
    } catch (openError) {
      setSelected(null);
      setError(messageOf(openError, "Could not open this expense."));
    }
  }

  useEffect(() => {
    if (recordId) {
      openExpense(recordId, formMode === "open");
    } else {
      setSelected(null);
      setShowPaymentForm(false);
    }
  }, [recordId]);

  useEffect(() => {
    if (recordId) setShowPaymentForm(formMode === "open");
  }, [formMode, recordId]);

  // The Record Payment view is rendered by this same route when ?record=<id>
  // is present. Reset the document scroll after that navigation so the
  // heading and the start of the payment form are visible instead of keeping
  // the Approved Expenses list's scroll offset. Only runs while the record
  // view is active, including when switching between different expenses.
  useEffect(() => {
    if (!recordId) return;
    window.scrollTo(0, 0);
  }, [recordId]);

  async function submitPayment(event) {
    event.preventDefault();
    if (!selected?.id) return;

    setSaving(true);
    setError("");
    setErrorDetail("");
    setNotice("");
    setSuccessDetail(null);
    setFieldErrors({});

    const submitted = {
      amount: form.amount,
      paymentDate: form.paymentDate,
      reference: form.transactionReference,
    };

    try {
      const payload = {
        expense_id: selected.id,
        payment_date: form.paymentDate,
        amount: form.amount,
        payment_method: form.paymentMethod,
        transaction_reference: form.transactionReference || null,
        paid_by: form.paidBy,
        notes: form.notes || null,
        submission_token: submissionToken,
      };

      if (form.paidBy === "PARTNER") {
        payload.partner_id = Number(form.partnerId) || null;
      } else {
        payload.account_id = Number(form.accountId) || null;
      }

      const response = await createExpensePayment(payload);

      setNotice(
        response?.replayed
          ? "Duplicate submission ignored; showing the existing payment."
          : "Payment recorded successfully."
      );
      const recorded = response?.data || {};
      setSuccessDetail({
        amount: recorded.amount || submitted.amount,
        paymentDate: recorded.paymentDate || submitted.paymentDate,
        paymentNumber: recorded.paymentNumber,
        reference: recorded.transactionReference || recorded.financeTransactionNumber || submitted.reference,
      });
      setForm(paymentFormFor(selected));
      setSubmissionToken(newSubmissionToken());
      setShowPaymentForm(false);
      setSearchParams({ record: String(selected.id) }, { replace: true });

      try {
        const detail = await getExpensePaymentExpense(selected.id);
        setSelected({ ...detail.data, loading: false });
        await load();
      } catch (refreshError) {
        setError("Payment recorded, but the latest details could not be refreshed.");
        setErrorDetail(messageOf(refreshError, "Please refresh the page."));
      }
    } catch (saveError) {
      setError("Payment could not be recorded. Please try again.");
      const specific = messageOf(saveError, "");
      if (specific) setErrorDetail(specific);
      setFieldErrors(fieldErrorsOf(saveError));
    } finally {
      setSaving(false);
    }
  }

  function cancelPaymentForm() {
    setShowPaymentForm(false);
    setForm(paymentFormFor(selected));
    setSubmissionToken(newSubmissionToken());
    setFieldErrors({});
    if (selected?.id) {
      setSearchParams({ record: String(selected.id) }, { replace: true });
    }
  }

  async function reversePayment(payment) {
    const reason = window.prompt("Reason for reversing this payment?");
    if (!reason || !reason.trim()) return;

    setError("");
    setNotice("");

    try {
      await reverseExpensePayment(payment.id, reason.trim());
      setNotice("Payment reversed and the reversal was posted.");
      const detail = await getExpensePaymentExpense(selected.id);
      setSelected({ ...detail.data, loading: false });
      await load();
    } catch (reverseError) {
      setError(messageOf(reverseError, "Could not reverse this payment."));
    }
  }

  function renderPaymentForm({ compact = false } = {}) {
    if (compact) {
      return (
        <section className="ep-panel">
          <div className="ep-panel-head">
            <h3 className="ep-section-title">Add Record Payment</h3>
            <button
              type="button"
              onClick={cancelPaymentForm}
              className="ep-btn ep-btn-secondary ep-btn-small"
            >
              Cancel
            </button>
          </div>
        <form onSubmit={submitPayment} className="ep-form-grid ep-section-body">
          <Field label="Payment date" error={fieldErrors.paymentDate}>
            <IndianDateInput
              className="ep-input"
              value={form.paymentDate}
              onChange={(value) => setForm({ ...form, paymentDate: value })}
            />
          </Field>
          <Field label="Amount" error={fieldErrors.amount}>
            <input
              className="ep-input"
              value={form.amount}
              onChange={(event) => setForm({ ...form, amount: event.target.value })}
              placeholder="0.00"
              inputMode="decimal"
              required
            />
          </Field>
          <Field label="Payment method" error={fieldErrors.paymentMethod}>
            <select
              className="ep-input"
              value={form.paymentMethod}
              onChange={(event) => setForm({ ...form, paymentMethod: event.target.value })}
            >
              {PAYMENT_METHODS.map((method) => (
                <option key={method} value={method}>{method}</option>
              ))}
            </select>
          </Field>
          <Field label="Transaction reference" error={fieldErrors.transactionReference}>
            <input
              className="ep-input"
              value={form.transactionReference}
              onChange={(event) => setForm({ ...form, transactionReference: event.target.value })}
              maxLength={100}
            />
          </Field>
          <Field label="Paid by" error={fieldErrors.paidBy}>
            <select
              className="ep-input"
              value={form.paidBy}
              onChange={(event) => {
                const paidBy = event.target.value;
                setForm({
                  ...form,
                  paidBy,
                  // Re-fetch the original expense partner when switching back
                  // to PARTNER; clear it completely for BUSINESS.
                  partnerId: paidBy === "PARTNER" && selected?.partnerId
                    ? String(selected.partnerId)
                    : "",
                  accountId: "",
                });
              }}
            >
              {selected?.isPartnerSubmitted ? (
                <option value="PARTNER">PARTNER</option>
              ) : (
                <option value="BUSINESS">BUSINESS</option>
              )}
            </select>
          </Field>
          {form.paidBy === "PARTNER" ? (
            <Field label="Partner Name" error={fieldErrors.partnerId}>
              <input
                className="ep-input"
                value={selected?.partnerName || ""}
                readOnly
                aria-readonly="true"
                placeholder="Partner not available"
              />
              {!selected?.partnerId ? (
                <p className="ep-muted">This expense has no partner. Partner payment is unavailable.</p>
              ) : null}
            </Field>
          ) : null}
          {form.paidBy === "BUSINESS" ? (
            <Field label="Business account" error={fieldErrors.accountId}>
              <select
                className="ep-input"
                value={form.accountId}
                onChange={(event) => setForm({ ...form, accountId: event.target.value })}
                required
              >
                <option value="">Select account</option>
                {accounts.map((account) => (
                  <option key={account.id} value={account.id}>{account.name}</option>
                ))}
              </select>
            </Field>
          ) : null}
          <div className="ep-form-field ep-form-actions">
            <Field label="Notes" error={fieldErrors.notes}>
              <textarea
                className="ep-input"
                rows={2}
                value={form.notes}
                onChange={(event) => setForm({ ...form, notes: event.target.value })}
              />
            </Field>
          </div>
          <div className="ep-form-actions">
            <button
              type="submit"
              disabled={saving}
              className="ep-btn ep-btn-primary"
            >
              {saving ? (
                <>
                  <Icon name="refresh" className="ep-icon ep-spin" />
                  Recording Payment...
                </>
              ) : (
                <>
                  <Icon name="paid" />
                  Record payment
                </>
              )}
            </button>
          </div>
        </form>
        </section>
      );
    }

    return (
    <section className="ep-panel">
        <div className="ep-panel-head">
          <div className="ep-section-title-wrap">
            <span className="ep-panel-icon">
              <Icon name="card" />
            </span>
            <div>
              <h3 className="ep-section-title">Record a payment</h3>
              <p className="ep-section-subtitle">Partial and multiple payments are supported.</p>
            </div>
          </div>
        </div>
        <form onSubmit={submitPayment} className="ep-form-grid ep-section-body">
          <Field label="Payment date" error={fieldErrors.paymentDate}>
            <IndianDateInput
              className="ep-input"
              value={form.paymentDate}
              onChange={(value) => setForm({ ...form, paymentDate: value })}
            />
          </Field>
          <Field label="Amount" error={fieldErrors.amount}>
            <input
              className="ep-input"
              value={form.amount}
              onChange={(event) => setForm({ ...form, amount: event.target.value })}
              placeholder="0.00"
              inputMode="decimal"
              required
            />
          </Field>
          <Field label="Payment method" error={fieldErrors.paymentMethod}>
            <select
              className="ep-input"
              value={form.paymentMethod}
              onChange={(event) => setForm({ ...form, paymentMethod: event.target.value })}
            >
              {PAYMENT_METHODS.map((method) => (
                <option key={method} value={method}>{method}</option>
              ))}
            </select>
          </Field>
          <Field label="Transaction reference" error={fieldErrors.transactionReference}>
            <input
              className="ep-input"
              value={form.transactionReference}
              onChange={(event) => setForm({ ...form, transactionReference: event.target.value })}
              maxLength={100}
            />
          </Field>
          <Field label="Paid by" error={fieldErrors.paidBy}>
            <select
              className="ep-input"
              value={form.paidBy}
              onChange={(event) => {
                const paidBy = event.target.value;
                setForm({
                  ...form,
                  paidBy,
                  // Re-fetch the original expense partner when switching back
                  // to PARTNER; clear it completely for BUSINESS.
                  partnerId: paidBy === "PARTNER" && selected?.partnerId
                    ? String(selected.partnerId)
                    : "",
                  accountId: "",
                });
              }}
            >
              {selected?.isPartnerSubmitted ? (
                <option value="PARTNER">PARTNER</option>
              ) : (
                <option value="BUSINESS">BUSINESS</option>
              )}
            </select>
          </Field>
          {form.paidBy === "PARTNER" ? (
            <Field label="Partner Name" error={fieldErrors.partnerId}>
              <input
                className="ep-input"
                value={selected?.partnerName || ""}
                readOnly
                aria-readonly="true"
                placeholder="Partner not available"
              />
              {!selected?.partnerId ? (
                <p className="ep-muted">This expense has no partner. Partner payment is unavailable.</p>
              ) : null}
            </Field>
          ) : null}
          {form.paidBy === "BUSINESS" ? (
            <Field label="Business account" error={fieldErrors.accountId}>
              <select
                className="ep-input"
                value={form.accountId}
                onChange={(event) => setForm({ ...form, accountId: event.target.value })}
                required
              >
                <option value="">Select account</option>
                {accounts.map((account) => (
                  <option key={account.id} value={account.id}>{account.name}</option>
                ))}
              </select>
            </Field>
          ) : null}
          <div className="ep-form-field ep-form-actions">
            <Field label="Notes" error={fieldErrors.notes}>
              <textarea
                className="ep-input"
                rows={2}
                value={form.notes}
                onChange={(event) => setForm({ ...form, notes: event.target.value })}
              />
            </Field>
          </div>
          <div className="ep-form-actions">
            <button
              type="submit"
              disabled={saving}
              className="ep-btn ep-btn-primary"
            >
              {saving ? (
                <>
                  <Icon name="refresh" className="ep-icon ep-spin" />
                  Recording Payment...
                </>
              ) : (
                <>
                  <Icon name="paid" />
                  Record payment
                </>
              )}
            </button>
          </div>
        </form>
      </section>
    );
  }

  function renderPaymentHistory() {
    return (
    <section className="ep-panel">
        <div className="ep-panel-head">
          <div className="ep-section-title-wrap">
            <span className="ep-panel-icon">
              <Icon name="history" />
            </span>
            <h3 className="ep-section-title">Payment history</h3>
          </div>
        </div>
        <div className="ep-history-scroll ep-section-body">
          <table className="ep-history-table">
            <thead>
              <tr>
                <th className="ep-th">Date</th>
                <th className="ep-th ep-th-right">Amount</th>
                <th className="ep-th">Payment number</th>
                <th className="ep-th">Paid by</th>
                <th className="ep-th">Method</th>
                <th className="ep-th">Partner</th>
                <th className="ep-th">Account</th>
                <th className="ep-th">Transaction reference</th>
                <th className="ep-th">Approval</th>
                <th className="ep-th">Posting</th>
                <th className="ep-th">Actions</th>
              </tr>
            </thead>
            <tbody>
              {(selected.payments || []).length === 0 ? (
                <tr>
                  <td colSpan={11} className="ep-empty">
                    No payments recorded yet.
                  </td>
                </tr>
              ) : (
                selected.payments.map((payment) => (
                  <tr key={payment.id} className="ep-row-hover">
                    <td className="ep-td ep-muted">
                      {payment.paymentDate ? formatDate(payment.paymentDate) : "—"}
                    </td>
                    <td className="ep-td ep-td-right ep-strong">{formatCurrency(payment.amount)}</td>
                    <td className="ep-td ep-cell-truncate">{payment.paymentNumber || "—"}</td>
                    <td className="ep-td ep-muted">{payment.paidBy || "—"}</td>
                    <td className="ep-td ep-muted">{payment.paymentMethod || "—"}</td>
                    <td className="ep-td ep-cell-truncate">{payment.partnerName || "—"}</td>
                    <td className="ep-td ep-cell-truncate">{payment.accountName || "—"}</td>
                    <td className="ep-td ep-cell-truncate">{payment.transactionReference || "—"}</td>
                    <td className="ep-td">
                      <MiniBadge value={payment.approvalStatus} />
                    </td>
                    <td className="ep-td">
                      <MiniBadge value={payment.postingStatus} />
                    </td>
                    <td className="ep-td">
                      {payment.reversalTransactionId ? (
                        <MiniBadge value="REVERSED" />
                      ) : (
                        <button
                          type="button"
                          onClick={() => reversePayment(payment)}
                          className="ep-btn ep-btn-danger"
                        >
                          <Icon name="close" className="ep-icon ep-icon-sm" />
                          Reverse
                        </button>
                      )}
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
      </section>
    );
  }

  function renderRecordPageBody() {
    if (selected.loading) {
      return (
        <div className="ep-loading">
          <span className="ep-spinner" />
          Loading details...
        </div>
      );
    }

    return (
      <div className="ep-record-page">
        <section className="ep-record-summary">
          <div className="ep-money-tile">
            <p className="ep-money-label">Total Approved Payments</p>
            <p className="ep-money-value ep-money-green">{formatCurrency(selected.approvedAmount)}</p>
          </div>
          <div className="ep-money-tile">
            <p className="ep-money-label">Total Paid</p>
            <p className="ep-money-value ep-money-paid">{formatCurrency(selected.amountPaid)}</p>
          </div>
          <div className="ep-money-tile ep-record-outstanding">
            <p className="ep-money-label">Outstanding Balance</p>
            <p className="ep-money-value ep-money-outstanding">{formatCurrency(selected.outstandingAmount)}</p>
          </div>
        </section>

        {showPaymentForm ? (
          renderPaymentForm({ compact: true })
        ) : (
          <section className="ep-panel">
            <div className="ep-panel-head">
              <button
                type="button"
                onClick={() => {
                  setForm(paymentFormFor(selected));
                  setShowPaymentForm(true);
                  if (selected?.id) {
                    setSearchParams({ record: String(selected.id), form: "open" }, { replace: true });
                  }
                }}
                className="ep-btn ep-btn-primary"
              >
                <Icon name="paid" />
                Record Payment
              </button>
            </div>
          </section>
        )}

        {renderPaymentHistory()}
      </div>
    );
  }

  function renderAlerts() {
    const successParts = [];
    if (successDetail?.amount) successParts.push(formatCurrency(successDetail.amount));
    if (successDetail?.paymentDate) successParts.push(formatDate(successDetail.paymentDate));
    if (successDetail?.paymentNumber) successParts.push(successDetail.paymentNumber);
    if (successDetail?.reference) successParts.push(successDetail.reference);

    return (
      <>
        {error ? (
          <div className="ep-alert ep-alert-error">
            <span className="ep-alert-icon">
              <Icon name="unpaid" className="ep-icon ep-icon-sm" />
            </span>
            <span>
              <strong>{error}</strong>
              {errorDetail ? <span className="ep-alert-detail">{errorDetail}</span> : null}
            </span>
          </div>
        ) : null}
        {notice ? (
          <div className="ep-alert ep-alert-success">
            <span className="ep-alert-icon">
              <Icon name="paid" className="ep-icon ep-icon-sm" />
            </span>
            <span>
              <strong>{notice}</strong>
              {successParts.length ? (
                <span className="ep-alert-detail">{successParts.join(" · ")}</span>
              ) : null}
            </span>
          </div>
        ) : null}
      </>
    );
  }

  const summaryCards = [
    { label: "Total Approved Expenses", value: summary.totalApprovedExpenses, tone: "green" },
    { label: "Total Paid", value: formatCurrency(summary.totalPaid), tone: "paid" },
    { label: "Total Outstanding", value: formatCurrency(summary.totalOutstanding), tone: "outstanding" },
    { label: "Unpaid Expenses", value: summary.unpaidExpenses, tone: "unpaid" },
  ];

  return (
    <AdminLayout
      title={recordId ? "Record Payment" : "Expense Payments"}
      subtitle={recordId ? null : "Record payments against approved expenses and review their settlement history."}
      hideBackToDashboard={Boolean(recordId)}
      topNav={recordId ? (
        <>
          <Link className="admin-back-link" to={dashboardPath}>← Back to Dashboard</Link>{" "}
          <Link className="admin-back-link" to="/admin/expense-payments">← Back to Expense Payments</Link>
        </>
      ) : null}
    >
      {!recordId ? (
        <>
          <div className="ep-stack">
            {renderAlerts()}

            <section className="ep-panel ep-filter-panel">
              <div className="ep-panel-head ep-filter-head">
                <h2 className="ep-panel-title">Filters</h2>
                {loading ? (
                  <span className="ep-filter-status" role="status" aria-live="polite">
                    <span className="ep-spinner ep-spinner-sm" aria-hidden="true" />
                    Updating…
                  </span>
                ) : null}
              </div>

              <div className="ep-filter-form">
                <div className="ep-filter-field ep-field-search">
                  <label className="ep-filter-label" htmlFor="ep-filter-search">Search</label>
                  <div className="ep-field-wrap ep-filter-control">
                    <span className="ep-input-icon">
                      <Icon name="search" />
                    </span>
                    <input
                      id="ep-filter-search"
                      className="ep-input ep-input-with-icon"
                      placeholder="Search number, description..."
                      value={searchInput}
                      onChange={(event) => setSearchInput(event.target.value)}
                    />
                  </div>
                </div>

                <div className="ep-filter-field">
                  <label className="ep-filter-label" htmlFor="ep-filter-from">From date</label>
                  <div className="ep-field-wrap ep-filter-control">
                    <span className="ep-input-icon">
                      <Icon name="calendar" />
                    </span>
                    <IndianDateInput
                      id="ep-filter-from"
                      aria-label="From date"
                      className="ep-input ep-input-with-icon"
                      value={filters.from}
                      onChange={(value) => updateFilter("from", value)}
                    />
                  </div>
                </div>

                <div className="ep-filter-field">
                  <label className="ep-filter-label" htmlFor="ep-filter-to">To date</label>
                  <div className="ep-field-wrap ep-filter-control">
                    <span className="ep-input-icon">
                      <Icon name="calendar" />
                    </span>
                    <IndianDateInput
                      id="ep-filter-to"
                      aria-label="To date"
                      className="ep-input ep-input-with-icon"
                      value={filters.to}
                      min={filters.from || undefined}
                      onChange={(value) => updateFilter("to", value)}
                    />
                  </div>
                </div>

                <div className="ep-filter-field">
                  <label className="ep-filter-label" htmlFor="ep-filter-type">Expense type</label>
                  <select
                    id="ep-filter-type"
                    className="ep-input"
                    value={filters.expenseType}
                    onChange={(event) => updateFilter("expenseType", event.target.value)}
                  >
                    <option value="">All expense types</option>
                    <option value="BUSINESS">BUSINESS</option>
                    <option value="PARTNER">PARTNER</option>
                  </select>
                </div>

                <div className="ep-filter-field">
                  <label className="ep-filter-label" htmlFor="ep-filter-partner">Partner</label>
                  <select
                    id="ep-filter-partner"
                    className="ep-input"
                    value={filters.partnerId}
                    onChange={(event) => updateFilter("partnerId", event.target.value)}
                  >
                    <option value="">All partners</option>
                    {partners.map((partner) => (
                      <option key={partner.id} value={partner.id}>{partner.name}</option>
                    ))}
                  </select>
                </div>

                <div className="ep-filter-field">
                  <label className="ep-filter-label" htmlFor="ep-filter-status">Payment status</label>
                  <select
                    id="ep-filter-status"
                    className="ep-input"
                    value={filters.paymentStatus}
                    onChange={(event) => updateFilter("paymentStatus", event.target.value)}
                  >
                    <option value="">All payment statuses</option>
                    <option value="UNPAID">UNPAID</option>
                    <option value="PARTIAL">PARTIAL</option>
                    <option value="PAID">PAID</option>
                  </select>
                </div>

                <div className="ep-actions-row">
                  <button type="button" onClick={resetFilters} className="ep-btn ep-btn-secondary ep-btn-small">Reset</button>
                </div>
              </div>
            </section>

            <section className="ep-summary-grid">
          {summaryCards.map((card) => {
            const tone = CARD_TONES[card.tone];
            return (
              <div key={card.label} className="ep-summary-card">
                <span className={`ep-summary-accent ${tone.accent}`} />
                <p className="ep-summary-label">{card.label}</p>
                <p className="ep-summary-value">{card.value}</p>
              </div>
            );
          })}
        </section>

        <section className="ep-panel">
          <div className="ep-panel-head">
            <div>
              <h2 className="ep-panel-title">Approved expenses</h2>
              <p className="ep-panel-subtitle">{meta.total || 0} matching expenses</p>
            </div>
            <button type="button" onClick={load} className="ep-btn ep-btn-secondary ep-btn-small">
              <Icon name="refresh" className={loading ? "ep-icon ep-spin" : "ep-icon"} />
              {loading ? "Refreshing..." : "Refresh"}
            </button>
          </div>

          <div className="ep-table-scroll">
            <table className="ep-table">
              <thead>
                <tr>
                  <th className="ep-th">Expense Date</th>
                  <th className="ep-th">Expense Number</th>
                  <th className="ep-th">Description</th>
                  <th className="ep-th">Expense Type</th>
                  <th className="ep-th">Partner</th>
                  <th className="ep-th ep-th-right">Approved Amount</th>
                  <th className="ep-th ep-th-right">Amount Paid</th>
                  <th className="ep-th ep-th-right">Outstanding Amount</th>
                  <th className="ep-th">Payment Status</th>
                  <th className="ep-th">Actions</th>
                </tr>
              </thead>
              <tbody>
                {rows.length === 0 ? (
                  <tr>
                    <td colSpan={10} className="ep-empty">
                      No approved expenses match the selected filters.
                    </td>
                  </tr>
                ) : (
                  rows.map((row) => (
                    <tr key={row.id} className="ep-row-hover">
                      <td className="ep-td ep-muted">
                        {row.expenseDate ? formatDate(row.expenseDate) : "—"}
                      </td>
                      <td className="ep-td ep-strong">{row.expenseNumber}</td>
                      <td className="ep-td">
                        <span className="ep-desc">{row.description}</span>
                        <span className="ep-desc-sub">{row.category || "—"}</span>
                      </td>
                      <td className="ep-td">
                        <span className="ep-type-chip">{row.expenseType}</span>
                      </td>
                      <td className="ep-td ep-muted">{row.partnerName || "—"}</td>
                      <td className="ep-td ep-td-right">{formatCurrency(row.approvedAmount)}</td>
                      <td className="ep-td ep-td-right">{formatCurrency(row.amountPaid)}</td>
                      <td className={`ep-td ep-td-right ep-outstanding ${row.paymentStatus === "PAID" ? "is-paid" : ""}`}>
                        {formatCurrency(row.outstandingAmount)}
                      </td>
                      <td className="ep-td">
                        <span className={statusClass(row.paymentStatus)}>
                          <span className={statusDotClass(row.paymentStatus)} />
                          {row.paymentStatus}
                        </span>
                      </td>
                      <td className="ep-td">
                        <div className="ep-action-icons">
                          <button
                            type="button"
                            title="View / Record Payment"
                            aria-label="View / Record Payment"
                            onClick={() => setSearchParams({ record: String(row.id) })}
                            className="ep-btn ep-btn-secondary ep-btn-small ep-action-icon-btn"
                          >
                            <Icon name="eye" className="ep-icon ep-icon-sm" />
                          </button>
                        </div>
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>

          {meta.lastPage > 1 ? (
            <div className="ep-pagination">
              <button
                type="button"
                disabled={page <= 1}
                onClick={() => setPage((current) => Math.max(1, current - 1))}
                className="ep-btn ep-btn-secondary ep-btn-small"
              >
                <Icon name="left" className="ep-icon ep-icon-sm" />
                Previous
              </button>
              <span className="ep-page-label">Page {meta.currentPage} of {meta.lastPage}</span>
              <button
                type="button"
                disabled={page >= meta.lastPage}
                onClick={() => setPage((current) => current + 1)}
                className="ep-btn ep-btn-secondary ep-btn-small"
              >
                Next
                <Icon name="right" className="ep-icon ep-icon-sm" />
              </button>
            </div>
          ) : null}
        </section>
          </div>
        </>
      ) : (
        <div className="ep-stack">
          {renderAlerts()}
          {selected ? renderRecordPageBody() : null}
        </div>
      )}

    </AdminLayout>
  );
}

function MiniBadge({ value }) {
  return <span className={miniBadgeClass(value)}>{value}</span>;
}

function Field({ label, children, error }) {
  return (
    <label className="ep-form-field">
      <span className="ep-form-label">{label}</span>
      {children}
      {error ? <span className="ep-field-error">{error}</span> : null}
    </label>
  );
}
