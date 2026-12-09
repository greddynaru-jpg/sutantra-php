import { useEffect, useState } from "react";
import { Link, useLocation, useNavigate } from "react-router-dom";
import AdminLayout from "../components/AdminLayout";
import BulkOrderInvoiceModal from "../components/bulk-orders/BulkOrderInvoiceModal";
import {
  EditIcon,
  FileTextIcon,
  TrashIcon,
  ViewIcon
} from "../components/bulk-orders/BulkOrderActionIcons";
import { deleteBulkOrder, getBulkOrders } from "../services/bulkOrdersApi";
import { formatCurrency, formatDate } from "../utils/indianFormat";
import "../styles/bulk-orders.css";

function formatQty(value) {
  const number = Number(value) || 0;
  return Number.isInteger(number) ? String(number) : number.toFixed(2);
}

export default function AdminBulkOrdersPage() {
  const navigate = useNavigate();
  const location = useLocation();

  const [orders, setOrders] = useState([]);
  const [meta, setMeta] = useState(null);
  const [page, setPage] = useState(1);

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

    getBulkOrders({ page, per_page: 20 })
      .then((payload) => {
        if (!active) return;
        setOrders(Array.isArray(payload?.data) ? payload.data : []);
        setMeta(payload?.meta || null);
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
  }, [page, reloadKey]);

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

  return (
    <AdminLayout
      title="Bulk Orders"
      subtitle="Manually entered corporate bulk orders and their invoices."
      actions={
        <Link className="button button-primary" to="/admin/bulk-orders/new">
          + Add Bulk Order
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

        <div className="admin-panel">
          {loading ? (
            <p className="admin-empty">Loading bulk orders…</p>
          ) : orders.length === 0 ? (
            <p className="admin-empty">
              No bulk orders yet. Use “+ Add Bulk Order” to create the first one.
            </p>
          ) : (
            <div className="admin-table-wrap" role="region" aria-label="Bulk order list" tabIndex={0}>
              <table className="admin-table bo-table">
                <thead>
                  <tr>
                    <th scope="col">Bulk Order Date</th>
                    <th scope="col">Order Number</th>
                    <th scope="col">Company</th>
                    <th scope="col">Item Description</th>
                    <th scope="col" className="bo-num">Qty</th>
                    <th scope="col" className="bo-num">Item Total</th>
                    <th scope="col" className="bo-num">Delivery Charges</th>
                    <th scope="col" className="bo-num">Grand Total</th>
                    <th scope="col">Invoice Number</th>
                    <th scope="col" className="admin-col-actions">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {orders.map((order) => {
                    const invoiceLabel = order.invoiceGenerated
                      ? "View invoice"
                      : "Generate invoice";

                    return (
                      <tr key={order.id}>
                        <td className="bo-nowrap">{formatDate(order.date)}</td>
                        <td className="bo-nowrap bo-order-number">#{order.id}</td>
                        <td className="admin-cell-strong">{order.company}</td>
                        <td className="admin-cell-muted">{order.itemDescription}</td>
                        <td className="bo-num">{formatQty(order.qty)}</td>
                        <td className="bo-num">{formatCurrency(order.itemTotal)}</td>
                        <td className="bo-num">{formatCurrency(order.deliveryCharges)}</td>
                        <td className="bo-num admin-cell-strong">{formatCurrency(order.grandTotal)}</td>
                        <td className="bo-invoice-cell">
                          {order.invoiceGenerated && order.invoiceNumber ? (
                            <span className="bo-invoice-number">{order.invoiceNumber}</span>
                          ) : (
                            <span className="bo-invoice-pending">Not generated</span>
                          )}
                        </td>
                        <td className="admin-col-actions">
                          <div className="bo-actions">
                            <Link
                              className="bo-action-icon"
                              to={`/admin/bulk-orders/${order.id}`}
                              aria-label={`View bulk order #${order.id}`}
                              title="View bulk order"
                            >
                              <ViewIcon />
                            </Link>
                            <Link
                              className="bo-action-icon"
                              to={`/admin/bulk-orders/${order.id}/edit`}
                              aria-label={`Edit bulk order #${order.id}`}
                              title="Edit bulk order"
                            >
                              <EditIcon />
                            </Link>
                            <button
                              className={`bo-action-icon${order.invoiceGenerated ? "" : " is-pending"}`}
                              type="button"
                              aria-label={`${invoiceLabel} for bulk order #${order.id}`}
                              title={invoiceLabel}
                              onClick={() => setInvoiceId(order.id)}
                            >
                              <FileTextIcon />
                            </button>
                            <button
                              className="bo-action-icon is-danger"
                              type="button"
                              aria-label={`Delete bulk order #${order.id}`}
                              title={deletingId === order.id ? "Deleting…" : "Delete bulk order"}
                              aria-busy={deletingId === order.id ? "true" : undefined}
                              onClick={() => remove(order)}
                              disabled={deletingId === order.id}
                            >
                              <TrashIcon />
                            </button>
                          </div>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          )}
        </div>

        {lastPage > 1 && (
          <div className="bo-pagination">
            <span className="bo-pagination-info">
              Page {currentPage} of {lastPage} · {meta?.total ?? orders.length} bulk orders
            </span>
            <div className="bo-pagination-controls">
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
        )}
      </div>

      {invoiceId && (
        <BulkOrderInvoiceModal
          bulkOrderId={invoiceId}
          onClose={() => {
            setInvoiceId(null);
            // The first invoice open assigns and persists the number, so
            // refresh the row once the modal closes.
            setReloadKey((key) => key + 1);
          }}
        />
      )}
    </AdminLayout>
  );
}
