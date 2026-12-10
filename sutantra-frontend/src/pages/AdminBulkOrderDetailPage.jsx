import { useEffect, useState } from "react";
import { Link, useLocation, useNavigate, useParams } from "react-router-dom";
import AdminLayout from "../components/AdminLayout";
import BulkOrderInvoiceModal from "../components/bulk-orders/BulkOrderInvoiceModal";
import {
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

  return (
    <AdminLayout
      title={order ? `Bulk Order #${order.id}` : "Bulk Order"}
      subtitle="Saved seller details, customer details and invoice."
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
              <h2>Seller Details</h2>
              <dl className="bo-detail-grid">
                <div>
                  <dt>Seller Name</dt>
                  <dd>{order.sellerName || "—"}</dd>
                </div>
                <div>
                  <dt>Phone Number</dt>
                  <dd>{order.sellerPhone || "—"}</dd>
                </div>
                <div>
                  <dt>FSSAI Registration No</dt>
                  <dd>{order.fssaiRegistration || "—"}</dd>
                </div>
                <div>
                  <dt>Udyam Registration No</dt>
                  <dd>{order.udyamRegistration || "—"}</dd>
                </div>
                <div className="bo-span-2">
                  <dt>Seller Address</dt>
                  <dd className="bo-address-full">{order.sellerAddress || "—"}</dd>
                </div>
              </dl>
            </div>

            <div className="admin-panel">
              <h2>Customer / Company Details</h2>
              <dl className="bo-detail-grid">
                <div>
                  <dt>Company / Billed To</dt>
                  <dd>{order.company}</dd>
                </div>
                <div className="bo-span-2">
                  <dt>Billing Address</dt>
                  <dd className="bo-address-full">{order.address || "—"}</dd>
                </div>
              </dl>
            </div>

            <div className="admin-panel">
              <h2>Order Details</h2>
              <dl className="bo-detail-grid">
                <div>
                  <dt>Order Date</dt>
                  <dd>{formatDate(order.date)}</dd>
                </div>
                <div className="bo-span-2">
                  <dt>Item Description</dt>
                  <dd>{order.itemDescription}</dd>
                </div>
                <div>
                  <dt>Quantity</dt>
                  <dd>{formatQty(order.qty)}</dd>
                </div>
                <div>
                  <dt>Unit Price</dt>
                  <dd>{formatCurrency(order.price)}</dd>
                </div>
                <div>
                  <dt>Item Total</dt>
                  <dd>{formatCurrency(order.itemTotal)}</dd>
                </div>
                <div>
                  <dt>Delivery Charges</dt>
                  <dd>{formatCurrency(order.deliveryCharges)}</dd>
                </div>
                <div>
                  <dt>Grand Total</dt>
                  <dd>
                    <strong>{formatCurrency(order.grandTotal)}</strong>
                  </dd>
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
                  <dt>Invoice Number</dt>
                  <dd>{order.invoiceNumber || "—"}</dd>
                </div>
                <div>
                  <dt>Generated At</dt>
                  <dd>{order.invoiceGeneratedAt ? formatDateTime(order.invoiceGeneratedAt) : "—"}</dd>
                </div>
              </dl>

              <div className="admin-form-actions">
                <button
                  className="button button-primary"
                  type="button"
                  onClick={() => setInvoiceOpen(true)}
                  disabled={busy !== ""}
                >
                  {order.invoiceGenerated ? "Preview Invoice" : "Generate Invoice"}
                </button>
                <button
                  className="button button-light"
                  type="button"
                  onClick={handleDownload}
                  disabled={busy !== ""}
                >
                  {busy === "download" ? "Downloading…" : "Download PDF"}
                </button>
                <button
                  className="button button-light"
                  type="button"
                  onClick={handlePrint}
                  disabled={busy !== ""}
                >
                  {busy === "print" ? "Opening…" : "Print"}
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
