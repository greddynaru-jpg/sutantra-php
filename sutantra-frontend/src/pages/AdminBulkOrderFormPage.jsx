import { useEffect, useState } from "react";
import { Link, useNavigate, useParams } from "react-router-dom";
import AdminLayout from "../components/AdminLayout";
import IndianDateInput from "../components/IndianDateInput";
import {
  createBulkOrder,
  getBulkOrder,
  updateBulkOrder
} from "../services/bulkOrdersApi";
import { formatCurrency, todayIso } from "../utils/indianFormat";
import "../styles/bulk-orders.css";

const EMPTY_FORM = {
  date: todayIso(),
  company: "ENOVIX",
  address: "",
  item_description: "",
  qty: "",
  price: "",
  delivery_charges: "0"
};

const DEFAULT_ISSUER = {
  companyName: "LMN HOME FOODS",
  fssaiRegistration: "23626028000989",
  udyamRegistration: "UDYAM-TS-09-0258019"
};

export default function AdminBulkOrderFormPage() {
  const { id } = useParams();
  const navigate = useNavigate();
  const isEdit = Boolean(id);

  const [form, setForm] = useState(EMPTY_FORM);
  const [issuer, setIssuer] = useState(DEFAULT_ISSUER);
  const [loading, setLoading] = useState(isEdit);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [clientErrors, setClientErrors] = useState({});
  const [serverErrors, setServerErrors] = useState({});

  useEffect(() => {
    if (!isEdit) return undefined;

    let active = true;
    setLoading(true);
    setError("");

    getBulkOrder(id)
      .then((payload) => {
        if (!active) return;
        const order = payload?.data ?? payload;

        setForm({
          date: order.date || todayIso(),
          company: order.company || "ENOVIX",
          address: order.address || "",
          item_description: order.itemDescription || "",
          qty: order.qty != null ? String(order.qty) : "",
          price: order.price != null ? String(order.price) : "",
          delivery_charges: order.deliveryCharges != null ? String(order.deliveryCharges) : "0"
        });

        setIssuer({
          companyName: order.companyName || DEFAULT_ISSUER.companyName,
          fssaiRegistration: order.fssaiRegistration || DEFAULT_ISSUER.fssaiRegistration,
          udyamRegistration: order.udyamRegistration || DEFAULT_ISSUER.udyamRegistration
        });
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
  }, [id, isEdit]);

  function setField(field, value) {
    setForm((previous) => ({ ...previous, [field]: value }));
    setClientErrors((previous) => ({ ...previous, [field]: undefined }));
    setServerErrors((previous) => ({ ...previous, [field]: undefined }));
  }

  function validate() {
    const errors = {};

    if (!form.date) errors.date = "Order date is required.";
    if (!form.item_description.trim()) errors.item_description = "Item description is required.";
    if (!(Number(form.qty) > 0)) errors.qty = "Quantity must be greater than zero.";
    if (form.price === "" || Number(form.price) < 0 || Number.isNaN(Number(form.price))) {
      errors.price = "Unit price must be zero or more.";
    }
    if (
      form.delivery_charges === "" ||
      Number(form.delivery_charges) < 0 ||
      Number.isNaN(Number(form.delivery_charges))
    ) {
      errors.delivery_charges = "Delivery charges must be zero or more.";
    }

    return errors;
  }

  function fieldError(field) {
    return clientErrors[field] || serverErrors?.[field]?.[0] || "";
  }

  async function submit(event) {
    event.preventDefault();
    setError("");
    setServerErrors({});

    const errors = validate();
    setClientErrors(errors);
    if (Object.keys(errors).length > 0) return;

    setSaving(true);

    const payload = {
      date: form.date,
      company: form.company.trim() || "ENOVIX",
      address: form.address.trim() === "" ? null : form.address,
      item_description: form.item_description.trim(),
      qty: Number(form.qty),
      price: Number(form.price),
      delivery_charges: Number(form.delivery_charges || 0)
    };

    try {
      const response = isEdit
        ? await updateBulkOrder(id, payload)
        : await createBulkOrder(payload);

      const saved = response?.data ?? response;

      navigate(`/admin/bulk-orders/${saved.id}`, {
        state: { notice: isEdit ? "Bulk order updated successfully." : "Bulk order created successfully." }
      });
    } catch (err) {
      setError(err.message || "Unable to save the bulk order.");
      if (err.errors) setServerErrors(err.errors);
    } finally {
      setSaving(false);
    }
  }

  const qtyNumber = Number(form.qty) || 0;
  const priceNumber = Number(form.price) || 0;
  const deliveryNumber = Number(form.delivery_charges) || 0;
  const itemTotal = qtyNumber > 0 && priceNumber >= 0 ? qtyNumber * priceNumber : 0;
  const grandTotal = itemTotal + (deliveryNumber > 0 ? deliveryNumber : 0);

  const cancelTo = isEdit ? `/admin/bulk-orders/${id}` : "/admin/bulk-orders";

  return (
    <AdminLayout
      title={isEdit ? "Edit Bulk Order" : "Add Bulk Order"}
      subtitle={
        isEdit
          ? "Update the corporate bulk order. Amounts are recalculated on the server."
          : "Enter a corporate bulk order manually. The issuer details are populated automatically."
      }
      actions={
        <Link className="button button-light" to="/admin/bulk-orders">
          Back to Bulk Orders
        </Link>
      }
    >
      <div className="bo-page">
        {error && (
          <div className="notice error" role="alert">
            {error}
          </div>
        )}

        {loading ? (
          <div className="admin-panel">
            <p className="admin-empty">Loading bulk order…</p>
          </div>
        ) : (
          <form className="admin-panel admin-form" onSubmit={submit} noValidate>
            <h2>Order details</h2>

            <div className="admin-form-grid">
              <label className="admin-label">
                Date <span aria-hidden="true">*</span>
                <IndianDateInput
                  value={form.date}
                  onChange={(value) => setField("date", value)}
                  aria-invalid={fieldError("date") ? "true" : "false"}
                />
                {fieldError("date") && <span className="bo-field-error">{fieldError("date")}</span>}
              </label>

              <label className="admin-label">
                Company
                <input
                  type="text"
                  maxLength={150}
                  placeholder="ENOVIX"
                  value={form.company}
                  onChange={(event) => setField("company", event.target.value)}
                />
              </label>

              <label className="admin-label admin-span-2">
                Address
                <textarea
                  rows={4}
                  maxLength={2000}
                  placeholder={"Customer billing address\nStreet, area\nCity, state, PIN"}
                  value={form.address}
                  onChange={(event) => setField("address", event.target.value)}
                />
                <span className="admin-cell-muted">
                  Billing address printed on the invoice. Line breaks are preserved.
                </span>
              </label>

              <label className="admin-label admin-span-2">
                Item description <span aria-hidden="true">*</span>
                <input
                  type="text"
                  maxLength={255}
                  placeholder="Premium Basmati Rice - 25kg pack"
                  value={form.item_description}
                  onChange={(event) => setField("item_description", event.target.value)}
                  aria-invalid={fieldError("item_description") ? "true" : "false"}
                />
                {fieldError("item_description") && (
                  <span className="bo-field-error">{fieldError("item_description")}</span>
                )}
              </label>

              <label className="admin-label">
                Quantity <span aria-hidden="true">*</span>
                <input
                  type="number"
                  min="0.01"
                  step="0.01"
                  inputMode="decimal"
                  value={form.qty}
                  onChange={(event) => setField("qty", event.target.value)}
                  aria-invalid={fieldError("qty") ? "true" : "false"}
                />
                {fieldError("qty") && <span className="bo-field-error">{fieldError("qty")}</span>}
              </label>

              <label className="admin-label">
                Unit price (₹) <span aria-hidden="true">*</span>
                <input
                  type="number"
                  min="0"
                  step="0.01"
                  inputMode="decimal"
                  value={form.price}
                  onChange={(event) => setField("price", event.target.value)}
                  aria-invalid={fieldError("price") ? "true" : "false"}
                />
                {fieldError("price") && <span className="bo-field-error">{fieldError("price")}</span>}
              </label>

              <label className="admin-label">
                Delivery charges (₹)
                <input
                  type="number"
                  min="0"
                  step="0.01"
                  inputMode="decimal"
                  value={form.delivery_charges}
                  onChange={(event) => setField("delivery_charges", event.target.value)}
                  aria-invalid={fieldError("delivery_charges") ? "true" : "false"}
                />
                {fieldError("delivery_charges") && (
                  <span className="bo-field-error">{fieldError("delivery_charges")}</span>
                )}
              </label>
            </div>

            <div className="bo-calc-grid" aria-live="polite">
              <div className="bo-calc-card">
                <span>Item total (Qty × Price)</span>
                <strong>{formatCurrency(itemTotal)}</strong>
              </div>
              <div className="bo-calc-card">
                <span>Delivery charges</span>
                <strong>{formatCurrency(deliveryNumber)}</strong>
              </div>
              <div className="bo-calc-card bo-calc-total">
                <span>Grand total</span>
                <strong>{formatCurrency(grandTotal)}</strong>
              </div>
            </div>

            <div className="bo-issuer-box" aria-label="Automatically populated issuer details">
              <strong>Invoice issuer (auto-populated)</strong>
              <span>Company name: {issuer.companyName}</span>
              <span>FSSAI Registration: {issuer.fssaiRegistration}</span>
              <span>Udyam Registration: {issuer.udyamRegistration}</span>
              <span>These seller details are applied automatically and are not edited here.</span>
            </div>

            <div className="admin-form-actions">
              <button className="button button-primary" type="submit" disabled={saving}>
                {saving ? "Saving…" : isEdit ? "Save changes" : "Create bulk order"}
              </button>
              <Link className="button button-light" to={cancelTo}>
                Cancel
              </Link>
            </div>
          </form>
        )}
      </div>
    </AdminLayout>
  );
}
