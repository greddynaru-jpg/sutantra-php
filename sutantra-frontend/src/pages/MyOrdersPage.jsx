import { useEffect, useMemo, useState } from "react";
import { createPortal } from "react-dom";
import { Link } from "react-router-dom";
import SiteHeader from "../components/SiteHeader";
import InvoiceModal from "../components/invoice/InvoiceModal";
import { CloseIcon, DownloadIcon, EyeIcon } from "../components/invoice/InvoiceIcons";
import {
  cancelCustomerOrder,
  getCatalogOrderStatuses,
  getCatalogPaymentStatuses,
  getOrders
} from "../services/api";
import { downloadInvoice } from "../services/invoiceApi";
import { productImageUrl } from "../utils/mediaHelpers";
import { formatCurrency, formatDateTime } from "../utils/indianFormat";

const fmt = (value) => formatCurrency(value);
const formatDate = (value) => formatDateTime(value);

function StatusBadge({ status, label }) {
  const s = String(status || "").toUpperCase();
  let cls = "order-status-badge";
  if (s.includes("DELIVER")) cls += " delivered";
  else if (s.includes("SHIP") || s.includes("OUT_FOR")) cls += " shipped";
  else if (s.includes("CONFIRM") || s.includes("PROCESS") || s.includes("PREPAR") || s.includes("READY")) cls += " processing";
  else if (s.includes("CANCEL")) cls += " cancelled";
  else cls += " placed";
  return <span className={cls}>{label || status || "Unknown"}</span>;
}

function PaymentBadge({ status, label }) {
  const s = String(status || "").toUpperCase();
  let cls = "order-payment-badge";
  if (s.includes("PAID") || s.includes("SUCCESS")) cls += " paid";
  else if (s.includes("FAIL")) cls += " failed";
  else if (s.includes("REFUND")) cls += " refunded";
  else cls += " pending";
  return <span className={cls}>{label || status || "Pending"}</span>;
}

// Codes come from the database-backed order status master; IDs are never hardcoded.
const NON_CANCELLABLE_CODES = ["OUT_FOR_DELIVERY", "DELIVERED", "CANCELLED"];

function normaliseStatusCode(status) {
  return String(status || "").trim().toUpperCase();
}

function canCancelOrder(order, statuses) {
  // Server payload is authoritative and derived from the order status master.
  if (typeof order?.canCancel === "boolean") return order.canCancel;

  // Fallback for older cached payloads that predate canCancel.
  const code = normaliseStatusCode(order?.status);
  if (!code) return false;

  const configuredCodes = new Set(
    (Array.isArray(statuses) ? statuses : []).map((entry) => normaliseStatusCode(entry?.code))
  );
  const blocked = new Set(
    NON_CANCELLABLE_CODES.filter(
      (blockedCode) => configuredCodes.size === 0 || configuredCodes.has(blockedCode)
    )
  );
  blocked.add("CANCELLED");
  // Legacy alias used by older SHIPPED orders, equivalent to Out for Delivery.
  blocked.add("SHIPPED");

  const effectiveCode = code === "SHIPPED" ? "OUT_FOR_DELIVERY" : code;
  return !blocked.has(effectiveCode);
}

function itemLabel(item) {
  return item.productName || item.name || "Product";
}

function deliverySummary(address) {
  if (!address) return "";
  const lines = String(address)
    .split(/\r?\n/)
    .map((line) => line.trim())
    .filter(Boolean);
  if (lines.length === 0) return "";
  return lines.slice(0, 2).join(" · ");
}

function CancelOrderDialog({ order, busy, error, onConfirm, onClose }) {
  useEffect(() => {
    const handleKey = (event) => {
      if (event.key === "Escape" && !busy) onClose();
    };
    const previousOverflow = document.body.style.overflow;
    window.addEventListener("keydown", handleKey);
    document.body.style.overflow = "hidden";

    return () => {
      window.removeEventListener("keydown", handleKey);
      document.body.style.overflow = previousOverflow;
    };
  }, [busy, onClose]);

  const orderNumber = order?.orderNumber || order?.order_number || order?.id;

  return createPortal(
    <div
      className="orders-dialog-backdrop"
      onMouseDown={(event) => {
        if (event.target === event.currentTarget && !busy) onClose();
      }}
    >
      <section
        className="orders-dialog"
        role="dialog"
        aria-modal="true"
        aria-labelledby="cancel-order-dialog-title"
      >
        <div className="orders-dialog-head">
          <h2 id="cancel-order-dialog-title">Cancel Order</h2>
          <button
            className="orders-action-icon"
            type="button"
            onClick={onClose}
            disabled={busy}
            title="Go Back"
            aria-label="Go Back"
          >
            <CloseIcon size={16} />
          </button>
        </div>

        <div className="orders-dialog-body">
          <p className="orders-dialog-order">Order #{orderNumber}</p>
          <p className="orders-dialog-message">Are you sure you want to cancel this order?</p>
          {error && <div className="orders-error" role="alert">{error}</div>}
        </div>

        <div className="orders-dialog-actions">
          <button
            className="button button-light"
            type="button"
            onClick={onClose}
            disabled={busy}
          >
            Go Back
          </button>
          <button
            className="button button-light orders-dialog-confirm"
            type="button"
            onClick={onConfirm}
            disabled={busy}
          >
            {busy ? "Cancelling…" : "Confirm Cancellation"}
          </button>
        </div>
      </section>
    </div>,
    document.body
  );
}

export default function MyOrdersPage() {
  const [orders, setOrders] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [orderStatuses, setOrderStatuses] = useState([]);
  const [paymentStatuses, setPaymentStatuses] = useState([]);
  const [invoiceOrder, setInvoiceOrder] = useState(null);
  const [invoiceError, setInvoiceError] = useState("");
  const [notice, setNotice] = useState("");
  const [cancelTarget, setCancelTarget] = useState(null);
  const [cancelError, setCancelError] = useState("");
  const [cancelling, setCancelling] = useState(false);

  useEffect(() => {
    let active = true;
    setLoading(true);
    Promise.all([
      getOrders(),
      getCatalogOrderStatuses().catch(() => []),
      getCatalogPaymentStatuses().catch(() => [])
    ])
      .then(([data, os, ps]) => {
        if (!active) return;
        const list = Array.isArray(data) ? data : data?.data || [];
        setOrders(list);
        setOrderStatuses(Array.isArray(os) ? os : os?.data || []);
        setPaymentStatuses(Array.isArray(ps) ? ps : ps?.data || []);
      })
      .catch((err) => {
        if (active) setError(err.message || "Unable to load orders.");
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, []);

  const orderLabel = useMemo(() => {
    const m = new Map();
    const aliases = new Map();
    const list = Array.isArray(orderStatuses) ? [...orderStatuses].sort((a,b)=>(a.sort_order??0)-(b.sort_order??0)) : [];
    list.forEach((s) => {
      const code = String(s.code || "").toUpperCase();
      const label = s.label || s.display_name || s.code;
      if (code) m.set(code, label);
    });
    // Derive aliases from DB masters only (do not hardcode unrelated values)
    if (m.has("ORDER_PLACED") && !m.has("CREATED")) aliases.set("CREATED", m.get("ORDER_PLACED"));
    if (m.has("ORDER_CONFIRMED") && !m.has("CONFIRMED")) aliases.set("CONFIRMED", m.get("ORDER_CONFIRMED"));
    if (m.has("DELIVERED") && !m.has("DELIVERED")) { /* no-op */ }
    return (code) => {
      const k = String(code || "").toUpperCase();
      if (m.has(k)) return m.get(k);
      if (aliases.has(k)) return aliases.get(k);
      return code || "Unknown";
    };
  }, [orderStatuses]);

  const paymentLabel = useMemo(() => {
    const m = new Map();
    const list = Array.isArray(paymentStatuses) ? [...paymentStatuses].sort((a,b)=>(a.sort_order??0)-(b.sort_order??0)) : [];
    list.forEach((s) => {
      const code = String(s.status_code || s.code || "").toUpperCase();
      const label = s.display_name || s.label || s.status_code || s.code;
      if (code) m.set(code, label);
    });
    return (code) => m.get(String(code || "").toUpperCase()) || code || "Pending";
  }, [paymentStatuses]);

  const handleInvoiceDownload = async (order) => {
    setInvoiceError("");
    try {
      await downloadInvoice(order.id, order.orderNumber || order.order_number || order.id);
    } catch (err) {
      setInvoiceError(err.message || "Unable to download invoice.");
    }
  };

  const refreshOrders = async () => {
    try {
      const data = await getOrders();
      setOrders(Array.isArray(data) ? data : data?.data || []);
    } catch {
      // Keep the locally updated status if the silent refresh fails.
    }
  };

  const handleCancelConfirm = async () => {
    if (!cancelTarget) return;

    setCancelling(true);
    setCancelError("");
    try {
      const response = await cancelCustomerOrder(cancelTarget.id);
      const updated = response?.data || null;
      const orderNumber = cancelTarget.orderNumber || cancelTarget.order_number || cancelTarget.id;

      setOrders((current) =>
        current.map((order) =>
          order.id === cancelTarget.id
            ? { ...order, ...(updated || {}), status: updated?.status || "CANCELLED" }
            : order
        )
      );
      setNotice(response?.message || `Order #${orderNumber} cancelled successfully.`);
      setCancelTarget(null);
      await refreshOrders();
    } catch (err) {
      setCancelError(err.message || "Unable to cancel this order.");
    } finally {
      setCancelling(false);
    }
  };

  return (
    <main className="orders-page my-orders-page">
      <SiteHeader />

      <div className="orders-shell">
        <div className="orders-page-head">
          <div>
            <h1>My Orders</h1>
            <p className="orders-subtitle">
              {loading
                ? "Loading your orders…"
                : error
                  ? "Track and manage your orders."
                  : `${orders.length} ${orders.length === 1 ? "order" : "orders"} placed`}
            </p>
          </div>
          <Link className="orders-shop-link" to="/products">
            Continue Shopping →
          </Link>
        </div>

        {invoiceError && (
          <div className="orders-error" role="alert">{invoiceError}</div>
        )}
        {notice && (
          <div className="orders-success" role="status">{notice}</div>
        )}

        {loading && <div className="orders-loading">Loading your orders…</div>}

        {!loading && error && (
          <div className="orders-error" role="alert">
            {error}
          </div>
        )}

        {!loading && !error && orders.length === 0 && (
          <div className="orders-empty">
            <div className="orders-empty-icon">🧾</div>
            <h2>No orders yet</h2>
            <p>You haven&apos;t placed any orders yet. Start shopping to see them here.</p>
            <Link className="button button-primary" to="/products">Start Shopping</Link>
          </div>
        )}

        {!loading && !error && orders.length > 0 && (
          <div className="orders-list">
            {orders.map((order) => {
              const items = order.items || [];
              const visibleItems = items.slice(0, 2);
              const extraCount = Math.max(0, items.length - visibleItems.length);
              const totalQty = items.reduce((sum, item) => sum + Number(item.quantity || 0), 0);
              const address = order.deliveryAddress || order.delivery_address;
              const addressText = deliverySummary(address);

              return (
                <article key={order.id} className="order-card">
                  <div className="order-card-main">
                    <div className="order-card-head">
                      <span className="order-number">
                        Order #{order.orderNumber || order.id}
                      </span>
                      <span className="order-date">
                        {formatDate(order.createdAt || order.created_at)}
                      </span>
                      <div className="order-card-badges">
                        <StatusBadge status={order.status} label={orderLabel(order.status)} />
                        <PaymentBadge status={order.paymentStatus || order.payment_status} label={paymentLabel(order.paymentStatus || order.payment_status)} />
                      </div>
                    </div>

                    <div className="order-items-preview">
                      {visibleItems.map((item, idx) => (
                        <div key={idx} className="order-item-preview">
                          {item.imageUrl && (
                            <img
                              src={productImageUrl(item.imageUrl)}
                              alt={itemLabel(item)}
                              className="order-item-thumb"
                              loading="lazy"
                            />
                          )}
                          <div className="order-item-preview-info">
                            <span className="order-item-preview-name" title={itemLabel(item)}>
                              {itemLabel(item)}
                            </span>
                            <span className="order-item-preview-meta">× {item.quantity}</span>
                          </div>
                        </div>
                      ))}
                      {extraCount > 0 && (
                        <span className="order-items-more">+{extraCount} more</span>
                      )}
                    </div>

                    {addressText && (
                      <p className="order-delivery-summary" title={address}>
                        <strong>Deliver to:</strong> {addressText}
                      </p>
                    )}
                  </div>

                  <div className="order-card-side">
                    <div className="order-card-total">
                      <span className="order-total-label">
                        {totalQty > 0 ? `${totalQty} ${totalQty === 1 ? "item" : "items"}` : "Total"}
                      </span>
                      <span className="order-total-amount">
                        {fmt(order.totalAmount || order.total_amount)}
                      </span>
                    </div>
                    <div className="orders-actions">
                      <button
                        className="orders-action-icon"
                        type="button"
                        onClick={() => setInvoiceOrder(order)}
                        title="View Invoice"
                        aria-label={`View Invoice for order ${order.orderNumber || order.id}`}
                      >
                        <EyeIcon size={16} />
                      </button>
                      <button
                        className="orders-action-icon"
                        type="button"
                        onClick={() => handleInvoiceDownload(order)}
                        title="Download Invoice"
                        aria-label={`Download Invoice for order ${order.orderNumber || order.id}`}
                      >
                        <DownloadIcon size={16} />
                      </button>
                      {canCancelOrder(order, orderStatuses) && (
                        <button
                          className="orders-action-icon orders-action-icon-danger"
                          type="button"
                          onClick={() => {
                            setCancelError("");
                            setCancelTarget(order);
                          }}
                          title="Cancel Order"
                          aria-label={`Cancel Order for order ${order.orderNumber || order.id}`}
                        >
                          <CloseIcon size={16} />
                        </button>
                      )}
                    </div>
                  </div>
                </article>
              );
            })}
          </div>
        )}
      </div>

      {invoiceOrder && (
        <InvoiceModal
          orderId={invoiceOrder.id}
          onClose={() => setInvoiceOrder(null)}
        />
      )}

      {cancelTarget && (
        <CancelOrderDialog
          order={cancelTarget}
          busy={cancelling}
          error={cancelError}
          onConfirm={handleCancelConfirm}
          onClose={() => {
            if (!cancelling) {
              setCancelTarget(null);
              setCancelError("");
            }
          }}
        />
      )}
    </main>
  );
}
