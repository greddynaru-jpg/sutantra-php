import { useEffect, useState } from "react";
import { Link, useLocation, useNavigate } from "react-router-dom";
import AdminLayout from "../components/AdminLayout";
import IndianDateInput from "../components/IndianDateInput";
import BulkOrderInvoiceModal from "../components/bulk-orders/BulkOrderInvoiceModal";
import { deleteBulkOrder, getBulkOrders } from "../services/bulkOrdersApi";
import { formatCurrency, formatDate } from "../utils/indianFormat";
import "../styles/bulk-orders.css";

const EMPTY_FILTERS = {
  search: "",
  company: "",
  item_description: "",
  address: "",
  order_id: "",
  invoice_number: "",
  date_from: "",
  date_to: "",
  invoice_status: ""
};

const EMPTY_SUMMARY = {
  totalOrders: 0,
  totalQty: 0,
  totalValue: 0,
  totalInvoices: 0
};

const SORT_OPTIONS = [
  { value: "date", label: "Date" },
  { value: "company", label: "Company" },
  { value: "qty", label: "Quantity" },
  { value: "price", label: "Unit price" },
  { value: "item_total", label: "Item total" },
  { value: "grand_total", label: "Grand total" }
];

function formatQty(value) {
  const number = Number(value) || 0;
  return Number.isInteger(number) ? String(number) : number.toFixed(2);
}

function hasActiveFilters(filters) {
  return Object.values(filters).some((value) => String(value ?? "").trim() !== "");
}

function addressPreview(address, max = 48) {
  if (!address) return "—";
  const singleLine = String(address).replace(/\s+/g, " ").trim();
  if (singleLine.length <= max) return singleLine;
  return `${singleLine.slice(0, max - 1)}…`;
}

export default function AdminBulkOrdersPage() {
  const navigate = useNavigate();
  const location = useLocation();

  const [orders, setOrders] = useState([]);
  const [meta, setMeta] = useState(null);
  const [summary, setSummary] = useState(EMPTY_SUMMARY);

  const [filters, setFilters] = useState(EMPTY_FILTERS);
  const [draft, setDraft] = useState(EMPTY_FILTERS);
  const [sort, setSort] = useState({ by: "date", dir: "desc" });
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(20);

  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [reloadKey, setReloadKey] = useState(0);

  const [invoiceId, setInvoiceId] = useState(null);
  const [deletingId, setDeletingId] = useState(null);

  useEffect(() => {
    if (location.state?.notice) {
      setNotice(location.state.notice);
      navigate(location.pathname, { replace: true, state: {} });
    }
  }, [location, navigate]);

  useEffect(() => {
    let active = true;
    setLoading(true);
    setError("");

    getBulkOrders({
      ...filters,
      sort: sort.by,
      direction: sort.dir,
      page,
      per_page: perPage
    })
      .then((payload) => {
        if (!active) return;
        setOrders(Array.isArray(payload?.data) ? payload.data : []);
        setMeta(payload?.meta || null);
        setSummary(payload?.summary || EMPTY_SUMMARY);
      })
      .catch((err) => {
        if (active) setError(err.message || "Unable to load bulk orders.");
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [filters, sort.by, sort.dir, page, perPage, reloadKey]);

  function setField(field, value) {
    setDraft((previous) => ({ ...previous, [field]: value }));
  }

  function applyFilters(event) {
    event.preventDefault();
    setFilters({ ...draft });
    setPage(1);
  }

  function clearFilters() {
    setDraft(EMPTY_FILTERS);
    setFilters(EMPTY_FILTERS);
    setPage(1);
  }

  function changeSort(patch) {
    setSort((previous) => ({ ...previous, ...patch }));
    setPage(1);
  }

  async function remove(order) {
    const confirmed = window.confirm(
      `Delete bulk order #${order.id} for ${order.company}? This cannot be undone.`
    );
    if (!confirmed) return;

    setDeletingId(order.id);
    setError("");

    try {
      await deleteBulkOrder(order.id);
      setNotice(`Bulk order #${order.id} deleted.`);

      if (orders.length === 1 && page > 1) {
        setPage(page - 1);
      } else {
        setReloadKey((key) => key + 1);
      }
    } catch (err) {
      setError(err.message || "Unable to delete the bulk order.");
    } finally {
      setDeletingId(null);
    }
  }

  const currentPage = meta?.current_page || 1;
  const lastPage = meta?.last_page || 1;
  const total = meta?.total ?? orders.length;
  const active = hasActiveFilters(filters);

  return (
    <AdminLayout
      title="Bulk Orders"
      subtitle="Manage corporate bulk orders entered manually by staff and generate professional invoices."
      actions={
        <Link className="button button-primary" to="/admin/bulk-orders/new">
          + Add bulk order
        </Link>
      }
    >
      <div className="bo-page">
        {error && (
          <div className="notice error" role="alert">
            {error}
          </div>
        )}
        {notice && (
          <div className="notice success" role="status">
            {notice}
          </div>
        )}

        <div className="bo-summary-grid">
          <div className="bo-summary-card">
            <span className="bo-summary-label">Total Bulk Orders</span>
            <span className="bo-summary-value">{summary.totalOrders}</span>
            <span className="bo-summary-hint">Matching current filters</span>
          </div>
          <div className="bo-summary-card">
            <span className="bo-summary-label">Total Quantity</span>
            <span className="bo-summary-value">{formatQty(summary.totalQty)}</span>
            <span className="bo-summary-hint">Across matching orders</span>
          </div>
          <div className="bo-summary-card">
            <span className="bo-summary-label">Total Order Value</span>
            <span className="bo-summary-value">{formatCurrency(summary.totalValue)}</span>
            <span className="bo-summary-hint">Item totals + delivery charges</span>
          </div>
          <div className="bo-summary-card">
            <span className="bo-summary-label">Total Invoices Generated</span>
            <span className="bo-summary-value">{summary.totalInvoices}</span>
            <span className="bo-summary-hint">Invoices issued for matching orders</span>
          </div>
        </div>

        <div className="admin-panel admin-filter-bar">
          <form className="admin-filters" role="search" aria-label="Bulk order filters" onSubmit={applyFilters}>
            <label className="admin-label admin-span-2">
              Search
              <input
                type="search"
                placeholder="Company, item, address, invoice no or order ID…"
                value={draft.search}
                onChange={(event) => setField("search", event.target.value)}
              />
            </label>

            <label className="admin-label">
              Company
              <input
                type="text"
                placeholder="ENOVIX"
                value={draft.company}
                onChange={(event) => setField("company", event.target.value)}
              />
            </label>

            <label className="admin-label">
              Item description
              <input
                type="text"
                placeholder="Rice, wheat…"
                value={draft.item_description}
                onChange={(event) => setField("item_description", event.target.value)}
              />
            </label>

            <label className="admin-label">
              Address
              <input
                type="text"
                placeholder="Hyderabad…"
                value={draft.address}
                onChange={(event) => setField("address", event.target.value)}
              />
            </label>

            <label className="admin-label">
              Order ID
              <input
                type="number"
                min="1"
                placeholder="e.g. 12"
                value={draft.order_id}
                onChange={(event) => setField("order_id", event.target.value)}
              />
            </label>

            <label className="admin-label">
              Invoice number
              <input
                type="text"
                placeholder="BULKINV-0001"
                value={draft.invoice_number}
                onChange={(event) => setField("invoice_number", event.target.value)}
              />
            </label>

            <label className="admin-label">
              Date from
              <IndianDateInput
                value={draft.date_from}
                max={draft.date_to || undefined}
                onChange={(value) => setField("date_from", value)}
              />
            </label>

            <label className="admin-label">
              Date to
              <IndianDateInput
                value={draft.date_to}
                min={draft.date_from || undefined}
                onChange={(value) => setField("date_to", value)}
              />
            </label>

            <label className="admin-label">
              Invoice status
              <select
                value={draft.invoice_status}
                onChange={(event) => setField("invoice_status", event.target.value)}
              >
                <option value="">All</option>
                <option value="generated">Generated</option>
                <option value="not_generated">Not generated</option>
              </select>
            </label>

            <label className="admin-label">
              Sort by
              <select value={sort.by} onChange={(event) => changeSort({ by: event.target.value })}>
                {SORT_OPTIONS.map((option) => (
                  <option key={option.value} value={option.value}>
                    {option.label}
                  </option>
                ))}
              </select>
            </label>

            <label className="admin-label">
              Direction
              <select value={sort.dir} onChange={(event) => changeSort({ dir: event.target.value })}>
                <option value="desc">Descending</option>
                <option value="asc">Ascending</option>
              </select>
            </label>

            <div className="admin-filter-foot">
              <span className="admin-filter-count">
                {loading ? "Loading…" : `Showing ${orders.length} of ${total} bulk orders`}
              </span>
              <div className="admin-filter-foot-actions">
                <button className="button button-light" type="submit">
                  Search
                </button>
                <button
                  className="button button-light"
                  type="button"
                  onClick={clearFilters}
                  disabled={!active && !hasActiveFilters(draft)}
                >
                  Clear filters
                </button>
              </div>
            </div>
          </form>
        </div>

        <div className="admin-panel">
          {loading ? (
            <p className="admin-empty">Loading bulk orders…</p>
          ) : orders.length === 0 ? (
            <p className="admin-empty">
              {active
                ? "No bulk orders match your search or filters."
                : "No bulk orders yet. Use “Add bulk order” to create the first one."}
            </p>
          ) : (
            <div className="admin-table-wrap" role="region" aria-label="Bulk order list" tabIndex={0}>
              <table className="admin-table">
                <thead>
                  <tr>
                    <th scope="col">Date</th>
                    <th scope="col">Company</th>
                    <th scope="col">Address</th>
                    <th scope="col">Item Description</th>
                    <th scope="col" className="bo-num">Qty</th>
                    <th scope="col" className="bo-num">Price</th>
                    <th scope="col" className="bo-num">Item Total</th>
                    <th scope="col" className="bo-num">Delivery Charges</th>
                    <th scope="col" className="bo-num">Grand Total</th>
                    <th scope="col">Invoice</th>
                    <th scope="col" className="admin-col-actions">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {orders.map((order) => (
                    <tr key={order.id}>
                      <td className="bo-nowrap">{formatDate(order.date)}</td>
                      <td className="admin-cell-strong">{order.company}</td>
                      <td>
                        <span className="bo-address-preview" title={order.address || ""}>
                          {addressPreview(order.address)}
                        </span>
                      </td>
                      <td className="admin-cell-muted">{order.itemDescription}</td>
                      <td className="bo-num">{formatQty(order.qty)}</td>
                      <td className="bo-num">{formatCurrency(order.price)}</td>
                      <td className="bo-num">{formatCurrency(order.itemTotal)}</td>
                      <td className="bo-num">{formatCurrency(order.deliveryCharges)}</td>
                      <td className="bo-num admin-cell-strong">{formatCurrency(order.grandTotal)}</td>
                      <td>
                        {order.invoiceGenerated ? (
                          <>
                            <span className="bo-badge ok">Generated</span>
                            <span className="bo-invoice-no">{order.invoiceNumber}</span>
                          </>
                        ) : (
                          <span className="bo-badge off">Not generated</span>
                        )}
                      </td>
                      <td className="admin-col-actions">
                        <div className="bo-actions">
                          <Link className="admin-link-btn" to={`/admin/bulk-orders/${order.id}`}>
                            View
                          </Link>
                          <Link className="admin-link-btn" to={`/admin/bulk-orders/${order.id}/edit`}>
                            Edit
                          </Link>
                          <button
                            className="admin-link-btn"
                            type="button"
                            onClick={() => setInvoiceId(order.id)}
                          >
                            {order.invoiceGenerated ? "Invoice" : "Generate invoice"}
                          </button>
                          <button
                            className="admin-link-btn danger"
                            type="button"
                            onClick={() => remove(order)}
                            disabled={deletingId === order.id}
                          >
                            {deletingId === order.id ? "Deleting…" : "Delete"}
                          </button>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>

        <div className="bo-pagination">
          <span className="bo-pagination-info">
            Page {currentPage} of {lastPage}
            {meta?.from != null && meta?.to != null ? ` · records ${meta.from}–${meta.to}` : ""}
          </span>
          <div className="bo-pagination-controls">
            <label className="admin-label" style={{ margin: 0 }}>
              Rows
              <select
                value={perPage}
                onChange={(event) => {
                  setPerPage(Number(event.target.value));
                  setPage(1);
                }}
              >
                <option value={10}>10</option>
                <option value={20}>20</option>
                <option value={50}>50</option>
                <option value={100}>100</option>
              </select>
            </label>
            <button
              className="button button-light"
              type="button"
              onClick={() => setPage((value) => Math.max(1, value - 1))}
              disabled={loading || currentPage <= 1}
            >
              Previous
            </button>
            <button
              className="button button-light"
              type="button"
              onClick={() => setPage((value) => Math.min(lastPage, value + 1))}
              disabled={loading || currentPage >= lastPage}
            >
              Next
            </button>
          </div>
        </div>
      </div>

      {invoiceId && (
        <BulkOrderInvoiceModal
          bulkOrderId={invoiceId}
          onClose={() => {
            setInvoiceId(null);
            setReloadKey((key) => key + 1);
          }}
        />
      )}
    </AdminLayout>
  );
}
