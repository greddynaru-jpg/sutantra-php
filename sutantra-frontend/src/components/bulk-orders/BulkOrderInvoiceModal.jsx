import { useEffect, useState } from "react";
import { createPortal } from "react-dom";
import {
  downloadBulkOrderInvoice,
  getBulkOrderInvoice,
  openBulkOrderInvoicePdf
} from "../../services/bulkOrdersApi";
import BulkOrderInvoiceDocument from "./BulkOrderInvoiceDocument";

/**
 * Modal that previews a Bulk Order invoice and offers PDF download/print.
 *
 * Opening the preview also guarantees an invoice number exists on the backend
 * (first call assigns it, later calls reuse it), so the parent can refresh the
 * order afterwards to show the tracked invoice number.
 */
export default function BulkOrderInvoiceModal({ bulkOrderId, onClose }) {
  const [invoice, setInvoice] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState("");

  useEffect(() => {
    let active = true;
    setLoading(true);
    setError("");

    getBulkOrderInvoice(bulkOrderId)
      .then((payload) => {
        if (active) setInvoice(payload?.data ?? payload);
      })
      .catch((err) => {
        if (active) setError(err.message || "Unable to load the invoice.");
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [bulkOrderId]);

  useEffect(() => {
    const handleKey = (event) => {
      if (event.key === "Escape") onClose();
    };

    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    window.addEventListener("keydown", handleKey);

    return () => {
      document.body.style.overflow = previousOverflow;
      window.removeEventListener("keydown", handleKey);
    };
  }, [onClose]);

  async function handleDownload() {
    setBusy("download");
    setError("");

    try {
      await downloadBulkOrderInvoice(bulkOrderId, invoice?.invoiceNumber);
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
      await openBulkOrderInvoicePdf(bulkOrderId);
    } catch (err) {
      setError(err.message || "Unable to open the printable invoice.");
    } finally {
      setBusy("");
    }
  }

  return createPortal(
    <div
      className="bo-modal-backdrop"
      role="presentation"
      onMouseDown={(event) => {
        if (event.target === event.currentTarget) onClose();
      }}
    >
      <div className="bo-modal" role="dialog" aria-modal="true" aria-label="Bulk order invoice">
        <div className="bo-modal-header">
          <h2>Invoice</h2>
          <button type="button" className="bo-icon-btn" onClick={onClose} aria-label="Close invoice">
            ×
          </button>
        </div>

        <div className="bo-modal-body">
          {loading ? (
            <p className="bo-empty">Loading invoice…</p>
          ) : error && !invoice ? (
            <div className="bo-alert bo-alert-error" role="alert">
              {error}
            </div>
          ) : (
            <BulkOrderInvoiceDocument invoice={invoice} />
          )}

          {error && invoice ? (
            <div className="bo-alert bo-alert-error" role="alert" style={{ marginTop: 12 }}>
              {error}
            </div>
          ) : null}
        </div>

        <div className="bo-modal-actions">
          <button type="button" className="button button-light" onClick={onClose}>
            Close
          </button>
          <button
            type="button"
            className="button button-light"
            onClick={handlePrint}
            disabled={!invoice || busy === "print"}
          >
            {busy === "print" ? "Opening…" : "Print PDF"}
          </button>
          <button
            type="button"
            className="button button-primary"
            onClick={handleDownload}
            disabled={!invoice || busy === "download"}
          >
            {busy === "download" ? "Downloading…" : "Download PDF"}
          </button>
        </div>
      </div>
    </div>,
    document.body
  );
}
