import { useEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";
import AdminLayout from "../components/AdminLayout";
import { useAuth } from "../contexts/AuthContext";
import { createUser, deleteUser, getAdminUsers, updateUser } from "../services/api";

const EMPTY = {
  name: "",
  email: "",
  phone: "",
  password: "",
  role: "USER",
  is_active: true
};

const USER_STYLES = `
.usr-root { --usr-ink:#172033; --usr-muted:#64748b; --usr-line:#e6eaf1; --usr-brand:#3b5bdb; --usr-soft:#f5f7fb; --usr-danger:#dc2626; width:100%; max-width:100%; }
.usr-root * { box-sizing:border-box; }
.usr-add { display:inline-flex; align-items:center; justify-content:center; gap:8px; min-height:48px; padding:0 18px; border:0; border-radius:12px; background:#3b5bdb; color:#fff; font-weight:650; font-size:14px; cursor:pointer; box-shadow:0 6px 16px rgba(59,91,219,.2); }
.usr-add:hover { background:#314dc4; }
.usr-root .usr-panel { background:#fff; border:1px solid var(--usr-line); border-radius:16px; box-shadow:0 6px 20px rgba(23,32,51,.04); padding:16px; margin-bottom:14px; }
.usr-root .usr-panel-head { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; margin-bottom:14px; }
.usr-root .usr-panel-title { margin:0; font-size:16px; font-weight:700; color:var(--usr-ink); }
.usr-root .usr-search { position:relative; display:block; width:100%; }
.usr-root .usr-search input { width:100%; min-height:48px; padding:0 54px 0 14px; border:1px solid var(--usr-line); border-radius:12px; font-size:16px; background:#fff; color:var(--usr-ink); }
.usr-root .usr-search input::placeholder { color:#94a3b8; }
.usr-root .usr-search input:focus { outline:2px solid #c7d2fe; outline-offset:1px; border-color:#a5b4fc; }
.usr-root .usr-search-btn { position:absolute; top:2px; right:2px; display:grid; place-items:center; width:44px; height:44px; border:0; border-radius:10px; background:transparent; color:var(--usr-brand); cursor:pointer; }
.usr-root .usr-search-btn:hover { background:#eef2ff; }
.usr-root .usr-cards { display:grid; grid-template-columns:minmax(0,1fr); gap:10px; }
.usr-root .usr-card { display:flex; align-items:center; gap:12px; min-width:0; border:1px solid var(--usr-line); border-radius:14px; background:#fff; padding:14px; }
.usr-root .usr-card-main { flex:1 1 auto; min-width:0; }
.usr-root .usr-card-title { display:flex; align-items:center; gap:8px; flex-wrap:wrap; min-width:0; }
.usr-root .usr-card-name { margin:0; font-size:15px; font-weight:700; line-height:1.3; color:var(--usr-ink); overflow-wrap:anywhere; }
.usr-root .usr-you { display:inline-flex; align-items:center; min-height:20px; padding:0 7px; border-radius:999px; background:#eef2ff; color:var(--usr-brand); font-size:10px; font-weight:700; }
.usr-root .usr-card-contact { margin:4px 0 0; font-size:12px; color:var(--usr-muted); overflow-wrap:anywhere; }
.usr-root .usr-card-meta { display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-top:8px; }
.usr-root .usr-role { display:inline-flex; align-items:center; min-height:24px; padding:0 9px; border-radius:999px; background:var(--usr-soft); color:var(--usr-ink); font-size:11px; font-weight:650; }
.usr-root .usr-actions { display:flex; gap:6px; flex:0 0 auto; }
.usr-root .usr-status { display:inline-flex; align-items:center; min-height:26px; padding:0 9px; border-radius:999px; font-size:11px; font-weight:700; background:#eefbf4; color:#0f9960; white-space:nowrap; }
.usr-root .usr-status.off { background:#fff4e5; color:#b45309; }
.usr-root .usr-icon-btn { display:grid; place-items:center; width:44px; height:44px; border:1px solid var(--usr-line); border-radius:12px; background:#fff; color:var(--usr-brand); cursor:pointer; }
.usr-root .usr-icon-btn.danger { color:var(--usr-danger); }
.usr-root .usr-icon-btn:hover:not(:disabled) { background:#eef2ff; border-color:#c7d2fe; }
.usr-root .usr-icon-btn.danger:hover:not(:disabled) { background:#fff1f2; border-color:#fecdd3; }
.usr-root .usr-icon-btn:disabled { opacity:.4; cursor:not-allowed; }
.usr-root .usr-icon-btn:focus-visible { outline:2px solid var(--usr-brand); outline-offset:2px; }
.usr-root .usr-table-wrap { display:none; }
.usr-root .usr-empty { padding:34px 16px; text-align:center; color:var(--usr-muted); font-size:13px; }
.usr-root .usr-form { display:grid; grid-template-columns:minmax(0,1fr); gap:14px; }
.usr-root .usr-section { min-width:0; margin:0; border:1px solid var(--usr-line); border-radius:12px; padding:14px; }
.usr-root .usr-section legend { padding:0 7px; font-size:12px; font-weight:700; color:var(--usr-brand); }
.usr-root .usr-section-grid { display:grid; grid-template-columns:minmax(0,1fr); gap:12px; }
.usr-root .usr-form label { display:flex; flex-direction:column; gap:6px; min-width:0; font-size:12px; font-weight:650; color:var(--usr-ink); }
.usr-root .usr-form input[type="text"], .usr-root .usr-form input[type="tel"], .usr-root .usr-form input[type="email"], .usr-root .usr-form input[type="password"], .usr-root .usr-form select { width:100%; min-height:46px; padding:10px 12px; border:1px solid var(--usr-line); border-radius:10px; font-size:16px; font-family:inherit; background:#fff; color:var(--usr-ink); }

.usr-root .usr-span-2 { grid-column:auto; }
.usr-root .usr-check { flex-direction:row !important; align-items:center; min-height:44px; }
.usr-root .usr-check input { width:20px; height:20px; min-height:20px; padding:0; accent-color:var(--usr-brand); }
.usr-root .usr-form-actions { display:flex; flex-direction:column; gap:10px; }
.usr-root .usr-form-actions button { min-height:48px; border:1px solid var(--usr-line); border-radius:10px; padding:10px 16px; font-size:14px; font-weight:650; cursor:pointer; background:#fff; color:var(--usr-ink); }
.usr-root .usr-form-actions .usr-primary { border-color:var(--usr-brand); background:var(--usr-brand); color:#fff; }
.usr-root .usr-form-actions button:disabled { opacity:.55; cursor:not-allowed; }
.usr-tip { position:fixed; z-index:2147483647; transform:translate(-50%,-100%); background:#172033; color:#fff; border-radius:7px; padding:6px 9px; font-size:11px; font-weight:600; line-height:1.25; white-space:nowrap; pointer-events:none; box-shadow:0 6px 18px rgba(15,23,42,.24); }
.usr-tip.is-below { transform:translate(-50%,0); }
.usr-tip::after { content:""; position:absolute; left:50%; bottom:-5px; width:8px; height:8px; background:#172033; transform:translateX(-50%) rotate(45deg); }
.usr-tip.is-below::after { bottom:auto; top:-5px; }
@media (min-width:600px) {
  .usr-root .usr-section-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
  .usr-root .usr-form-actions { flex-direction:row; }
  .usr-root .usr-panel { padding:18px; }
}
@media (min-width:900px) {
  .usr-root .usr-search { flex:1 1 340px; }
  .usr-root .usr-search input { min-height:44px; font-size:13px; }
  .usr-root .usr-cards { display:none; }
  .usr-root .usr-table-wrap { display:block; border:1px solid var(--usr-line); border-radius:12px; }
  .usr-root .usr-table { display:table; width:100%; min-width:0; table-layout:fixed; border-collapse:collapse; font-size:13px; }
  .usr-root .usr-table th { text-align:left; padding:11px 14px; background:var(--usr-soft); color:var(--usr-muted); font-size:11px; text-transform:uppercase; letter-spacing:.06em; border-bottom:1px solid var(--usr-line); }
  .usr-root .usr-table th:nth-child(1) { width:28%; }
  .usr-root .usr-table th:nth-child(2) { width:26%; }
  .usr-root .usr-table th:nth-child(3) { width:20%; }
  .usr-root .usr-table th:nth-child(4) { width:12%; }
  .usr-root .usr-table th:nth-child(5) { width:14%; }
  .usr-root .usr-table td { padding:12px 14px; border-bottom:1px solid #f0f2f7; vertical-align:middle; color:var(--usr-ink); overflow-wrap:anywhere; }
  .usr-root .usr-table tbody tr:last-child td { border-bottom:0; }
  .usr-root .usr-table tbody tr:hover { background:#fbfcff; }
  .usr-root .usr-table-name { font-weight:700; }
  .usr-root .usr-table-actions { display:flex; justify-content:flex-end; gap:6px; }
  .usr-root .usr-form { grid-template-columns:repeat(2,minmax(0,1fr)); }
}
`;

const ROLE_LABELS = {
  SUPER_ADMIN: "Super Admin",
  ADMIN: "Admin",
  USER: "Customer"
};

function roleSummary(user) {
  return ROLE_LABELS[user.role] || user.role || "—";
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
  if (name === "trash") return <svg {...common}><path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13" /><path d="M10 11v6M14 11v6" /></svg>;
  return null;
}

export default function AdminUsersPage() {
  const { user: currentUser } = useAuth();
  const isSuper = currentUser?.role === "SUPER_ADMIN";
  // An ADMIN may only manage customer (USER) accounts; the API enforces this.
  const canManage = (target) => isSuper || target.role === "USER";
  const [users, setUsers] = useState([]);
  const [search, setSearch] = useState("");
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

  async function load(term = search) {
    try {
      setLoading(true);
      const list = await getAdminUsers(term);
      setUsers(Array.isArray(list) ? list : []);
    } catch (loadError) {
      setError(loadError.message || "Unable to load users.");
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

  function openEdit(user) {
    hideTip();
    setError("");
    setNotice("");
    setForm({
      id: user.id,
      name: user.name || "",
      email: user.email || "",
      phone: user.phone || "",
      password: "",
      role: user.role,
      is_active: user.is_active !== false
    });
  }

  function closeForm() {
    setForm(null);
  }

  function setField(key, value) {
    setForm((current) => ({ ...current, [key]: value }));
  }

  async function submit(event) {
    event.preventDefault();
    setBusy(true);
    setError("");
    setNotice("");
    try {
      const fields = {
        name: form.name.trim(),
        email: form.email.trim(),
        phone: form.phone.trim(),
        role: form.role,
        is_active: Boolean(form.is_active)
      };
      if (form.password) {
        fields.password = form.password;
      }

      if (form.id) {
        if (!fields.password) delete fields.password;
        await updateUser(form.id, fields);
        setNotice("User updated.");
      } else {
        await createUser(fields);
        setNotice("User created.");
      }
      closeForm();
      await load();
    } catch (submitError) {
      setError(submitError.message || "Unable to save the user.");
    } finally {
      setBusy(false);
    }
  }

  async function remove(user) {
    hideTip();
    if (!window.confirm(`Delete ${user.name || user.email}? This cannot be undone.`)) return;
    try {
      setError("");
      setNotice("");
      await deleteUser(user.id);
      setNotice("User deleted.");
      await load();
    } catch (removeError) {
      setError(removeError.message || "Unable to delete the user.");
    }
  }

  function onSearchSubmit(event) {
    event.preventDefault();
    hideTip();
    load(search);
  }

  function statusBadge(user) {
    const active = user.is_active !== false;
    return <span className={`usr-status ${active ? "" : "off"}`}>{active ? "Active" : "Disabled"}</span>;
  }

  function actionButtons(user) {
    const editable = canManage(user);
    const deletable = user.id !== currentUser?.id && editable;
    const editLabel = editable ? "Edit user" : "Only a super admin can edit administrator accounts";
    const deleteLabel =
      user.id === currentUser?.id
        ? "You cannot delete your own account"
        : editable
          ? "Delete user"
          : "Only a super admin can delete administrator accounts";

    return (
      <div className="usr-actions">
        <button
          className="usr-icon-btn"
          type="button"
          aria-label={editLabel}
          title={editLabel}
          aria-disabled={!editable}
          disabled={!editable}
          onClick={() => openEdit(user)}
          {...tipProps(editLabel, !editable)}
        >
          <Icon name="edit" size={17} />
        </button>
        <button
          className="usr-icon-btn danger"
          type="button"
          aria-label={deleteLabel}
          title={deleteLabel}
          aria-disabled={!deletable}
          disabled={!deletable}
          onClick={() => remove(user)}
          {...tipProps(deleteLabel, !deletable)}
        >
          <Icon name="trash" size={17} />
        </button>
      </div>
    );
  }

  return (
    <AdminLayout
      title="Users"
      actions={
        <button className="usr-add" type="button" onClick={openCreate}>
          <Icon name="plus" size={17} /> {isSuper ? "Add user" : "Add customer"}
        </button>
      }
    >
      <style>{USER_STYLES}</style>
      <div className="usr-root">
        {tip && createPortal(
          <div className={`usr-tip${tip.below ? " is-below" : ""}`} style={{ left: tip.left, top: tip.top }} role="tooltip">
            {tip.label}
          </div>,
          document.body
        )}

        {error && <div className="notice error" role="alert">{error}</div>}

        {notice && <div className="notice success" role="status">{notice}</div>}

        {form && (
          <section className="usr-panel">
            <div className="usr-panel-head">
              <h2 className="usr-panel-title">{form.id ? (isSuper ? "Edit user" : "Edit customer") : isSuper ? "New user" : "New customer"}</h2>
            </div>
            <form className="usr-form" onSubmit={submit}>
              <fieldset className="usr-section">
                <legend>Account</legend>
                <div className="usr-section-grid">
                  <label>
                    Name
                    <input type="text" maxLength={150} value={form.name} onChange={(event) => setField("name", event.target.value)} />
                  </label>
                  <label>
                    Email
                    <input type="email" maxLength={150} required value={form.email} onChange={(event) => setField("email", event.target.value)} />
                  </label>
                  <label>
                    Phone
                    <input type="tel" maxLength={15} required value={form.phone} onChange={(event) => setField("phone", event.target.value)} />
                  </label>
                </div>
              </fieldset>

              <fieldset className="usr-section">
                <legend>Access</legend>
                <div className="usr-section-grid">
                  <label>
                    Role
                    <select
                      value={form.role}
                      disabled={!isSuper}
                      onChange={(event) => setField("role", event.target.value)}
                    >
                      <option value="USER">Customer</option>
                      {isSuper && <option value="ADMIN">Admin</option>}
                      {isSuper && <option value="SUPER_ADMIN">Super Admin</option>}
                    </select>
                  </label>
                  {(isSuper || !form.id) && (
                    <label className="usr-span-2">
                      {form.id ? "New password (optional)" : "Password"}
                      <input
                        type="password"
                        minLength={6}
                        maxLength={72}
                        required={!form.id}
                        autoComplete="new-password"
                        value={form.password}
                        onChange={(event) => setField("password", event.target.value)}
                      />
                    </label>
                  )}
                  <label className="usr-check usr-span-2">
                    <input type="checkbox" checked={form.is_active} onChange={(event) => setField("is_active", event.target.checked)} />
                    Account active
                  </label>
                </div>
              </fieldset>

              <div className="usr-form-actions">
                <button className="usr-primary" type="submit" disabled={busy}>
                  {busy ? "Saving…" : form.id ? "Save changes" : isSuper ? "Create user" : "Create customer"}
                </button>
                <button type="button" onClick={closeForm} disabled={busy}>Cancel</button>
              </div>
            </form>
          </section>
        )}

        <section className="usr-panel">
          <form className="usr-search" onSubmit={onSearchSubmit}>
            <input
              type="search"
              placeholder="Search by name, email or phone"
              value={search}
              onChange={(event) => setSearch(event.target.value)}
            />
            <button className="usr-search-btn" type="submit" aria-label="Search users" {...tipProps("Search users")}>
              <Icon name="search" size={17} />
            </button>
          </form>

          {loading ? (
            <div className="usr-empty">Loading users…</div>
          ) : users.length === 0 ? (
            <div className="usr-empty">No users found.</div>
          ) : (
            <>
              <div className="usr-cards">
                {users.map((user) => (
                  <article className="usr-card" key={user.id}>
                    <div className="usr-card-main">
                      <div className="usr-card-title">
                        <h3 className="usr-card-name">{user.name || "—"}</h3>
                        {user.id === currentUser?.id && <span className="usr-you">You</span>}
                      </div>
                      <p className="usr-card-contact">{user.email}{user.phone ? ` · ${user.phone}` : ""}</p>
                      <div className="usr-card-meta">
                        <span className="usr-role">{roleSummary(user)}</span>
                        {statusBadge(user)}
                      </div>
                    </div>
                    {actionButtons(user)}
                  </article>
                ))}
              </div>

              <div className="usr-table-wrap">
                <table className="usr-table">
                  <thead>
                    <tr>
                      <th>Name</th>
                      <th>Contact</th>
                      <th>Role</th>
                      <th>Status</th>
                      <th style={{ textAlign: "right" }}>Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {users.map((user) => (
                      <tr key={user.id}>
                        <td className="usr-table-name">
                          {user.name || "—"}
                          {user.id === currentUser?.id && <span className="usr-you">You</span>}
                        </td>
                        <td>{user.email}<br />{user.phone || "—"}</td>
                        <td><span className="usr-role">{roleSummary(user)}</span></td>
                        <td>{statusBadge(user)}</td>
                        <td><div className="usr-table-actions">{actionButtons(user)}</div></td>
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
