import { useEffect, useMemo, useState } from "react";
import { Link, useLocation, useNavigate } from "react-router-dom";
import { roleHome, useAuth } from "../contexts/AuthContext";
import Brand from "./Brand";
import UserGreeting from "./UserGreeting";

/**
 * Shared chrome for the admin / super-admin area.
 *
 * The former horizontal module tab bar has been replaced by one grouped
 * sidebar. Its links come from ADMIN_NAV_GROUPS below, which is also reused by
 * the dashboard cards so a module is never listed twice under different names.
 * Visibility mirrors the existing route guards: SUPER_ADMIN-only entries stay
 * SUPER_ADMIN-only; the API remains the authorization authority.
 */

const ICON_PATHS = {
  dashboard: ["M3 3h7v7H3z", "M14 3h7v7h-7z", "M3 14h7v7H3z", "M14 14h7v7h-7z"],
  people: [
    "M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2",
    "M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8",
    "M22 21v-2a4 4 0 0 0-3-3.87",
    "M16 3.13a4 4 0 0 1 0 7.75"
  ],
  orders: [
    "M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z",
    "M3 6h18",
    "M16 10a4 4 0 0 1-8 0"
  ],
  operations: [
    "M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z",
    "M3.27 6.96 12 12.01l8.73-5.05",
    "M12 22.08V12"
  ],
  payments: ["M2 5h20v14H2z", "M2 10h20", "M6 15h4"],
  financial: ["M3 3v18h18", "M7 16l4-5 4 3 5-7"],
  menu: ["M4 6h16", "M4 12h16", "M4 18h16"],
  panelLeft: ["M3 3h18v18H3z", "M9 3v18"],
  administration: [
    "M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6",
    "M19.4 15a1.7 1.7 0 0 0 .34 1.88l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.7 1.7 0 0 0-1.88-.34 1.7 1.7 0 0 0-1 1.55V21a2 2 0 1 1-4 0v-.09a1.7 1.7 0 0 0-1.1-1.55 1.7 1.7 0 0 0-1.88.34l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.7 1.7 0 0 0 .34-1.88 1.7 1.7 0 0 0-1.55-1H3a2 2 0 1 1 0-4h.09a1.7 1.7 0 0 0 1.55-1.1 1.7 1.7 0 0 0-.34-1.88l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.7 1.7 0 0 0 1.88.34h.06a1.7 1.7 0 0 0 1-1.55V3a2 2 0 1 1 4 0v.09a1.7 1.7 0 0 0 1 1.55 1.7 1.7 0 0 0 1.88-.34l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.7 1.7 0 0 0-.34 1.88v.06a1.7 1.7 0 0 0 1.55 1H21a2 2 0 1 1 0 4h-.09a1.7 1.7 0 0 0-1.51 1z"
  ]
};

export function AdminNavIcon({ name, size = 18 }) {
  const paths = ICON_PATHS[name] || ICON_PATHS.dashboard;
  return (
    <svg
      width={size}
      height={size}
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.8"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
      focusable="false"
    >
      {paths.map((d) => <path key={d} d={d} />)}
    </svg>
  );
}

/**
 * One source of truth for the grouped sidebar and the dashboard cards.
 * `superOnly` mirrors the existing SUPER_ADMIN-only routes; no new permission
 * identifiers or role checks are introduced here.
 */
export const ADMIN_NAV_GROUPS = [
  {
    id: "dashboard",
    label: "Dashboard",
    icon: "dashboard",
    items: [
      { dashboard: true, to: "/admin", title: "Dashboard", note: "Business overview and module shortcuts." }
    ]
  },
  {
    id: "people",
    label: "People Management",
    icon: "people",
    items: [
      { to: "/admin/customers", title: "Customers", note: "Manage customer profiles, codes and billing/delivery details; logins are optional." },
      { to: "/admin/employees", title: "Employees", note: "Manage designations and employment history separately from access roles." },
      { to: "/admin/users", title: "Users", note: "Manage customer accounts.", superNote: "Manage customers and administrators." },
      { to: "/admin/designations", title: "Employee Designations", note: "Maintain the database-driven list of job responsibilities." },
      { to: "/admin/roles", title: "Application Roles", note: "Define roles and the permissions each role grants." },
      { to: "/admin/permissions", title: "Permissions", note: "Maintain the catalogue of enforceable action codes." },
      { to: "/admin/user-roles", title: "User Role Assignments", note: "Assign multiple roles to an account without changing its account type." }
    ]
  },
  {
    id: "orders",
    label: "Order Management",
    icon: "orders",
    items: [
      { to: "/admin/orders", title: "Order Management", note: "View and manage customer orders." },
      { to: "/admin/bulk-orders", title: "Bulk Orders", note: "Manage corporate bulk orders and generate invoices." },
      { to: "/admin/order-statuses", title: "Order Status Management", note: "Configure order status definitions." }
    ]
  },
  {
    id: "operations",
    label: "Operations Management",
    icon: "operations",
    items: [
      { to: "/admin/products", title: "Products", note: "Create, edit and retire catalogue items." },
      { to: "/admin/categories", title: "Categories", note: "Add and organise product categories." },
      { to: "/admin/offers", title: "Offer Codes", note: "Create and manage discount offer codes." }
    ]
  },
  {
    id: "payments",
    label: "Payment Management",
    icon: "payments",
    items: [
      { to: "/admin/payment-statuses", title: "Payment Status Management", note: "Configure payment status definitions.", superOnly: true }
    ]
  },
  {
    id: "financial",
    label: "Financial Management",
    icon: "financial",
    items: [
      { to: "/admin/finance?tab=overview", title: "Overview", note: "Balances, profit share and recent activity.", query: { tab: "overview" }, isDefault: true },
      { to: "/admin/finance?tab=transactions", title: "Transactions", note: "Post and reverse ledger entries.", query: { tab: "transactions" } },
      { to: "/admin/finance?tab=expenses", title: "Expenses", note: "Approve, settle and reverse partner expenses.", query: { tab: "expenses" } },
      { to: "/admin/expense-payments", title: "Expense Payments", note: "Record and track payments against approved expenses." },
      { to: "/admin/order-refunds", title: "Order Refunds", note: "Record and confirm customer refunds." },
      {
        id: "partner-transactions",
        to: "/admin/partner-transactions",
        title: "Partner Transactions",
        note: "Record contributions, withdrawals and reimbursements.",
        children: [
          { to: "/admin/partner-transactions?tab=all", title: "All Transactions", query: { tab: "all" }, isDefault: true, exact: true },
          { to: "/admin/partner-transactions?tab=contributions", title: "Contributions", query: { tab: "contributions" }, exact: true },
          { to: "/admin/partner-transactions?tab=withdrawals", title: "Withdrawals", query: { tab: "withdrawals" }, exact: true },
          { to: "/admin/partner-transactions/reimbursements", title: "Reimbursements", exact: true },
          { to: "/admin/partner-transactions?tab=history", title: "Partner-wise History", query: { tab: "history" }, exact: true }
        ]
      },
      { to: "/admin/finance?tab=partners", title: "Partners", note: "Manage partner profiles and status.", query: { tab: "partners" } },
      { to: "/admin/finance?tab=accounts", title: "Accounts", note: "Maintain cash, bank and wallet accounts.", query: { tab: "accounts" } },
      { to: "/admin/finance?tab=loans", title: "Partner Loans", note: "Track money lent to or received from partners.", query: { tab: "loans" } },
      { to: "/admin/finance?tab=shares", title: "Profit Share", note: "Effective-dated partner share rules.", query: { tab: "shares" } }
    ]
  },
  {
    id: "administration",
    label: "Administration",
    icon: "administration",
    items: [
      { to: "/admin/home-page", title: "Home Page", note: "Logo, banners, directors’ vision, policies and our team.", superOnly: true }
    ]
  }
];

function resolveItems(group, isSuper, dashboardPath) {
  return group.items
    .filter((item) => !item.superOnly || isSuper)
    .map((item) => (item.dashboard ? { ...item, to: dashboardPath } : item));
}

function navItemKey(item) {
  return item.id || item.to;
}

function isPathActive(pathname, item, search = "") {
  const itemPath = item.to.split("?")[0];
  const activeByPath = item.dashboard || item.exact
    ? pathname === itemPath
    : pathname === itemPath || pathname.startsWith(`${itemPath}/`);
  if (!activeByPath) return false;
  if (!item.query) return true;
  const params = new URLSearchParams(search);
  if (item.isDefault && !params.has("tab")) return true;
  return Object.entries(item.query).every(([key, value]) => params.get(key) === value);
}

export default function AdminLayout({ title, subtitle, actions, titleClassName = "", topNav = null, hideBackToDashboard = false, children }) {
  const { user, logout } = useAuth();
  const navigate = useNavigate();
  const location = useLocation();

  const isSuper = user?.role === "SUPER_ADMIN";
  // The signed-in role's own dashboard: ADMIN → /admin, SUPER_ADMIN → /super-admin.
  const dashboardPath = user ? roleHome(user.role) : "/admin";
  const showBackToDashboard = !hideBackToDashboard && location.pathname !== dashboardPath;
  const isBmsActive = location.pathname === "/super-admin" || location.pathname.startsWith("/admin");

  const navGroups = useMemo(
    () => ADMIN_NAV_GROUPS.map((group) => ({ ...group, items: resolveItems(group, isSuper, dashboardPath) })),
    [isSuper, dashboardPath]
  );

  const activeGroupIds = navGroups
    .filter((group) => group.items.some((item) => isPathActive(location.pathname, item, location.search)))
    .map((group) => group.id);
  const activeSubmenuIds = navGroups.flatMap((group) =>
    group.items
      .filter((item) => item.children?.length && isPathActive(location.pathname, item, location.search))
      .map(navItemKey)
  );
  const [openGroups, setOpenGroups] = useState(() => new Set(activeGroupIds));
  const [openSubmenus, setOpenSubmenus] = useState(() => new Set(activeSubmenuIds));
  const [sidebarCollapsed, setSidebarCollapsed] = useState(false);
  const [mobileNavOpen, setMobileNavOpen] = useState(false);

  useEffect(() => {
    setOpenGroups((current) => {
      const next = new Set(current);
      navGroups.forEach((group) => {
        if (group.items.some((item) => isPathActive(location.pathname, item, location.search))) next.add(group.id);
      });
      return next;
    });
    setOpenSubmenus((current) => {
      const next = new Set(current);
      navGroups.forEach((group) => {
        group.items.forEach((item) => {
          if (item.children?.length && isPathActive(location.pathname, item, location.search)) {
            next.add(navItemKey(item));
          }
        });
      });
      return next;
    });
  }, [location.pathname, location.search, navGroups]);

  useEffect(() => {
    setMobileNavOpen(false);
  }, [location.pathname, location.search]);

  function toggleGroup(groupId) {
    if (sidebarCollapsed) {
      setSidebarCollapsed(false);
      setOpenGroups((current) => new Set(current).add(groupId));
      return;
    }
    setOpenGroups((current) => {
      const next = new Set(current);
      if (next.has(groupId)) {
        next.delete(groupId);
      } else {
        next.add(groupId);
      }
      return next;
    });
  }

  async function signOut() {
    await logout();
    navigate("/", { replace: true });
  }

  function toggleSubmenu(itemKey) {
    if (sidebarCollapsed) {
      setSidebarCollapsed(false);
      setOpenSubmenus((current) => new Set(current).add(itemKey));
      return;
    }
    setOpenSubmenus((current) => {
      const next = new Set(current);
      if (next.has(itemKey)) {
        next.delete(itemKey);
      } else {
        next.add(itemKey);
      }
      return next;
    });
  }

  function sidebarLink(item, group, isSub = false) {
    const active = isPathActive(location.pathname, item, location.search);
    return (
      <Link
        key={item.to}
        to={item.to}
        className={`admin-sidebar-link${active ? " is-active" : ""}${isSub ? " is-sub" : ""}`}
        aria-current={active ? "page" : undefined}
        title={item.title}
      >
        <AdminNavIcon name={group.icon} size={isSub ? 15 : 18} />
        <span className="admin-nav-label">{item.title}</span>
      </Link>
    );
  }

  function sidebarItem(item, group, isSub = false) {
    if (!item.children?.length) return sidebarLink(item, group, isSub);

    const itemKey = navItemKey(item);
    const active = isPathActive(location.pathname, item, location.search);
    const isOpen = openSubmenus.has(itemKey);
    const submenuId = `admin-nav-sub-${itemKey}`;

    return (
      <div className={`admin-nav-item${active ? " is-active" : ""}${isOpen ? " is-open" : ""}`} key={itemKey}>
        <button
          className="admin-sidebar-link admin-nav-toggle"
          type="button"
          aria-expanded={isOpen}
          aria-controls={submenuId}
          title={item.title}
          onClick={() => toggleSubmenu(itemKey)}
        >
          <AdminNavIcon name={group.icon} size={isSub ? 15 : 18} />
          <span className="admin-nav-label">{item.title}</span>
          <span className="admin-nav-chevron" aria-hidden="true">{isOpen ? "−" : "+"}</span>
        </button>
        <div className="admin-nav-submenu is-nested" id={submenuId} aria-hidden={!isOpen}>
          {item.children.map((child) => sidebarLink(child, group, true))}
        </div>
      </div>
    );
  }

  return (
    <main className="admin-page">
      <header className="admin-header">
        <div className="admin-header-brand">
          <button
            className="button button-light admin-mobile-nav-trigger"
            type="button"
            aria-label="Toggle navigation"
            aria-controls="admin-sidebar"
            aria-expanded={mobileNavOpen}
            onClick={() => setMobileNavOpen((open) => !open)}
          >
            <AdminNavIcon name="menu" size={18} />
          </button>
          <Brand />
        </div>
        <div className="header-actions">
          <UserGreeting name={user?.name} className="admin-user-greeting" />
          <Link
            className={`button button-outline admin-bms-button${isBmsActive ? " is-active" : ""}`}
            to={dashboardPath}
            aria-current={isBmsActive ? "page" : undefined}
            title="Business Management System"
          >
            BMS
          </Link>
          {isSuper && <Link className="button button-light" to="/">Home</Link>}
          <Link className="button button-light" to="/products">View Store</Link>
          <button className="button button-outline" type="button" onClick={signOut}>Logout</button>
        </div>
      </header>

      {mobileNavOpen && (
        <button className="admin-nav-scrim" type="button" aria-label="Close navigation" onClick={() => setMobileNavOpen(false)} />
      )}

      <div className={`admin-shell${sidebarCollapsed ? " is-sidebar-collapsed" : ""}`}>
        <aside
          id="admin-sidebar"
          className={`admin-sidebar${sidebarCollapsed ? " is-collapsed" : ""}${mobileNavOpen ? " is-mobile-open" : ""}`}
          aria-label="Business management navigation"
        >
          <div className="admin-sidebar-heading">
            <span className="admin-brand-mark" aria-hidden="true">S</span>
            <div className="admin-brand-copy">
              <span className="admin-sidebar-eyebrow">SUTANTRA</span>
              <strong>{isSuper ? "Business Management System" : "Admin Dashboard"}</strong>
            </div>
            <button
              className="admin-sidebar-collapse"
              type="button"
              aria-label={sidebarCollapsed ? "Expand sidebar" : "Collapse sidebar"}
              title={sidebarCollapsed ? "Expand sidebar" : "Collapse sidebar"}
              onClick={() => setSidebarCollapsed((collapsed) => !collapsed)}
            >
              <AdminNavIcon name="panelLeft" size={16} />
            </button>
          </div>

          <nav className="admin-sidebar-nav">
            {navGroups.filter((group) => group.items.length > 0).map((group) => {
              const groupActive = group.items.some((item) => isPathActive(location.pathname, item, location.search));

              if (group.items.length === 1) {
                return (
                  <div className="admin-nav-group is-single" key={group.id}>
                    {sidebarItem(group.items[0], group, false)}
                  </div>
                );
              }

              const isOpen = openGroups.has(group.id);
              return (
                <div className={`admin-nav-group${groupActive ? " is-active" : ""}${isOpen ? " is-open" : ""}`} key={group.id}>
                  <button
                    className="admin-sidebar-link admin-nav-toggle"
                    type="button"
                    aria-expanded={isOpen}
                    aria-controls={`admin-nav-${group.id}`}
                    title={group.label}
                    onClick={() => toggleGroup(group.id)}
                  >
                    <AdminNavIcon name={group.icon} />
                    <span className="admin-nav-label">{group.label}</span>
                    <span className="admin-nav-chevron" aria-hidden="true">{isOpen ? "−" : "+"}</span>
                  </button>
                  <div className="admin-nav-submenu" id={`admin-nav-${group.id}`} aria-hidden={!isOpen}>
                    {group.items.map((item) => sidebarItem(item, group, true))}
                  </div>
                </div>
              );
            })}
          </nav>
        </aside>

        <section className="admin-content content-width">
          {topNav && <div className="admin-top-nav">{topNav}</div>}
          <div className="admin-page-head">
            <div>
              {showBackToDashboard && (
                <Link className="admin-back-link" to={dashboardPath}>
                  ← Back to Dashboard
                </Link>
              )}
              <h1 className={titleClassName || undefined}>{title}</h1>
              {subtitle && <p className="admin-subtitle">{subtitle}</p>}
            </div>
            {actions && <div className="admin-page-actions">{actions}</div>}
          </div>

          {children}
        </section>
      </div>
    </main>
  );
}
