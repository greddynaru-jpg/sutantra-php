import { useEffect, useMemo, useRef, useState } from "react";
import { createPortal } from "react-dom";
import AdminLayout from "../components/AdminLayout";
import {
  assignUserRoles,
  getAdminRoles,
  getAdminUsers,
  getUserRoles
} from "../services/api";

function errorMessage(error, fallback) {
  const errors = error?.payload?.errors;
  if (errors && typeof errors === "object") {
    const first = Object.values(errors)[0];
    if (Array.isArray(first) && first.length) return first[0];
  }
  return error?.message || fallback;
}

function initials(name) {
  return String(name || "?")
    .split(/\s+/)
    .slice(0, 2)
    .map((part) => part.charAt(0).toUpperCase())
    .join("");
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

  if (name === "search") return <svg {...common}><circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" /></svg>;
  if (name === "eye") return <svg {...common}><path d="M2.06 12.35a1 1 0 0 1 0-.7 10.75 10.75 0 0 1 19.88 0 1 1 0 0 1 0 .7 10.75 10.75 0 0 1-19.88 0" /><circle cx="12" cy="12" r="3" /></svg>;
  if (name === "pencil") return <svg {...common}><path d="M21.17 6.81a1 1 0 0 0-3.98-3.99L3.84 16.17a2 2 0 0 0-.5.83l-1.32 4.35a.5.5 0 0 0 .62.62l4.35-1.32a2 2 0 0 0 .83-.5z" /><path d="m15 5 4 4" /></svg>;
  if (name === "shield") return <svg {...common}><path d="M12 22s8-3.6 8-10V5l-8-3-8 3v7c0 6.4 8 10 8 10Z" /><path d="m9 12 2 2 4-4" /></svg>;
  if (name === "check") return <svg {...common}><path d="m5 12 4 4L19 6" /></svg>;
  if (name === "close") return <svg {...common}><path d="M18 6 6 18M6 6l12 12" /></svg>;
  return null;
}

const USER_ROLE_STYLES = `
.urv-root { --urv-ink:#172033; --urv-muted:#64748b; --urv-line:#e6eaf1; --urv-brand:#3b5bdb; --urv-soft:#f5f7fb; --urv-good:#0f9960; --urv-warn:#b45309; }
.urv-root .urv-panel { background:#fff; border:1px solid var(--urv-line); border-radius:16px; box-shadow:0 8px 24px rgba(23,32,51,.05); padding:20px; margin-bottom:18px; }
.urv-root .urv-panel-head { display:flex; align-items:flex-start; justify-content:space-between; gap:14px; flex-wrap:wrap; margin-bottom:16px; }
.urv-root .urv-title { margin:0; font-size:16px; font-weight:700; color:var(--urv-ink); letter-spacing:.01em; }
.urv-root .urv-sub { margin:5px 0 0; font-size:12px; color:var(--urv-muted); }
.urv-root .urv-toolbar { display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:16px; }
.urv-root .urv-search { position:relative; flex:1 1 300px; }
.urv-root .urv-search svg { position:absolute; left:12px; top:50%; transform:translateY(-50%); color:#94a3b8; }
.urv-root .urv-search input { width:100%; padding:10px 12px 10px 36px; border:1px solid var(--urv-line); border-radius:10px; font-size:13px; background:var(--urv-soft); color:var(--urv-ink); }
.urv-root .urv-toolbar select { min-width:145px; padding:10px 12px; border:1px solid var(--urv-line); border-radius:10px; font-size:13px; background:#fff; color:var(--urv-ink); }
.urv-root .urv-btn { display:inline-flex; align-items:center; justify-content:center; gap:7px; border:1px solid var(--urv-line); background:#fff; color:var(--urv-ink); border-radius:10px; padding:10px 14px; font-size:13px; font-weight:600; cursor:pointer; }
.urv-root .urv-btn:hover:not(:disabled) { background:var(--urv-soft); }
.urv-root .urv-btn-primary { border-color:var(--urv-brand); background:var(--urv-brand); color:#fff; }
.urv-root .urv-btn-primary:hover:not(:disabled) { background:#314dc4; }
.urv-root .urv-btn:disabled { opacity:.5; cursor:not-allowed; }
.urv-root .urv-count { font-size:12px; color:var(--urv-muted); }
.urv-root .urv-table-wrap { overflow-x:auto; border:1px solid var(--urv-line); border-radius:12px; }
.urv-root .urv-table { width:100%; border-collapse:collapse; min-width:860px; font-size:13px; }
.urv-root .urv-table th { text-align:left; padding:11px 14px; background:var(--urv-soft); color:var(--urv-muted); font-size:11px; text-transform:uppercase; letter-spacing:.06em; border-bottom:1px solid var(--urv-line); white-space:nowrap; }
.urv-root .urv-table td { padding:13px 14px; border-bottom:1px solid #f0f2f7; vertical-align:middle; color:var(--urv-ink); }
.urv-root .urv-table tbody tr:last-child td { border-bottom:0; }
.urv-root .urv-table tbody tr:hover { background:#fbfcff; }
.urv-root .urv-person { display:flex; align-items:center; gap:10px; }
.urv-root .urv-avatar { width:34px; height:34px; border-radius:10px; display:grid; place-items:center; background:#eef2ff; color:var(--urv-brand); font-weight:700; font-size:11px; flex:0 0 auto; }
.urv-root .urv-name { display:block; font-weight:650; }
.urv-root .urv-id { display:block; margin-top:2px; font-size:11px; color:var(--urv-muted); }
.urv-root .urv-contact { display:block; font-size:12px; }
.urv-root .urv-contact-muted { display:block; margin-top:2px; font-size:11px; color:var(--urv-muted); }
.urv-root .urv-role-list { display:flex; flex-wrap:wrap; gap:5px; max-width:250px; }
.urv-root .urv-chip { display:inline-flex; align-items:center; border-radius:7px; padding:4px 8px; background:#eef2ff; color:#3949ab; font-size:10px; font-weight:650; white-space:nowrap; }
.urv-root .urv-chip.muted { background:var(--urv-soft); color:var(--urv-muted); }
.urv-root .urv-none { font-size:12px; color:var(--urv-muted); }
.urv-root .urv-badge { display:inline-block; border-radius:999px; padding:5px 10px; font-size:11px; font-weight:700; background:var(--urv-soft); color:var(--urv-muted); }
.urv-root .urv-badge.ok { background:#eefbf4; color:var(--urv-good); }
.urv-root .urv-badge.off { background:#fff4e5; color:var(--urv-warn); }
.urv-root .urv-badge.brand { background:#eef2ff; color:#3949ab; }
.urv-root .urv-actions { display:flex; flex-wrap:wrap; gap:6px; }
.urv-root .urv-action { display:inline-flex; align-items:center; justify-content:center; width:34px; height:34px; border:1px solid var(--urv-line); background:#fff; color:var(--urv-brand); border-radius:9px; cursor:pointer; transition:background .15s ease, border-color .15s ease, transform .15s ease; }
.urv-root .urv-action:hover:not([aria-disabled="true"]) { background:#eef2ff; border-color:#c7d2fe; transform:translateY(-1px); }
.urv-root .urv-action:focus-visible { outline:2px solid var(--urv-brand); outline-offset:2px; }
.urv-root .urv-action[aria-disabled="true"] { opacity:.4; cursor:not-allowed; }
.urv-root .urv-empty { padding:34px 16px; text-align:center; color:var(--urv-muted); font-size:13px; }
.urv-root .urv-user-strip { display:flex; align-items:center; gap:14px; flex-wrap:wrap; border:1px solid var(--urv-line); border-radius:12px; padding:12px 14px; background:var(--urv-soft); margin-bottom:18px; }
.urv-root .urv-strip-copy { flex:1 1 200px; min-width:0; }
.urv-root .urv-strip-meta { display:flex; flex-wrap:wrap; align-items:center; gap:7px; margin-top:6px; }
.urv-root .urv-role-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:10px; }
.urv-root .urv-role { display:flex; align-items:flex-start; gap:10px; border:1px solid var(--urv-line); border-radius:11px; padding:12px; cursor:pointer; min-width:0; }
.urv-root .urv-role:hover:not(.is-locked) { background:var(--urv-soft); }
.urv-root .urv-role.is-assigned { border-color:#c7d2fe; background:#f5f7ff; }
.urv-root .urv-role.is-locked { cursor:not-allowed; opacity:.72; }
.urv-root .urv-role input { width:16px; height:16px; margin-top:2px; accent-color:var(--urv-brand); flex:0 0 auto; }
.urv-root .urv-role-copy { display:flex; flex-direction:column; gap:3px; flex:1 1 auto; min-width:0; }
.urv-root .urv-role-name { font-size:13px; font-weight:650; color:var(--urv-ink); }
.urv-root .urv-role-code { font-size:10px; color:var(--urv-muted); letter-spacing:.03em; }
.urv-root .urv-role-meta { font-size:10px; color:var(--urv-muted); }
.urv-root .urv-tag { border-radius:6px; padding:3px 7px; font-size:10px; font-weight:700; background:#e0e7ff; color:#3730a3; white-space:nowrap; }
.urv-root .urv-tag.muted { background:var(--urv-soft); color:var(--urv-muted); }
.urv-root .urv-mini { border:0; background:transparent; color:var(--urv-brand); font-size:11px; font-weight:700; cursor:pointer; padding:4px 6px; border-radius:6px; }
.urv-root .urv-mini:hover:not(:disabled) { background:#eef2ff; }
.urv-root .urv-mini:disabled { opacity:.4; cursor:not-allowed; }
.urv-root .urv-form-actions { display:flex; gap:10px; margin-top:18px; flex-wrap:wrap; }
.urv-root .urv-stats { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:10px; }
.urv-root .urv-stat { border:1px solid var(--urv-line); border-radius:11px; padding:12px 14px; background:var(--urv-soft); }
.urv-root .urv-stat-label { display:block; font-size:10px; text-transform:uppercase; letter-spacing:.06em; color:var(--urv-muted); font-weight:700; }
.urv-root .urv-stat-value { display:block; margin-top:5px; font-size:13px; font-weight:700; color:var(--urv-ink); word-break:break-word; }
.urv-root .urv-section-title { margin:18px 0 9px; font-size:13px; font-weight:700; color:var(--urv-ink); }
.urv-tip { position:fixed; z-index:2147483647; transform:translate(-50%,-100%); background:#172033; color:#fff; border-radius:7px; padding:6px 9px; font-size:11px; font-weight:600; line-height:1.25; white-space:nowrap; pointer-events:none; box-shadow:0 6px 18px rgba(15,23,42,.24); }
.urv-tip.is-below { transform:translate(-50%,0); }
.urv-tip::after { content:""; position:absolute; left:50%; bottom:-5px; width:8px; height:8px; background:#172033; transform:translateX(-50%) rotate(45deg); }
.urv-tip.is-below::after { bottom:auto; top:-5px; }
@media (max-width:900px) {
  .urv-root .urv-role-grid, .urv-root .urv-stats { grid-template-columns:1fr; }
}
@media (max-width:760px) {
  .urv-root .urv-table { min-width:0; }
  .urv-root .urv-table thead { display:none; }
  .urv-root .urv-table, .urv-root .urv-table tbody, .urv-root .urv-table tr, .urv-root .urv-table td { display:block; width:100%; }
  .urv-root .urv-table tr { padding:12px; border-bottom:1px solid var(--urv-line); }
  .urv-root .urv-table td { border:0; padding:6px 0; display:flex; justify-content:space-between; gap:12px; }
  .urv-root .urv-table td::before { content:attr(data-label); flex:0 0 96px; color:var(--urv-muted); font-size:11px; text-transform:uppercase; letter-spacing:.05em; font-weight:700; }
  .urv-root .urv-toolbar select { flex:1 1 140px; }
}
`;

export default function AdminUserRolesPage() {
  const [users, setUsers] = useState([]);
  const [roles, setRoles] = useState([]);
  const [search, setSearch] = useState("");
  const [typeFilter, setTypeFilter] = useState("");
  const [statusFilter, setStatusFilter] = useState("");
  const [selectedUser, setSelectedUser] = useState(null);
  const [viewUser, setViewUser] = useState(null);
  const [currentRoles, setCurrentRoles] = useState([]);
  const [assignedIds, setAssignedIds] = useState([]);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [tip, setTip] = useState(null);
  const tipTimer = useRef(null);

  useEffect(() => {
    loadUsers();
    loadRoles();
  }, []);

  useEffect(() => () => clearTimeout(tipTimer.current), []);

  async function loadUsers() {
    try {
      setLoading(true);
      const list = await getAdminUsers();
      setUsers(Array.isArray(list) ? list : []);
    } catch (loadError) {
      setError(errorMessage(loadError, "Unable to load users."));
    } finally {
      setLoading(false);
    }
  }

  async function loadRoles() {
    try {
      const list = await getAdminRoles({ is_active: "true" });
      setRoles(Array.isArray(list) ? list : []);
    } catch (loadError) {
      setError(errorMessage(loadError, "Unable to load roles."));
    }
  }

  function scheduleTip(label, event) {
    const element = event.currentTarget;
    clearTimeout(tipTimer.current);
    tipTimer.current = setTimeout(() => {
      const rect = element.getBoundingClientRect();
      const below = rect.top < 52;
      setTip({
        label,
        left: Math.min(Math.max(rect.left + rect.width / 2, 70), window.innerWidth - 70),
        top: below ? rect.bottom + 8 : rect.top - 8,
        below
      });
    }, 220);
  }

  function hideTip() {
    clearTimeout(tipTimer.current);
    setTip(null);
  }

  function resetPanels() {
    hideTip();
    setError("");
    setNotice("");
    setSelectedUser(null);
    setViewUser(null);
    setCurrentRoles([]);
    setAssignedIds([]);
  }

  function iconAction(label, icon, onClick) {
    return (
      <button
        type="button"
        className="urv-action"
        aria-label={label}
        onClick={() => {
          hideTip();
          onClick();
        }}
        onMouseEnter={(event) => scheduleTip(label, event)}
        onMouseLeave={hideTip}
        onFocus={(event) => scheduleTip(label, event)}
        onBlur={hideTip}
      >
        <Icon name={icon} size={15} />
      </button>
    );
  }

  function openView(user) {
    resetPanels();
    setViewUser(user);
  }

  async function openAssign(user) {
    resetPanels();
    try {
      setBusy(true);
      const assigned = await getUserRoles(user.id);
      const list = Array.isArray(assigned) ? assigned : [];
      setSelectedUser(user);
      setCurrentRoles(list);
      setAssignedIds(list.map((role) => role.id));
    } catch (loadError) {
      setError(errorMessage(loadError, "Unable to load this user's roles."));
    } finally {
      setBusy(false);
    }
  }

  const assignableRoles = useMemo(
    () => roles.filter((role) => role.code !== "SUPER_ADMIN" && role.isActive !== false),
    [roles]
  );

  const assignableIds = useMemo(() => assignableRoles.map((role) => role.id), [assignableRoles]);

  function toggleRole(id) {
    setAssignedIds((current) =>
      current.includes(id) ? current.filter((item) => item !== id) : [...current, id]
    );
  }

  function selectAll() {
    setAssignedIds((current) => [...new Set([...current, ...assignableIds])]);
  }

  function clearAll() {
    const lockedIds = roles.filter((role) => role.code === "SUPER_ADMIN").map((role) => role.id);
    setAssignedIds((current) => current.filter((id) => lockedIds.includes(id)));
  }

  async function save(event) {
    event.preventDefault();
    if (!selectedUser) return;
    try {
      setBusy(true);
      setError("");
      setNotice("");
      const saved = await assignUserRoles(selectedUser.id, assignedIds);
      const list = Array.isArray(saved) ? saved : [];
      setCurrentRoles(list);
      setAssignedIds(list.map((role) => role.id));
      setNotice("User roles saved.");
      await loadUsers();
    } catch (saveError) {
      setError(errorMessage(saveError, "Unable to save user roles."));
    } finally {
      setBusy(false);
    }
  }

  const filteredUsers = useMemo(() => {
    const term = search.trim().toLowerCase();
    return users.filter((user) => {
      const matchesTerm =
        !term ||
        [user.id, user.name, user.email, user.phone]
          .some((value) => String(value ?? "").toLowerCase().includes(term));
      const matchesType = !typeFilter || user.role === typeFilter;
      const matchesStatus = !statusFilter || String(Boolean(user.is_active)) === statusFilter;
      return matchesTerm && matchesType && matchesStatus;
    });
  }, [users, search, typeFilter, statusFilter]);

  const allSelected = assignableIds.length > 0 && assignableIds.every((id) => assignedIds.includes(id));

  return (
    <AdminLayout title="User Role Assignment">
      <style>{USER_ROLE_STYLES}</style>
      <div className="urv-root">
        {tip && createPortal(
          <div
            className={`urv-tip${tip.below ? " is-below" : ""}`}
            style={{ left: tip.left, top: tip.top }}
            role="tooltip"
          >
            {tip.label}
          </div>,
          document.body
        )}
        {error && <div className="notice error" role="alert">{error}</div>}
        {notice && <div className="notice success" role="status">{notice}</div>}

        {viewUser && (
          <section className="urv-panel">
            <div className="urv-panel-head">
              <div>
                <h2 className="urv-title">{viewUser.name}</h2>
                <p className="urv-sub">Account details and current application roles.</p>
              </div>
              <div className="urv-actions">
                <button className="urv-btn" type="button" onClick={() => openAssign(viewUser)}>Assign roles</button>
                <button className="urv-btn" type="button" onClick={() => setViewUser(null)}>Close</button>
              </div>
            </div>
            <div className="urv-stats">
              <div className="urv-stat"><span className="urv-stat-label">User ID</span><span className="urv-stat-value">#{viewUser.id}</span></div>
              <div className="urv-stat"><span className="urv-stat-label">Email</span><span className="urv-stat-value">{viewUser.email || "—"}</span></div>
              <div className="urv-stat"><span className="urv-stat-label">Contact</span><span className="urv-stat-value">{viewUser.phone || "—"}</span></div>
              <div className="urv-stat"><span className="urv-stat-label">Account type</span><span className="urv-stat-value">{viewUser.role || "—"}</span></div>
              <div className="urv-stat"><span className="urv-stat-label">Status</span><span className="urv-stat-value">{viewUser.is_active ? "Active" : "Inactive"}</span></div>
              <div className="urv-stat"><span className="urv-stat-label">Roles</span><span className="urv-stat-value">{Array.isArray(viewUser.roles) ? viewUser.roles.length : 0}</span></div>
            </div>
            <h3 className="urv-section-title">Current roles</h3>
            {Array.isArray(viewUser.roles) && viewUser.roles.length > 0 ? (
              <div className="urv-role-list">
                {viewUser.roles.map((role) => <span key={role.id} className="urv-chip">{role.name}</span>)}
              </div>
            ) : (
              <p className="urv-empty">No roles assigned.</p>
            )}
          </section>
        )}

        {selectedUser && (
          <section className="urv-panel">
            <div className="urv-panel-head">
              <div>
                <h2 className="urv-title">Assign roles</h2>
                <p className="urv-sub">Choose the application roles for this account.</p>
              </div>
              <div className="urv-actions">
                <button className="urv-mini" type="button" onClick={selectAll} disabled={busy || assignableIds.length === 0 || allSelected}>Select all</button>
                <button className="urv-mini" type="button" onClick={clearAll} disabled={busy || assignedIds.length === 0}>Clear</button>
              </div>
            </div>

            <div className="urv-user-strip">
              <span className="urv-avatar">{initials(selectedUser.name)}</span>
              <span className="urv-strip-copy">
                <span className="urv-name">{selectedUser.name}</span>
                <span className="urv-contact-muted">#{selectedUser.id} · {selectedUser.email || "No email"} · {selectedUser.phone || "No phone"}</span>
                <span className="urv-strip-meta">
                  <span className="urv-badge brand">{selectedUser.role || "—"}</span>
                  <span className={`urv-badge ${selectedUser.is_active ? "ok" : "off"}`}>{selectedUser.is_active ? "Active" : "Inactive"}</span>
                  {currentRoles.map((role) => (
                    <span key={role.id} className="urv-chip">{role.name}</span>
                  ))}
                </span>
              </span>
            </div>

            <form onSubmit={save}>
              <div className="urv-role-grid">
                {roles.map((role) => {
                  const isSuper = role.code === "SUPER_ADMIN";
                  const checked = assignedIds.includes(role.id);
                  return (
                    <label
                      key={role.id}
                      className={`urv-role ${checked ? "is-assigned" : ""} ${isSuper ? "is-locked" : ""}`}
                    >
                      <input
                        type="checkbox"
                        checked={checked}
                        disabled={isSuper || busy}
                        onChange={() => toggleRole(role.id)}
                      />
                      <span className="urv-role-copy">
                        <span className="urv-role-name">{role.name}</span>
                        <span className="urv-role-code">{role.code}</span>
                        {(typeof role.permissionsCount === "number" || typeof role.usersCount === "number") && (
                          <span className="urv-role-meta">
                            {role.permissionsCount ?? 0} permissions · {role.usersCount ?? 0} users
                          </span>
                        )}
                      </span>
                      {checked && <span className="urv-tag">Assigned</span>}
                      {isSuper && <span className="urv-tag muted">Account type</span>}
                    </label>
                  );
                })}
              </div>
              <div className="urv-form-actions">
                <button className="urv-btn urv-btn-primary" type="submit" disabled={busy}>{busy ? "Saving…" : "Save roles"}</button>
                <button className="urv-btn" type="button" onClick={resetPanels} disabled={busy}>Cancel</button>
              </div>
            </form>
          </section>
        )}

        <section className="urv-panel">
          <div className="urv-toolbar">
            <form
              className="urv-search"
              onSubmit={(event) => event.preventDefault()}
            >
              <Icon name="search" />
              <input
                type="search"
                placeholder="Search name, email, phone or ID"
                value={search}
                onChange={(event) => setSearch(event.target.value)}
              />
            </form>
            <select aria-label="Filter by account type" value={typeFilter} onChange={(event) => setTypeFilter(event.target.value)}>
              <option value="">All account types</option>
              <option value="USER">User</option>
              <option value="ADMIN">Admin</option>
              <option value="SUPER_ADMIN">Super Admin</option>
            </select>
            <select aria-label="Filter by status" value={statusFilter} onChange={(event) => setStatusFilter(event.target.value)}>
              <option value="">All statuses</option>
              <option value="true">Active</option>
              <option value="false">Inactive</option>
            </select>
            <button
              className="urv-btn"
              type="button"
              disabled={!search && !typeFilter && !statusFilter}
              onClick={() => {
                setSearch("");
                setTypeFilter("");
                setStatusFilter("");
              }}
            >
              <Icon name="close" size={13} /> Reset
            </button>
            <span className="urv-count">
              {loading ? "Loading…" : `${filteredUsers.length} user${filteredUsers.length === 1 ? "" : "s"}`}
            </span>
          </div>

          {loading ? (
            <div className="urv-empty">Loading users…</div>
          ) : filteredUsers.length === 0 ? (
            <div className="urv-empty">No users match the current search and filters.</div>
          ) : (
            <div className="urv-table-wrap">
              <table className="urv-table">
                <thead>
                  <tr>
                    <th>User</th>
                    <th>Contact</th>
                    <th>Assigned roles</th>
                    <th>Account type</th>
                    <th>Status</th>
                    <th>Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {filteredUsers.map((user) => {
                    const userRoles = Array.isArray(user.roles) ? user.roles : [];
                    return (
                      <tr key={user.id}>
                        <td data-label="User">
                          <div className="urv-person">
                            <span className="urv-avatar">{initials(user.name)}</span>
                            <span>
                              <span className="urv-name">{user.name}</span>
                              <span className="urv-id">#{user.id}</span>
                            </span>
                          </div>
                        </td>
                        <td data-label="Contact">
                          <span className="urv-contact">{user.email || "—"}</span>
                          <span className="urv-contact-muted">{user.phone || "No phone"}</span>
                        </td>
                        <td data-label="Assigned roles">
                          <div className="urv-role-list">
                            {userRoles.length === 0 ? (
                              <span className="urv-none">None</span>
                            ) : (
                              <>
                                {userRoles.slice(0, 2).map((role) => (
                                  <span key={role.id} className="urv-chip">{role.name}</span>
                                ))}
                                {userRoles.length > 2 && <span className="urv-chip muted">+{userRoles.length - 2}</span>}
                              </>
                            )}
                          </div>
                        </td>
                        <td data-label="Account type"><span className="urv-badge brand">{user.role || "—"}</span></td>
                        <td data-label="Status">
                          <span className={`urv-badge ${user.is_active ? "ok" : "off"}`}>{user.is_active ? "Active" : "Inactive"}</span>
                        </td>
                        <td data-label="Actions">
                          <div className="urv-actions">
                            {iconAction("View User", "eye", () => openView(user))}
                            {iconAction("Assign Roles", "pencil", () => openAssign(user))}
                          </div>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          )}
        </section>
      </div>
    </AdminLayout>
  );
}
