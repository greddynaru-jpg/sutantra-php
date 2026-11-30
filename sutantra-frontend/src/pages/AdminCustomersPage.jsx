import { useEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";
import AdminLayout from "../components/AdminLayout";
import UserLinkField from "../components/admin/UserLinkField";
import {
  createCustomer,
  getAdminCustomers,
  setCustomerStatus,
  updateCustomer
} from "../services/api";

const EMPTY = {
  name: "",
  phone: "",
  email: "",
  status: "ACTIVE",
  userId: null,
  billingName: "",
  billingPhone: "",
  billingEmail: "",
  billingAddress: "",
  billingCity: "",
  billingState: "",
  billingPincode: "",
  deliverySameAsBilling: true,
  deliveryName: "",
  deliveryPhone: "",
  deliveryAddress: "",
  deliveryCity: "",
  deliveryState: "",
  deliveryPincode: "",
  notes: ""
};

const CUSTOMER_STYLES = `
.cust-root { --cust-ink:#172033; --cust-muted:#64748b; --cust-line:#e6eaf1; --cust-brand:#3b5bdb; --cust-soft:#f5f7fb; --cust-good:#0f9960; --cust-warn:#b45309; width:100%; max-width:100%; }
.cust-root * { box-sizing:border-box; }
.cust-add { display:inline-flex; align-items:center; justify-content:center; gap:8px; min-height:48px; padding:0 18px; border:0; border-radius:12px; background:#3b5bdb; color:#fff; font-weight:650; font-size:14px; cursor:pointer; box-shadow:0 6px 16px rgba(59,91,219,.2); }
.cust-add:hover { background:#314dc4; }
.cust-root .cust-panel { background:#fff; border:1px solid var(--cust-line); border-radius:16px; box-shadow:0 6px 20px rgba(23,32,51,.04); padding:16px; margin-bottom:14px; }
.cust-root .cust-panel-head { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; margin-bottom:14px; }
.cust-root .cust-panel-title { margin:0; font-size:16px; font-weight:700; letter-spacing:.01em; color:var(--cust-ink); }
.cust-root .cust-toolbar { display:flex; flex-direction:column; gap:10px; margin-bottom:14px; }
.cust-root .cust-search { position:relative; display:block; width:100%; }
.cust-root .cust-search input { width:100%; min-height:48px; padding:0 54px 0 14px; border:1px solid var(--cust-line); border-radius:12px; font-size:16px; background:#fff; color:var(--cust-ink); }
.cust-root .cust-search input::placeholder { color:#94a3b8; }
.cust-root .cust-search input:focus { outline:2px solid #c7d2fe; outline-offset:1px; border-color:#a5b4fc; }
.cust-root .cust-search-btn { position:absolute; top:2px; right:2px; display:grid; place-items:center; width:44px; height:44px; border:0; border-radius:10px; background:transparent; color:var(--cust-brand); cursor:pointer; }
.cust-root .cust-search-btn:hover { background:#eef2ff; }
.cust-root .cust-search-btn:focus-visible { outline:2px solid var(--cust-brand); outline-offset:1px; }
.cust-root .cust-status-filter { min-height:48px; width:100%; padding:0 12px; border:1px solid var(--cust-line); border-radius:12px; font-size:16px; background:#fff; color:var(--cust-ink); }
.cust-root .cust-cards { display:grid; grid-template-columns:minmax(0,1fr); gap:10px; }
.cust-root .cust-card { display:flex; align-items:center; gap:12px; min-width:0; border:1px solid var(--cust-line); border-radius:14px; background:#fff; padding:14px; box-shadow:0 2px 10px rgba(23,32,51,.04); }
.cust-root .cust-card-main { flex:1 1 auto; min-width:0; }
.cust-root .cust-card-title { display:flex; align-items:center; gap:8px; flex-wrap:wrap; min-width:0; }
.cust-root .cust-card-name { margin:0; font-size:15px; font-weight:700; line-height:1.3; color:var(--cust-ink); overflow-wrap:anywhere; }
.cust-root .cust-card-phone { margin:4px 0 0; font-size:13px; color:var(--cust-muted); overflow-wrap:anywhere; }
.cust-root .cust-card-actions { display:flex; gap:6px; flex:0 0 auto; }
.cust-root .cust-status { display:inline-flex; align-items:center; min-height:26px; padding:0 9px; border-radius:999px; font-size:11px; font-weight:700; background:#eefbf4; color:var(--cust-good); white-space:nowrap; }
.cust-root .cust-status.off { background:#fff4e5; color:var(--cust-warn); }
.cust-root .cust-icon-btn { display:grid; place-items:center; width:44px; height:44px; border:1px solid var(--cust-line); border-radius:12px; background:#fff; color:var(--cust-brand); cursor:pointer; transition:background .15s ease, border-color .15s ease; }
.cust-root .cust-icon-btn:hover { background:#eef2ff; border-color:#c7d2fe; }
.cust-root .cust-icon-btn:focus-visible { outline:2px solid var(--cust-brand); outline-offset:2px; }
.cust-root .cust-table-wrap { display:none; }
.cust-root .cust-empty { padding:34px 16px; text-align:center; color:var(--cust-muted); font-size:13px; }
.cust-root .cust-form { display:grid; grid-template-columns:minmax(0,1fr); gap:14px; }
.cust-root .cust-section { min-width:0; margin:0; border:1px solid var(--cust-line); border-radius:12px; padding:14px; }
.cust-root .cust-section legend { padding:0 7px; font-size:12px; font-weight:700; color:var(--cust-brand); }
.cust-root .cust-section-grid { display:grid; grid-template-columns:minmax(0,1fr); gap:12px; }
.cust-root .cust-form .admin-label { display:flex; flex-direction:column; gap:6px; min-width:0; font-size:12px; font-weight:650; color:var(--cust-ink); }
.cust-root .cust-form input[type="text"], .cust-root .cust-form input[type="tel"], .cust-root .cust-form input[type="email"], .cust-root .cust-form select, .cust-root .cust-form textarea { width:100%; min-height:46px; padding:10px 12px; border:1px solid var(--cust-line); border-radius:10px; font-size:16px; font-family:inherit; background:#fff; color:var(--cust-ink); }
.cust-root .cust-form textarea { min-height:76px; resize:vertical; }
.cust-root .cust-form small { color:var(--cust-muted); font-size:11px; font-weight:500; line-height:1.4; }
.cust-root .cust-span-2 { grid-column:auto; }
.cust-root .cust-check { flex-direction:row !important; align-items:center; min-height:44px; }
.cust-root .cust-check input { width:20px; height:20px; min-height:20px; padding:0; accent-color:var(--cust-brand); }
.cust-root .cust-required { color:#dc2626; }
.cust-root .cust-form-actions { display:flex; flex-direction:column; gap:10px; }
.cust-root .cust-form-actions button { min-height:48px; border:1px solid var(--cust-line); border-radius:10px; padding:10px 16px; font-size:14px; font-weight:650; cursor:pointer; background:#fff; color:var(--cust-ink); }
.cust-root .cust-form-actions .cust-primary { border-color:var(--cust-brand); background:var(--cust-brand); color:#fff; }
.cust-root .cust-form-actions button:disabled { opacity:.55; cursor:not-allowed; }
.cust-tip { position:fixed; z-index:2147483647; transform:translate(-50%,-100%); background:#172033; color:#fff; border-radius:7px; padding:6px 9px; font-size:11px; font-weight:600; line-height:1.25; white-space:nowrap; pointer-events:none; box-shadow:0 6px 18px rgba(15,23,42,.24); }
.cust-tip.is-below { transform:translate(-50%,0); }
.cust-tip::after { content:""; position:absolute; left:50%; bottom:-5px; width:8px; height:8px; background:#172033; transform:translateX(-50%) rotate(45deg); }
.cust-tip.is-below::after { bottom:auto; top:-5px; }
@media (min-width:600px) {
  .cust-root .cust-section-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
  .cust-root .cust-form-actions { flex-direction:row; }
  .cust-root .cust-panel { padding:18px; }
}
@media (min-width:900px) {
  .cust-root .cust-toolbar { flex-direction:row; align-items:center; }
  .cust-root .cust-search { flex:1 1 340px; }
  .cust-root .cust-search input { min-height:44px; font-size:13px; }
  .cust-root .cust-status-filter { width:180px; flex:0 0 180px; min-height:44px; font-size:13px; }
  .cust-root .cust-cards { display:none; }
  .cust-root .cust-table-wrap { display:block; border:1px solid var(--cust-line); border-radius:12px; }
  .cust-root .cust-table { display:table; width:100%; min-width:0; table-layout:fixed; border-collapse:collapse; font-size:13px; }
  .cust-root .cust-table th { text-align:left; padding:11px 14px; background:var(--cust-soft); color:var(--cust-muted); font-size:11px; text-transform:uppercase; letter-spacing:.06em; border-bottom:1px solid var(--cust-line); }
  .cust-root .cust-table th:nth-child(1) { width:40%; }
  .cust-root .cust-table th:nth-child(2) { width:25%; }
  .cust-root .cust-table th:nth-child(3) { width:15%; }
  .cust-root .cust-table th:nth-child(4) { width:20%; }
  .cust-root .cust-table td { padding:12px 14px; border-bottom:1px solid #f0f2f7; vertical-align:middle; color:var(--cust-ink); overflow-wrap:anywhere; }
  .cust-root .cust-table tbody tr:last-child td { border-bottom:0; }
  .cust-root .cust-table tbody tr:hover { background:#fbfcff; }
  .cust-root .cust-table-name { font-weight:700; }
  .cust-root .cust-table-actions { display:flex; justify-content:flex-end; gap:6px; }
  .cust-root .cust-form { grid-template-columns:repeat(2,minmax(0,1fr)); }
}
`;

function nullable(value) {
  return value === "" ? null : value;
}

function Icon({ name, size = 16 }) {
  const common = {
    width: size,
    height: size,
    viewBox: "0 0 24 24",
    fill: "none",
    stroke: "currentColor",
    strokeWidth: 1.8,
    strokeLinecap: "round",
    strokeLinejoin: "round",
    "aria-hidden": true
  };

  if (name === "plus") return <svg {...common}><path d="M12 5v14M5 12h14" /></svg>;
  if (name === "search") return <svg {...common}><circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" /></svg>;
  if (name === "edit") return <svg {...common}><path d="M12 20h9" /><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z" /></svg>;
  if (name === "power") return <svg {...common}><path d="M12 3v9" /><path d="M6.35 6.35a8 8 0 1 0 11.3 0" /></svg>;
  return null;
}

export default function AdminCustomersPage() {
  const [customers, setCustomers] = useState([]);
  const [search, setSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState(false);
  const [form, setForm] = useState(null);
  const [tip, setTip] = useState(null);
  const tipTimer = useRef(null);
  const tipHideTimer = useRef(null);

  useEffect(() => {
    load();
  }, []);

  useEffect(() => {
    const hide = () => setTip(null);
    window.addEventListener("scroll", hide, true);
    window.addEventListener("resize", hide);
    return () => {
      window.removeEventListener("scroll", hide, true);
      window.removeEventListener("resize", hide);
      clearTimeout(tipTimer.current);
      clearTimeout(tipHideTimer.current);
    };
  }, []);

  async function load(term = search, status = statusFilter) {
    try {
      setLoading(true);
      const list = await getAdminCustomers({ search: term, status });
      setCustomers(Array.isArray(list) ? list : []);
    } catch (loadError) {
      setError(loadError.message || "Unable to load customers.");
    } finally {
      setLoading(false);
    }
  }

  function scheduleTip(label, event, delay = 220) {
    clearTimeout(tipTimer.current);
    clearTimeout(tipHideTimer.current);
    const rect = event.currentTarget.getBoundingClientRect();
    tipTimer.current = setTimeout(() => {
      const below = rect.top < 52;
      setTip({
        label,
        left: Math.min(Math.max(rect.left + rect.width / 2, 72), window.innerWidth - 72),
        top: below ? rect.bottom + 8 : rect.top - 8,
        below
      });
    }, delay);
  }

  function hideTip() {
    clearTimeout(tipTimer.current);
    clearTimeout(tipHideTimer.current);
    setTip(null);
  }

  function queueTipHide() {
    clearTimeout(tipHideTimer.current);
    tipHideTimer.current = setTimeout(() => setTip(null), 1400);
  }

  function tipProps(label) {
    return {
      onMouseEnter: (event) => scheduleTip(label, event),
      onMouseLeave: hideTip,
      onFocus: (event) => scheduleTip(label, event, 120),
      onBlur: hideTip,
      onTouchStart: (event) => scheduleTip(label, event, 0),
      onTouchEnd: queueTipHide
    };
  }

  function openCreate() {
    hideTip();
    setError("");
    setNotice("");
    setForm({ ...EMPTY });
  }

  function openEdit(customer) {
    hideTip();
    setError("");
    setNotice("");
    setForm({
      id: customer.id,
      customerCode: customer.customerCode || "",
      name: customer.name || "",
      phone: customer.phone || "",
      email: customer.email || "",
      status: customer.status || "ACTIVE",
      userId: customer.userId ?? null,
      billingName: customer.billingName || "",
      billingPhone: customer.billingPhone || "",
      billingEmail: customer.billingEmail || "",
      billingAddress: customer.billingAddress || "",
      billingCity: customer.billingCity || "",
      billingState: customer.billingState || "",
      billingPincode: customer.billingPincode || "",
      deliverySameAsBilling: customer.deliverySameAsBilling !== false,
      deliveryName: customer.deliveryName || "",
      deliveryPhone: customer.deliveryPhone || "",
      deliveryAddress: customer.deliveryAddress || "",
      deliveryCity: customer.deliveryCity || "",
      deliveryState: customer.deliveryState || "",
      deliveryPincode: customer.deliveryPincode || "",
      notes: customer.notes || ""
    });
  }

  function closeForm() {
    setForm(null);
  }

  function setField(key, value) {
    setForm((current) => ({ ...current, [key]: value }));
  }

  function payload() {
    return {
      name: form.name,
      phone: nullable(form.phone),
      email: nullable(form.email),
      status: form.status,
      user_id: form.userId ?? null,
      billing_name: nullable(form.billingName),
      billing_phone: nullable(form.billingPhone),
      billing_email: nullable(form.billingEmail),
      billing_address: nullable(form.billingAddress),
      billing_city: nullable(form.billingCity),
      billing_state: nullable(form.billingState),
      billing_pincode: nullable(form.billingPincode),
      delivery_same_as_billing: form.deliverySameAsBilling,
      delivery_name: nullable(form.deliveryName),
      delivery_phone: nullable(form.deliveryPhone),
      delivery_address: nullable(form.deliveryAddress),
      delivery_city: nullable(form.deliveryCity),
      delivery_state: nullable(form.deliveryState),
      delivery_pincode: nullable(form.deliveryPincode),
      notes: nullable(form.notes)
    };
  }

  async function submit(event) {
    event.preventDefault();
    try {
      setBusy(true);
      setError("");
      setNotice("");
      const fields = payload();

      if (form.id) {
        await updateCustomer(form.id, fields);
        setNotice("Customer updated.");
      } else {
        await createCustomer(fields);
        setNotice("Customer created.");
      }

      closeForm();
      await load();
    } catch (submitError) {
      setError(submitError.message || "Unable to save the customer.");
    } finally {
      setBusy(false);
    }
  }

  async function toggleStatus(customer) {
    const next = customer.status === "ACTIVE" ? "INACTIVE" : "ACTIVE";
    if (!window.confirm(`Set ${customer.name} to ${next}?`)) return;

    try {
      setError("");
      setNotice("");
      await setCustomerStatus(customer.id, next);
      setNotice("Customer status updated.");
      await load();
    } catch (statusError) {
      setError(statusError.message || "Unable to update the customer status.");
    }
  }

  function onSearchSubmit(event) {
    event.preventDefault();
    hideTip();
    load(search, statusFilter);
  }

  function statusBadge(customer) {
    const active = customer.status === "ACTIVE";
    return <span className={`cust-status ${active ? "" : "off"}`}>{active ? "Active" : "Inactive"}</span>;
  }

  function actionButtons(customer) {
    const deactivate = customer.status === "ACTIVE";
    const statusLabel = deactivate ? "Deactivate customer" : "Activate customer";
    return (
      <div className="cust-card-actions">
        <button
          className="cust-icon-btn"
          type="button"
          aria-label="Edit customer"
          {...tipProps("Edit customer")}
          onClick={() => openEdit(customer)}
        >
          <Icon name="edit" size={17} />
        </button>
        <button
          className="cust-icon-btn"
          type="button"
          aria-label={statusLabel}
          {...tipProps(statusLabel)}
          onClick={() => toggleStatus(customer)}
        >
          <Icon name="power" size={17} />
        </button>
      </div>
    );
  }

  return (
    <AdminLayout
      title="Customers"
      actions={
        <button className="cust-add" type="button" onClick={openCreate}>
          <Icon name="plus" size={17} /> Add customer
        </button>
      }
    >
      <style>{CUSTOMER_STYLES}</style>
      <div className="cust-root">
        {tip && createPortal(
          <div
            className={`cust-tip${tip.below ? " is-below" : ""}`}
            style={{ left: tip.left, top: tip.top }}
            role="tooltip"
          >
            {tip.label}
          </div>,
          document.body
        )}

        {error && <div className="notice error" role="alert">{error}</div>}
        {notice && <div className="notice success" role="status">{notice}</div>}

        {form && (
          <section className="cust-panel">
            <div className="cust-panel-head">
              <h2 className="cust-panel-title">{form.id ? `Edit customer ${form.customerCode || ""}` : "New customer"}</h2>
            </div>
            <form className="cust-form" onSubmit={submit}>
              <fieldset className="cust-section">
                <legend>Customer</legend>
                <div className="cust-section-grid">
                  <label className="admin-label">
                    Name <span className="cust-required">*</span>
                    <input type="text" required maxLength={150} value={form.name} onChange={(event) => setField("name", event.target.value)} />
                  </label>
                  <label className="admin-label">
                    Phone
                    <input type="tel" maxLength={20} value={form.phone} onChange={(event) => setField("phone", event.target.value)} />
                  </label>
                  <label className="admin-label">
                    Email
                    <input type="email" maxLength={150} value={form.email} onChange={(event) => setField("email", event.target.value)} />
                  </label>
                  <label className="admin-label">
                    Status
                    <select value={form.status} onChange={(event) => setField("status", event.target.value)}>
                      <option value="ACTIVE">Active</option>
                      <option value="INACTIVE">Inactive</option>
                    </select>
                  </label>
                  <UserLinkField
                    value={form.userId}
                    onChange={(value) => setField("userId", value)}
                    hint="Create the login first in Users if the customer needs one."
                  />
                </div>
              </fieldset>

              <fieldset className="cust-section">
                <legend>Billing</legend>
                <div className="cust-section-grid">
                  <label className="admin-label">
                    Billing name
                    <input type="text" maxLength={150} value={form.billingName} onChange={(event) => setField("billingName", event.target.value)} />
                  </label>
                  <label className="admin-label">
                    Billing phone
                    <input type="tel" maxLength={20} value={form.billingPhone} onChange={(event) => setField("billingPhone", event.target.value)} />
                  </label>
                  <label className="admin-label">
                    Billing email
                    <input type="email" maxLength={150} value={form.billingEmail} onChange={(event) => setField("billingEmail", event.target.value)} />
                  </label>
                  <label className="admin-label cust-span-2">
                    Billing address
                    <input type="text" maxLength={500} value={form.billingAddress} onChange={(event) => setField("billingAddress", event.target.value)} />
                  </label>
                  <label className="admin-label">
                    Billing city
                    <input type="text" maxLength={100} value={form.billingCity} onChange={(event) => setField("billingCity", event.target.value)} />
                  </label>
                  <label className="admin-label">
                    Billing state
                    <input type="text" maxLength={100} value={form.billingState} onChange={(event) => setField("billingState", event.target.value)} />
                  </label>
                  <label className="admin-label">
                    Billing PIN code
                    <input inputMode="numeric" maxLength={6} value={form.billingPincode} onChange={(event) => setField("billingPincode", event.target.value)} />
                  </label>
                </div>
              </fieldset>

              <fieldset className="cust-section">
                <legend>Delivery</legend>
                <div className="cust-section-grid">
                  <label className="admin-label cust-check cust-span-2">
                    <input
                      type="checkbox"
                      checked={form.deliverySameAsBilling}
                      onChange={(event) => setField("deliverySameAsBilling", event.target.checked)}
                    />
                    Use billing details for delivery
                  </label>
                  {!form.deliverySameAsBilling && (
                    <>
                      <label className="admin-label">
                        Delivery name
                        <input type="text" maxLength={150} value={form.deliveryName} onChange={(event) => setField("deliveryName", event.target.value)} />
                      </label>
                      <label className="admin-label">
                        Delivery phone
                        <input type="tel" maxLength={20} value={form.deliveryPhone} onChange={(event) => setField("deliveryPhone", event.target.value)} />
                      </label>
                      <label className="admin-label cust-span-2">
                        Delivery address
                        <input type="text" maxLength={500} value={form.deliveryAddress} onChange={(event) => setField("deliveryAddress", event.target.value)} />
                      </label>
                      <label className="admin-label">
                        Delivery city
                        <input type="text" maxLength={100} value={form.deliveryCity} onChange={(event) => setField("deliveryCity", event.target.value)} />
                      </label>
                      <label className="admin-label">
                        Delivery state
                        <input type="text" maxLength={100} value={form.deliveryState} onChange={(event) => setField("deliveryState", event.target.value)} />
                      </label>
                      <label className="admin-label">
                        Delivery PIN code
                        <input inputMode="numeric" maxLength={6} value={form.deliveryPincode} onChange={(event) => setField("deliveryPincode", event.target.value)} />
                      </label>
                    </>
                  )}
                </div>
              </fieldset>

              <fieldset className="cust-section">
                <legend>Notes</legend>
                <div className="cust-section-grid">
                  <label className="admin-label cust-span-2">
                    Notes
                    <textarea rows={2} maxLength={1000} value={form.notes} onChange={(event) => setField("notes", event.target.value)} />
                  </label>
                </div>
              </fieldset>

              <div className="cust-form-actions">
                <button className="cust-primary" type="submit" disabled={busy}>
                  {busy ? "Saving…" : form.id ? "Save changes" : "Create customer"}
                </button>
                <button type="button" onClick={closeForm} disabled={busy}>Cancel</button>
              </div>
            </form>
          </section>
        )}

        <section className="cust-panel">
          <form className="cust-toolbar" onSubmit={onSearchSubmit}>
            <div className="cust-search">
              <input
                type="search"
                placeholder="Search by code, name, phone or email"
                value={search}
                onChange={(event) => setSearch(event.target.value)}
              />
              <button
                className="cust-search-btn"
                type="submit"
                aria-label="Search customers"
                {...tipProps("Search customers")}
              >
                <Icon name="search" size={17} />
              </button>
            </div>
            <select
              className="cust-status-filter"
              value={statusFilter}
              onChange={(event) => setStatusFilter(event.target.value)}
              aria-label="Filter by status"
            >
              <option value="">All statuses</option>
              <option value="ACTIVE">Active</option>
              <option value="INACTIVE">Inactive</option>
            </select>
          </form>

          {loading ? (
            <div className="cust-empty">Loading customers…</div>
          ) : customers.length === 0 ? (
            <div className="cust-empty">No customers found.</div>
          ) : (
            <>
              <div className="cust-cards">
                {customers.map((customer) => (
                  <article className="cust-card" key={customer.id}>
                    <div className="cust-card-main">
                      <div className="cust-card-title">
                        <h3 className="cust-card-name">{customer.name}</h3>
                        {statusBadge(customer)}
                      </div>
                      <p className="cust-card-phone">{customer.phone || "No mobile number"}</p>
                    </div>
                    {actionButtons(customer)}
                  </article>
                ))}
              </div>

              <div className="cust-table-wrap">
                <table className="cust-table">
                  <thead>
                    <tr>
                      <th>Name</th>
                      <th>Mobile number</th>
                      <th>Status</th>
                      <th style={{ textAlign: "right" }}>Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {customers.map((customer) => (
                      <tr key={customer.id}>
                        <td className="cust-table-name">{customer.name}</td>
                        <td>{customer.phone || "—"}</td>
                        <td>{statusBadge(customer)}</td>
                        <td>
                          <div className="cust-table-actions">{actionButtons(customer)}</div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </>
          )}
        </section>
      </div>
    </AdminLayout>
  );
}
