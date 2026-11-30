import { useEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";
import AdminLayout from "../components/AdminLayout";
import {
  createDesignation,
  getAdminDesignations,
  setDesignationActive,
  updateDesignation
} from "../services/api";

const EMPTY = { id: null, code: "", name: "", description: "", isActive: true };

const DESIGNATION_STYLES = `
.des-root { --des-ink:#172033; --des-muted:#64748b; --des-line:#e6eaf1; --des-brand:#3b5bdb; --des-soft:#f5f7fb; width:100%; max-width:100%; }
.des-root * { box-sizing:border-box; }
.des-add { display:inline-flex; align-items:center; justify-content:center; gap:8px; min-height:48px; padding:0 18px; border:0; border-radius:12px; background:#3b5bdb; color:#fff; font-weight:650; font-size:14px; cursor:pointer; box-shadow:0 6px 16px rgba(59,91,219,.2); }
.des-add:hover { background:#314dc4; }
.des-root .des-panel { background:#fff; border:1px solid var(--des-line); border-radius:16px; box-shadow:0 6px 20px rgba(23,32,51,.04); padding:16px; margin-bottom:14px; }
.des-root .des-panel-head { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; margin-bottom:14px; }
.des-root .des-panel-title { margin:0; font-size:16px; font-weight:700; color:var(--des-ink); }
.des-root .des-cards { display:grid; grid-template-columns:minmax(0,1fr); gap:10px; }
.des-root .des-card { display:flex; align-items:center; gap:12px; min-width:0; border:1px solid var(--des-line); border-radius:14px; background:#fff; padding:14px; }
.des-root .des-card-main { flex:1 1 auto; min-width:0; }
.des-root .des-card-title { display:flex; align-items:center; gap:8px; flex-wrap:wrap; min-width:0; }
.des-root .des-card-name { margin:0; font-size:15px; font-weight:700; line-height:1.3; color:var(--des-ink); overflow-wrap:anywhere; }
.des-root .des-card-code { margin:4px 0 0; font-size:12px; color:var(--des-muted); overflow-wrap:anywhere; }
.des-root .des-card-meta { display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-top:8px; }
.des-root .des-count { display:inline-flex; align-items:center; min-height:24px; padding:0 9px; border-radius:999px; background:var(--des-soft); color:var(--des-ink); font-size:11px; font-weight:650; }
.des-root .des-actions { display:flex; gap:6px; flex:0 0 auto; }
.des-root .des-status { display:inline-flex; align-items:center; min-height:26px; padding:0 9px; border-radius:999px; font-size:11px; font-weight:700; background:#eefbf4; color:#0f9960; white-space:nowrap; }
.des-root .des-status.off { background:#fff4e5; color:#b45309; }
.des-root .des-icon-btn { display:grid; place-items:center; width:44px; height:44px; border:1px solid var(--des-line); border-radius:12px; background:#fff; color:var(--des-brand); cursor:pointer; }
.des-root .des-icon-btn:hover:not(:disabled) { background:#eef2ff; border-color:#c7d2fe; }
.des-root .des-icon-btn:disabled { opacity:.45; cursor:not-allowed; }
.des-root .des-icon-btn:focus-visible { outline:2px solid var(--des-brand); outline-offset:2px; }
.des-root .des-table-wrap { display:none; }
.des-root .des-empty { padding:34px 16px; text-align:center; color:var(--des-muted); font-size:13px; }
.des-root .des-form { display:grid; grid-template-columns:minmax(0,1fr); gap:14px; }
.des-root .des-section { min-width:0; margin:0; border:1px solid var(--des-line); border-radius:12px; padding:14px; }
.des-root .des-section legend { padding:0 7px; font-size:12px; font-weight:700; color:var(--des-brand); }
.des-root .des-section-grid { display:grid; grid-template-columns:minmax(0,1fr); gap:12px; }
.des-root .des-form label { display:flex; flex-direction:column; gap:6px; min-width:0; font-size:12px; font-weight:650; color:var(--des-ink); }
.des-root .des-form input[type="text"], .des-root .des-form textarea { width:100%; min-height:46px; padding:10px 12px; border:1px solid var(--des-line); border-radius:10px; font-size:16px; font-family:inherit; background:#fff; color:var(--des-ink); }
.des-root .des-form textarea { min-height:76px; resize:vertical; }
.des-root .des-form input:disabled { background:var(--des-soft); color:var(--des-muted); }
.des-root .des-span-2 { grid-column:auto; }
.des-root .des-check { flex-direction:row !important; align-items:center; min-height:44px; }
.des-root .des-check input { width:20px; height:20px; min-height:20px; padding:0; accent-color:var(--des-brand); }
.des-root .des-form-actions { display:flex; flex-direction:column; gap:10px; }
.des-root .des-form-actions button { min-height:48px; border:1px solid var(--des-line); border-radius:10px; padding:10px 16px; font-size:14px; font-weight:650; cursor:pointer; background:#fff; color:var(--des-ink); }
.des-root .des-form-actions .des-primary { border-color:var(--des-brand); background:var(--des-brand); color:#fff; }
.des-root .des-form-actions button:disabled { opacity:.55; cursor:not-allowed; }
.des-tip { position:fixed; z-index:2147483647; transform:translate(-50%,-100%); background:#172033; color:#fff; border-radius:7px; padding:6px 9px; font-size:11px; font-weight:600; line-height:1.25; white-space:nowrap; pointer-events:none; box-shadow:0 6px 18px rgba(15,23,42,.24); }
.des-tip.is-below { transform:translate(-50%,0); }
.des-tip::after { content:""; position:absolute; left:50%; bottom:-5px; width:8px; height:8px; background:#172033; transform:translateX(-50%) rotate(45deg); }
.des-tip.is-below::after { bottom:auto; top:-5px; }
@media (min-width:600px) {
  .des-root .des-section-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
  .des-root .des-form-actions { flex-direction:row; }
  .des-root .des-panel { padding:18px; }
}
@media (min-width:900px) {
  .des-root .des-cards { display:none; }
  .des-root .des-table-wrap { display:block; border:1px solid var(--des-line); border-radius:12px; }
  .des-root .des-table { display:table; width:100%; min-width:0; table-layout:fixed; border-collapse:collapse; font-size:13px; }
  .des-root .des-table th { text-align:left; padding:11px 14px; background:var(--des-soft); color:var(--des-muted); font-size:11px; text-transform:uppercase; letter-spacing:.06em; border-bottom:1px solid var(--des-line); }
  .des-root .des-table th:nth-child(1) { width:38%; }
  .des-root .des-table th:nth-child(2) { width:18%; }
  .des-root .des-table th:nth-child(3) { width:16%; }
  .des-root .des-table th:nth-child(4) { width:28%; }
  .des-root .des-table td { padding:12px 14px; border-bottom:1px solid #f0f2f7; vertical-align:middle; color:var(--des-ink); overflow-wrap:anywhere; }
  .des-root .des-table tbody tr:last-child td { border-bottom:0; }
  .des-root .des-table tbody tr:hover { background:#fbfcff; }
  .des-root .des-table-name { font-weight:700; }
  .des-root .des-table-actions { display:flex; justify-content:flex-end; gap:6px; }
  .des-root .des-form { grid-template-columns:repeat(2,minmax(0,1fr)); }
}
`;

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
  if (name === "edit") return <svg {...common}><path d="M12 20h9" /><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z" /></svg>;
  if (name === "power") return <svg {...common}><path d="M12 3v9" /><path d="M6.35 6.35a8 8 0 1 0 11.3 0" /></svg>;
  return null;
}

export default function AdminDesignationsPage() {
  const [designations, setDesignations] = useState([]);
  const [form, setForm] = useState(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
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

  async function load() {
    try {
      setLoading(true);
      const list = await getAdminDesignations();
      setDesignations(Array.isArray(list) ? list : []);
    } catch (loadError) {
      setError(loadError.message || "Unable to load designations.");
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

  function tipProps(label, disabled = false) {
    if (disabled) return {};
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

  function openEdit(designation) {
    hideTip();
    setError("");
    setNotice("");
    setForm({
      id: designation.id,
      code: designation.code || "",
      name: designation.name || "",
      description: designation.description || "",
      isActive: Boolean(designation.isActive)
    });
  }

  function setField(key, value) {
    setForm((current) => ({ ...current, [key]: value }));
  }

  async function submit(event) {
    event.preventDefault();
    try {
      setBusy(true);
      setError("");
      setNotice("");
      const fields = {
        // The code is immutable on the server; sending the existing value
        // keeps the request shape identical for create and edit.
        code: form.code.trim() || null,
        name: form.name,
        description: form.description || null,
        is_active: form.isActive
      };
      if (form.id) {
        await updateDesignation(form.id, fields);
        setNotice("Designation updated.");
      } else {
        await createDesignation(fields);
        setNotice("Designation created.");
      }
      setForm(null);
      await load();
    } catch (submitError) {
      setError(submitError.message || "Unable to save the designation.");
    } finally {
      setBusy(false);
    }
  }

  async function toggleActive(designation) {
    hideTip();
    try {
      setBusy(true);
      setError("");
      setNotice("");
      await setDesignationActive(designation.id, !designation.isActive);
      setNotice(designation.isActive ? "Designation deactivated." : "Designation activated.");
      await load();
    } catch (toggleError) {
      setError(toggleError.message || "Unable to change the designation status.");
    } finally {
      setBusy(false);
    }
  }

  function statusBadge(designation) {
    const active = Boolean(designation.isActive);
    return <span className={`des-status ${active ? "" : "off"}`}>{active ? "Active" : "Inactive"}</span>;
  }

  function actionButtons(designation) {
    const statusLabel = designation.isActive ? "Deactivate designation" : "Activate designation";
    return (
      <div className="des-actions">
        <button
          className="des-icon-btn"
          type="button"
          aria-label="Edit designation"
          disabled={busy}
          onClick={() => openEdit(designation)}
          {...tipProps("Edit designation", busy)}
        >
          <Icon name="edit" size={17} />
        </button>
        <button
          className="des-icon-btn"
          type="button"
          aria-label={statusLabel}
          disabled={busy}
          onClick={() => toggleActive(designation)}
          {...tipProps(statusLabel, busy)}
        >
          <Icon name="power" size={17} />
        </button>
      </div>
    );
  }

  return (
    <AdminLayout
      title="Employee Designations"
      actions={
        <button className="des-add" type="button" onClick={openCreate}>
          <Icon name="plus" size={17} /> Add designation
        </button>
      }
    >
      <style>{DESIGNATION_STYLES}</style>
      <div className="des-root">
        {tip && createPortal(
          <div className={`des-tip${tip.below ? " is-below" : ""}`} style={{ left: tip.left, top: tip.top }} role="tooltip">
            {tip.label}
          </div>,
          document.body
        )}

        {error && <div className="notice error" role="alert">{error}</div>}
        {notice && <div className="notice success" role="status">{notice}</div>}

        {form && (
          <section className="des-panel">
            <div className="des-panel-head">
              <h2 className="des-panel-title">{form.id ? `Edit designation ${form.code}` : "New designation"}</h2>
            </div>
            <form className="des-form" onSubmit={submit}>
              <fieldset className="des-section">
                <legend>Details</legend>
                <div className="des-section-grid">
                  <label>
                    Code
                    <input
                      type="text"
                      maxLength={50}
                      value={form.code}
                      disabled={Boolean(form.id)}
                      placeholder="Generated from name when blank"
                      onChange={(event) => setField("code", event.target.value)}
                    />
                  </label>
                  <label>
                    Name
                    <input
                      type="text"
                      required
                      maxLength={100}
                      value={form.name}
                      onChange={(event) => setField("name", event.target.value)}
                    />
                  </label>
                  <label className="des-span-2">
                    Description
                    <textarea
                      rows={2}
                      maxLength={255}
                      value={form.description}
                      onChange={(event) => setField("description", event.target.value)}
                    />
                  </label>
                </div>
              </fieldset>

              <fieldset className="des-section">
                <legend>Status</legend>
                <div className="des-section-grid">
                  <label className="des-check des-span-2">
                    <input
                      type="checkbox"
                      checked={form.isActive}
                      onChange={(event) => setField("isActive", event.target.checked)}
                    />
                    Active (can be assigned to employees)
                  </label>
                </div>
              </fieldset>

              <div className="des-form-actions">
                <button className="des-primary" type="submit" disabled={busy}>
                  {busy ? "Saving…" : form.id ? "Save changes" : "Create designation"}
                </button>
                <button type="button" onClick={() => setForm(null)} disabled={busy}>Cancel</button>
              </div>
            </form>
          </section>
        )}

        <section className="des-panel">
          {loading ? (
            <div className="des-empty">Loading designations…</div>
          ) : designations.length === 0 ? (
            <div className="des-empty">No designations yet. Add the first one above.</div>
          ) : (
            <>
              <div className="des-cards">
                {designations.map((designation) => (
                  <article className="des-card" key={designation.id}>
                    <div className="des-card-main">
                      <div className="des-card-title">
                        <h3 className="des-card-name">{designation.name}</h3>
                        {statusBadge(designation)}
                      </div>
                      <p className="des-card-code">{designation.code}</p>
                      <div className="des-card-meta">
                        <span className="des-count">{designation.employeesCount ?? 0} employees</span>
                      </div>
                    </div>
                    {actionButtons(designation)}
                  </article>
                ))}
              </div>

              <div className="des-table-wrap">
                <table className="des-table">
                  <thead>
                    <tr>
                      <th>Name</th>
                      <th>Employees</th>
                      <th>Status</th>
                      <th style={{ textAlign: "right" }}>Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {designations.map((designation) => (
                      <tr key={designation.id}>
                        <td className="des-table-name">
                          {designation.name}
                          <div className="des-card-code">{designation.code}</div>
                        </td>
                        <td>{designation.employeesCount ?? "—"}</td>
                        <td>{statusBadge(designation)}</td>
                        <td><div className="des-table-actions">{actionButtons(designation)}</div></td>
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
