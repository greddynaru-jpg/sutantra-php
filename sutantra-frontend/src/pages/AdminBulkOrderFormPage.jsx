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
  delivery_charges: "0",
  seller_name: "LMN HOME FOODS",
  seller_address: "",
  seller_phone: "",
  fssai_registration: "23626028000989",
  udyam_registration: "UDYAM-TS-09-0258019"
};

export default function AdminBulkOrderFormPage() {
  const { id } = useParams();
  const navigate = useNavigate();
  const isEdit = Boolean(id);

  const [form, setForm] = useState(EMPTY_FORM);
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
          delivery_charges: order.deliveryCharges != null ? String(order.deliveryCharges) : "0",
          seller_name: order.sellerName || "LMN HOME FOODS",
          seller_address: order.sellerAddress || "",
          seller_phone: order.sellerPhone || "",
          fssai_registration: order.fssaiRegistration || "23626028000989",
          udyam_registration: order.udyamRegistration || "UDYAM-TS-09-0258019"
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
      delivery_charges: Number(form.delivery_charges || 0),
      seller_name: form.seller_name.trim() || "LMN HOME FOODS",
      seller_address: form.seller_address.trim() === "" ? null : form.seller_address,
      seller_phone: form.seller_phone.trim() === "" ? null : form.seller_phone.trim(),
      fssai_registration: form.fssai_registration.trim() || "23626028000989",
      udyam_registration: form.udyam_registration.trim() || "UDYAM-TS-09-0258019"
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
          ? "Update the bulk order. Amounts are recalculated on the server."
          : "Enter a corporate bulk order manually."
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
            <section className="bo-form-section">
              <h2>Seller Details</h2>
              <p className="bo-form-note">
                These details are saved with this order and printed on the invoice.
              </p>

              <div className="admin-form-grid">
                <label className="admin-label">
                  Seller Name
                  <input
                    type="text"
                    maxLength={200}
                    placeholder="LMN HOME FOODS"
                    value={form.seller_name}
                    onChange={(event) => setField("seller_name", event.target.value)}
                  />
                </label>

                <label className="admin-label">
                  Phone Number
                  <input
                    type="tel"
                    maxLength={30}
                    inputMode="tel"
                    placeholder="LMN HOME FOODS business phone"
                    value={form.seller_phone}
                    onChange={(event) => setField("seller_phone", event.target.value)}
                  />
                </label>

                <label className="admin-label">
                  FSSAI Registration No
                  <input
                    type="text"
                    maxLength={100}
                    placeholder="23626028000989"
                    value={form.fssai_registration}
                    onChange={(event) => setField("fssai_registration", event.target.value)}
                  />
                </label>

                <label className="admin-label">
                  Udyam Registration No
                  <input
                    type="text"
                    maxLength={100}
                    placeholder="UDYAM-TS-09-0258019"
                    value={form.udyam_registration}
                    onChange={(event) => setField("udyam_registration", event.target.value)}
                  />
                </label>

                <label className="admin-label admin-span-2">
                  Seller Address
                  <textarea
                    rows={3}
                    maxLength={2000}
                    placeholder={"Seller address printed on the invoice\nStreet, area\nCity, state, PIN"}
                    value={form.seller_address}
                    onChange={(event) => setField("seller_address", event.target.value)}
                  />
                </label>
              </div>
            </section>

            <section className="bo-form-section">
              <h2>Order Details</h2>

              <div className="admin-form-grid">
                <label className="admin-label">
                  Order Date <span aria-hidden="true">*</span>
                  <IndianDateInput
                    value={form.date}
                    onChange={(value) => setField("date", value)}
                    aria-invalid={fieldError("date") ? "true" : "false"}
                  />
                  {fieldError("date") && <span className="bo-field-error">{fieldError("date")}</span>}
                </label>

                <label className="admin-label">
                  Company / Billed To
                  <input
                    type="text"
                    maxLength={150}
                    placeholder="ENOVIX"
                    value={form.company}
                    onChange={(event) => setField("company", event.target.value)}
                  />
                </label>

                <label className="admin-label admin-span-2">
                  Billing Address
                  <textarea
                    rows={4}
                    maxLength={2000}
                    placeholder={"Customer billing address\nStreet, area\nCity, state, PIN"}
                    value={form.address}
                    onChange={(event) => setField("address", event.target.value)}
                  />
                  <span className="admin-cell-muted">Line breaks are preserved on the invoice.</span>
                </label>

                <label className="admin-label admin-span-2">
                  Item Description <span aria-hidden="true">*</span>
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
                  Unit Price (₹) <span aria-hidden="true">*</span>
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
                  Delivery Charges (₹)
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
                  <span>Item Total (Qty × Price)</span>
                  <strong>{formatCurrency(itemTotal)}</strong>
                </div>
                <div className="bo-calc-card">
                  <span>Delivery Charges</span>
                  <strong>{formatCurrency(deliveryNumber)}</strong>
                </div>
                <div className="bo-calc-card bo-calc-total">
                  <span>Grand Total</span>
                  <strong>{formatCurrency(grandTotal)}</strong>
                </div>
              </div>
            </section>

            <div className="admin-form-actions">
              <button className="button button-primary" type="submit" disabled={saving}>
                {saving ? "Saving…" : isEdit ? "Save Changes" : "Save Bulk Order"}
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
