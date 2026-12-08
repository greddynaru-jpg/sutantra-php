import { useCallback, useEffect, useRef, useState } from "react";
import { Link, Navigate, useLocation, useSearchParams } from "react-router-dom";
import AdminLayout from "../components/AdminLayout";
import IndianDateInput from "../components/IndianDateInput";
import PartnerTransactionIcon from "../components/PartnerTransactionIcon";
import {
  cancelPartnerReimbursementPayment,
  getPartnerReimbursementPayments,
  getPartnerReimbursementSummary,
  getPartnerTransactionHistory,
  getPartnerTransactions,
  getPartnerTransactionOptions,
} from "../services/api";
import { formatCurrency, formatDate } from "../utils/indianFormat";
import { messageOf, statusClass, statusLabel, typeLabel } from "../utils/partnerTransactions";
import "../styles/partner-transactions.css";

const EMPTY_SUMMARY = {
  totalContributions: "0.00",
  totalWithdrawals: "0.00",
  totalReimbursements: "0.00",
  pendingTransactions: 0,
};

const EMPTY_REIMBURSEMENT_SUMMARY = {
  totalEligibleAmount: "0.00",
  totalReimbursedAmount: "0.00",
  outstandingReimbursement: "0.00",
  totalReimbursements: "0.00",
  settledReimbursements: "0.00",
};

const EMPTY_META = { currentPage: 1, lastPage: 1, perPage: 20, total: 0 };

function emptyFilters() {
  return { type: "", partnerId: "", status: "", from: "", to: "", search: "" };
}

export default function AdminPartnerTransactionsPage({ mode = "transactions" }) {
  const [searchParams] = useSearchParams();
  const location = useLocation();
  const tab = searchParams.get("tab") || "all";
  const isReimbursementPage = mode === "reimbursements";

  const [options, setOptions] = useState({ types: [], partners: [], accounts: [], statuses: [], paymentMethods: [] });
  const [filters, setFilters] = useState(emptyFilters);
  const [draft, setDraft] = useState(emptyFilters);
  const [summary, setSummary] = useState(EMPTY_SUMMARY);
  const [rows, setRows] = useState([]);
  const [meta, setMeta] = useState(EMPTY_META);
  const [page, setPage] = useState(1);
  const [historyPartners, setHistoryPartners] = useState([]);
  const [historyLoading, setHistoryLoading] = useState(false);
  const [reimbursementPartners, setReimbursementPartners] = useState([]);
  const [reimbursementSummary, setReimbursementSummary] = useState(EMPTY_REIMBURSEMENT_SUMMARY);
  const [reimbursementRows, setReimbursementRows] = useState([]);
  const [reimbursementMeta, setReimbursementMeta] = useState(EMPTY_META);
  const [reimbursementPage, setReimbursementPage] = useState(1);
  const [reimbursementLoading, setReimbursementLoading] = useState(false);
  const [reimbursementPaymentsLoading, setReimbursementPaymentsLoading] = useState(false);
  const [cancellingId, setCancellingId] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [errorDetail, setErrorDetail] = useState("");
  const [notice, setNotice] = useState(location.state?.notice || "");
  const historySearchTimerRef = useRef(null);
  const historyRequestRef = useRef(0);
  const isHistory = !isReimbursementPage && tab === "history";
  const isWithdrawals = !isReimbursementPage && tab === "withdrawals";
  const isContributions = !isReimbursementPage && tab === "contributions";
  const detailLinkState = isWithdrawals
    ? { origin: "WITHDRAWALS" }
    : isContributions
      ? { origin: "CONTRIBUTIONS" }
      : undefined;

  const loadOptions = useCallback(async () => {
    try {
      const response = await getPartnerTransactionOptions();
      setOptions(response?.data || {});
    } catch {
      setOptions({ types: [], partners: [], accounts: [], statuses: [], paymentMethods: [] });
    }
  }, []);

  const loadTransactions = useCallback(async () => {
    if (isReimbursementPage || tab === "history" || tab === "reimbursements") return;
    setLoading(true);
    setError("");
    setErrorDetail("");
    try {
      const params = {
        page,
        type: tab === "all" ? filters.type : (tab === "contributions" ? "CONTRIBUTION" : tab === "withdrawals" ? "WITHDRAWAL" : "REIMBURSEMENT"),
        partner_id: filters.partnerId,
        status: filters.status,
        from: filters.from,
        to: filters.to,
        search: filters.search,
      };
      const response = await getPartnerTransactions(params);
      setRows(response?.data?.transactions || []);
      setSummary(response?.data?.summary || EMPTY_SUMMARY);
      setMeta(response?.meta || { currentPage: 1, lastPage: 1, perPage: 20, total: 0 });
    } catch (e) {
      setRows([]);
      setError("Could not load partner transactions.");
      setErrorDetail(messageOf(e, "Please try again."));
    } finally {
      setLoading(false);
    }
  }, [isReimbursementPage, tab, filters, page]);

  const loadHistory = useCallback(async () => {
    if (isReimbursementPage || tab !== "history") return;
    const requestId = ++historyRequestRef.current;
    setHistoryLoading(true);
    setError("");
    setErrorDetail("");
    try {
      const response = await getPartnerTransactionHistory({
        page,
        type: filters.type,
        partner_id: filters.partnerId,
        status: filters.status,
        from: filters.from,
        to: filters.to,
        search: filters.search,
      });
      if (requestId !== historyRequestRef.current) return;
      setHistoryPartners(response?.data?.partners || []);
      setRows(response?.data?.transactions || []);
      setSummary(response?.data?.summary || EMPTY_SUMMARY);
      setMeta(response?.meta || { currentPage: 1, lastPage: 1, perPage: 20, total: 0 });
    } catch (e) {
      if (requestId !== historyRequestRef.current) return;
      setHistoryPartners([]);
      setRows([]);
      setError("Could not load partner-wise history.");
      setErrorDetail(messageOf(e, "Please try again."));
    } finally {
      if (requestId === historyRequestRef.current) setHistoryLoading(false);
    }
  }, [isReimbursementPage, tab, filters, page]);

  const loadReimbursementSummary = useCallback(async () => {
    if (!isReimbursementPage) return;
    setReimbursementLoading(true);
    setError("");
    setErrorDetail("");
    try {
      const response = await getPartnerReimbursementSummary();
      setReimbursementPartners(response?.data?.partners || []);
      setReimbursementSummary(response?.data?.summary || EMPTY_REIMBURSEMENT_SUMMARY);
    } catch (e) {
      setReimbursementPartners([]);
      setReimbursementSummary(EMPTY_REIMBURSEMENT_SUMMARY);
      setError("Could not load the reimbursement summary.");
      setErrorDetail(messageOf(e, "Please try again."));
    } finally {
      setReimbursementLoading(false);
    }
  }, [isReimbursementPage]);

  const loadReimbursementPayments = useCallback(async () => {
    if (!isReimbursementPage) return;
    setReimbursementPaymentsLoading(true);
    setError("");
    setErrorDetail("");
    try {
      const response = await getPartnerReimbursementPayments({
        page: reimbursementPage,
        partner_id: filters.partnerId,
        from: filters.from,
        to: filters.to,
        payment_number: filters.search,
      });
      setReimbursementRows(response?.data || []);
      setReimbursementMeta(response?.meta || EMPTY_META);
    } catch (e) {
      setReimbursementRows([]);
      setReimbursementMeta(EMPTY_META);
      setError("Could not load reimbursement payments.");
      setErrorDetail(messageOf(e, "Please try again."));
    } finally {
      setReimbursementPaymentsLoading(false);
    }
  }, [isReimbursementPage, filters, reimbursementPage]);

  useEffect(() => { loadOptions(); }, [loadOptions]);

  // Partner-wise History only: auto-apply text search with debounce.
  useEffect(() => {
    if (!isHistory) return undefined;
    if (historySearchTimerRef.current) window.clearTimeout(historySearchTimerRef.current);
    if (draft.search === filters.search) return undefined;
    historySearchTimerRef.current = window.setTimeout(() => {
      setFilters((prev) => (prev.search === draft.search ? prev : { ...prev, search: draft.search }));
      setPage(1);
    }, 350);
    return () => {
      if (historySearchTimerRef.current) window.clearTimeout(historySearchTimerRef.current);
    };
  }, [isHistory, draft.search, filters.search]);

  // Discard any in-flight history response once the user leaves that tab so it
  // cannot overwrite the shared transaction list.
  useEffect(() => {
    if (!isHistory) historyRequestRef.current += 1;
  }, [isHistory]);

  useEffect(() => { setPage(1); setReimbursementPage(1); }, [isReimbursementPage, tab, filters]);
  useEffect(() => { loadTransactions(); }, [loadTransactions]);
  useEffect(() => { loadHistory(); }, [loadHistory]);
  useEffect(() => { loadReimbursementSummary(); }, [loadReimbursementSummary]);
  useEffect(() => { loadReimbursementPayments(); }, [loadReimbursementPayments]);

  useEffect(() => {
    if (!isReimbursementPage) return undefined;
    // Refresh summary and history when the user returns to this page.
    const refresh = () => {
      loadReimbursementSummary();
      loadReimbursementPayments();
    };
    window.addEventListener("focus", refresh);
    return () => window.removeEventListener("focus", refresh);
  }, [isReimbursementPage, loadReimbursementSummary, loadReimbursementPayments]);

  async function cancelReimbursementPayment(row) {
    if (!window.confirm(`Cancel reimbursement payment ${row.paymentNumber}?`)) return;
    const reason = window.prompt("Enter the cancellation reason:");
    if (reason === null) return;
    if (!reason.trim()) {
      setError("A cancellation reason is required.");
      setErrorDetail("");
      return;
    }

    setCancellingId(row.id);
    setError("");
    setErrorDetail("");
    try {
      await cancelPartnerReimbursementPayment(row.id, reason.trim());
      setNotice(`Reimbursement payment ${row.paymentNumber} cancelled.`);
      await Promise.all([loadReimbursementSummary(), loadReimbursementPayments()]);
    } catch (e) {
      setError("Could not cancel this reimbursement payment.");
      setErrorDetail(messageOf(e, "Please try again."));
    } finally {
      setCancellingId(null);
    }
  }

  // Preserve old bookmarks: Reimbursements is now a dedicated page, not a tab.
  if (!isReimbursementPage && tab === "reimbursements") {
    return <Navigate to="/admin/partner-transactions/reimbursements" replace />;
  }

  function applyFilters(event) {
    event.preventDefault();
    setFilters({ ...draft });
    setPage(1);
    setReimbursementPage(1);
  }

  function clearFilters() {
    setDraft(emptyFilters());
    setFilters(emptyFilters());
    setPage(1);
    setReimbursementPage(1);
  }

  function updateDraft(patch, immediate = false) {
    const next = { ...draft, ...patch };
    setDraft(next);
    // Only Partner-wise History auto-applies; other tabs keep the existing Apply flow.
    if (isHistory && immediate) {
      setFilters(next);
      setPage(1);
    }
  }

  const hasHistoryFilterInput = Boolean(
    draft.type || draft.partnerId || draft.status || draft.from || draft.to || draft.search
  );

  const pageTitle = isReimbursementPage ? "Reimbursements" : isHistory ? "Partner-wise History" : isWithdrawals ? "Withdrawals" : isContributions ? "Contributions" : "Partner Transactions";
  const pageSubtitle = isReimbursementPage
    ? "Partner-wise original partner-paid expenses, settled reimbursements and outstanding balances."
    : "Contributions, withdrawals and reimbursements for business partners.";

  return (
    <AdminLayout title={pageTitle} activeGroup="financial">
      <div className="ptx-page">
        {!isHistory && (
          <section className={`ptx-heading ${isWithdrawals ? "ptx-heading-withdrawals" : isContributions ? "ptx-heading-contributions" : ""}`}>
            {!isWithdrawals && !isContributions && (
              <div>
                <h2 className="ptx-title">{pageTitle}</h2>
                <p className="ptx-subtitle">{pageSubtitle}</p>
              </div>
            )}
            <div className="ptx-actions">
              {isReimbursementPage ? (
                <Link to="/admin/partner-transactions/new?type=REIMBURSEMENT" className="ptx-btn ptx-btn-primary">
                  <PartnerTransactionIcon name="plus" /> Record Reimbursement
                </Link>
              ) : isWithdrawals ? (
                <Link
                  to="/admin/partner-transactions/new?type=WITHDRAWAL"
                  state={{ origin: "WITHDRAWALS" }}
                  className="ptx-btn ptx-btn-primary"
                >
                  <PartnerTransactionIcon name="plus" /> Record Withdrawal
                </Link>
              ) : isContributions ? (
                <Link
                  to="/admin/partner-transactions/new?type=CONTRIBUTION"
                  state={{ origin: "CONTRIBUTIONS" }}
                  className="ptx-btn ptx-btn-primary"
                >
                  <PartnerTransactionIcon name="plus" /> Record Contribution
                </Link>
              ) : (
                <>
                  <Link to="/admin/partner-transactions/new?type=CONTRIBUTION" className="ptx-btn ptx-btn-primary">
                    <PartnerTransactionIcon name="plus" /> Record Contribution
                  </Link>
                  <Link to="/admin/partner-transactions/new?type=WITHDRAWAL" className="ptx-btn ptx-btn-secondary">
                    <PartnerTransactionIcon name="plus" /> Record Withdrawal
                  </Link>
                  <Link to="/admin/partner-transactions/new?type=REIMBURSEMENT" className="ptx-btn ptx-btn-secondary">
                    <PartnerTransactionIcon name="plus" /> Record Reimbursement
                  </Link>
                </>
              )}
            </div>
          </section>
        )}

        {notice && <div className="ptx-alert ptx-alert-success"><span>{notice}</span></div>}
        {error && (
          <div className="ptx-alert ptx-alert-error">
            <span>{error}</span>
            {errorDetail && <span className="ptx-alert-detail">{errorDetail}</span>}
          </div>
        )}

        {!isReimbursementPage && !isHistory && !isWithdrawals && !isContributions && (
          <div className="ptx-summary-grid">
            <div className="ptx-summary-card">
              <span className="ptx-summary-accent ptx-accent-contribution" />
              <p className="ptx-summary-label">Total Contributions</p>
              <p className="ptx-summary-value">{formatCurrency(summary.totalContributions)}</p>
            </div>
            <div className="ptx-summary-card">
              <span className="ptx-summary-accent ptx-accent-withdrawal" />
              <p className="ptx-summary-label">Total Withdrawals</p>
              <p className="ptx-summary-value">{formatCurrency(summary.totalWithdrawals)}</p>
            </div>
            <div className="ptx-summary-card">
              <span className="ptx-summary-accent ptx-accent-reimbursement" />
              <p className="ptx-summary-label">Total Reimbursements</p>
              <p className="ptx-summary-value">{formatCurrency(summary.totalReimbursements)}</p>
            </div>
            <div className="ptx-summary-card">
              <span className="ptx-summary-accent ptx-accent-pending" />
              <p className="ptx-summary-label">Pending Transactions</p>
              <p className="ptx-summary-value">{summary.pendingTransactions}</p>
            </div>
          </div>
        )}

        {isReimbursementPage && (
          <section className="ptx-reimbursement-summary">
            <div className="ptx-panel-head">
              <div>
                <h3 className="ptx-panel-title">Partner-wise Reimbursement Summary</h3>
                <p className="ptx-panel-subtitle">
                  Valid partner-paid expense payments, reimbursement payments and the remaining balance for each partner.
                </p>
              </div>
              <span className="ptx-secondary-text">
                Outstanding total: {formatCurrency(reimbursementSummary.outstandingReimbursement)}
              </span>
            </div>
            {reimbursementLoading ? (
              <div className="ptx-empty">Loading reimbursement summary...</div>
            ) : reimbursementPartners.length === 0 ? (
              <div className="ptx-empty">No active partners found.</div>
            ) : (
              <div className="ptx-reimbursement-summary-grid">
                {reimbursementPartners.map((partner) => (
                  <article className="ptx-reimbursement-card" key={partner.id}>
                    <div className="ptx-reimbursement-card-head">
                      <div>
                        <h4 className="ptx-reimbursement-name">{partner.name || "-"}</h4>
                        <p className="ptx-secondary-text">{partner.phone || "Partner"}</p>
                      </div>
                      <span className="ptx-reimbursement-outstanding">
                        {formatCurrency(partner.outstandingReimbursement)}
                      </span>
                    </div>
                    <dl className="ptx-reimbursement-metrics">
                      <div>
                        <dt>Total Eligible Amount</dt>
                        <dd>{formatCurrency(partner.totalEligibleAmount)}</dd>
                      </div>
                      <div>
                        <dt>Total Reimbursed Amount</dt>
                        <dd>{formatCurrency(partner.totalReimbursedAmount)}</dd>
                      </div>
                      <div>
                        <dt>Outstanding Reimbursement</dt>
                        <dd>{formatCurrency(partner.outstandingReimbursement)}</dd>
                      </div>
                    </dl>
                  </article>
                ))}
              </div>
            )}
          </section>
        )}

        <form className={`ptx-filters ptx-filters-top ${isHistory ? "ptx-filters-history" : ""} ${isWithdrawals ? "ptx-filters-withdrawals" : ""} ${isContributions ? "ptx-filters-contributions" : ""}`} onSubmit={isHistory ? (e) => e.preventDefault() : applyFilters}>
          {!isReimbursementPage && (
            <div className="ptx-field">
              <label className="ptx-field-label">Type</label>
              <select className="ptx-select" value={draft.type} onChange={(e) => updateDraft({ type: e.target.value }, isHistory)}>
                <option value="">All types</option>
                <option value="CONTRIBUTION">Contribution</option>
                <option value="WITHDRAWAL">Withdrawal</option>
                <option value="REIMBURSEMENT">Reimbursement</option>
              </select>
            </div>
          )}
          <div className="ptx-field">
            <label className="ptx-field-label">Partner</label>
            <select className="ptx-select" value={draft.partnerId} onChange={(e) => updateDraft({ partnerId: e.target.value }, isHistory)}>
              <option value="">All partners</option>
              {(options.partners || []).map((p) => (
                <option key={p.id} value={p.id}>{p.name}</option>
              ))}
            </select>
          </div>
          {!isReimbursementPage && (
            <div className="ptx-field">
              <label className="ptx-field-label">Status</label>
              <select className="ptx-select" value={draft.status} onChange={(e) => updateDraft({ status: e.target.value }, isHistory)}>
                <option value="">All statuses</option>
                {(options.statuses || []).map((s) => (
                  <option key={s} value={s}>{statusLabel(s)}</option>
                ))}
              </select>
            </div>
          )}
          <div className="ptx-field">
            <label className="ptx-field-label">{isReimbursementPage ? "Reimbursement date from" : "From"}</label>
            {isHistory ? (
              <div className="ptx-date-field">
                <IndianDateInput className="ptx-input" value={draft.from} onChange={(v) => updateDraft({ from: v }, true)} aria-label="From date" />
                {draft.from ? (
                  <button type="button" className="ptx-date-clear" aria-label="Clear from date" onClick={() => updateDraft({ from: "" }, true)}>×</button>
                ) : null}
              </div>
            ) : (
              <IndianDateInput className="ptx-input" value={draft.from} onChange={(v) => updateDraft({ from: v }, false)} aria-label="From date" />
            )}
          </div>
          <div className="ptx-field">
            <label className="ptx-field-label">{isReimbursementPage ? "Reimbursement date to" : "To"}</label>
            {isHistory ? (
              <div className="ptx-date-field">
                <IndianDateInput className="ptx-input" value={draft.to} onChange={(v) => updateDraft({ to: v }, true)} min={draft.from || undefined} aria-label="To date" />
                {draft.to ? (
                  <button type="button" className="ptx-date-clear" aria-label="Clear to date" onClick={() => updateDraft({ to: "" }, true)}>×</button>
                ) : null}
              </div>
            ) : (
              <IndianDateInput className="ptx-input" value={draft.to} onChange={(v) => updateDraft({ to: v }, false)} min={draft.from || undefined} aria-label="To date" />
            )}
          </div>
          <div className="ptx-field ptx-search-field">
            <label className="ptx-field-label">{isReimbursementPage ? "Reimbursement payment number" : "Search"}</label>
            <input
              className="ptx-input"
              placeholder={isReimbursementPage ? "PTP-..." : "Transaction number or description"}
              value={draft.search}
              onChange={(e) => updateDraft({ search: e.target.value }, false)}
            />
          </div>
          <div className={`ptx-filter-actions ${isHistory ? "ptx-filter-actions-auto" : ""}`}>
            {isHistory && historyLoading ? <span className="ptx-secondary-text" role="status" aria-live="polite">Updating…</span> : null}
            {!isHistory && <button type="submit" className="ptx-btn ptx-btn-secondary">Apply</button>}
            <button
              type="button"
              className="ptx-btn ptx-btn-secondary"
              onClick={clearFilters}
              disabled={isHistory && !hasHistoryFilterInput && page === 1}
            >
              {isReimbursementPage ? "Clear Filters" : "Clear"}
            </button>
          </div>
        </form>

        {isReimbursementPage && (
          <section className="ptx-panel">
            <div className="ptx-panel-head">
              <div>
                <h3 className="ptx-panel-title">Reimbursement Payments</h3>
                <p className="ptx-panel-subtitle">
                  {reimbursementMeta.total} payment record{reimbursementMeta.total === 1 ? "" : "s"} for the selected filters.
                </p>
              </div>
            </div>
            <div className="ptx-table-wrap">
              <table className="ptx-table">
                <thead>
                  <tr>
                    <th>Payment Number</th>
                    <th>Partner</th>
                    <th>Payment Date</th>
                    <th className="ptx-num">Reimbursement Amount</th>
                    <th>Payment Method</th>
                    <th>Business Account</th>
                    <th>Transaction Reference</th>
                    <th>Status</th>
                    <th>Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {reimbursementPaymentsLoading ? (
                    <tr><td colSpan={9} className="ptx-empty">Loading reimbursement payments...</td></tr>
                  ) : reimbursementRows.length === 0 ? (
                    <tr><td colSpan={9} className="ptx-empty">No reimbursement payments found for the selected filters.</td></tr>
                  ) : reimbursementRows.map((row) => (
                    <tr key={row.id}>
                      <td className="ptx-primary-text">{row.paymentNumber}</td>
                      <td>{row.partnerName || "-"}</td>
                      <td>{formatDate(row.paymentDate)}</td>
                      <td className="ptx-num">{formatCurrency(row.amount)}</td>
                      <td>{row.paymentMethod || "-"}</td>
                      <td>{row.accountName || "-"}</td>
                      <td>{row.transactionReference || "-"}</td>
                      <td><span className={statusClass(row.status)}>{statusLabel(row.status)}</span></td>
                      <td>
                        {row.status === "CANCELLED" ? (
                          <span className="ptx-secondary-text">Cancelled</span>
                        ) : (
                          <button
                            type="button"
                            className="ptx-icon-btn ptx-icon-btn-danger"
                            title={row.canCancel ? "Cancel reimbursement payment" : "This payment cannot be cancelled"}
                            disabled={!row.canCancel || cancellingId === row.id}
                            onClick={() => cancelReimbursementPayment(row)}
                          >
                            <PartnerTransactionIcon name="cancel" />
                          </button>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="ptx-pagination">
              <span>Page {reimbursementMeta.currentPage} of {reimbursementMeta.lastPage}</span>
              <div className="ptx-pagination-controls">
                <button type="button" className="ptx-btn ptx-btn-secondary ptx-btn-sm" disabled={reimbursementMeta.currentPage <= 1 || reimbursementPaymentsLoading} onClick={() => setReimbursementPage((p) => p - 1)}>Previous</button>
                <button type="button" className="ptx-btn ptx-btn-secondary ptx-btn-sm" disabled={reimbursementMeta.currentPage >= reimbursementMeta.lastPage || reimbursementPaymentsLoading} onClick={() => setReimbursementPage((p) => p + 1)}>Next</button>
              </div>
            </div>
          </section>
        )}

        {tab !== "history" && !isReimbursementPage && (
          <section className="ptx-panel">
            <div className={`ptx-panel-head ${isWithdrawals ? "ptx-panel-head-withdrawals" : isContributions ? "ptx-panel-head-contributions" : ""}`}>
              {isWithdrawals || isContributions ? (
                <>
                  <h3 className="ptx-panel-title">Transactions</h3>
                  <p className="ptx-panel-subtitle">{meta.total} record{meta.total === 1 ? "" : "s"}</p>
                </>
              ) : (
                <div>
                  <h3 className="ptx-panel-title">Transactions</h3>
                  <p className="ptx-panel-subtitle">{meta.total} record{meta.total === 1 ? "" : "s"}</p>
                </div>
              )}
            </div>
            <div className="ptx-table-wrap">
              <table className="ptx-table">
                <thead>
                  <tr>
                    <th>Transaction</th>
                    <th>Date</th>
                    <th>Partner</th>
                    <th>Type</th>
                    <th className="ptx-num">Amount</th>
                    <th className="ptx-num">Paid</th>
                    <th className="ptx-num">Outstanding</th>
                    <th>Status</th>
                    <th>Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {loading ? (
                    <tr><td colSpan={9} className="ptx-empty">Loading transactions...</td></tr>
                  ) : rows.length === 0 ? (
                    <tr><td colSpan={9} className="ptx-empty">No partner transactions found.</td></tr>
                  ) : rows.map((row) => (
                    <tr key={row.id}>
                      <td>
                        <div className="ptx-primary-text">{row.transactionNumber}</div>
                        {row.description && <div className="ptx-secondary-text">{row.description}</div>}
                      </td>
                      <td>{formatDate(row.transactionDate)}</td>
                      <td>{row.partnerName || "-"}</td>
                      <td>
                        <span className="ptx-type">
                          <span className={`ptx-type-dot ptx-type-${String(row.type || "").toLowerCase()}`} />
                          {typeLabel(row.type)}
                        </span>
                      </td>
                      <td className="ptx-num">{formatCurrency(row.amount)}</td>
                      <td className="ptx-num">{formatCurrency(row.paidAmount)}</td>
                      <td className="ptx-num">{formatCurrency(row.outstandingAmount)}</td>
                      <td><span className={statusClass(row.status)}>{statusLabel(row.status)}</span></td>
                      <td>
                        <div style={{ display: "flex", gap: 6 }}>
                          <Link className="ptx-icon-btn" to={`/admin/partner-transactions/${row.id}`} state={detailLinkState} title="View details">
                            <PartnerTransactionIcon name="view" />
                          </Link>
                          <Link className="ptx-icon-btn" to={`/admin/partner-transactions/${row.id}?section=payments`} state={detailLinkState} title="Payment history">
                            <PartnerTransactionIcon name="history" />
                          </Link>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="ptx-pagination">
              <span>Page {meta.currentPage} of {meta.lastPage}</span>
              <div className="ptx-pagination-controls">
                <button type="button" className="ptx-btn ptx-btn-secondary ptx-btn-sm" disabled={meta.currentPage <= 1 || loading} onClick={() => setPage((p) => p - 1)}>Previous</button>
                <button type="button" className="ptx-btn ptx-btn-secondary ptx-btn-sm" disabled={meta.currentPage >= meta.lastPage || loading} onClick={() => setPage((p) => p + 1)}>Next</button>
              </div>
            </div>
          </section>
        )}

        {tab === "history" && !isReimbursementPage && (
          <section className="ptx-panel ptx-panel-history">
            <div className="ptx-panel-head ptx-panel-head-compact ptx-panel-head-inline">
              <h3 className="ptx-panel-title">Partner totals</h3>
              <p className="ptx-panel-subtitle">{historyPartners.length} partner{historyPartners.length === 1 ? "" : "s"}</p>
            </div>

            <div className="ptx-table-wrap">
              <table className="ptx-table ptx-table-partner-totals">
                <colgroup>
                  <col className="ptx-col-partner-name" />
                  <col className="ptx-col-money" />
                  <col className="ptx-col-money" />
                  <col className="ptx-col-money" />
                  <col className="ptx-col-money" />
                  <col className="ptx-col-money" />
                  <col className="ptx-col-money" />
                </colgroup>
                <thead>
                  <tr>
                    <th>Partner</th>
                    <th className="ptx-num">Contributions</th>
                    <th className="ptx-num">Withdrawals</th>
                    <th className="ptx-num">Reimbursements</th>
                    <th className="ptx-num">Received</th>
                    <th className="ptx-num">Paid</th>
                    <th className="ptx-num">Outstanding</th>
                  </tr>
                </thead>
                <tbody>
                  {historyLoading && historyPartners.length === 0 ? (
                    <tr><td colSpan={7} className="ptx-empty">Loading partner history...</td></tr>
                  ) : historyPartners.length === 0 ? (
                    <tr><td colSpan={7} className="ptx-empty">No partners found.</td></tr>
                  ) : historyPartners.map((p) => (
                    <tr key={p.id}>
                      <td className="ptx-primary-text">{p.name}</td>
                      <td className="ptx-num">{formatCurrency(p.totals?.contribution)}</td>
                      <td className="ptx-num">{formatCurrency(p.totals?.withdrawal)}</td>
                      <td className="ptx-num">{formatCurrency(p.totals?.reimbursement)}</td>
                      <td className="ptx-num">{formatCurrency(p.totals?.received)}</td>
                      <td className="ptx-num">{formatCurrency(p.totals?.paid)}</td>
                      <td className="ptx-num">{formatCurrency(p.totals?.outstanding)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div className="ptx-panel-head ptx-panel-head-compact ptx-panel-head-inline ptx-history-subhead">
              <h3 className="ptx-panel-title">Transactions</h3>
              <p className="ptx-panel-subtitle">{meta.total} record{meta.total === 1 ? "" : "s"}</p>
            </div>
            <div className="ptx-table-wrap">
              <table className="ptx-table">
                <thead>
                  <tr>
                    <th>Transaction</th><th>Date</th><th>Type</th>
                    <th className="ptx-num">Amount</th><th className="ptx-num">Paid</th><th className="ptx-num">Outstanding</th>
                    <th>Status</th>
                  </tr>
                </thead>
                <tbody>
                  {historyLoading && rows.length === 0 ? (
                    <tr><td colSpan={7} className="ptx-empty">Loading transactions...</td></tr>
                  ) : rows.length === 0 ? (
                    <tr><td colSpan={7} className="ptx-empty">No transactions for the selected filters.</td></tr>
                  ) : rows.map((row) => (
                    <tr key={row.id}>
                      <td className="ptx-primary-text">{row.transactionNumber}</td>
                      <td>{formatDate(row.transactionDate)}</td>
                      <td>{typeLabel(row.type)}</td>
                      <td className="ptx-num">{formatCurrency(row.amount)}</td>
                      <td className="ptx-num">{formatCurrency(row.paidAmount)}</td>
                      <td className="ptx-num">{formatCurrency(row.outstandingAmount)}</td>
                      <td><span className={statusClass(row.status)}>{statusLabel(row.status)}</span></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="ptx-pagination">
              <span>Page {meta.currentPage} of {meta.lastPage}</span>
              <div className="ptx-pagination-controls">
                <button type="button" className="ptx-btn ptx-btn-secondary ptx-btn-sm" disabled={meta.currentPage <= 1 || historyLoading} onClick={() => setPage((p) => p - 1)}>Previous</button>
                <button type="button" className="ptx-btn ptx-btn-secondary ptx-btn-sm" disabled={meta.currentPage >= meta.lastPage || historyLoading} onClick={() => setPage((p) => p + 1)}>Next</button>
              </div>
            </div>
          </section>
        )}
      </div>
    </AdminLayout>
  );
}
