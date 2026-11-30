import { useEffect, useMemo, useRef, useState } from "react";
import { createPortal } from "react-dom";
import AdminLayout from "../components/AdminLayout";
import {
  assignRolePermissions,
  createRole,
  getAdminPermissions,
  getAdminRole,
  getAdminRoles,
  getRolePermissions,
  getRoleUsers,
  setRoleActive,
  updateRole
} from "../services/api";

const EMPTY = { code: "", name: "", description: "", isActive: true };

function errorMessage(error, fallback) {
  const errors = error?.payload?.errors;
  if (errors && typeof errors === "object") {
    const first = Object.values(errors)[0];
    if (Array.isArray(first) && first.length) return first[0];
  }
  return error?.message || fallback;
}

function moduleLabel(module) {
  return String(module || "General")
    .replace(/_/g, " ")
    .replace(/\b\w/g, (letter) => letter.toUpperCase());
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

  if (name === "plus") return <svg {...common}><path d="M12 5v14M5 12h14" /></svg>;
  if (name === "search") return <svg {...common}><circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" /></svg>;
  if (name === "eye") return <svg {...common}><path d="M2.06 12.35a1 1 0 0 1 0-.7 10.75 10.75 0 0 1 19.88 0 1 1 0 0 1 0 .7 10.75 10.75 0 0 1-19.88 0" /><circle cx="12" cy="12" r="3" /></svg>;
  if (name === "pencil") return <svg {...common}><path d="M21.17 6.81a1 1 0 0 0-3.98-3.99L3.84 16.17a2 2 0 0 0-.5.83l-1.32 4.35a.5.5 0 0 0 .62.62l4.35-1.32a2 2 0 0 0 .83-.5z" /><path d="m15 5 4 4" /></svg>;
  if (name === "shield") return <svg {...common}><path d="M12 22s8-3.6 8-10V5l-8-3-8 3v7c0 6.4 8 10 8 10Z" /><path d="m9 12 2 2 4-4" /></svg>;
  if (name === "shield-check") return <svg {...common}><path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z" /><path d="m9 12 2 2 4-4" /></svg>;
  if (name === "power") return <svg {...common}><path d="M12 3v9" /><path d="M6.3 6.3a9 9 0 1 0 11.4 0" /></svg>;
  if (name === "users") return <svg {...common}><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" /><circle cx="9" cy="7" r="4" /><path d="M22 21v-2a4 4 0 0 0-3-3.87" /></svg>;
  if (name === "check") return <svg {...common}><path d="m5 12 4 4L19 6" /></svg>;
  if (name === "close") return <svg {...common}><path d="M18 6 6 18M6 6l12 12" /></svg>;
  return null;
}

const ROLE_STYLES = `
.rolv-root { --rolv-ink:#172033; --rolv-muted:#64748b; --rolv-line:#e6eaf1; --rolv-brand:#3b5bdb; --rolv-soft:#f5f7fb; --rolv-good:#0f9960; --rolv-warn:#b45309; }
.rolv-root .rolv-panel { background:#fff; border:1px solid var(--rolv-line); border-radius:16px; box-shadow:0 8px 24px rgba(23,32,51,.05); padding:20px; margin-bottom:18px; }
.rolv-root .rolv-panel-head { display:flex; align-items:flex-start; justify-content:space-between; gap:14px; flex-wrap:wrap; margin-bottom:16px; }
.rolv-root .rolv-title { margin:0; font-size:16px; font-weight:700; color:var(--rolv-ink); letter-spacing:.01em; }
.rolv-root .rolv-sub { margin:5px 0 0; font-size:12px; color:var(--rolv-muted); }
.rolv-root .rolv-add { display:inline-flex; align-items:center; gap:8px; border:0; border-radius:10px; padding:10px 16px; background:var(--rolv-brand); color:#fff; font-weight:650; font-size:13px; cursor:pointer; box-shadow:0 6px 16px rgba(59,91,219,.22); }
.rolv-root .rolv-add:hover { background:#314dc4; }
.rolv-root .rolv-toolbar { display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:16px; }
.rolv-root .rolv-search { position:relative; flex:1 1 280px; }
.rolv-root .rolv-search svg { position:absolute; left:12px; top:50%; transform:translateY(-50%); color:#94a3b8; }
.rolv-root .rolv-search input { width:100%; padding:10px 12px 10px 36px; border:1px solid var(--rolv-line); border-radius:10px; font-size:13px; background:var(--rolv-soft); color:var(--rolv-ink); }
.rolv-root .rolv-toolbar select { min-width:150px; padding:10px 12px; border:1px solid var(--rolv-line); border-radius:10px; font-size:13px; background:#fff; color:var(--rolv-ink); }
.rolv-root .rolv-btn { display:inline-flex; align-items:center; justify-content:center; gap:7px; border:1px solid var(--rolv-line); background:#fff; color:var(--rolv-ink); border-radius:10px; padding:10px 14px; font-size:13px; font-weight:600; cursor:pointer; }
.rolv-root .rolv-btn:hover:not(:disabled) { background:var(--rolv-soft); }
.rolv-root .rolv-btn-primary { border-color:var(--rolv-brand); background:var(--rolv-brand); color:#fff; }
.rolv-root .rolv-btn-primary:hover:not(:disabled) { background:#314dc4; }
.rolv-root .rolv-btn:disabled { opacity:.5; cursor:not-allowed; }
.rolv-root .rolv-count { font-size:12px; color:var(--rolv-muted); }
.rolv-root .rolv-table-wrap { overflow-x:auto; border:1px solid var(--rolv-line); border-radius:12px; }
.rolv-root .rolv-table { width:100%; border-collapse:collapse; min-width:720px; font-size:13px; }
.rolv-root .rolv-table th { text-align:left; padding:11px 14px; background:var(--rolv-soft); color:var(--rolv-muted); font-size:11px; text-transform:uppercase; letter-spacing:.06em; border-bottom:1px solid var(--rolv-line); white-space:nowrap; }
.rolv-root .rolv-table td { padding:13px 14px; border-bottom:1px solid #f0f2f7; vertical-align:middle; color:var(--rolv-ink); }
.rolv-root .rolv-table tbody tr:last-child td { border-bottom:0; }
.rolv-root .rolv-table tbody tr:hover { background:#fbfcff; }
.rolv-root .rolv-person { display:flex; align-items:center; gap:10px; }
.rolv-root .rolv-avatar { width:34px; height:34px; border-radius:10px; display:grid; place-items:center; background:#eef2ff; color:var(--rolv-brand); font-weight:700; font-size:11px; flex:0 0 auto; }
.rolv-root .rolv-name { display:block; font-weight:650; }
.rolv-root .rolv-code { display:block; margin-top:2px; font-size:11px; color:var(--rolv-muted); letter-spacing:.03em; }
.rolv-root .rolv-count-pill { display:inline-flex; align-items:center; gap:6px; border-radius:999px; padding:5px 10px; background:#eef2ff; color:#3949ab; font-size:11px; font-weight:650; white-space:nowrap; }
.rolv-root .rolv-status { display:inline-flex; align-items:center; gap:7px; border-radius:999px; padding:5px 10px; font-size:11px; font-weight:700; background:#eefbf4; color:var(--rolv-good); }
.rolv-root .rolv-status.off { background:#fff4e5; color:var(--rolv-warn); }
.rolv-root .rolv-dot { width:7px; height:7px; border-radius:50%; background:currentColor; }
.rolv-root .rolv-tag { display:inline-block; margin-left:6px; border-radius:6px; padding:3px 7px; background:var(--rolv-soft); color:var(--rolv-muted); font-size:10px; font-weight:700; text-transform:uppercase; letter-spacing:.04em; }
.rolv-root .rolv-actions { display:flex; flex-wrap:wrap; gap:6px; }
.rolv-root .rolv-action { display:inline-flex; align-items:center; justify-content:center; width:34px; height:34px; border:1px solid var(--rolv-line); background:#fff; color:var(--rolv-brand); border-radius:9px; cursor:pointer; transition:background .15s ease, border-color .15s ease, transform .15s ease; }
.rolv-root .rolv-action:hover:not([aria-disabled="true"]) { background:#eef2ff; border-color:#c7d2fe; transform:translateY(-1px); }
.rolv-root .rolv-action:focus-visible { outline:2px solid var(--rolv-brand); outline-offset:2px; }
.rolv-root .rolv-action[aria-disabled="true"] { opacity:.4; cursor:not-allowed; }
.rolv-root .rolv-action.danger { color:#b42318; }
.rolv-root .rolv-action.danger:hover:not([aria-disabled="true"]) { background:#fff1f0; border-color:#fecaca; }
.rolv-tip { position:fixed; z-index:2147483647; transform:translate(-50%,-100%); background:#172033; color:#fff; border-radius:7px; padding:6px 9px; font-size:11px; font-weight:600; line-height:1.25; white-space:nowrap; pointer-events:none; box-shadow:0 6px 18px rgba(15,23,42,.24); }
.rolv-tip.is-below { transform:translate(-50%,0); }
.rolv-tip::after { content:""; position:absolute; left:50%; bottom:-5px; width:8px; height:8px; background:#172033; transform:translateX(-50%) rotate(45deg); }
.rolv-tip.is-below::after { bottom:auto; top:-5px; }
.rolv-root .rolv-empty { padding:34px 16px; text-align:center; color:var(--rolv-muted); font-size:13px; }
.rolv-root .rolv-form-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:16px; }
.rolv-root .rolv-field { display:flex; flex-direction:column; gap:7px; font-size:12px; font-weight:650; color:var(--rolv-ink); }
.rolv-root .rolv-field input[type="text"], .rolv-root .rolv-field textarea { width:100%; border:1px solid var(--rolv-line); border-radius:10px; padding:10px 12px; font-size:13px; color:var(--rolv-ink); background:#fff; font-family:inherit; }
.rolv-root .rolv-field textarea { resize:vertical; }
.rolv-root .rolv-field input:disabled { background:var(--rolv-soft); color:var(--rolv-muted); }
.rolv-root .rolv-hint { font-size:11px; font-weight:400; color:var(--rolv-muted); }
.rolv-root .rolv-span-2 { grid-column:1 / -1; }
.rolv-root .rolv-toggle { display:flex; align-items:center; gap:12px; border:1px solid var(--rolv-line); border-radius:12px; padding:12px 14px; background:var(--rolv-soft); }
.rolv-root .rolv-toggle input { width:18px; height:18px; accent-color:var(--rolv-brand); }
.rolv-root .rolv-toggle-copy { display:flex; flex-direction:column; gap:3px; }
.rolv-root .rolv-toggle-copy strong { font-size:13px; }
.rolv-root .rolv-toggle-copy span { font-size:11px; color:var(--rolv-muted); }
.rolv-root .rolv-form-actions { display:flex; gap:10px; margin-top:18px; flex-wrap:wrap; }
.rolv-root .rolv-group-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:14px; }
.rolv-root .rolv-group { border:1px solid var(--rolv-line); border-radius:12px; padding:14px; margin:0; min-width:0; }
.rolv-root .rolv-group-head { display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap; margin-bottom:10px; }
.rolv-root .rolv-group-name { margin:0; font-size:13px; font-weight:700; color:var(--rolv-ink); }
.rolv-root .rolv-group-meta { margin:3px 0 0; font-size:11px; color:var(--rolv-muted); }
.rolv-root .rolv-group-actions { display:flex; gap:6px; }
.rolv-root .rolv-mini { border:0; background:transparent; color:var(--rolv-brand); font-size:11px; font-weight:700; cursor:pointer; padding:3px 5px; border-radius:6px; }
.rolv-root .rolv-mini:hover:not(:disabled) { background:#eef2ff; }
.rolv-root .rolv-mini:disabled { opacity:.4; cursor:not-allowed; }
.rolv-root .rolv-perms { display:grid; gap:7px; }
.rolv-root .rolv-perm { display:flex; align-items:center; gap:9px; border:1px solid transparent; border-radius:9px; padding:8px 9px; cursor:pointer; }
.rolv-root .rolv-perm:hover:not(.is-locked) { background:var(--rolv-soft); }
.rolv-root .rolv-perm.is-assigned { border-color:#c7d2fe; background:#f5f7ff; }
.rolv-root .rolv-perm.is-locked { cursor:not-allowed; opacity:.72; }
.rolv-root .rolv-perm input { width:16px; height:16px; accent-color:var(--rolv-brand); flex:0 0 auto; }
.rolv-root .rolv-perm-copy { display:flex; flex-direction:column; gap:2px; min-width:0; flex:1 1 auto; }
.rolv-root .rolv-perm-name { font-size:12px; font-weight:650; color:var(--rolv-ink); }
.rolv-root .rolv-perm-code { font-size:10px; color:var(--rolv-muted); word-break:break-word; }
.rolv-root .rolv-perm-tag { border-radius:6px; padding:3px 7px; font-size:10px; font-weight:700; background:#e0e7ff; color:#3730a3; white-space:nowrap; }
.rolv-root .rolv-perm-tag.muted { background:var(--rolv-soft); color:var(--rolv-muted); }
.rolv-root .rolv-stats { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:10px; margin-bottom:18px; }
.rolv-root .rolv-stat { border:1px solid var(--rolv-line); border-radius:11px; padding:12px 14px; background:var(--rolv-soft); }
.rolv-root .rolv-stat-label { display:block; font-size:10px; text-transform:uppercase; letter-spacing:.06em; color:var(--rolv-muted); font-weight:700; }
.rolv-root .rolv-stat-value { display:block; margin-top:5px; font-size:14px; font-weight:700; color:var(--rolv-ink); word-break:break-word; }
.rolv-root .rolv-section-title { margin:18px 0 9px; font-size:13px; font-weight:700; color:var(--rolv-ink); }
.rolv-root .rolv-chips { display:flex; flex-wrap:wrap; gap:7px; }
.rolv-root .rolv-chip { border-radius:8px; padding:6px 10px; background:#eef2ff; color:#3949ab; font-size:11px; font-weight:650; }
.rolv-root .rolv-users { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:8px; }
.rolv-root .rolv-user { display:flex; align-items:center; gap:9px; border:1px solid var(--rolv-line); border-radius:10px; padding:9px 11px; }
.rolv-root .rolv-user-name { display:block; font-size:12px; font-weight:650; }
.rolv-root .rolv-user-meta { display:block; margin-top:2px; font-size:11px; color:var(--rolv-muted); }
@media (max-width:900px) {
  .rolv-root .rolv-group-grid, .rolv-root .rolv-users { grid-template-columns:1fr; }
  .rolv-root .rolv-stats { grid-template-columns:repeat(2,minmax(0,1fr)); }
}
@media (max-width:760px) {
  .rolv-root .rolv-form-grid { grid-template-columns:1fr; }
  .rolv-root .rolv-span-2 { grid-column:auto; }
  .rolv-root .rolv-table { min-width:0; }
  .rolv-root .rolv-table thead { display:none; }
  .rolv-root .rolv-table, .rolv-root .rolv-table tbody, .rolv-root .rolv-table tr, .rolv-root .rolv-table td { display:block; width:100%; }
  .rolv-root .rolv-table tr { padding:12px; border-bottom:1px solid var(--rolv-line); }
  .rolv-root .rolv-table td { border:0; padding:6px 0; display:flex; justify-content:space-between; gap:12px; }
  .rolv-root .rolv-table td::before { content:attr(data-label); flex:0 0 92px; color:var(--rolv-muted); font-size:11px; text-transform:uppercase; letter-spacing:.05em; font-weight:700; }
  .rolv-root .rolv-toolbar select { flex:1 1 140px; }
}
`;

export default function AdminRolesPage() {
  const [roles, setRoles] = useState([]);
  const [permissions, setPermissions] = useState([]);
  const [search, setSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState("");
  const [form, setForm] = useState(null);
  const [view, setView] = useState(null);
  const [selectedRole, setSelectedRole] = useState(null);
  const [assignedIds, setAssignedIds] = useState([]);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [tip, setTip] = useState(null);
  const tipTimer = useRef(null);

  useEffect(() => {
    load();
    loadPermissions();
  }, []);

  useEffect(() => () => clearTimeout(tipTimer.current), []);

  async function load(term = search, status = statusFilter) {
    try {
      setLoading(true);
      const list = await getAdminRoles({ search: term, is_active: status });
      setRoles(Array.isArray(list) ? list : []);
    } catch (loadError) {
      setError(errorMessage(loadError, "Unable to load roles."));
    } finally {
      setLoading(false);
    }
  }

  async function loadPermissions() {
    try {
      const list = await getAdminPermissions();
      setPermissions(Array.isArray(list) ? list : []);
    } catch {
      setPermissions([]);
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
    setForm(null);
    setView(null);
    setSelectedRole(null);
    setAssignedIds([]);
  }

  function openCreate() {
    resetPanels();
    setForm({ ...EMPTY });
  }

  function openEdit(role) {
    resetPanels();
    setForm({
      id: role.id,
      code: role.code || "",
      name: role.name || "",
      description: role.description || "",
      isActive: Boolean(role.isActive)
    });
  }

  async function openView(role) {
    resetPanels();
    try {
      setBusy(true);
      const [detail, assigned, users] = await Promise.all([
        getAdminRole(role.id),
        getRolePermissions(role.id),
        getRoleUsers(role.id)
      ]);
      setView({
        detail,
        permissions: Array.isArray(assigned) ? assigned : [],
        users: Array.isArray(users) ? users : []
      });
    } catch (viewError) {
      setError(errorMessage(viewError, "Unable to load the role."));
    } finally {
      setBusy(false);
    }
  }

  async function openAssignments(role) {
    resetPanels();
    try {
      setBusy(true);
      const [detail, assigned] = await Promise.all([
        getAdminRole(role.id),
        getRolePermissions(role.id)
      ]);
      setSelectedRole(detail);
      setAssignedIds((Array.isArray(assigned) ? assigned : []).map((item) => item.id));
    } catch (assignmentError) {
      setError(errorMessage(assignmentError, "Unable to load role permissions."));
    } finally {
      setBusy(false);
    }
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
        description: form.description || null,
        is_active: form.isActive
      };
      if (form.id) {
        await updateRole(form.id, fields);
        setNotice("Role updated.");
      } else {
        await createRole(fields);
        setNotice("Role created.");
      }
      setForm(null);
      await load();
    } catch (submitError) {
      setError(errorMessage(submitError, "Unable to save the role."));
    } finally {
      setBusy(false);
    }
  }

  async function toggleActive(role) {
    try {
      setBusy(true);
      setError("");
      setNotice("");
      await setRoleActive(role.id, !role.isActive);
      setNotice(role.isActive ? "Role deactivated." : "Role activated.");
      await load();
    } catch (toggleError) {
      setError(errorMessage(toggleError, "Unable to change the role status."));
    } finally {
      setBusy(false);
    }
  }

  function roleAction(label, icon, onClick, options = {}) {
    const restricted = Boolean(options.restricted);
    return (
      <button
        type="button"
        className={`rolv-action${options.danger ? " danger" : ""}`}
        aria-label={label}
        aria-disabled={restricted || undefined}
        onClick={() => {
          if (restricted) return;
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

  const editableIds = useMemo(
    () => permissions.filter((permission) => permission.isActive).map((permission) => permission.id),
    [permissions]
  );

  const groups = useMemo(() => {
    const byModule = new Map();
    permissions.forEach((permission) => {
      const key = permission.module || "General";
      if (!byModule.has(key)) byModule.set(key, []);
      byModule.get(key).push(permission);
    });

    return [...byModule.entries()]
      .sort(([left], [right]) => left.localeCompare(right))
      .map(([module, items]) => {
        const editable = items.filter((permission) => permission.isActive).map((permission) => permission.id);
        return {
          key: module,
          label: moduleLabel(module),
          items,
          editable,
          selected: editable.filter((id) => assignedIds.includes(id)).length
        };
      });
  }, [permissions, assignedIds]);

  function togglePermission(id) {
    setAssignedIds((current) =>
      current.includes(id) ? current.filter((item) => item !== id) : [...current, id]
    );
  }

  function selectGroup(group) {
    setAssignedIds((current) => [...new Set([...current, ...group.editable])]);
  }

  function clearGroup(group) {
    setAssignedIds((current) => current.filter((id) => !group.editable.includes(id)));
  }

  function selectAll() {
    setAssignedIds((current) => [...new Set([...current, ...editableIds])]);
  }

  function clearAll() {
    setAssignedIds((current) => current.filter((id) => !editableIds.includes(id)));
  }

  async function saveAssignments(event) {
    event.preventDefault();
    if (!selectedRole || selectedRole.isProtected) return;
    try {
      setBusy(true);
      setError("");
      setNotice("");
      const saved = await assignRolePermissions(selectedRole.id, assignedIds);
      setAssignedIds((Array.isArray(saved) ? saved : []).map((item) => item.id));
      setNotice("Role permissions saved.");
      await load();
    } catch (saveError) {
      setError(errorMessage(saveError, "Unable to save role permissions."));
    } finally {
      setBusy(false);
    }
  }

  const locked = Boolean(selectedRole?.isProtected);

  return (
    <AdminLayout
      title="Roles & Permissions"
      actions={
        <button className="rolv-add" type="button" onClick={openCreate}>
          <Icon name="plus" /> Add role
        </button>
      }
    >
      <style>{ROLE_STYLES}</style>
      <div className="rolv-root">
        {tip && createPortal(
          <div
            className={`rolv-tip${tip.below ? " is-below" : ""}`}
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
          <section className="rolv-panel">
            <div className="rolv-panel-head">
              <div>
                <h2 className="rolv-title">{form.id ? "Edit role" : "New role"}</h2>
                <p className="rolv-sub">{form.id ? `Updating ${form.code}` : "Create a role and choose whether it is active."}</p>
              </div>
            </div>
            <form onSubmit={submit}>
              <div className="rolv-form-grid">
                <label className="rolv-field">
                  Role name
                  <input
                    type="text"
                    required
                    maxLength={100}
                    value={form.name}
                    onChange={(event) => setField("name", event.target.value)}
                  />
                </label>
                <label className="rolv-field">
                  Code
                  <input
                    type="text"
                    required
                    maxLength={50}
                    value={form.code}
                    disabled={Boolean(form.id)}
                    onChange={(event) => setField("code", event.target.value)}
                  />
                  {!form.id && <span className="rolv-hint">Uppercase letters, numbers and underscores.</span>}
                </label>
                <label className="rolv-field rolv-span-2">
                  Description
                  <textarea
                    rows={2}
                    maxLength={255}
                    value={form.description}
                    onChange={(event) => setField("description", event.target.value)}
                  />
                </label>
                <div className="rolv-field rolv-span-2">
                  <label className="rolv-toggle">
                    <input
                      type="checkbox"
                      checked={form.isActive}
                      onChange={(event) => setField("isActive", event.target.checked)}
                    />
                    <span className="rolv-toggle-copy">
                      <strong>Active</strong>
                      <span>Inactive roles do not grant access to assigned users.</span>
                    </span>
                  </label>
                </div>
              </div>
              <div className="rolv-form-actions">
                <button className="rolv-btn rolv-btn-primary" type="submit" disabled={busy}>
                  {busy ? "Saving…" : form.id ? "Save changes" : "Create role"}
                </button>
                <button className="rolv-btn" type="button" onClick={() => setForm(null)} disabled={busy}>
                  Cancel
                </button>
              </div>
            </form>
          </section>
        )}

        {view && (
          <section className="rolv-panel">
            <div className="rolv-panel-head">
              <div>
                <h2 className="rolv-title">{view.detail?.name || "Role"}</h2>
                <p className="rolv-sub">Role details, assigned permissions and users.</p>
              </div>
              <div className="rolv-actions">
                <button className="rolv-btn" type="button" onClick={() => openEdit(view.detail)}>Edit role</button>
                <button className="rolv-btn" type="button" onClick={() => openAssignments(view.detail)}>Manage permissions</button>
                <button className="rolv-btn" type="button" onClick={() => setView(null)}>Close</button>
              </div>
            </div>
            <div className="rolv-stats">
              <div className="rolv-stat"><span className="rolv-stat-label">Code</span><span className="rolv-stat-value">{view.detail?.code || "—"}</span></div>
              <div className="rolv-stat"><span className="rolv-stat-label">Status</span><span className="rolv-stat-value">{view.detail?.isActive ? "Active" : "Inactive"}</span></div>
              <div className="rolv-stat"><span className="rolv-stat-label">Permissions</span><span className="rolv-stat-value">{view.permissions.length}</span></div>
              <div className="rolv-stat"><span className="rolv-stat-label">Users</span><span className="rolv-stat-value">{view.users.length}</span></div>
            </div>
            {view.detail?.isProtected && <p className="rolv-sub">This role is protected and always has every permission.</p>}

            <h3 className="rolv-section-title">Assigned permissions</h3>
            {view.permissions.length === 0 ? (
              <p className="rolv-empty">No permissions assigned.</p>
            ) : (
              <div className="rolv-chips">
                {view.permissions.map((permission) => (
                  <span key={permission.id} className="rolv-chip" title={permission.code}>
                    {permission.name || permission.code}
                  </span>
                ))}
              </div>
            )}

            <h3 className="rolv-section-title">Users with this role</h3>
            {view.users.length === 0 ? (
              <p className="rolv-empty">No users assigned.</p>
            ) : (
              <div className="rolv-users">
                {view.users.map((user) => (
                  <div key={user.id} className="rolv-user">
                    <span className="rolv-avatar">{initials(user.name)}</span>
                    <span>
                      <span className="rolv-user-name">{user.name}</span>
                      <span className="rolv-user-meta">{user.email || "No email"} · {user.role || "—"}</span>
                    </span>
                  </div>
                ))}
              </div>
            )}
          </section>
        )}

        {selectedRole && (
          <section className="rolv-panel">
            <div className="rolv-panel-head">
              <div>
                <h2 className="rolv-title">Permissions for {selectedRole.name}</h2>
                <p className="rolv-sub">
                  {locked
                    ? "This role always has every permission and cannot be edited here."
                    : "Choose the permissions this role grants. Saving replaces the current selection."}
                </p>
              </div>
              {!locked && (
                <div className="rolv-actions">
                  <button className="rolv-mini" type="button" onClick={selectAll} disabled={busy || editableIds.length === 0}>Select all</button>
                  <button className="rolv-mini" type="button" onClick={clearAll} disabled={busy || assignedIds.length === 0}>Clear all</button>
                </div>
              )}
            </div>
            <form onSubmit={saveAssignments}>
              <div className="rolv-group-grid">
                {groups.map((group) => {
                  const groupLocked = locked || group.editable.length === 0;
                  return (
                    <fieldset key={group.key} className="rolv-group">
                      <div className="rolv-group-head">
                        <div>
                          <h3 className="rolv-group-name">{group.label}</h3>
                          <p className="rolv-group-meta">{group.selected} of {group.editable.length} selected</p>
                        </div>
                        <div className="rolv-group-actions">
                          <button className="rolv-mini" type="button" onClick={() => selectGroup(group)} disabled={busy || groupLocked || group.selected === group.editable.length}>Select all</button>
                          <button className="rolv-mini" type="button" onClick={() => clearGroup(group)} disabled={busy || groupLocked || group.selected === 0}>Clear</button>
                        </div>
                      </div>
                      <div className="rolv-perms">
                        {group.items.map((permission) => {
                          const checked = assignedIds.includes(permission.id);
                          const itemLocked = locked || !permission.isActive;
                          return (
                            <label
                              key={permission.id}
                              className={`rolv-perm ${checked ? "is-assigned" : ""} ${itemLocked ? "is-locked" : ""}`}
                            >
                              <input
                                type="checkbox"
                                checked={checked}
                                disabled={itemLocked || busy}
                                onChange={() => togglePermission(permission.id)}
                              />
                              <span className="rolv-perm-copy">
                                <span className="rolv-perm-name">{permission.name || permission.code}</span>
                                <span className="rolv-perm-code">{permission.code}</span>
                              </span>
                              {checked && <span className="rolv-perm-tag">Assigned</span>}
                              {!permission.isActive && <span className="rolv-perm-tag muted">Inactive</span>}
                            </label>
                          );
                        })}
                      </div>
                    </fieldset>
                  );
                })}
              </div>
              {!locked && (
                <div className="rolv-form-actions">
                  <button className="rolv-btn rolv-btn-primary" type="submit" disabled={busy}>
                    {busy ? "Saving…" : "Save permissions"}
                  </button>
                  <button className="rolv-btn" type="button" onClick={() => setSelectedRole(null)} disabled={busy}>
                    Cancel
                  </button>
                </div>
              )}
            </form>
          </section>
        )}

        <section className="rolv-panel">
          <div className="rolv-toolbar">
            <form
              className="rolv-search"
              onSubmit={(event) => {
                event.preventDefault();
                load(search, statusFilter);
              }}
            >
              <Icon name="search" />
              <input
                type="search"
                placeholder="Search by role name or code"
                value={search}
                onChange={(event) => setSearch(event.target.value)}
              />
            </form>
            <select
              aria-label="Filter by status"
              value={statusFilter}
              onChange={(event) => {
                setStatusFilter(event.target.value);
                load(search, event.target.value);
              }}
            >
              <option value="">All statuses</option>
              <option value="true">Active</option>
              <option value="false">Inactive</option>
            </select>
            <button
              className="rolv-btn"
              type="button"
              disabled={!search && !statusFilter}
              onClick={() => {
                setSearch("");
                setStatusFilter("");
                load("", "");
              }}
            >
              <Icon name="close" size={13} /> Reset
            </button>
            <span className="rolv-count">
              {loading ? "Loading…" : `${roles.length} role${roles.length === 1 ? "" : "s"}`}
            </span>
          </div>

          {loading ? (
            <div className="rolv-empty">Loading roles…</div>
          ) : roles.length === 0 ? (
            <div className="rolv-empty">No roles match the current search and filter.</div>
          ) : (
            <div className="rolv-table-wrap">
              <table className="rolv-table">
                <thead>
                  <tr>
                    <th>Role</th>
                    <th>Assigned permissions</th>
                    <th>Status</th>
                    <th>Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {roles.map((role) => (
                    <tr key={role.id}>
                      <td data-label="Role">
                        <div className="rolv-person">
                          <span className="rolv-avatar">{initials(role.name)}</span>
                          <span>
                            <span className="rolv-name">{role.name}</span>
                            <span className="rolv-code">{role.code}</span>
                          </span>
                        </div>
                      </td>
                      <td data-label="Permissions">
                        <span className="rolv-count-pill"><Icon name="shield" size={12} /> {role.permissionsCount ?? 0} permissions</span>
                      </td>
                      <td data-label="Status">
                        <span className={`rolv-status ${role.isActive ? "" : "off"}`}>
                          <span className="rolv-dot" /> {role.isActive ? "Active" : "Inactive"}
                        </span>
                        {role.isProtected && <span className="rolv-tag">Protected</span>}
                      </td>
                      <td data-label="Actions">
                        <div className="rolv-actions">
                          {roleAction("View Role", "eye", () => openView(role))}
                          {roleAction("Edit Role", "pencil", () => openEdit(role))}
                          {roleAction("Manage Permissions", "shield-check", () => openAssignments(role))}
                          {roleAction(
                            role.isProtected
                              ? "Protected roles cannot be deactivated"
                              : role.isActive ? "Deactivate Role" : "Activate Role",
                            "power",
                            () => toggleActive(role),
                            { danger: role.isActive, restricted: busy || role.isProtected }
                          )}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </section>
      </div>
    </AdminLayout>
  );
}
