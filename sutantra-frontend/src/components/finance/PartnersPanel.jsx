import { useEffect, useMemo, useRef, useState } from "react";
import { createPortal } from "react-dom";
import IndianDateInput from "../IndianDateInput";
import UserLinkField from "../admin/UserLinkField";
import { formatDate } from "../../utils/indianFormat";

/**
 * Partners tab for Financial Management.
 *
 * This component is intentionally self-contained: its styles are scoped under
 * `.ptn-root` (plus the `.ptn-add` / `.ptn-tip` helpers it owns) and it makes no
 * changes to any shared finance or People Management component. It follows the
 * People Management (Customers/Employees) design language: mobile-first cards,
 * a desktop table, icon actions with tooltips, and sectioned forms.
 */

const PARTNER_STYLES = `
.ptn-add { display:inline-flex; align-items:center; justify-content:center; gap:8px; min-height:48px; padding:0 18px; border:0; border-radius:12px; background:#3b5bdb; color:#fff; font-weight:650; font-size:14px; cursor:pointer; box-shadow:0 6px 16px rgba(59,91,219,.2); }
.ptn-add:hover { background:#314dc4; }
.ptn-root { --ptn-ink:#172033; --ptn-muted:#64748b; --ptn-line:#e6eaf1; --ptn-brand:#3b5bdb; --ptn-soft:#f5f7fb; --ptn-good:#0f9960; --ptn-warn:#b45309; width:100%; max-width:100%; }
.ptn-root * { box-sizing:border-box; }
.ptn-root .ptn-panel { background:#fff; border:1px solid var(--ptn-line); border-radius:16px; box-shadow:0 6px 20px rgba(23,32,51,.04); padding:16px; margin-bottom:14px; }
.ptn-root .ptn-panel-head { display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; margin-bottom:14px; }
.ptn-root .ptn-panel-title { margin:0; font-size:16px; font-weight:700; letter-spacing:.01em; color:var(--ptn-ink); }
.ptn-root .ptn-panel-sub { margin:4px 0 0; font-size:12px; color:var(--ptn-muted); }
.ptn-root .ptn-toolbar { display:flex; flex-direction:column; gap:10px; margin-bottom:12px; }
.ptn-root .ptn-search { position:relative; width:100%; }
.ptn-root .ptn-search svg { position:absolute; left:14px; top:50%; transform:translateY(-50%); color:#94a3b8; pointer-events:none; }
.ptn-root .ptn-search input { width:100%; min-height:48px; padding:0 14px 0 44px; border:1px solid var(--ptn-line); border-radius:12px; font-size:16px; background:#fff; color:var(--ptn-ink); }
.ptn-root .ptn-search input::placeholder { color:#94a3b8; }
.ptn-root .ptn-search input:focus { outline:2px solid #c7d2fe; outline-offset:1px; border-color:#a5b4fc; }
.ptn-root .ptn-filter-toggle { display:flex; align-items:center; justify-content:center; gap:8px; width:100%; min-height:48px; border:1px solid var(--ptn-line); background:#fff; color:var(--ptn-ink); border-radius:12px; font-size:14px; font-weight:650; cursor:pointer; }
.ptn-root .ptn-filter-toggle:hover { background:var(--ptn-soft); }
.ptn-root .ptn-filter-count { display:inline-grid; place-items:center; min-width:20px; height:20px; padding:0 6px; border-radius:999px; background:var(--ptn-brand); color:#fff; font-size:11px; font-weight:700; }
.ptn-root .ptn-filters { display:none; flex-direction:column; gap:10px; border:1px solid var(--ptn-line); border-radius:12px; background:var(--ptn-soft); padding:12px; margin-bottom:14px; }
.ptn-root .ptn-filters.is-open { display:flex; }
.ptn-root .ptn-filters select, .ptn-root .ptn-filters .ptn-btn { width:100%; min-height:46px; padding:0 12px; border:1px solid var(--ptn-line); border-radius:10px; font-size:16px; background:#fff; color:var(--ptn-ink); }
.ptn-root .ptn-count { margin:4px 0 0; font-size:12px; color:var(--ptn-muted); }
.ptn-root .ptn-btn { border:1px solid var(--ptn-line); background:#fff; color:var(--ptn-ink); border-radius:10px; padding:10px 14px; font-size:13px; font-weight:600; cursor:pointer; }
.ptn-root .ptn-btn:hover { background:var(--ptn-soft); }
.ptn-root .ptn-btn:disabled { opacity:.55; cursor:not-allowed; }
.ptn-root .ptn-cards { display:grid; grid-template-columns:minmax(0,1fr); gap:10px; }
.ptn-root .ptn-card { position:relative; border:1px solid var(--ptn-line); border-radius:14px; background:#fff; padding:14px; box-shadow:0 2px 10px rgba(23,32,51,.04); }
.ptn-root .ptn-card-top { display:flex; align-items:flex-start; gap:10px; }
.ptn-root .ptn-card-person { display:flex; align-items:center; gap:11px; flex:1 1 auto; min-width:0; }
.ptn-root .ptn-avatar { width:40px; height:40px; border-radius:12px; display:grid; place-items:center; background:#eef2ff; color:var(--ptn-brand); font-weight:700; font-size:13px; flex:0 0 auto; }
.ptn-root .ptn-card-copy { min-width:0; }
.ptn-root .ptn-card-name { margin:0; font-size:15px; font-weight:700; line-height:1.3; color:var(--ptn-ink); overflow-wrap:anywhere; }
.ptn-root .ptn-card-code { margin:3px 0 0; font-size:12px; color:var(--ptn-muted); overflow-wrap:anywhere; }
.ptn-root .ptn-card-actions { display:flex; gap:6px; flex:0 0 auto; }
.ptn-root .ptn-icon-btn { display:grid; place-items:center; width:44px; height:44px; border:1px solid var(--ptn-line); border-radius:12px; background:#fff; color:var(--ptn-brand); cursor:pointer; transition:background .15s ease, border-color .15s ease; }
.ptn-root .ptn-icon-btn:hover { background:#eef2ff; border-color:#c7d2fe; }
.ptn-root .ptn-icon-btn:focus-visible { outline:2px solid var(--ptn-brand); outline-offset:2px; }
.ptn-root .ptn-icon-btn.is-warn { color:var(--ptn-warn); }
.ptn-root .ptn-icon-btn.is-warn:hover { background:#fff4e5; border-color:#fcd9a8; }
.ptn-root .ptn-icon-btn:disabled { opacity:.55; cursor:not-allowed; }
.ptn-root .ptn-card-meta { display:flex; flex-wrap:wrap; gap:4px 12px; margin-top:12px; font-size:12px; color:var(--ptn-muted); }
.ptn-root .ptn-card-meta span { overflow-wrap:anywhere; }
.ptn-root .ptn-card-meta span + span::before { content:"·"; margin-right:10px; color:#cbd5e1; }
.ptn-root .ptn-card-footer { margin-top:12px; }
.ptn-root .ptn-status { display:inline-flex; align-items:center; gap:6px; min-height:28px; padding:0 10px; border-radius:999px; font-size:11px; font-weight:700; background:#eefbf4; color:var(--ptn-good); }
.ptn-root .ptn-status.off { background:#fff4e5; color:var(--ptn-warn); }
.ptn-root .ptn-dot { width:7px; height:7px; border-radius:50%; background:currentColor; flex:0 0 auto; }
.ptn-root .ptn-table-wrap { display:none; }
.ptn-root .ptn-empty { padding:34px 16px; text-align:center; color:var(--ptn-muted); font-size:13px; }
.ptn-root .ptn-form-grid { display:grid; grid-template-columns:minmax(0,1fr); gap:14px; }
.ptn-root .ptn-section { min-width:0; margin:0; border:1px solid var(--ptn-line); border-radius:12px; padding:14px; }
.ptn-root .ptn-section legend { padding:0 7px; font-size:12px; font-weight:700; color:var(--ptn-brand); }
.ptn-root .ptn-section-grid { display:grid; grid-template-columns:minmax(0,1fr); gap:12px; }
.ptn-root .ptn-form-grid .admin-label { display:flex; flex-direction:column; gap:6px; min-width:0; font-size:12px; font-weight:650; color:var(--ptn-ink); }
.ptn-root .ptn-form-grid input[type="text"], .ptn-root .ptn-form-grid input[type="tel"], .ptn-root .ptn-form-grid input[type="email"], .ptn-root .ptn-form-grid select, .ptn-root .ptn-form-grid textarea { width:100%; min-height:46px; padding:10px 12px; border:1px solid var(--ptn-line); border-radius:10px; font-size:16px; font-family:inherit; background:#fff; color:var(--ptn-ink); }
.ptn-root .ptn-form-grid textarea { min-height:76px; resize:vertical; }
.ptn-root .ptn-form-grid small { color:var(--ptn-muted); font-size:11px; font-weight:500; line-height:1.4; }
.ptn-root .ptn-span-2 { grid-column:auto; }
.ptn-root .ptn-required { color:#dc2626; }
.ptn-root .ptn-form-actions { display:flex; flex-direction:column; gap:10px; margin-top:2px; }
.ptn-root .ptn-form-actions button { min-height:48px; border:1px solid var(--ptn-line); border-radius:10px; padding:10px 16px; font-size:14px; font-weight:650; cursor:pointer; background:#fff; color:var(--ptn-ink); }
.ptn-root .ptn-form-actions .ptn-primary { border-color:var(--ptn-brand); background:var(--ptn-brand); color:#fff; }
.ptn-root .ptn-form-actions button:disabled { opacity:.55; cursor:not-allowed; }
.ptn-root .ptn-sr-only { position:absolute; width:1px; height:1px; padding:0; margin:-1px; overflow:hidden; clip:rect(0,0,0,0); white-space:nowrap; border:0; }
@media (min-width:600px) {
  .ptn-root .ptn-section-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
  .ptn-root .ptn-span-2 { grid-column:1 / -1; }
  .ptn-root .ptn-form-actions { flex-direction:row; }
  .ptn-root .ptn-panel { padding:18px; }
}
@media (min-width:900px) {
  .ptn-root .ptn-toolbar { flex-direction:row; align-items:center; }
  .ptn-root .ptn-search { flex:1 1 300px; }
  .ptn-root .ptn-search input { min-height:44px; font-size:13px; }
  .ptn-root .ptn-filter-toggle { display:none; }
  .ptn-root .ptn-filters, .ptn-root .ptn-filters.is-open { display:flex; flex-direction:row; align-items:center; gap:8px; margin:0; padding:0; border:0; background:transparent; }
  .ptn-root .ptn-filters select, .ptn-root .ptn-filters .ptn-btn { width:auto; min-height:44px; font-size:13px; }
  .ptn-root .ptn-cards { display:none; }
  .ptn-root .ptn-table-wrap { display:block; border:1px solid var(--ptn-line); border-radius:12px; }
  .ptn-root .ptn-table { display:table; width:100%; min-width:0; table-layout:fixed; border-collapse:collapse; font-size:13px; }
  .ptn-root .ptn-table th { text-align:left; padding:11px 14px; background:var(--ptn-soft); color:var(--ptn-muted); font-size:11px; text-transform:uppercase; letter-spacing:.06em; border-bottom:1px solid var(--ptn-line); }
  .ptn-root .ptn-table th:nth-child(1) { width:30%; }
  .ptn-root .ptn-table th:nth-child(2) { width:28%; }
  .ptn-root .ptn-table th:nth-child(3) { width:14%; }
  .ptn-root .ptn-table th:nth-child(4) { width:12%; }
  .ptn-root .ptn-table th:nth-child(5) { width:16%; }
  .ptn-root .ptn-table td { padding:12px 14px; border-bottom:1px solid #f0f2f7; vertical-align:middle; color:var(--ptn-ink); overflow-wrap:anywhere; }
  .ptn-root .ptn-table tbody tr:last-child td { border-bottom:0; }
  .ptn-root .ptn-table tbody tr:hover { background:#fbfcff; }
  .ptn-root .ptn-person { display:flex; align-items:center; gap:10px; min-width:0; }
  .ptn-root .ptn-person-name { display:block; font-weight:650; overflow-wrap:anywhere; }
  .ptn-root .ptn-person-code { display:block; margin-top:2px; font-size:11px; color:var(--ptn-muted); }
  .ptn-root .ptn-contact { display:flex; flex-direction:column; gap:2px; font-size:12px; color:var(--ptn-muted); }
  .ptn-root .ptn-contact span { overflow-wrap:anywhere; }
  .ptn-root .ptn-action-cell { text-align:right; }
  .ptn-root .ptn-table .ptn-card-actions { justify-content:flex-end; }
}
@media (min-width:1200px) {
  .ptn-root .ptn-section-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
}
.ptn-tip { position:fixed; z-index:2147483647; transform:translate(-50%,-100%); background:#172033; color:#fff; border-radius:7px; padding:6px 9px; font-size:11px; font-weight:600; line-height:1.25; white-space:nowrap; pointer-events:none; box-shadow:0 6px 18px rgba(15,23,42,.24); }
.ptn-tip.is-below { transform:translate(-50%,0); }
.ptn-tip::after { content:""; position:absolute; left:50%; bottom:-5px; width:8px; height:8px; background:#172033; transform:translateX(-50%) rotate(45deg); }
.ptn-tip.is-below::after { bottom:auto; top:-5px; }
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

  switch (name) {
    case "plus":
      return <svg {...common}><path d="M12 5v14M5 12h14" /></svg>;
    case "search":
      return <svg {...common}><circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" /></svg>;
    case "edit":
      return <svg {...common}><path d="M12 20h9" /><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z" /></svg>;
    case "check-circle":
      return <svg {...common}><circle cx="12" cy="12" r="9" /><path d="m8.5 12 2.5 2.5 4.5-5" /></svg>;
    case "ban":
      return <svg {...common}><circle cx="12" cy="12" r="9" /><path d="M5.6 5.6l12.8 12.8" /></svg>;
    case "sliders":
      return <svg {...common}><path d="M4 7h16M4 17h16" /><circle cx="9" cy="7" r="2" fill="#fff" /><circle cx="15" cy="17" r="2" fill="#fff" /></svg>;
    default:
      return null;
  }
}

export function PartnerAddButton({ onClick }) {
  return (
    <button className="ptn-add" type="button" onClick={onClick}>
      <Icon name="plus" size={17} /> Add partner
    </button>
  );
}

function initials(name) {
  return String(name || "?")
    .split(/\s+/)
    .slice(0, 2)
    .map((part) => part.charAt(0).toUpperCase())
    .join("");
}

function statusBadge(partner) {
  const active = partner.status === "ACTIVE";
  return (
    <span
      className={`ptn-status ${active ? "" : "off"}`}
      aria-label={`Status: ${active ? "Active" : "Inactive"}`}
    >
      <span className="ptn-dot" /> {active ? "Active" : "Inactive"}
    </span>
  );
}

export default function PartnersPanel({
  partners = [],
  isSuper = false,
  loading = false,
  busy = false,
  form = null,
  onSubmit,
  onCancel,
  onField,
  onEdit,
  onToggle
}) {
  const [search, setSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState("");
  const [sortBy, setSortBy] = useState("name");
  const [sortDir, setSortDir] = useState("asc");
  const [filtersOpen, setFiltersOpen] = useState(false);
  const [tip, setTip] = useState(null);
  const tipTimer = useRef(null);
  const tipHideTimer = useRef(null);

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

  const visiblePartners = useMemo(() => {
    const term = search.trim().toLowerCase();
    const rows = partners.filter((partner) => {
      if (statusFilter && partner.status !== statusFilter) return false;
      if (!term) return true;
      return [partner.name, partner.partner_code, partner.phone, partner.email]
        .some((value) => String(value || "").toLowerCase().includes(term));
    });

    const valueFor = (partner) => {
      if (sortBy === "code") return partner.partner_code || "";
      if (sortBy === "joined") return partner.joined_on || "";
      if (sortBy === "status") return partner.status || "";
      return partner.name || "";
    };

    rows.sort((left, right) => {
      const compared = String(valueFor(left)).localeCompare(String(valueFor(right)), undefined, {
        numeric: true,
        sensitivity: "base"
      });
      return sortDir === "asc" ? compared : -compared;
    });

    return rows;
  }, [partners, search, statusFilter, sortBy, sortDir]);

  const activeFilterCount = (statusFilter ? 1 : 0)
    + (sortBy !== "name" ? 1 : 0)
    + (sortDir !== "asc" ? 1 : 0);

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

  function resetFilters() {
    setSearch("");
    setStatusFilter("");
    setSortBy("name");
    setSortDir("asc");
    hideTip();
  }

  function actionButtons(partner) {
    const deactivate = partner.status === "ACTIVE";
    const statusLabel = deactivate ? "Deactivate partner" : "Activate partner";
    return (
      <div className="ptn-card-actions">
        <button
          className="ptn-icon-btn"
          type="button"
          aria-label={`Edit ${partner.name}`}
          {...tipProps(`Edit ${partner.name}`)}
          onClick={() => {
            hideTip();
            onEdit(partner);
          }}
        >
          <Icon name="edit" size={17} />
        </button>
        <button
          className={`ptn-icon-btn${deactivate ? " is-warn" : ""}`}
          type="button"
          aria-label={`${statusLabel}: ${partner.name}`}
          {...tipProps(statusLabel)}
          disabled={busy}
          onClick={() => {
            hideTip();
            onToggle(partner);
          }}
        >
          <Icon name={deactivate ? "ban" : "check-circle"} size={18} />
        </button>
      </div>
    );
  }

  const isEditing = !!form?.id;
  const formTitle = isEditing
    ? (form.partnerCode ? `Edit partner ${form.partnerCode}` : "Edit partner")
    : "New partner";

  return (
    <>
      <style>{PARTNER_STYLES}</style>
      <div className="ptn-root">
        {tip && createPortal(
          <div
            className={`ptn-tip${tip.below ? " is-below" : ""}`}
            style={{ left: tip.left, top: tip.top }}
            role="tooltip"
          >
            {tip.label}
          </div>,
          document.body
        )}

        {form && (
          <section className="ptn-panel">
            <div className="ptn-panel-head">
              <div>
                <h2 className="ptn-panel-title">{formTitle}</h2>
                <p className="ptn-panel-sub">Fields marked <span className="ptn-required">*</span> are required. All existing partner details are retained.</p>
              </div>
            </div>

            <form className="ptn-form-grid" onSubmit={onSubmit}>
              <fieldset className="ptn-section">
                <legend>Partner details</legend>
                <div className="ptn-section-grid">
                  <label className="admin-label">
                    Name <span className="ptn-required">*</span>
                    <input
                      type="text"
                      required
                      maxLength={120}
                      value={form.name}
                      onChange={(event) => onField("name", event.target.value)}
                    />
                  </label>
                  <label className="admin-label">
                    Phone
                    <input
                      type="tel"
                      maxLength={20}
                      value={form.phone}
                      onChange={(event) => onField("phone", event.target.value)}
                    />
                  </label>
                  <label className="admin-label">
                    Email
                    <input
                      type="email"
                      maxLength={150}
                      value={form.email}
                      onChange={(event) => onField("email", event.target.value)}
                    />
                  </label>
                  <label className="admin-label">
                    Joined on
                    <IndianDateInput
                      value={form.joined_on}
                      onChange={(value) => onField("joined_on", value)}
                    />
                  </label>
                </div>
              </fieldset>

              <fieldset className="ptn-section">
                <legend>Access</legend>
                <div className="ptn-section-grid">
                  <div className="ptn-span-2">
                    <UserLinkField
                      value={form.userId}
                      onChange={(value) => onField("userId", value)}
                      hint="Optional. Link to an existing login without granting a role."
                    />
                  </div>
                </div>
              </fieldset>

              <fieldset className="ptn-section">
                <legend>Notes</legend>
                <div className="ptn-section-grid">
                  <label className="admin-label ptn-span-2">
                    Notes
                    <textarea
                      rows={2}
                      maxLength={1000}
                      value={form.notes}
                      onChange={(event) => onField("notes", event.target.value)}
                    />
                  </label>
                </div>
              </fieldset>

              <div className="ptn-form-actions">
                <button className="ptn-primary" type="submit" disabled={busy}>
                  {busy ? "Saving…" : isEditing ? "Save changes" : "Create partner"}
                </button>
                <button type="button" onClick={onCancel} disabled={busy}>Cancel</button>
              </div>
            </form>
          </section>
        )}

        <section className="ptn-panel">
          <div className="ptn-toolbar">
            <form
              className="ptn-search"
              role="search"
              onSubmit={(event) => {
                event.preventDefault();
                hideTip();
              }}
            >
              <Icon name="search" />
              <input
                type="search"
                aria-label="Search partners"
                placeholder="Search name, code, phone or email"
                value={search}
                onChange={(event) => setSearch(event.target.value)}
              />
            </form>
            <button
              className="ptn-filter-toggle"
              type="button"
              aria-expanded={filtersOpen}
              onClick={() => setFiltersOpen((current) => !current)}
            >
              <Icon name="sliders" size={17} /> Filters
              {activeFilterCount > 0 && <span className="ptn-filter-count">{activeFilterCount}</span>}
            </button>
            <div className={`ptn-filters ${filtersOpen ? "is-open" : ""}`}>
              <select
                aria-label="Filter by status"
                value={statusFilter}
                onChange={(event) => setStatusFilter(event.target.value)}
              >
                <option value="">All statuses</option>
                <option value="ACTIVE">Active</option>
                <option value="INACTIVE">Inactive</option>
              </select>
              <select
                aria-label="Sort partners"
                value={sortBy}
                onChange={(event) => setSortBy(event.target.value)}
              >
                <option value="name">Sort: Name</option>
                <option value="code">Sort: Partner code</option>
                <option value="joined">Sort: Joined date</option>
                <option value="status">Sort: Status</option>
              </select>
              <button
                className="ptn-btn"
                type="button"
                onClick={() => setSortDir((current) => (current === "asc" ? "desc" : "asc"))}
                title={sortDir === "asc" ? "Ascending" : "Descending"}
              >
                {sortDir === "asc" ? "Asc" : "Desc"}
              </button>
              <button
                className="ptn-btn"
                type="button"
                onClick={resetFilters}
                disabled={!search && !statusFilter && sortBy === "name" && sortDir === "asc"}
              >
                Reset
              </button>
            </div>
          </div>

          <div className="ptn-panel-head">
            <div>
              <h2 className="ptn-panel-title">Partner directory</h2>
              <p className="ptn-count">
                {loading ? "Loading…" : `${visiblePartners.length} partner${visiblePartners.length === 1 ? "" : "s"}`}
              </p>
            </div>
          </div>

          {loading ? (
            <div className="ptn-empty">Loading partners…</div>
          ) : visiblePartners.length === 0 ? (
            <div className="ptn-empty">No partners match the current search and filters.</div>
          ) : (
            <>
              <div className="ptn-cards">
                {visiblePartners.map((partner) => (
                  <article className="ptn-card" key={partner.id}>
                    <div className="ptn-card-top">
                      <div className="ptn-card-person">
                        <span className="ptn-avatar">{initials(partner.name)}</span>
                        <div className="ptn-card-copy">
                          <h3 className="ptn-card-name">{partner.name}</h3>
                          <p className="ptn-card-code">{partner.partner_code || "Partner"}</p>
                        </div>
                      </div>
                      {isSuper && actionButtons(partner)}
                    </div>
                    {(partner.phone || partner.email || partner.joined_on) && (
                      <div className="ptn-card-meta">
                        {partner.phone && <span>{partner.phone}</span>}
                        {partner.email && <span>{partner.email}</span>}
                        {partner.joined_on && <span>Joined {formatDate(partner.joined_on)}</span>}
                      </div>
                    )}
                    <div className="ptn-card-footer">{statusBadge(partner)}</div>
                  </article>
                ))}
              </div>

              <div className="ptn-table-wrap">
                <table className="ptn-table">
                  <caption className="ptn-sr-only">Partners</caption>
                  <thead>
                    <tr>
                      <th scope="col">Partner</th>
                      <th scope="col">Contact</th>
                      <th scope="col">Joined</th>
                      <th scope="col">Status</th>
                      {isSuper && <th scope="col"><span className="ptn-sr-only">Actions</span></th>}
                    </tr>
                  </thead>
                  <tbody>
                    {visiblePartners.map((partner) => (
                      <tr key={partner.id}>
                        <td>
                          <div className="ptn-person">
                            <span className="ptn-avatar">{initials(partner.name)}</span>
                            <span>
                              <span className="ptn-person-name">{partner.name}</span>
                              <span className="ptn-person-code">{partner.partner_code || "—"}</span>
                            </span>
                          </div>
                        </td>
                        <td>
                          <div className="ptn-contact">
                            <span>{partner.phone || "—"}</span>
                            {partner.email && <span>{partner.email}</span>}
                          </div>
                        </td>
                        <td>{formatDate(partner.joined_on) || "—"}</td>
                        <td>{statusBadge(partner)}</td>
                        {isSuper && <td className="ptn-action-cell">{actionButtons(partner)}</td>}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </>
          )}
        </section>
      </div>
    </>
  );
}
