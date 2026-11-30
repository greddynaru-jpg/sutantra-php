import { useEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";
import AdminLayout from "../components/AdminLayout";
import {
  createPermission,
  getAdminPermissions,
  setPermissionActive,
  updatePermission
} from "../services/api";

const EMPTY = { id: null, code: "", name: "", module: "", description: "", isActive: true };

const PERMISSION_STYLES = `
.per-root { --per-ink:#172033; --per-muted:#64748b; --per-line:#e6eaf1; --per-brand:#3b5bdb; --per-soft:#f5f7fb; width:100%; max-width:100%; }
.per-root * { box-sizing:border-box; }
.per-add { display:inline-flex; align-items:center; justify-content:center; gap:8px; min-height:48px; padding:0 18px; border:0; border-radius:12px; background:#3b5bdb; color:#fff; font-weight:650; font-size:14px; cursor:pointer; box-shadow:0 6px 16px rgba(59,91,219,.2); }
.per-add:hover { background:#314dc4; }
.per-root .per-panel { background:#fff; border:1px solid var(--per-line); border-radius:16px; box-shadow:0 6px 20px rgba(23,32,51,.04); padding:16px; margin-bottom:14px; }
.per-root .per-panel-head { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; margin-bottom:14px; }
.per-root .per-panel-title { margin:0; font-size:16px; font-weight:700; color:var(--per-ink); }
.per-root .per-cards { display:grid; grid-template-columns:minmax(0,1fr); gap:10px; }
.per-root .per-card { display:flex; align-items:center; gap:12px; min-width:0; border:1px solid var(--per-line); border-radius:14px; background:#fff; padding:14px; }
.per-root .per-card-main { flex:1 1 auto; min-width:0; }
.per-root .per-card-title { display:flex; align-items:center; gap:8px; flex-wrap:wrap; min-width:0; }
.per-root .per-card-name { margin:0; font-size:15px; font-weight:700; line-height:1.3; color:var(--per-ink); overflow-wrap:anywhere; }
.per-root .per-card-code { margin:4px 0 0; font-size:12px; color:var(--per-muted); overflow-wrap:anywhere; }
.per-root .per-card-meta { display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-top:8px; }
.per-root .per-count { display:inline-flex; align-items:center; min-height:24px; padding:0 9px; border-radius:999px; background:var(--per-soft); color:var(--per-ink); font-size:11px; font-weight:650; }
.per-root .per-actions { display:flex; gap:6px; flex:0 0 auto; }
.per-root .per-status { display:inline-flex; align-items:center; min-height:26px; padding:0 9px; border-radius:999px; font-size:11px; font-weight:700; background:#eefbf4; color:#0f9960; white-space:nowrap; }
.per-root .per-status.off { background:#fff4e5; color:#b45309; }
.per-root .per-icon-btn { display:grid; place-items:center; width:44px; height:44px; border:1px solid var(--per-line); border-radius:12px; background:#fff; color:var(--per-brand); cursor:pointer; }
.per-root .per-icon-btn:hover:not(:disabled) { background:#eef2ff; border-color:#c7d2fe; }
.per-root .per-icon-btn:disabled { opacity:.45; cursor:not-allowed; }
.per-root .per-icon-btn:focus-visible { outline:2px solid var(--per-brand); outline-offset:2px; }
.per-root .per-table-wrap { display:none; }
.per-root .per-empty { padding:34px 16px; text-align:center; color:var(--per-muted); font-size:13px; }
.per-root .per-form { display:grid; grid-template-columns:minmax(0,1fr); gap:14px; }
.per-root .per-section { min-width:0; margin:0; border:1px solid var(--per-line); border-radius:12px; padding:14px; }
.per-root .per-section legend { padding:0 7px; font-size:12px; font-weight:700; color:var(--per-brand); }
.per-root .per-section-grid { display:grid; grid-template-columns:minmax(0,1fr); gap:12px; }
.per-root .per-form label { display:flex; flex-direction:column; gap:6px; min-width:0; font-size:12px; font-weight:650; color:var(--per-ink); }
.per-root .per-form input[type="text"] { width:100%; min-height:46px; padding:10px 12px; border:1px solid var(--per-line); border-radius:10px; font-size:16px; font-family:inherit; background:#fff; color:var(--per-ink); }
.per-root .per-form input:disabled { background:var(--per-soft); color:var(--per-muted); }
.per-root .per-span-2 { grid-column:auto; }
.per-root .per-check { flex-direction:row !important; align-items:center; min-height:44px; }
.per-root .per-check input { width:20px; height:20px; min-height:20px; padding:0; accent-color:var(--per-brand); }
.per-root .per-form-actions { display:flex; flex-direction:column; gap:10px; }
.per-root .per-form-actions button { min-height:48px; border:1px solid var(--per-line); border-radius:10px; padding:10px 16px; font-size:14px; font-weight:650; cursor:pointer; background:#fff; color:var(--per-ink); }
.per-root .per-form-actions .per-primary { border-color:var(--per-brand); background:var(--per-brand); color:#fff; }
.per-root .per-form-actions button:disabled { opacity:.55; cursor:not-allowed; }
.per-tip { position:fixed; z-index:2147483647; transform:translate(-50%,-100%); background:#172033; color:#fff; border-radius:7px; padding:6px 9px; font-size:11px; font-weight:600; line-height:1.25; white-space:nowrap; pointer-events:none; box-shadow:0 6px 18px rgba(15,23,42,.24); }
.per-tip.is-below { transform:translate(-50%,0); }
.per-tip::after { content:""; position:absolute; left:50%; bottom:-5px; width:8px; height:8px; background:#172033; transform:translateX(-50%) rotate(45deg); }
.per-tip.is-below::after { bottom:auto; top:-5px; }
@media (min-width:600px) {
  .per-root .per-section-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
  .per-root .per-form-actions { flex-direction:row; }
  .per-root .per-panel { padding:18px; }
}
@media (min-width:900px) {
  .per-root .per-cards { display:none; }
  .per-root .per-table-wrap { display:block; border:1px solid var(--per-line); border-radius:12px; }
  .per-root .per-table { display:table; width:100%; min-width:0; table-layout:fixed; border-collapse:collapse; font-size:13px; }
  .per-root .per-table th { text-align:left; padding:11px 14px; background:var(--per-soft); color:var(--per-muted); font-size:11px; text-transform:uppercase; letter-spacing:.06em; border-bottom:1px solid var(--per-line); }
  .per-root .per-table th:nth-child(1) { width:40%; }
  .per-root .per-table th:nth-child(2) { width:16%; }
  .per-root .per-table th:nth-child(3) { width:16%; }
  .per-root .per-table th:nth-child(4) { width:28%; }
  .per-root .per-table td { padding:12px 14px; border-bottom:1px solid #f0f2f7; vertical-align:middle; color:var(--per-ink); overflow-wrap:anywhere; }
  .per-root .per-table tbody tr:last-child td { border-bottom:0; }
  .per-root .per-table tbody tr:hover { background:#fbfcff; }
  .per-root .per-table-name { font-weight:700; }
  .per-root .per-table-actions { display:flex; justify-content:flex-end; gap:6px; }
  .per-root .per-form { grid-template-columns:repeat(2,minmax(0,1fr)); }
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

export default function AdminPermissionsPage() {
  const [permissions, setPermissions] = useState([]);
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
      const list = await getAdminPermissions();
      setPermissions(Array.isArray(list) ? list : []);
    } catch (loadError) {
      setError(loadError.message || "Unable to load permissions.");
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

  function openEdit(permission) {
    hideTip();
    setError("");
    setNotice("");
    setForm({
      id: permission.id,
      code: permission.code || "",
      name: permission.name || "",
      module: permission.module || "",
      description: permission.description || "",
      isActive: Boolean(permission.isActive)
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
        code: form.code.trim(),
        name: form.name,
        module: form.module.trim() || null,
        description: form.description || null,
        is_active: form.isActive
      };
      if (form.id) {
        await updatePermission(form.id, fields);
        setNotice("Permission updated.");
      } else {
        await createPermission(fields);
        setNotice("Permission created.");
      }
      setForm(null);
      await load();
    } catch (submitError) {
      setError(submitError.message || "Unable to save the permission.");
    } finally {
      setBusy(false);
    }
  }

  async function toggleActive(permission) {
    hideTip();
    try {
      setBusy(true);
      setError("");
      setNotice("");
      await setPermissionActive(permission.id, !permission.isActive);
      setNotice(permission.isActive ? "Permission deactivated." : "Permission activated.");
      await load();
    } catch (toggleError) {
      setError(toggleError.message || "Unable to change the permission status.");
    } finally {
      setBusy(false);
    }
  }

  function statusBadge(permission) {
    const active = Boolean(permission.isActive);
    return <span className={`per-status ${active ? "" : "off"}`}>{active ? "Active" : "Inactive"}</span>;
  }

  function actionButtons(permission) {
    const statusLabel = permission.isActive ? "Deactivate permission" : "Activate permission";
    return (
      <div className="per-actions">
        <button
          className="per-icon-btn"
          type="button"
          aria-label="Edit permission"
          disabled={busy}
          onClick={() => openEdit(permission)}
          {...tipProps("Edit permission", busy)}
        >
          <Icon name="edit" size={17} />
        </button>
        <button
          className="per-icon-btn"
          type="button"
          aria-label={statusLabel}
          disabled={busy}
          onClick={() => toggleActive(permission)}
          {...tipProps(statusLabel, busy)}
        >
          <Icon name="power" size={17} />
        </button>
      </div>
    );
  }

  return (
    <AdminLayout
      title="Permissions"
      actions={
        <button className="per-add" type="button" onClick={openCreate}>
          <Icon name="plus" size={17} /> Add permission
        </button>
      }
    >
      <style>{PERMISSION_STYLES}</style>
      <div className="per-root">
        {tip && createPortal(
          <div className={`per-tip${tip.below ? " is-below" : ""}`} style={{ left: tip.left, top: tip.top }} role="tooltip">
            {tip.label}
          </div>,
          document.body
        )}

        {error && <div className="notice error" role="alert">{error}</div>}
        {notice && <div className="notice success" role="status">{notice}</div>}

        {form && (
          <section className="per-panel">
            <div className="per-panel-head">
              <h2 className="per-panel-title">{form.id ? `Edit permission ${form.code}` : "New permission"}</h2>
            </div>
            <form className="per-form" onSubmit={submit}>
              <fieldset className="per-section">
                <legend>Details</legend>
                <div className="per-section-grid">
                  <label>
                    Code
                    <input
                      type="text"
                      required
                      maxLength={100}
                      value={form.code}
                      disabled={Boolean(form.id)}
                      placeholder="designations.view"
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
                  <label>
                    Module
                    <input
                      type="text"
                      maxLength={50}
                      value={form.module}
                      placeholder="designations"
                      onChange={(event) => setField("module", event.target.value)}
                    />
                  </label>
                  <label>
                    Description
                    <input
                      type="text"
                      maxLength={255}
                      value={form.description}
                      onChange={(event) => setField("description", event.target.value)}
                    />
                  </label>
                </div>
              </fieldset>

              <fieldset className="per-section">
                <legend>Status</legend>
                <div className="per-section-grid">
                  <label className="per-check per-span-2">
                    <input
                      type="checkbox"
                      checked={form.isActive}
                      onChange={(event) => setField("isActive", event.target.checked)}
                    />
                    Active
                  </label>
                </div>
              </fieldset>

              <div className="per-form-actions">
                <button className="per-primary" type="submit" disabled={busy}>
                  {busy ? "Saving…" : form.id ? "Save changes" : "Create permission"}
                </button>
                <button type="button" onClick={() => setForm(null)} disabled={busy}>Cancel</button>
              </div>
            </form>
          </section>
        )}

        <section className="per-panel">
          {loading ? (
            <div className="per-empty">Loading permissions…</div>
          ) : permissions.length === 0 ? (
            <div className="per-empty">No permissions yet. Add the first one above.</div>
          ) : (
            <>
              <div className="per-cards">
                {permissions.map((permission) => (
                  <article className="per-card" key={permission.id}>
                    <div className="per-card-main">
                      <div className="per-card-title">
                        <h3 className="per-card-name">{permission.name}</h3>
                        {statusBadge(permission)}
                      </div>
                      <p className="per-card-code">{permission.code}{permission.module ? ` · ${permission.module}` : ""}</p>
                      <div className="per-card-meta">
                        <span className="per-count">{permission.rolesCount ?? 0} roles</span>
                      </div>
                    </div>
                    {actionButtons(permission)}
                  </article>
                ))}
              </div>

              <div className="per-table-wrap">
                <table className="per-table">
                  <thead>
                    <tr>
                      <th>Name</th>
                      <th>Roles</th>
                      <th>Status</th>
                      <th style={{ textAlign: "right" }}>Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {permissions.map((permission) => (
                      <tr key={permission.id}>
                        <td className="per-table-name">
                          {permission.name}
                          <div className="per-card-code">{permission.code}{permission.module ? ` · ${permission.module}` : ""}</div>
                        </td>
                        <td>{permission.rolesCount ?? "—"}</td>
                        <td>{statusBadge(permission)}</td>
                        <td><div className="per-table-actions">{actionButtons(permission)}</div></td>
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
