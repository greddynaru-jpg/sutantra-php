import { useEffect, useMemo, useRef, useState } from "react";
import { createPortal } from "react-dom";
import AdminLayout from "../components/AdminLayout";
import IndianDateInput from "../components/IndianDateInput";
import UserLinkField from "../components/admin/UserLinkField";
import {
  createEmployee,
  getAdminDesignations,
  getAdminEmployees,
  getEmployee,
  updateEmployee
} from "../services/api";

const EMPTY = {
  name: "",
  phone: "",
  email: "",
  designationId: null,
  designationName: "",
  joiningDate: "",
  userId: null,
  notes: ""
};

const STATUS_OPTIONS = ["ACTIVE", "RESIGNED", "TERMINATED"];

function nullable(value) {
  return value === "" ? null : value;
}

function today() {
  return new Date().toISOString().slice(0, 10);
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
  if (name === "eye") return <svg {...common}><path d="M2.06 12.35a1 1 0 0 1 0-.7 10.75 10.75 0 0 1 19.88 0 1 1 0 0 1 0 .7 10.75 10.75 0 0 1-19.88 0" /><circle cx="12" cy="12" r="3" /></svg>;
  if (name === "more") return <svg {...common} strokeWidth="2.6"><path d="M5 12h.01M12 12h.01M19 12h.01" /></svg>;
  if (name === "sliders") return <svg {...common}><path d="M4 7h16M4 17h16" /><circle cx="9" cy="7" r="2" fill="#fff" /><circle cx="15" cy="17" r="2" fill="#fff" /></svg>;
  if (name === "close") return <svg {...common}><path d="M18 6 6 18M6 6l12 12" /></svg>;
  return null;
}

const EMPLOYEE_STYLES = `
.empv-root { --empv-ink:#172033; --empv-muted:#64748b; --empv-line:#e6eaf1; --empv-brand:#3b5bdb; --empv-soft:#f5f7fb; --empv-good:#0f9960; --empv-warn:#b45309; width:100%; max-width:100%; }
.empv-root * { box-sizing:border-box; }
.empv-add { display:inline-flex; align-items:center; justify-content:center; gap:8px; min-height:48px; padding:0 18px; border:0; border-radius:12px; background:#3b5bdb; color:#fff; font-weight:650; font-size:14px; cursor:pointer; box-shadow:0 6px 16px rgba(59,91,219,.2); }
.empv-add:hover { background:#314dc4; }
.empv-root .empv-panel { background:#fff; border:1px solid var(--empv-line); border-radius:16px; box-shadow:0 6px 20px rgba(23,32,51,.04); padding:16px; margin-bottom:14px; }
.empv-root .empv-panel-head { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; margin-bottom:14px; }
.empv-root .empv-panel-title { margin:0; font-size:16px; font-weight:700; letter-spacing:.01em; color:var(--empv-ink); }
.empv-root .empv-panel-sub { margin:4px 0 0; font-size:12px; color:var(--empv-muted); }
.empv-root .empv-toolbar { display:flex; flex-direction:column; gap:10px; margin-bottom:12px; }
.empv-root .empv-search { position:relative; width:100%; }
.empv-root .empv-search svg { position:absolute; left:14px; top:50%; transform:translateY(-50%); color:#94a3b8; pointer-events:none; }
.empv-root .empv-search input { width:100%; min-height:48px; padding:0 14px 0 44px; border:1px solid var(--empv-line); border-radius:12px; font-size:16px; background:#fff; color:var(--empv-ink); }
.empv-root .empv-search input::placeholder { color:#94a3b8; }
.empv-root .empv-filter-toggle { display:flex; align-items:center; justify-content:center; gap:8px; width:100%; min-height:48px; border:1px solid var(--empv-line); background:#fff; color:var(--empv-ink); border-radius:12px; font-size:14px; font-weight:650; cursor:pointer; }
.empv-root .empv-filter-toggle:hover { background:var(--empv-soft); }
.empv-root .empv-filter-count { display:inline-grid; place-items:center; min-width:20px; height:20px; padding:0 6px; border-radius:999px; background:var(--empv-brand); color:#fff; font-size:11px; font-weight:700; }
.empv-root .empv-filters { display:none; flex-direction:column; gap:10px; border:1px solid var(--empv-line); border-radius:12px; background:var(--empv-soft); padding:12px; margin-bottom:14px; }
.empv-root .empv-filters.is-open { display:flex; }
.empv-root .empv-filters select, .empv-root .empv-filters .empv-btn { width:100%; min-height:46px; padding:0 12px; border:1px solid var(--empv-line); border-radius:10px; font-size:16px; background:#fff; color:var(--empv-ink); }
.empv-root .empv-count { margin:4px 0 0; font-size:12px; color:var(--empv-muted); }
.empv-root .empv-btn { border:1px solid var(--empv-line); background:#fff; color:var(--empv-ink); border-radius:10px; padding:10px 14px; font-size:13px; font-weight:600; cursor:pointer; }
.empv-root .empv-btn:hover { background:var(--empv-soft); }
.empv-root .empv-btn-primary { border-color:var(--empv-brand); background:var(--empv-brand); color:#fff; }
.empv-root .empv-btn-primary:hover { background:#314dc4; }
.empv-root .empv-btn:disabled { opacity:.55; cursor:not-allowed; }
.empv-root .empv-cards { display:grid; grid-template-columns:minmax(0,1fr); gap:10px; }
.empv-root .empv-card { position:relative; border:1px solid var(--empv-line); border-radius:14px; background:#fff; padding:14px; box-shadow:0 2px 10px rgba(23,32,51,.04); }
.empv-root .empv-card-top { display:flex; align-items:flex-start; gap:10px; }
.empv-root .empv-card-person { display:flex; align-items:center; gap:11px; flex:1 1 auto; min-width:0; }
.empv-root .empv-avatar { width:40px; height:40px; border-radius:12px; display:grid; place-items:center; background:#eef2ff; color:var(--empv-brand); font-weight:700; font-size:13px; flex:0 0 auto; }
.empv-root .empv-card-copy { min-width:0; }
.empv-root .empv-card-name { margin:0; font-size:15px; font-weight:700; line-height:1.3; color:var(--empv-ink); overflow-wrap:anywhere; }
.empv-root .empv-card-designation { margin:3px 0 0; font-size:12px; color:var(--empv-muted); overflow-wrap:anywhere; }
.empv-root .empv-menu-wrap { position:relative; flex:0 0 auto; }
.empv-root .empv-more { display:grid; place-items:center; width:44px; height:44px; border:1px solid var(--empv-line); border-radius:12px; background:#fff; color:var(--empv-ink); cursor:pointer; }
.empv-root .empv-more:hover, .empv-root .empv-more[aria-expanded="true"] { background:#eef2ff; border-color:#c7d2fe; color:var(--empv-brand); }
.empv-root .empv-more:focus-visible, .empv-root .empv-menu button:focus-visible { outline:2px solid var(--empv-brand); outline-offset:2px; }
.empv-root .empv-menu { position:absolute; right:0; top:calc(100% + 4px); min-width:164px; padding:6px; border:1px solid var(--empv-line); border-radius:12px; background:#fff; box-shadow:0 12px 30px rgba(15,23,42,.14); z-index:60; }
.empv-root .empv-menu button { display:flex; align-items:center; gap:10px; width:100%; min-height:44px; padding:0 12px; border:0; border-radius:9px; background:transparent; color:var(--empv-ink); font-size:14px; font-weight:600; cursor:pointer; text-align:left; }
.empv-root .empv-menu button:hover { background:var(--empv-soft); color:var(--empv-brand); }
.empv-root .empv-card-meta { display:flex; flex-wrap:wrap; gap:4px 12px; margin-top:12px; font-size:12px; color:var(--empv-muted); }
.empv-root .empv-card-meta span { overflow-wrap:anywhere; }
.empv-root .empv-card-meta span + span::before { content:"·"; margin-right:10px; color:#cbd5e1; }
.empv-root .empv-card-footer { margin-top:12px; }
.empv-root .empv-status { display:inline-flex; align-items:center; gap:6px; min-height:28px; padding:0 10px; border-radius:999px; font-size:11px; font-weight:700; background:#eefbf4; color:var(--empv-good); }
.empv-root .empv-status.off { background:#fff4e5; color:var(--empv-warn); }
.empv-root .empv-dot { width:7px; height:7px; border-radius:50%; background:currentColor; flex:0 0 auto; }
.empv-root .empv-table-wrap { display:none; }
.empv-root .empv-empty { padding:34px 16px; text-align:center; color:var(--empv-muted); font-size:13px; }
.empv-root .empv-form-grid { display:grid; grid-template-columns:minmax(0,1fr); gap:12px; }
.empv-root .empv-field { display:flex; flex-direction:column; gap:7px; font-size:12px; font-weight:650; color:var(--empv-ink); min-width:0; }
.empv-root .empv-field input[type="text"], .empv-root .empv-field input[type="tel"], .empv-root .empv-field input[type="email"], .empv-root .empv-field select, .empv-root .empv-field textarea, .empv-root .admin-label select { width:100%; min-height:46px; border:1px solid var(--empv-line); border-radius:10px; padding:10px 12px; font-size:16px; color:var(--empv-ink); background:#fff; font-family:inherit; }
.empv-root .empv-field textarea { min-height:76px; resize:vertical; }
.empv-root .empv-span-2 { grid-column:auto; }
.empv-root .empv-toggle { display:flex; align-items:center; gap:12px; min-height:56px; border:1px solid var(--empv-line); border-radius:12px; padding:12px 14px; background:var(--empv-soft); }
.empv-root .empv-toggle input { width:22px; height:22px; accent-color:var(--empv-brand); flex:0 0 auto; }
.empv-root .empv-toggle-copy { display:flex; flex-direction:column; gap:3px; }
.empv-root .empv-toggle-copy strong { font-size:13px; }
.empv-root .empv-toggle-copy span { font-size:11px; color:var(--empv-muted); }
.empv-root .empv-form-actions { display:flex; flex-direction:column; gap:10px; margin-top:16px; }
.empv-root .empv-form-actions .empv-btn { min-height:48px; }
.empv-root .empv-locked { border-left:3px solid #f59e0b; background:#fffbeb; border-radius:8px; padding:9px 12px; font-size:12px; font-weight:400; color:#92400e; }
.empv-root .empv-view-grid { display:grid; grid-template-columns:minmax(0,1fr); gap:10px; }
.empv-root .empv-view-item { border:1px solid var(--empv-line); border-radius:12px; background:var(--empv-soft); padding:12px 14px; min-width:0; }
.empv-root .empv-view-label { display:block; font-size:10px; text-transform:uppercase; letter-spacing:.06em; color:var(--empv-muted); font-weight:700; }
.empv-root .empv-view-value { display:block; margin-top:5px; font-size:14px; font-weight:650; color:var(--empv-ink); overflow-wrap:anywhere; }
.empv-root .empv-icon-btn { display:grid; place-items:center; width:44px; height:44px; border:1px solid var(--empv-line); border-radius:12px; background:#fff; color:var(--empv-muted); cursor:pointer; }
.empv-root .empv-sr-only { position:absolute; width:1px; height:1px; padding:0; margin:-1px; overflow:hidden; clip:rect(0,0,0,0); white-space:nowrap; border:0; }
@media (min-width:600px) {
  .empv-root .empv-cards { grid-template-columns:repeat(2,minmax(0,1fr)); }
  .empv-root .empv-form-grid, .empv-root .empv-view-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
  .empv-root .empv-span-2 { grid-column:1 / -1; }
  .empv-root .empv-form-actions { flex-direction:row; }
  .empv-root .empv-panel { padding:18px; }
}
@media (min-width:900px) {
  .empv-root .empv-toolbar { flex-direction:row; align-items:center; }
  .empv-root .empv-search { flex:1 1 300px; }
  .empv-root .empv-search input { min-height:44px; font-size:13px; }
  .empv-root .empv-filter-toggle { display:none; }
  .empv-root .empv-filters, .empv-root .empv-filters.is-open { display:flex; flex-direction:row; align-items:center; gap:8px; margin:0; padding:0; border:0; background:transparent; }
  .empv-root .empv-filters select, .empv-root .empv-filters .empv-btn { width:auto; min-height:44px; font-size:13px; }
  .empv-root .empv-cards { display:none; }
  .empv-root .empv-table-wrap { display:block; border:1px solid var(--empv-line); border-radius:12px; }
  .empv-root .empv-table { display:table; width:100%; min-width:0; table-layout:fixed; border-collapse:collapse; font-size:13px; }
  .empv-root .empv-table th { text-align:left; padding:11px 14px; background:var(--empv-soft); color:var(--empv-muted); font-size:11px; text-transform:uppercase; letter-spacing:.06em; border-bottom:1px solid var(--empv-line); }
  .empv-root .empv-table th:nth-child(1) { width:30%; }
  .empv-root .empv-table th:nth-child(2) { width:27%; }
  .empv-root .empv-table th:nth-child(3) { width:20%; }
  .empv-root .empv-table th:nth-child(4) { width:13%; }
  .empv-root .empv-table th:nth-child(5) { width:10%; }
  .empv-root .empv-table td { padding:12px 14px; border-bottom:1px solid #f0f2f7; vertical-align:middle; color:var(--empv-ink); overflow-wrap:anywhere; }
  .empv-root .empv-table tbody tr:last-child td { border-bottom:0; }
  .empv-root .empv-table tbody tr:hover { background:#fbfcff; }
  .empv-root .empv-person { display:flex; align-items:center; gap:10px; min-width:0; }
  .empv-root .empv-person-name { font-weight:650; overflow-wrap:anywhere; }
  .empv-root .empv-pill { display:inline-flex; align-items:center; border-radius:999px; padding:5px 10px; background:#eef2ff; color:#3949ab; font-size:11px; font-weight:650; }
  .empv-root .empv-action-cell { text-align:right; }
  .empv-root .empv-action-cell .empv-menu-wrap { display:inline-block; }
  .empv-root .empv-action-cell .empv-menu { right:0; top:calc(100% + 2px); }
}
@media (min-width:1200px) {
  .empv-root .empv-view-grid { grid-template-columns:repeat(3,minmax(0,1fr)); }
}
.empv-tip { position:fixed; z-index:2147483647; transform:translate(-50%,-100%); background:#172033; color:#fff; border-radius:7px; padding:6px 9px; font-size:11px; font-weight:600; line-height:1.25; white-space:nowrap; pointer-events:none; box-shadow:0 6px 18px rgba(15,23,42,.24); }
.empv-tip.is-below { transform:translate(-50%,0); }
.empv-tip::after { content:""; position:absolute; left:50%; bottom:-5px; width:8px; height:8px; background:#172033; transform:translateX(-50%) rotate(45deg); }
.empv-tip.is-below::after { bottom:auto; top:-5px; }
`;

export default function AdminEmployeesPage() {
  const [employees, setEmployees] = useState([]);
  const [designations, setDesignations] = useState([]);
  const [search, setSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState("");
  const [designationFilter, setDesignationFilter] = useState("");
  const [sortBy, setSortBy] = useState("name");
  const [sortDir, setSortDir] = useState("asc");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState(false);
  const [form, setForm] = useState(null);
  const [filtersOpen, setFiltersOpen] = useState(false);
  const [menuFor, setMenuFor] = useState(null);
  const [view, setView] = useState(null);
  const [viewLoading, setViewLoading] = useState(false);
  const [tip, setTip] = useState(null);
  const tipTimer = useRef(null);
  const tipHideTimer = useRef(null);

  useEffect(() => {
    load();
    loadDesignations();
  }, []);

  useEffect(() => {
    if (!menuFor) return undefined;
    function closeOnOutside(event) {
      if (event.target?.closest && !event.target.closest(".empv-menu-wrap")) setMenuFor(null);
    }
    function closeOnEscape(event) {
      if (event.key === "Escape") setMenuFor(null);
    }
    document.addEventListener("pointerdown", closeOnOutside);
    document.addEventListener("keydown", closeOnEscape);
    return () => {
      document.removeEventListener("pointerdown", closeOnOutside);
      document.removeEventListener("keydown", closeOnEscape);
    };
  }, [menuFor]);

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

  async function loadDesignations() {
    try {
      const list = await getAdminDesignations({ is_active: "true" });
      setDesignations(Array.isArray(list) ? list.filter((item) => item.isActive !== false) : []);
    } catch {
      setDesignations([]);
    }
  }

  async function load(term = search, status = statusFilter, designation = designationFilter) {
    try {
      setLoading(true);
      const list = await getAdminEmployees({
        search: term,
        employment_status: status,
        designation_id: designation
      });
      setEmployees(Array.isArray(list) ? list : []);
    } catch (loadError) {
      setError(loadError.message || "Unable to load employees.");
    } finally {
      setLoading(false);
    }
  }

  const activeDesignationIds = useMemo(
    () => new Set(designations.map((item) => String(item.id))),
    [designations]
  );

  const visibleEmployees = useMemo(() => {
    const rows = [...employees];
    const valueFor = (employee) => {
      if (sortBy === "employeeCode") return employee.employeeCode || "";
      if (sortBy === "designation") return employee.designationName || employee.designation || "";
      if (sortBy === "joiningDate") return employee.joiningDate || "";
      if (sortBy === "status") return employee.employmentStatus || "";
      return employee.name || "";
    };

    rows.sort((left, right) => {
      const compared = String(valueFor(left)).localeCompare(String(valueFor(right)), undefined, {
        numeric: true,
        sensitivity: "base"
      });
      return sortDir === "asc" ? compared : -compared;
    });

    return rows;
  }, [employees, sortBy, sortDir]);

  const lockedDesignation = useMemo(() => {
    if (!form?.id || !form.designationId) return null;
    const inactive = form.designationActive === false;
    const missingFromActive = designations.length > 0 && !activeDesignationIds.has(String(form.designationId));
    if (!inactive && !missingFromActive) return null;
    return {
      id: form.designationId,
      name: form.designationName || form.designation || "Existing designation"
    };
  }, [form, designations, activeDesignationIds]);

  const activeFilterCount = (statusFilter ? 1 : 0) + (designationFilter ? 1 : 0);

  function openCreate() {
    setError("");
    setNotice("");
    setMenuFor(null);
    setView(null);
    setForm({ ...EMPTY, joiningDate: today() });
  }

  function openEdit(employee) {
    setError("");
    setNotice("");
    setMenuFor(null);
    setView(null);
    setForm({
      id: employee.id,
      employeeCode: employee.employeeCode || "",
      name: employee.name || "",
      phone: employee.phone || "",
      email: employee.email || "",
      designationId: employee.designationId ?? null,
      originalDesignationId: employee.designationId ?? null,
      designationName: employee.designationName || employee.designation || "",
      designationActive: employee.designationActive,
      joiningDate: employee.joiningDate || "",
      userId: employee.userId ?? null,
      notes: employee.notes || "",
      employmentStatus: employee.employmentStatus || "ACTIVE"
    });
  }

  async function openView(employee) {
    setMenuFor(null);
    setError("");
    setNotice("");
    try {
      setViewLoading(true);
      const details = await getEmployee(employee.id);
      setView(details);
    } catch (viewError) {
      setError(viewError.message || "Unable to load employee details.");
    } finally {
      setViewLoading(false);
    }
  }

  function closeForm() {
    setForm(null);
  }

  function setField(key, value) {
    setForm((current) => ({ ...current, [key]: value }));
  }

  async function submit(event) {
    event.preventDefault();

    const designationId = form.designationId || form.originalDesignationId;
    if (!designationId) {
      setError("Choose an active designation before saving.");
      return;
    }

    try {
      setBusy(true);
      setError("");
      setNotice("");
      const fields = {
        name: form.name,
        phone: nullable(form.phone),
        email: nullable(form.email),
        designation_id: Number(designationId),
        joining_date: form.joiningDate,
        user_id: form.userId ?? null,
        notes: nullable(form.notes)
      };

      if (form.id) {
        fields.employment_status = form.employmentStatus;
        await updateEmployee(form.id, fields);
        setNotice("Employee updated.");
      } else {
        await createEmployee(fields);
        setNotice("Employee created.");
      }

      closeForm();
      await load();
    } catch (submitError) {
      setError(submitError.message || "Unable to save the employee.");
    } finally {
      setBusy(false);
    }
  }

  function applyFilters(term = search, status = statusFilter, designation = designationFilter) {
    load(term, status, designation);
  }

  function resetFilters() {
    setSearch("");
    setStatusFilter("");
    setDesignationFilter("");
    setSortBy("name");
    setSortDir("asc");
    load("", "", "");
  }

  function initials(name) {
    return String(name || "?")
      .split(/\s+/)
      .slice(0, 2)
      .map((part) => part.charAt(0).toUpperCase())
      .join("");
  }

  function statusBadge(employee) {
    const active = employee.employmentStatus === "ACTIVE";
    return (
      <span
        className={`empv-status ${active ? "" : "off"}`}
        title={employee.employmentStatus || ""}
        aria-label={`Status: ${employee.employmentStatus || "unknown"}`}
      >
        <span className="empv-dot" /> {active ? "Active" : "Inactive"}
      </span>
    );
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

  function actionMenu(employee) {
    const open = menuFor === employee.id;
    return (
      <div className="empv-menu-wrap">
        <button
          className="empv-more"
          type="button"
          aria-label={`Actions for ${employee.name}`}
          aria-haspopup="menu"
          aria-expanded={open}
          onClick={() => {
            hideTip();
            setMenuFor(open ? null : employee.id);
          }}
          {...tipProps(`Actions for ${employee.name}`)}
        >
          <Icon name="more" size={18} />
        </button>
        {open && (
          <div className="empv-menu" role="menu">
            <button type="button" role="menuitem" autoFocus onClick={() => openView(employee)}>
              <Icon name="eye" size={16} /> View
            </button>
            <button type="button" role="menuitem" onClick={() => openEdit(employee)}>
              <Icon name="edit" size={16} /> Edit
            </button>
          </div>
        )}
      </div>
    );
  }

  return (
    <AdminLayout
      title="Employees"
      actions={
        <button className="empv-add" type="button" onClick={openCreate}>
          <Icon name="plus" /> Add employee
        </button>
      }
    >
      <style>{EMPLOYEE_STYLES}</style>
      <div className="empv-root">
        {tip && createPortal(
          <div className={`empv-tip${tip.below ? " is-below" : ""}`} style={{ left: tip.left, top: tip.top }} role="tooltip">
            {tip.label}
          </div>,
          document.body
        )}
        {error && <div className="notice error" role="alert">{error}</div>}
        {notice && <div className="notice success" role="status">{notice}</div>}

        {viewLoading && <div className="empv-empty">Loading employee details…</div>}
        {view && (
          <section className="empv-panel">
            <div className="empv-panel-head">
              <div>
                <h2 className="empv-panel-title">{view.name}</h2>
                <p className="empv-panel-sub">Employee details</p>
              </div>
              <button className="empv-icon-btn" type="button" aria-label="Close details" onClick={() => setView(null)}>
                <Icon name="close" size={18} />
              </button>
            </div>
            <div className="empv-view-grid">
              <div className="empv-view-item">
                <span className="empv-view-label">Designation</span>
                <span className="empv-view-value">{view.designationName || view.designation || "—"}</span>
              </div>
              {(view.department || view.departmentName) && (
                <div className="empv-view-item">
                  <span className="empv-view-label">Department</span>
                  <span className="empv-view-value">{view.department || view.departmentName}</span>
                </div>
              )}
              {view.phone && (
                <div className="empv-view-item">
                  <span className="empv-view-label">Contact</span>
                  <span className="empv-view-value">{view.phone}</span>
                </div>
              )}
              <div className="empv-view-item">
                <span className="empv-view-label">Status</span>
                <span className="empv-view-value">{view.employmentStatus || "—"}</span>
              </div>
              {view.joiningDate && (
                <div className="empv-view-item">
                  <span className="empv-view-label">Joined</span>
                  <span className="empv-view-value">{view.joiningDate}</span>
                </div>
              )}
            </div>
            <div className="empv-form-actions">
              <button className="empv-btn empv-btn-primary" type="button" onClick={() => openEdit(view)}>Edit employee</button>
              <button className="empv-btn" type="button" onClick={() => setView(null)}>Close</button>
            </div>
          </section>
        )}

        {form && (
          <section className="empv-panel">
            <div className="empv-panel-head">
              <div>
                <h2 className="empv-panel-title">
                  {form.id ? `Edit employee ${form.employeeCode || ""}` : "New employee"}
                </h2>
                <p className="empv-panel-sub">
                  Designations come from the active designation master. Employment status is saved with its history.
                </p>
              </div>
            </div>

            <form onSubmit={submit}>
              <div className="empv-form-grid">
                <label className="empv-field">
                  Name
                  <input
                    type="text"
                    required
                    maxLength={150}
                    value={form.name}
                    onChange={(event) => setField("name", event.target.value)}
                  />
                </label>
                <label className="empv-field">
                  Phone
                  <input
                    type="tel"
                    maxLength={20}
                    value={form.phone}
                    onChange={(event) => setField("phone", event.target.value)}
                  />
                </label>
                <label className="empv-field">
                  Email
                  <input
                    type="email"
                    maxLength={150}
                    value={form.email}
                    onChange={(event) => setField("email", event.target.value)}
                  />
                </label>
                <label className="empv-field">
                  Designation
                  <select
                    required
                    value={lockedDesignation ? "" : form.designationId ? String(form.designationId) : ""}
                    onChange={(event) => {
                      const selected = designations.find((item) => String(item.id) === event.target.value);
                      setField("designationId", selected ? selected.id : null);
                      setField("designationName", selected ? selected.name : "");
                    }}
                  >
                    <option value="">Select designation</option>
                    {designations.map((designation) => (
                      <option key={designation.id} value={designation.id}>{designation.name}</option>
                    ))}
                  </select>
                  {lockedDesignation && (
                    <span className="empv-locked">
                      Current designation “{lockedDesignation.name}” is inactive. Saving without choosing another keeps it; choose an active designation to change it.
                    </span>
                  )}
                </label>
                <label className="empv-field">
                  Joining date
                  <IndianDateInput required value={form.joiningDate} onChange={(value) => setField("joiningDate", value)} />
                </label>
                <UserLinkField
                  value={form.userId}
                  onChange={(value) => setField("userId", value)}
                  hint="Required for employees who need to sign in; optional otherwise."
                />
                {form.id && (
                  <div className="empv-field empv-span-2">
                    <label className="empv-toggle">
                      <input
                        type="checkbox"
                        checked={form.employmentStatus === "ACTIVE"}
                        onChange={(event) => setField("employmentStatus", event.target.checked ? "ACTIVE" : "RESIGNED")}
                      />
                      <span className="empv-toggle-copy">
                        <strong>Active</strong>
                        <span>
                          {form.employmentStatus === "ACTIVE"
                            ? "Employee is currently active. Uncheck to deactivate."
                            : `Currently ${String(form.employmentStatus).toLowerCase()}. Check to reactivate.`}
                        </span>
                      </span>
                    </label>
                  </div>
                )}
                <label className="empv-field empv-span-2">
                  Notes
                  <textarea rows={2} maxLength={1000} value={form.notes} onChange={(event) => setField("notes", event.target.value)} />
                </label>
              </div>

              <div className="empv-form-actions">
                <button className="empv-btn empv-btn-primary" type="submit" disabled={busy}>
                  {busy ? "Saving…" : form.id ? "Save changes" : "Create employee"}
                </button>
                <button className="empv-btn" type="button" onClick={closeForm} disabled={busy}>Cancel</button>
              </div>
            </form>
          </section>
        )}

        <section className="empv-panel">
          <div className="empv-toolbar">
            <form
              className="empv-search"
              onSubmit={(event) => {
                event.preventDefault();
                applyFilters(search);
              }}
            >
              <Icon name="search" />
              <input
                type="search"
                placeholder="Search name, code or contact"
                value={search}
                onChange={(event) => setSearch(event.target.value)}
              />
            </form>
            <button
              className="empv-filter-toggle"
              type="button"
              aria-expanded={filtersOpen}
              onClick={() => setFiltersOpen((current) => !current)}
            >
              <Icon name="sliders" size={17} /> Filters
              {activeFilterCount > 0 && <span className="empv-filter-count">{activeFilterCount}</span>}
            </button>
            <div className={`empv-filters ${filtersOpen ? "is-open" : ""}`}>
              <select
                aria-label="Filter by status"
                value={statusFilter}
                onChange={(event) => {
                  setStatusFilter(event.target.value);
                  applyFilters(search, event.target.value);
                }}
              >
                <option value="">All statuses</option>
                {STATUS_OPTIONS.map((status) => <option key={status} value={status}>{status}</option>)}
              </select>
              <select
                aria-label="Filter by designation"
                value={designationFilter}
                onChange={(event) => {
                  setDesignationFilter(event.target.value);
                  applyFilters(search, statusFilter, event.target.value);
                }}
              >
                <option value="">All designations</option>
                {designations.map((designation) => (
                  <option key={designation.id} value={designation.id}>{designation.name}</option>
                ))}
              </select>
              <select
                aria-label="Sort employees"
                value={sortBy}
                onChange={(event) => setSortBy(event.target.value)}
              >
                <option value="name">Sort: Name</option>
                <option value="employeeCode">Sort: Employee ID</option>
                <option value="designation">Sort: Designation</option>
                <option value="joiningDate">Sort: Joining date</option>
                <option value="status">Sort: Status</option>
              </select>
              <button
                className="empv-btn"
                type="button"
                onClick={() => setSortDir((current) => (current === "asc" ? "desc" : "asc"))}
                title={sortDir === "asc" ? "Ascending" : "Descending"}
              >
                {sortDir === "asc" ? "â†‘ Asc" : "â†“ Desc"}
              </button>
              <button
                className="empv-btn"
                type="button"
                onClick={resetFilters}
                disabled={!search && !statusFilter && !designationFilter && sortBy === "name" && sortDir === "asc"}
              >
                Reset
              </button>
            </div>
          </div>

          <div className="empv-panel-head">
            <div>
              <h2 className="empv-panel-title">Employee directory</h2>
              <p className="empv-count">
                {loading ? "Loading…" : `${visibleEmployees.length} employee${visibleEmployees.length === 1 ? "" : "s"}`}
              </p>
            </div>
          </div>

          {loading ? (
            <div className="empv-empty">Loading employees…</div>
          ) : visibleEmployees.length === 0 ? (
            <div className="empv-empty">No employees match the current search and filters.</div>
          ) : (
            <>
              <div className="empv-cards">
                {visibleEmployees.map((employee) => {
                  const department = employee.department || employee.departmentName || "";
                  return (
                    <article className="empv-card" key={employee.id}>
                      <div className="empv-card-top">
                        <div className="empv-card-person">
                          <span className="empv-avatar">{initials(employee.name)}</span>
                          <div className="empv-card-copy">
                            <h3 className="empv-card-name">{employee.name}</h3>
                            <p className="empv-card-designation">{employee.designationName || employee.designation || "No designation"}</p>
                          </div>
                        </div>
                        {actionMenu(employee)}
                      </div>
                      {(department || employee.phone) && (
                        <div className="empv-card-meta">
                          {department && <span>{department}</span>}
                          {employee.phone && <span>{employee.phone}</span>}
                        </div>
                      )}
                      <div className="empv-card-footer">{statusBadge(employee)}</div>
                    </article>
                  );
                })}
              </div>

              <div className="empv-table-wrap">
                <table className="empv-table">
                  <thead>
                    <tr>
                      <th>Employee</th>
                      <th>Designation</th>
                      <th>Contact</th>
                      <th>Status</th>
                      <th><span className="empv-sr-only">Actions</span></th>
                    </tr>
                  </thead>
                  <tbody>
                    {visibleEmployees.map((employee) => (
                      <tr key={employee.id}>
                        <td>
                          <div className="empv-person">
                            <span className="empv-avatar">{initials(employee.name)}</span>
                            <span className="empv-person-name">{employee.name}</span>
                          </div>
                        </td>
                        <td><span className="empv-pill">{employee.designationName || employee.designation || "—"}</span></td>
                        <td>{employee.phone || "—"}</td>
                        <td>{statusBadge(employee)}</td>
                        <td className="empv-action-cell">{actionMenu(employee)}</td>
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
