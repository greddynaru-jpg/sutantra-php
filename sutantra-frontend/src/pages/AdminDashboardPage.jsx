import { useEffect, useMemo, useState } from "react";
import { Link } from "react-router-dom";
import AdminLayout, { AdminNavIcon } from "../components/AdminLayout";
import { OrderValueTrendChart } from "../components/admin/OrderCharts";
import { useAuth } from "../contexts/AuthContext";
import {
  getAdminOrders,
  getAdminOrdersAnalytics,
  getFinanceOverview
} from "../services/api";
import { formatCount, formatCurrency, statusTone } from "../utils/orderStatus";
import { todayIso } from "../utils/indianFormat";

const DASHBOARD_STYLES = `
.bms-dash { display: grid; gap: 18px; }
.bms-section {
  background: #FFFFFF;
  border: 1px solid #E6EAF2;
  border-radius: 16px;
  box-shadow: 0 10px 30px rgba(31, 42, 90, 0.05);
  padding: 20px;
}
.bms-section-head { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; margin-bottom: 16px; }
.bms-section-head h2 { margin: 0; font-size: 17px; font-weight: 700; letter-spacing: -0.02em; color: #1F2430; }
.bms-section-head p { margin: 0; font-size: 12px; color: #6B7280; }
.bms-welcome { display: flex; align-items: center; justify-content: space-between; gap: 18px; padding: 22px 24px; }
.bms-welcome-eyebrow { margin: 0 0 4px; font-size: 10px; font-weight: 700; letter-spacing: 0.14em; text-transform: uppercase; color: #2F8F83; }
.bms-welcome h2 { margin: 0; font-size: 21px; font-weight: 700; letter-spacing: -0.02em; color: #1F2430; }
.bms-welcome-date { margin: 6px 0 0; font-size: 13px; color: #6B7280; }
.bms-filter { display: grid; gap: 6px; min-width: 180px; }
.bms-filter span { font-size: 10px; font-weight: 700; letter-spacing: 0.1em; text-transform: uppercase; color: #6B7280; }
.bms-filter select {
  min-height: 38px;
  padding: 0 12px;
  border: 1px solid #E6EAF2;
  border-radius: 9px;
  background: #FFFFFF;
  color: #1F2430;
  font-size: 13px;
  font-weight: 600;
}
.bms-filter select:focus { border-color: #2F8F83; box-shadow: 0 0 0 3px rgba(47, 143, 131, 0.14); outline: none; }
.bms-state { padding: 28px; text-align: center; color: #6B7280; font-size: 13px; }
.bms-error {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 12px 16px;
  border: 1px solid #F3D2CE;
  border-radius: 12px;
  background: #FDF3F2;
  color: #8A2F28;
  font-size: 13px;
}
.bms-error button {
  border: 1px solid #E7B7B1;
  border-radius: 8px;
  background: #FFFFFF;
  color: #8A2F28;
  padding: 6px 12px;
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
}
.bms-kpi-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
.bms-kpi {
  display: grid;
  gap: 10px;
  padding: 16px;
  border: 1px solid #E6EAF2;
  border-radius: 14px;
  background: #FFFFFF;
  text-decoration: none;
  transition: transform 0.18s ease, box-shadow 0.18s ease, border-color 0.18s ease;
}
.bms-kpi:hover { transform: translateY(-2px); border-color: #CFD8EA; box-shadow: 0 14px 28px rgba(31, 42, 90, 0.09); }
.bms-kpi-top { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.bms-kpi-label { font-size: 12px; font-weight: 600; color: #6B7280; }
.bms-kpi-icon {
  width: 30px;
  height: 30px;
  border-radius: 9px;
  background: #EEF2FF;
  color: #1F2A5A;
  display: grid;
  place-items: center;
}
.bms-kpi-value { font-size: 24px; font-weight: 700; letter-spacing: -0.03em; color: #1F2430; }
.bms-kpi-hint { font-size: 11px; color: #8A92A3; }
.bms-chart-wrap { min-height: 280px; }
.bms-status-list { display: grid; gap: 10px; max-height: 320px; overflow-y: auto; padding-right: 4px; }
.bms-status-row { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 8px 12px; text-decoration: none; }
.bms-status-name { display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; color: #1F2430; }
.bms-status-dot { width: 8px; height: 8px; border-radius: 50%; flex: 0 0 auto; }
.bms-status-code { font-size: 10px; font-weight: 600; color: #9AA2B1; }
.bms-status-count { font-size: 13px; font-weight: 700; color: #1F2430; }
.bms-status-track { grid-column: 1 / -1; height: 6px; border-radius: 99px; background: #F1F3F8; overflow: hidden; }
.bms-status-fill { height: 100%; border-radius: 99px; }
.bms-alert-list { display: grid; gap: 10px; }
.bms-alert {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 12px 14px;
  border: 1px solid #E6EAF2;
  border-radius: 12px;
  background: #FAFBFE;
  text-decoration: none;
}
.bms-alert:hover { border-color: #CFD8EA; background: #F6F8FD; }
.bms-alert-title { display: block; font-size: 13px; font-weight: 700; color: #1F2430; }
.bms-alert-detail { display: block; margin-top: 2px; font-size: 11px; color: #6B7280; }
.bms-alert-link { font-size: 11px; font-weight: 700; color: #1F2A5A; white-space: nowrap; }
.bms-empty {
  padding: 24px;
  border: 1px dashed #DCE3EE;
  border-radius: 12px;
  text-align: center;
  color: #6B7280;
  font-size: 13px;
}
.bms-activity-list { display: grid; gap: 2px; }
.bms-activity-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: 6px 12px;
  padding: 10px 0;
  border-bottom: 1px solid #F1F3F8;
  text-decoration: none;
}
.bms-activity-row:last-child { border-bottom: 0; }
.bms-activity-title { display: block; font-size: 13px; font-weight: 700; color: #1F2430; }
.bms-activity-detail { display: block; font-size: 11px; color: #6B7280; }
.bms-activity-amount { display: block; font-size: 13px; font-weight: 700; color: #1F2430; text-align: right; }
.bms-activity-time { display: block; font-size: 10px; color: #9AA2B1; text-align: right; }
@media (max-width: 1100px) { .bms-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 620px) {
  .bms-section { padding: 16px; }
  .bms-welcome { flex-direction: column; align-items: flex-start; }
  .bms-filter { width: 100%; }
  .bms-kpi-grid { grid-template-columns: 1fr; }
  .bms-section-head { align-items: flex-start; flex-direction: column; }
}
`;

function shiftIsoDays(iso, days) {
  const date = new Date(`${iso}T00:00:00Z`);
  date.setUTCDate(date.getUTCDate() + days);
  return date.toISOString().slice(0, 10);
}

function RangeOptions(today) {
  return {
    today: { label: "Today", params: { period: "daily" } },
    week: {
      label: "Last 7 days",
      params: { period: "custom", dateFrom: shiftIsoDays(today, -6), dateTo: today }
    },
    month: { label: "This month", params: { period: "monthly", anchor: today } }
  };
}

function businessDate() {
  return new Intl.DateTimeFormat("en-IN", {
    timeZone: "Asia/Kolkata",
    weekday: "long",
    day: "numeric",
    month: "long",
    year: "numeric"
  }).format(new Date());
}

function pendingStatusCount(analytics) {
  return (analytics?.statusBreakdown || []).reduce((total, row) => {
    const code = String(row?.code || "");
    const label = String(row?.label || "");
    return `${code} ${label}`.toUpperCase().includes("PENDING")
      ? total + Number(row?.count || 0)
      : total;
  }, 0);
}

export default function AdminDashboardPage({ title = "Admin Dashboard" }) {
  const { user } = useAuth();
  const [today] = useState(todayIso);
  const ranges = useMemo(() => RangeOptions(today), [today]);
  const [rangeKey, setRangeKey] = useState("week");
  const [retry, setRetry] = useState(0);

  const [todayAnalytics, setTodayAnalytics] = useState(null);
  const [rangeAnalytics, setRangeAnalytics] = useState(null);
  const [finance, setFinance] = useState(null);
  const [recentOrders, setRecentOrders] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    let ignore = false;
    setLoading(true);
    setError("");

    Promise.allSettled([
      getAdminOrdersAnalytics(ranges.today.params),
      getAdminOrdersAnalytics(ranges[rangeKey].params)
    ])
      .then((results) => {
        if (ignore) return;
        const [todayResult, rangeResult] = results;
        setTodayAnalytics(todayResult.status === "fulfilled" ? todayResult.value : null);
        setRangeAnalytics(rangeResult.status === "fulfilled" ? rangeResult.value : null);

        const failures = results.filter((result) => result.status === "rejected");
        if (failures.length === results.length) {
          setError(failures[0].reason?.message || "Unable to load dashboard data.");
        } else if (failures.length > 0) {
          setError("Some dashboard figures could not be loaded.");
        }
      })
      .finally(() => {
        if (!ignore) setLoading(false);
      });

    return () => {
      ignore = true;
    };
  }, [ranges, rangeKey, retry]);

  useEffect(() => {
    let ignore = false;

    Promise.allSettled([getFinanceOverview(), getAdminOrders({ perPage: 6 })])
      .then(([financeResult, ordersResult]) => {
        if (ignore) return;
        setFinance(financeResult.status === "fulfilled" ? financeResult.value : null);
        const payload = ordersResult.status === "fulfilled" ? ordersResult.value : null;
        setRecentOrders(Array.isArray(payload?.data) ? payload.data : []);
      });

    return () => {
      ignore = true;
    };
  }, [retry]);

  const todaySummary = todayAnalytics?.summary || {};
  const trend = rangeAnalytics?.trend || [];
  const statuses = rangeAnalytics?.statusBreakdown || [];
  const rangeLabel = rangeAnalytics?.range?.label || ranges[rangeKey].label;
  const financeSummary = finance?.data?.summary || {};
  const pendingApprovals = Number(financeSummary.pendingPartnerExpenseApprovals || 0);

  const kpis = useMemo(() => {
    const pendingToday = pendingStatusCount(todayAnalytics);

    return [
      {
        label: "Today's Orders",
        value: formatCount(todaySummary.todayOrders || 0),
        hint: "orders placed today",
        icon: "orders",
        to: "/admin/orders"
      },
      {
        label: "Today's Sales",
        value: formatCurrency(todaySummary.grossOrderValue || 0),
        hint: "gross order value today",
        icon: "financial",
        to: "/admin/orders"
      },
      {
        label: "Payments Collected",
        value: formatCurrency(todaySummary.paidAmount || 0),
        hint: "paid order value today",
        icon: "payments",
        to: "/admin/finance"
      },
      {
        label: "Pending Orders",
        value: formatCount(pendingToday),
        hint: "orders in pending statuses today",
        icon: "orders",
        to: "/admin/orders"
      }
    ];
  }, [todayAnalytics, todaySummary]);

  const alerts = useMemo(() => {
    const items = [];
    const pendingToday = pendingStatusCount(todayAnalytics);
    const pendingPaymentAmount = Number(todaySummary.pendingPaymentAmount || 0);

    if (pendingToday > 0) {
      items.push({
        key: "pending-orders",
        title: `${formatCount(pendingToday)} orders need attention`,
        detail: "Orders currently in a pending status.",
        to: "/admin/orders"
      });
    }

    if (pendingPaymentAmount > 0) {
      items.push({
        key: "pending-payments",
        title: `${formatCurrency(pendingPaymentAmount)} in pending payments`,
        detail: "Order value awaiting payment confirmation.",
        to: "/admin/orders"
      });
    }

    if (pendingApprovals > 0) {
      items.push({
        key: "expense-approvals",
        title: `${formatCount(pendingApprovals)} partner expenses awaiting approval`,
        detail: "Approvals recorded in the finance ledger.",
        to: "/admin/finance"
      });
    }

    return items;
  }, [todayAnalytics, todaySummary, pendingApprovals]);

  const activity = useMemo(() => {
    const rows = [];

    (recentOrders || []).forEach((order) => {
      rows.push({
        id: `order-${order.id}`,
        title: order.orderNumber || `Order ${order.id}`,
        detail: `${order.statusDisplayName || order.status || "Order"} · ${order.customerName || "Customer"}`,
        amount: formatCurrency(order.totalAmount || 0),
        at: order.createdAt,
        to: "/admin/orders"
      });
    });

    (finance?.data?.recentTransactions || []).forEach((item) => {
      rows.push({
        id: `finance-${item.id}`,
        title: item.transactionNumber || `Transaction ${item.id}`,
        detail: `${item.description || item.category || "Finance entry"} · ${item.direction || ""}`.trim(),
        amount: formatCurrency(item.amount || 0),
        at: item.transactionDate,
        to: "/admin/finance"
      });
    });

    return rows
      .filter((row) => row.at)
      .sort((a, b) => new Date(b.at).getTime() - new Date(a.at).getTime())
      .slice(0, 6);
  }, [recentOrders, finance]);

  const maxStatusCount = Math.max(1, ...statuses.map((row) => Number(row.count || 0)));

  return (
    <AdminLayout
      title={title}
      titleClassName="admin-dashboard-title"
      subtitle={`Welcome, ${user?.name || user?.email}. Here's your business at a glance.`}
    >
      <style>{DASHBOARD_STYLES}</style>

      <div className="bms-dash">
        <section className="bms-section bms-welcome" aria-labelledby="bms-overview-heading">
          <div>
            <p className="bms-welcome-eyebrow">Business Overview</p>
            <h2 id="bms-overview-heading">Business Management System</h2>
            <p className="bms-welcome-date">{businessDate()}</p>
          </div>
          <label className="bms-filter">
            <span>Performance period</span>
            <select value={rangeKey} onChange={(event) => setRangeKey(event.target.value)}>
              <option value="today">Today</option>
              <option value="week">Last 7 days</option>
              <option value="month">This month</option>
            </select>
          </label>
        </section>

        {error && (
          <div className="bms-error" role="alert">
            <span>{error}</span>
            <button type="button" onClick={() => setRetry((value) => value + 1)}>Retry</button>
          </div>
        )}

        {loading && !todayAnalytics && !rangeAnalytics ? (
          <div className="bms-section bms-state" role="status">Loading dashboard…</div>
        ) : (
          <>
            <section className="bms-section" aria-labelledby="bms-snapshot-heading">
              <div className="bms-section-head">
                <h2 id="bms-snapshot-heading">Business Snapshot</h2>
                <p>Today · live from order records</p>
              </div>
              <div className="bms-kpi-grid">
                {kpis.map((kpi) => (
                  <Link key={kpi.label} className="bms-kpi" to={kpi.to}>
                    <span className="bms-kpi-top">
                      <span className="bms-kpi-label">{kpi.label}</span>
                      <span className="bms-kpi-icon"><AdminNavIcon name={kpi.icon} size={16} /></span>
                    </span>
                    <strong className="bms-kpi-value">{kpi.value}</strong>
                    <span className="bms-kpi-hint">{kpi.hint}</span>
                  </Link>
                ))}
              </div>
            </section>

            <section className="bms-section" aria-labelledby="bms-sales-heading">
              <div className="bms-section-head">
                <h2 id="bms-sales-heading">Sales Performance</h2>
                <p>{rangeLabel}</p>
              </div>
              {trend.length > 0 ? (
                <div className="bms-chart-wrap">
                  <OrderValueTrendChart data={trend} rangeLabel={rangeLabel} />
                </div>
              ) : (
                <div className="bms-empty">No sales data available for this period.</div>
              )}
            </section>

            <section className="bms-section" aria-labelledby="bms-orders-heading">
              <div className="bms-section-head">
                <h2 id="bms-orders-heading">Order Overview</h2>
                <p>Counts by configured order status · {rangeLabel}</p>
              </div>
              {statuses.length > 0 ? (
                <div className="bms-status-list">
                  {statuses.map((item) => {
                    const tone = statusTone(item.code);
                    const count = Number(item.count || 0);
                    return (
                      <Link className="bms-status-row" to="/admin/orders" key={item.code} title={`Open Orders: ${item.label || item.code}`}>
                        <span className="bms-status-name">
                          <span className="bms-status-dot" style={{ background: tone.solid }} />
                          {item.label || item.code}
                          <span className="bms-status-code">{item.code}</span>
                        </span>
                        <span className="bms-status-count">{formatCount(count)}</span>
                        <span className="bms-status-track">
                          <span
                            className="bms-status-fill"
                            style={{ width: `${Math.max(2, (count / maxStatusCount) * 100)}%`, background: tone.solid }}
                          />
                        </span>
                      </Link>
                    );
                  })}
                </div>
              ) : (
                <div className="bms-empty">No orders recorded for this period.</div>
              )}
            </section>

            <section className="bms-section" aria-labelledby="bms-alerts-heading">
              <div className="bms-section-head">
                <h2 id="bms-alerts-heading">Important Business Alerts</h2>
                <p>Based on available live data</p>
              </div>
              {alerts.length > 0 ? (
                <div className="bms-alert-list">
                  {alerts.map((alert) => (
                    <Link className="bms-alert" to={alert.to} key={alert.key}>
                      <span>
                        <span className="bms-alert-title">{alert.title}</span>
                        <span className="bms-alert-detail">{alert.detail}</span>
                      </span>
                      <span className="bms-alert-link">Review →</span>
                    </Link>
                  ))}
                </div>
              ) : (
                <div className="bms-empty">No urgent alerts from the available data.</div>
              )}
            </section>

            <section className="bms-section" aria-labelledby="bms-activity-heading">
              <div className="bms-section-head">
                <h2 id="bms-activity-heading">Recent Business Activity</h2>
                <p>Latest orders and finance entries</p>
              </div>
              {activity.length > 0 ? (
                <div className="bms-activity-list">
                  {activity.map((row) => (
                    <Link className="bms-activity-row" to={row.to} key={row.id}>
                      <span>
                        <span className="bms-activity-title">{row.title}</span>
                        <span className="bms-activity-detail">{row.detail}</span>
                      </span>
                      <span>
                        <span className="bms-activity-amount">{row.amount}</span>
                        <span className="bms-activity-time">{row.at}</span>
                      </span>
                    </Link>
                  ))}
                </div>
              ) : (
                <div className="bms-empty">No recent activity available.</div>
              )}
            </section>
          </>
        )}
      </div>
    </AdminLayout>
  );
}
