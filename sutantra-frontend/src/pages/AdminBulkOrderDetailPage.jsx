import { useEffect, useState } from "react";
import { Link, useLocation, useNavigate, useParams } from "react-router-dom";
import AdminLayout from "../components/AdminLayout";
import BulkOrderInvoiceModal from "../components/bulk-orders/BulkOrderInvoiceModal";
import {
  deleteBulkOrder,
  downloadBulkOrderInvoice,
  getBulkOrder,
  openBulkOrderInvoicePdf
} from "../services/bulkOrdersApi";
import { formatCurrency, formatDate, formatDateTime } from "../utils/indianFormat";
import "../styles/bulk-orders.css";

function formatQty(value) {
  const number = Number(value) || 0;
  return Number.isInteger(number) ? String(number) : number.toFixed(2);
}

export default function AdminBulkOrderDetailPage() {
  const { id } = useParams();
  const navigate = useNavigate();
  const location = useLocation();

  const [order, setOrder] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [reloadKey, setReloadKey] = useState(0);
  const [invoiceOpen, setInvoiceOpen] = useState(false);
  const [busy, setBusy] = useState("");
  const [deleting, setDeleting] = useState(false);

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

    getBulkOrder(id)
      .then((payload) => {
        if (active) setOrder(payload?.data ?? payload);
      })
      .catch((err) => {
        if (active) setError(err.message || "Unable to load the bulk order.");
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [id, reloadKey]);

  async function handleDownload() {
    setBusy("download");
    setError("");

    try {
      await downloadBulkOrderInvoice(id, order?.invoiceNumber);
      setReloadKey((key) => key + 1);
    } catch (err) {
      setError(err.message || "Unable to download the invoice.");
    } finally {
      setBusy("");
    }
  }

  async function handlePrint() {
    setBusy("print");
    setError("");

    try {
      await openBulkOrderInvoicePdf(id);
      setReloadKey((key) => key + 1);
    } catch (err) {
      setError(err.message || "Unable to open the printable invoice.");
    } finally {
      setBusy("");
    }
  }

  async function remove() {
    const confirmed = window.confirm(
      `Delete bulk order #${id}${order?.company ? ` for ${order.company}` : ""}? This cannot be undone.`
    );
    if (!confirmed) return;

    setDeleting(true);
    setError("");

    try {
      await deleteBulkOrder(id);
      navigate("/admin/bulk-orders", {
        state: { notice: `Bulk order #${id} deleted.` }
      });
    } catch (err) {
      setError(err.message || "Unable to delete the bulk order.");
    } finally {
      setDeleting(false);
    }
  }

  return (
    <AdminLayout
      title={order ? `Bulk Order #${order.id}` : "Bulk Order"}
      subtitle="Saved bulk order, billing address and invoice details."
      actions={
        <div className="admin-page-actions">
          <Link className="button button-light" to="/admin/bulk-orders">
            Back to Bulk Orders
          </Link>
          <Link className="button button-primary" to={`/admin/bulk-orders/${id}/edit`}>
            Edit
          </Link>
        </div>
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

        {loading ? (
          <div className="admin-panel">
            <p className="admin-empty">Loading bulk order…</p>
          </div>
        ) : !order ? (
          <div className="admin-panel">
            <p className="admin-empty">This bulk order could not be found.</p>
          </div>
        ) : (
          <>
            <div className="admin-panel">
              <h2>Order details</h2>
              <dl className="bo-detail-grid">
                <div>
                  <dt>Order date</dt>
                  <dd>{formatDate(order.date)}</dd>
                </div>
                <div>
                  <dt>Company</dt>
                  <dd>{order.company}</dd>
                </div>
                <div>
                  <dt>Item description</dt>
                  <dd>{order.itemDescription}</dd>
                </div>
                <div>
                  <dt>Quantity</dt>
                  <dd>{formatQty(order.qty)}</dd>
                </div>
                <div>
                  <dt>Unit price</dt>
                  <dd>{formatCurrency(order.price)}</dd>
                </div>
                <div>
                  <dt>Item total</dt>
                  <dd>{formatCurrency(order.itemTotal)}</dd>
                </div>
                <div>
                  <dt>Delivery charges</dt>
                  <dd>{formatCurrency(order.deliveryCharges)}</dd>
                </div>
                <div>
                  <dt>Grand total</dt>
                  <dd>
                    <strong>{formatCurrency(order.grandTotal)}</strong>
                  </dd>
                </div>
                <div className="bo-span-2">
                  <dt>Billing address</dt>
                  <dd className="bo-address-full">{order.address || "—"}</dd>
                </div>
              </dl>
            </div>

            <div className="admin-panel">
              <h2>Company registration</h2>
              <dl className="bo-detail-grid">
                <div>
                  <dt>Company name</dt>
                  <dd>{order.companyName}</dd>
                </div>
                <div>
                  <dt>FSSAI Registration</dt>
                  <dd>{order.fssaiRegistration}</dd>
                </div>
                <div>
                  <dt>Udyam Registration</dt>
                  <dd>{order.udyamRegistration}</dd>
                </div>
              </dl>
            </div>

            <div className="admin-panel">
              <h2>Invoice</h2>
              <dl className="bo-detail-grid">
                <div>
                  <dt>Status</dt>
                  <dd>
                    {order.invoiceGenerated ? (
                      <span className="bo-badge ok">Generated</span>
                    ) : (
                      <span className="bo-badge off">Not generated</span>
                    )}
                  </dd>
                </div>
                <div>
                  <dt>Invoice number</dt>
                  <dd>{order.invoiceNumber || "—"}</dd>
                </div>
                <div>
                  <dt>Generated at</dt>
                  <dd>{order.invoiceGeneratedAt ? formatDateTime(order.invoiceGeneratedAt) : "—"}</dd>
                </div>
              </dl>

              <div className="admin-form-actions">
                <button
                  className="button button-primary"
                  type="button"
                  onClick={() => setInvoiceOpen(true)}
                  disabled={busy !== "" || deleting}
                >
                  {order.invoiceGenerated ? "Preview invoice" : "Generate invoice"}
                </button>
                <button
                  className="button button-light"
                  type="button"
                  onClick={handleDownload}
                  disabled={busy !== "" || deleting}
                >
                  {busy === "download" ? "Downloading…" : "Download PDF"}
                </button>
                <button
                  className="button button-light"
                  type="button"
                  onClick={handlePrint}
                  disabled={busy !== "" || deleting}
                >
                  {busy === "print" ? "Opening…" : "Print PDF"}
                </button>
                <button
                  className="button button-light bo-danger-btn"
                  type="button"
                  onClick={remove}
                  disabled={deleting || busy !== ""}
                >
                  {deleting ? "Deleting…" : "Delete"}
                </button>
              </div>
            </div>
          </>
        )}
      </div>

      {invoiceOpen && (
        <BulkOrderInvoiceModal
          bulkOrderId={id}
          onClose={() => {
            setInvoiceOpen(false);
            setReloadKey((key) => key + 1);
          }}
        />
      )}
    </AdminLayout>
  );
}
