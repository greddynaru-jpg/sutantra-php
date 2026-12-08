import { useCallback, useEffect, useState } from "react";
import { Link, useLocation, useNavigate, useSearchParams } from "react-router-dom";
import AdminLayout from "../components/AdminLayout";
import IndianDateInput from "../components/IndianDateInput";
import { getOrderRefunds } from "../services/api";
import { formatCurrency, formatDate } from "../utils/indianFormat";
import "../styles/order-refunds.css";

const EMPTY_SUMMARY = {
  totalCompletedRefundCount: 0,
  totalCompletedRefundAmount: "0.00",
  totalPendingRefundAmount: "0.00",
  totalRemainingRefundable: "0.00",
};

const REFUND_STATUS_FILTERS = [
  { value: "NOT_REFUNDED", label: "Not Refunded" },
  { value: "PENDING", label: "Pending" },
  { value: "PARTIALLY_REFUNDED", label: "Partially Refunded" },
  { value: "COMPLETED", label: "Fully Refunded" },
  { value: "FAILED", label: "Failed" },
  { value: "CANCELLED", label: "Cancelled" },
];

function emptyFilters() {
  return {
    search: "",
    customer: "",
    refundStatus: "",
    orderFrom: "",
    orderTo: "",
    refundFrom: "",
    refundTo: "",
  };
}

function filtersFromSearch(searchParams) {
  return {
    search: searchParams.get("search") || "",
    customer: searchParams.get("customer") || "",
    refundStatus: searchParams.get("refundStatus") || "",
    orderFrom: searchParams.get("orderFrom") || "",
    orderTo: searchParams.get("orderTo") || "",
    refundFrom: searchParams.get("refundFrom") || "",
    refundTo: searchParams.get("refundTo") || "",
  };
}

function pageFromSearch(searchParams) {
  const page = Number.parseInt(searchParams.get("page") || "1", 10);
  return Number.isFinite(page) && page > 0 ? page : 1;
}

function moneyToMinor(value) {
  const parsed = Number.parseFloat(String(value ?? "").replace(/,/g, ""));
  return Number.isFinite(parsed) && parsed > 0 ? Math.round(parsed * 100) : 0;
}

function messageOf(error, fallback) {
  const payload = error?.payload || error?.response?.data || null;
  const firstError = Object.values(payload?.errors || {})[0]?.[0];
  return payload?.message || firstError || error?.message || fallback;
}

function statusLabel(status) {
  const found = REFUND_STATUS_FILTERS.find((item) => item.value === status);
  if (found) return found.label;
  const value = String(status || "");
  return value ? value.charAt(0) + value.slice(1).toLowerCase().replace(/_/g, " ") : "";
}

function statusClass(status) {
  return `or-badge or-badge-${String(status || "").toLowerCase()}`;
}

function Field({ label, children }) {
  return (
    <label className="or-field">
      <span className="or-field-label">{label}</span>
      {children}
    </label>
  );
}

function EyeIcon() {
  return (
    <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden="true">
      <path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6-10-6-10-6Z" />
      <circle cx="12" cy="12" r="2.6" />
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

export default function AdminOrderRefundsPage() {
  const navigate = useNavigate();
  const location = useLocation();
  const [searchParams, setSearchParams] = useSearchParams();

  const [draft, setDraft] = useState(() => filtersFromSearch(searchParams));
  const [page, setPage] = useState(() => pageFromSearch(searchParams));
  const [rows, setRows] = useState([]);
  const [summary, setSummary] = useState(EMPTY_SUMMARY);
  const [meta, setMeta] = useState({ currentPage: 1, lastPage: 1, total: 0 });
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [errorDetail, setErrorDetail] = useState("");
  const [notice, setNotice] = useState("");

  useEffect(() => {
    const message = location.state?.notice;
    if (typeof message === "string" && message) {
      setNotice(message);
      navigate(`${location.pathname}${location.search}`, { replace: true, state: {} });
    }
  }, [location, navigate]);

  useEffect(() => {
    setDraft(filtersFromSearch(searchParams));
    setPage(pageFromSearch(searchParams));
  }, [searchParams]);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      const next = new URLSearchParams();
      Object.entries(draft).forEach(([key, value]) => {
        if (value) next.set(key, value);
      });
      if (page > 1) next.set("page", String(page));
      if (next.toString() !== searchParams.toString()) {
        setSearchParams(next, { replace: true });
      }
    }, 300);
    return () => window.clearTimeout(timer);
  }, [draft, page, searchParams, setSearchParams]);

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    setErrorDetail("");

    const applied = filtersFromSearch(searchParams);
    const currentPage = pageFromSearch(searchParams);
    const params = {
      search: applied.search,
      customer: applied.customer,
      refund_status: applied.refundStatus,
      order_from: applied.orderFrom,
      order_to: applied.orderTo,
      refund_from: applied.refundFrom,
      refund_to: applied.refundTo,
      page: currentPage,
      per_page: 20,
    };
    Object.keys(params).forEach((key) => {
      if (params[key] === "" || params[key] === null || params[key] === undefined) delete params[key];
    });

    try {
      const response = await getOrderRefunds(params);
      setRows(Array.isArray(response?.data) ? response.data : []);
      setSummary(response?.summary || EMPTY_SUMMARY);
      setMeta(response?.meta || { currentPage: 1, lastPage: 1, total: 0 });
    } catch (loadError) {
      setError(loadError?.payload?.message || loadError?.message || "Could not load order refunds.");
      const specific = messageOf(loadError, "");
      if (specific) setErrorDetail(specific);
    } finally {
      setLoading(false);
    }
  }, [searchParams]);

  useEffect(() => {
    load();
  }, [load]);

  function updateDraft(key, value) {
    setDraft((current) => ({ ...current, [key]: value }));
    setPage(1);
  }

  return (
    <AdminLayout
      title="Order Refunds"
      subtitle="Review cancelled orders, record partial or full refunds, and confirm them in the ledger."
    >
      <div className="or-page">
        {error ? (
          <div className="or-alert or-alert-error" role="alert">
            <span>
              <strong>{error}</strong>
              {errorDetail ? <span className="or-alert-detail">{errorDetail}</span> : null}
            </span>
            <button type="button" className="or-alert-close" aria-label="Dismiss error" onClick={() => { setError(""); setErrorDetail(""); }}>×</button>
          </div>
        ) : null}
        {notice ? (
          <div className="or-alert or-alert-success" role="status">
            <span><strong>{notice}</strong></span>
            <button type="button" className="or-alert-close" aria-label="Dismiss message" onClick={() => setNotice("")}>×</button>
          </div>
        ) : null}

        <section className="admin-panel or-panel or-filter-panel">
          <div className="admin-section-head or-section-head">
            <div>
              <h2>Filters</h2>
              <p className="admin-head-note">Results refresh automatically as filters change.</p>
            </div>
            <button type="button" className="or-btn or-btn-secondary" onClick={() => { setDraft(emptyFilters()); setPage(1); }}>
              Clear Filters
            </button>
          </div>

          <div className="or-filter-form">
            <Field label="Order Number">
              <input className="or-input" value={draft.search} onChange={(event) => updateDraft("search", event.target.value)} placeholder="Order number" autoComplete="off" />
            </Field>
            <Field label="Customer Name">
              <input className="or-input" value={draft.customer} onChange={(event) => updateDraft("customer", event.target.value)} placeholder="Customer name" autoComplete="off" />
            </Field>
            <Field label="Refund Status">
              <select className="or-input" value={draft.refundStatus} onChange={(event) => updateDraft("refundStatus", event.target.value)}>
                <option value="">All statuses</option>
                {REFUND_STATUS_FILTERS.map((status) => (
                  <option key={status.value} value={status.value}>{status.label}</option>
                ))}
              </select>
            </Field>
            <Field label="Order Date From">
              <IndianDateInput className="or-input" value={draft.orderFrom} onChange={(value) => updateDraft("orderFrom", value)} />
            </Field>
            <Field label="Order Date To">
              <IndianDateInput className="or-input" value={draft.orderTo} min={draft.orderFrom || undefined} onChange={(value) => updateDraft("orderTo", value)} />
            </Field>
            <Field label="Refund Date From">
              <IndianDateInput className="or-input" value={draft.refundFrom} onChange={(value) => updateDraft("refundFrom", value)} />
            </Field>
            <Field label="Refund Date To">
              <IndianDateInput className="or-input" value={draft.refundTo} min={draft.refundFrom || undefined} onChange={(value) => updateDraft("refundTo", value)} />
            </Field>
          </div>
        </section>

        <section className="or-summary-grid" aria-label="Refund summary">
          {[
            { label: "Completed Refunds", value: summary.totalCompletedRefundCount || 0, tone: "completed" },
            { label: "Completed Refund Amount", value: formatCurrency(summary.totalCompletedRefundAmount), tone: "total" },
            { label: "Pending Refund Amount", value: formatCurrency(summary.totalPendingRefundAmount), tone: "pending" },
            { label: "Remaining Refundable", value: formatCurrency(summary.totalRemainingRefundable), tone: "reservation" },
          ].map((card) => (
            <div key={card.label} className={`or-summary-card or-summary-${card.tone}`}>
              <span className="or-summary-accent" />
              <span className="or-summary-label">{card.label}</span>
              <strong className="or-summary-value">{card.value}</strong>
            </div>
          ))}
        </section>

        <section className="admin-panel or-panel">
          <div className="admin-section-head or-section-head">
            <div>
              <h2>Cancelled Orders</h2>
              <p className="admin-head-note">{meta.total || 0} order{meta.total === 1 ? "" : "s"} with refundable payments</p>
            </div>
            <button type="button" className="or-btn or-btn-secondary" onClick={load} disabled={loading}>
              {loading ? "Refreshing…" : "Refresh"}
            </button>
          </div>

          <div className="or-table-wrap">
            <table className="admin-table or-table">
              <thead>
                <tr>
                  <th>Order Number</th>
                  <th>Customer Name</th>
                  <th>Order Date</th>
                  <th className="or-th-right">Order Price</th>
                  <th className="or-th-right">Eligible Paid Amount</th>
                  <th className="or-th-right">Completed Refund Amount</th>
                  <th className="or-th-right">Pending Refund Amount</th>
                  <th className="or-th-right">Remaining Refundable</th>
                  <th>Refund Status</th>
                  <th className="or-th-center">Actions</th>
                </tr>
              </thead>
              <tbody>
                {rows.length === 0 ? (
                  <tr>
                    <td colSpan={10} className="or-empty">
                      {loading ? "Loading orders…" : "No cancelled orders match the selected filters."}
                    </td>
                  </tr>
                ) : (
                  rows.map((order) => (
                    <tr key={order.id}>
                      <td className="or-strong">{order.orderNumber || "—"}</td>
                      <td>
                        <span className="or-cell-main">{order.customerName || "—"}</span>
                        <span className="or-cell-sub">{order.customerPhone || "—"}</span>
                      </td>
                      <td>{formatDate(order.orderDate) || "—"}</td>
                      <td className="or-td-right">{formatCurrency(order.orderPrice)}</td>
                      <td className="or-td-right">{formatCurrency(order.eligiblePaidAmount)}</td>
                      <td className="or-td-right">{formatCurrency(order.completedRefunds)}</td>
                      <td className="or-td-right">{formatCurrency(order.pendingReservations)}</td>
                      <td className="or-td-right or-amount">{formatCurrency(order.remainingRefundable)}</td>
                      <td><span className={statusClass(order.refundStatus)}>{statusLabel(order.refundStatus)}</span></td>
                      <td className="or-td-center">
                        <div className="or-row-actions or-row-actions-center">
                          {moneyToMinor(order.availableForRefund) > 0 ? (
                            <Link
                              className="or-icon-btn or-icon-record"
                              to={`/admin/order-refunds/${order.id}`}
                              state={{ fromSearch: location.search || "", expandForm: true }}
                              title="Record Refund"
                              aria-label={`Record Refund for order ${order.orderNumber}`}
                            >
                              <ReceiptIcon />
                            </Link>
                          ) : null}
                          {Array.isArray(order.refunds) && order.refunds.length > 0 ? (
                            <Link
                              className="or-icon-btn"
                              to={`/admin/order-refunds/${order.id}`}
                              state={{ fromSearch: location.search || "", expandForm: false }}
                              title="View Refund History"
                              aria-label={`View Refund History for order ${order.orderNumber}`}
                            >
                              <EyeIcon />
                            </Link>
                          ) : null}
                          {moneyToMinor(order.availableForRefund) <= 0 &&
                          (!Array.isArray(order.refunds) || order.refunds.length === 0) ? (
                            <span className="or-muted">—</span>
                          ) : null}
                        </div>
                      </td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>

          {meta.lastPage > 1 ? (
            <div className="or-pagination">
              <button type="button" className="or-btn or-btn-secondary" disabled={page <= 1} onClick={() => setPage((current) => Math.max(1, current - 1))}>Previous</button>
              <span>Page {meta.currentPage} of {meta.lastPage}</span>
              <button type="button" className="or-btn or-btn-secondary" disabled={page >= meta.lastPage} onClick={() => setPage((current) => current + 1)}>Next</button>
            </div>
          ) : null}
        </section>

      </div>
    </AdminLayout>
  );
}
