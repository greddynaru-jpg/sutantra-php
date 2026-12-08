import { useCallback, useEffect, useState } from "react";
import { Link, useLocation, useParams } from "react-router-dom";
import AdminLayout from "../components/AdminLayout";
import IndianDateInput from "../components/IndianDateInput";
import PartnerTransactionIcon from "../components/PartnerTransactionIcon";
import {
  approvePartnerWithdrawal,
  getPartnerTransaction,
  getPartnerTransactionOptions,
  recordPartnerTransactionPayment,
  rejectPartnerWithdrawal,
} from "../services/api";
import { formatCurrency, formatDate, todayIso } from "../utils/indianFormat";
import { fieldErrorsOf, messageOf, PAYMENT_METHODS, statusClass, statusLabel, typeLabel } from "../utils/partnerTransactions";
import "../styles/partner-transactions.css";

const ORIGIN_BACK = {
  WITHDRAWALS: { label: "Back to Withdrawals", to: "/admin/partner-transactions?tab=withdrawals" },
  CONTRIBUTIONS: { label: "Back to Contributions", to: "/admin/partner-transactions?tab=contributions" },
};

const DEFAULT_BACK = { label: "Back to All Transactions", to: "/admin/partner-transactions?tab=all" };

const PAYMENT_FIELD_KEYS = {
  amount: ["amount"],
  paymentDate: ["payment_date"],
  paymentMethod: ["payment_method"],
  accountId: ["account_id"],
  transactionReference: ["transaction_reference"],
};

function emptyPayment() {
  return { amount: "", paymentDate: todayIso(), paymentMethod: "CASH", accountId: "", transactionReference: "" };
}

export default function AdminPartnerTransactionDetailPage() {
  const { id } = useParams();
  const location = useLocation();

  const [transaction, setTransaction] = useState(null);
  const [accounts, setAccounts] = useState([]);
  const [payment, setPayment] = useState(emptyPayment);
  const [paymentErrors, setPaymentErrors] = useState({});
  const [rejectReason, setRejectReason] = useState("");
  const [rejecting, setRejecting] = useState(false);
  const [showPayment, setShowPayment] = useState(location.search.includes("section=payments"));
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [errorDetail, setErrorDetail] = useState("");
  const [notice, setNotice] = useState(location.state?.notice || "");
  const back = ORIGIN_BACK[location.state?.origin] || DEFAULT_BACK;

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    setErrorDetail("");
    try {
      const response = await getPartnerTransaction(id);
      setTransaction(response?.data || null);
    } catch (e) {
      setTransaction(null);
      setError("Could not load this transaction.");
      setErrorDetail(messageOf(e, "Please go back and try again."));
    } finally {
      setLoading(false);
    }
  }, [id]);

  useEffect(() => { load(); }, [load]);
  useEffect(() => {
    getPartnerTransactionOptions().then((r) => setAccounts(r?.data?.accounts || [])).catch(() => setAccounts([]));
  }, []);

  async function approve() {
    if (!window.confirm("Approve this withdrawal for payment?")) return;
    setSaving(true);
    setError("");
    setErrorDetail("");
    try {
      await approvePartnerWithdrawal(id);
      setNotice("Withdrawal approved.");
      await load();
    } catch (e) {
      setError("Could not approve this withdrawal.");
      setErrorDetail(messageOf(e, "Please try again."));
    } finally {
      setSaving(false);
    }
  }

  async function reject() {
    const reason = rejectReason.trim();
    if (!reason) {
      setError("A rejection reason is required.");
      return;
    }
    if (!window.confirm("Reject this withdrawal?")) return;
    setRejecting(true);
    setError("");
    setErrorDetail("");
    try {
      await rejectPartnerWithdrawal(id, reason);
      setNotice("Withdrawal rejected.");
      setRejectReason("");
      await load();
    } catch (e) {
      setError("Could not reject this withdrawal.");
      setErrorDetail(messageOf(e, "Please try again."));
    } finally {
      setRejecting(false);
    }
  }

  async function recordPayment(event) {
    event.preventDefault();
    setSaving(true);
    setError("");
    setErrorDetail("");
    setPaymentErrors({});
    try {
      await recordPartnerTransactionPayment(id, {
        amount: payment.amount,
        payment_date: payment.paymentDate,
        payment_method: payment.paymentMethod,
        account_id: payment.accountId,
        transaction_reference: payment.transactionReference,
      });
      setNotice("Payment recorded.");
      setPayment(emptyPayment());
      setShowPayment(false);
      await load();
    } catch (e) {
      setError("Could not record the payment.");
      setErrorDetail(messageOf(e, "Please review the highlighted fields."));
      setPaymentErrors(fieldErrorsOf(e, PAYMENT_FIELD_KEYS));
    } finally {
      setSaving(false);
    }
  }

  return (
    <AdminLayout title="Partner Transaction Detail" activeGroup="financial">
      <div className="ptx-page">
        <section className="ptx-heading">
          <div>
            <h2 className="ptx-title">{transaction?.transactionNumber || "Transaction detail"}</h2>
            <p className="ptx-subtitle">
              {transaction ? `${typeLabel(transaction.type)} · ${transaction.partnerName || "-"}` : "Loading transaction..."}
            </p>
          </div>
          <Link to={back.to} className="ptx-btn ptx-btn-secondary">
            <PartnerTransactionIcon name="back" /> {back.label}
          </Link>
        </section>

        {notice && <div className="ptx-alert ptx-alert-success"><span>{notice}</span></div>}
        {error && (
          <div className="ptx-alert ptx-alert-error">
            <span>{error}</span>
            {errorDetail && <span className="ptx-alert-detail">{errorDetail}</span>}
          </div>
        )}

        {loading ? (
          <section className="ptx-panel"><div className="ptx-empty">Loading transaction...</div></section>
        ) : !transaction ? (
          <section className="ptx-panel"><div className="ptx-empty">Transaction not found.</div></section>
        ) : (
          <>
            <section className="ptx-panel">
              <div className="ptx-panel-head">
                <h3 className="ptx-panel-title">Transaction summary</h3>
                <span className={statusClass(transaction.status)}>{statusLabel(transaction.status)}</span>
              </div>
              <div className="ptx-detail-grid">
                <div className="ptx-detail-item">
                  <div className="ptx-detail-label">Transaction date</div>
                  <div className="ptx-detail-value">{formatDate(transaction.transactionDate)}</div>
                </div>
                <div className="ptx-detail-item">
                  <div className="ptx-detail-label">Partner</div>
                  <div className="ptx-detail-value">{transaction.partnerName || "-"}</div>
                </div>
                <div className="ptx-detail-item">
                  <div className="ptx-detail-label">Type</div>
                  <div className="ptx-detail-value">{typeLabel(transaction.type)}</div>
                </div>
                <div className="ptx-detail-item">
                  <div className="ptx-detail-label">Amount</div>
                  <div className="ptx-detail-value">{formatCurrency(transaction.amount)}</div>
                </div>
                <div className="ptx-detail-item">
                  <div className="ptx-detail-label">Paid amount</div>
                  <div className="ptx-detail-value">{formatCurrency(transaction.paidAmount)}</div>
                </div>
                <div className="ptx-detail-item">
                  <div className="ptx-detail-label">Outstanding</div>
                  <div className="ptx-detail-value">{formatCurrency(transaction.outstandingAmount)}</div>
                </div>
                {transaction.expenseNumber && (
                  <div className="ptx-detail-item">
                    <div className="ptx-detail-label">Original expense</div>
                    <div className="ptx-detail-value">{transaction.expenseNumber}</div>
                  </div>
                )}
                {transaction.approval && (
                  <div className="ptx-detail-item ptx-full" style={{ gridColumn: "1 / -1" }}>
                    <div className="ptx-detail-label">Approval</div>
                    <div className="ptx-detail-value">
                      {transaction.approval.action === "PARTNER_WITHDRAWAL_APPROVED" ? "Approved" : "Rejected"}
                      {transaction.approval.actor ? ` by ${transaction.approval.actor}` : ""}
                      {transaction.approval.reason ? ` · ${transaction.approval.reason}` : ""}
                    </div>
                  </div>
                )}
              </div>
            </section>

            {transaction.type === "WITHDRAWAL" && transaction.status === "PENDING" && (
              <section className="ptx-panel">
                <div className="ptx-panel-head"><h3 className="ptx-panel-title">Approval decision</h3></div>
                <div className="ptx-form-grid">
                  <div className="ptx-field ptx-full">
                    <label className="ptx-field-label">Rejection reason</label>
                    <input className="ptx-input" placeholder="Required when rejecting" value={rejectReason} onChange={(e) => setRejectReason(e.target.value)} />
                  </div>
                </div>
                <div className="ptx-form-footer">
                  <button type="button" className="ptx-btn ptx-btn-danger" disabled={saving || rejecting || !transaction.canApprove} onClick={reject} title={transaction.canApprove ? "" : "Only the other active partner can reject"}>
                    <PartnerTransactionIcon name="reject" /> Reject
                  </button>
                  <button type="button" className="ptx-btn ptx-btn-primary" disabled={saving || !transaction.canApprove} onClick={approve} title={transaction.canApprove ? "" : "Only the other active partner can approve"}>
                    <PartnerTransactionIcon name="approve" /> Approve
                  </button>
                </div>
              </section>
            )}

            {transaction.canRecordPayment && (
              <section className="ptx-panel">
                <div className="ptx-panel-head">
                  <div>
                    <h3 className="ptx-panel-title">Payment management</h3>
                    <p className="ptx-panel-subtitle">Outstanding: {formatCurrency(transaction.outstandingAmount)}</p>
                  </div>
                  <button type="button" className="ptx-btn ptx-btn-secondary" onClick={() => setShowPayment((v) => !v)}>
                    <PartnerTransactionIcon name="pay" /> {showPayment ? "Hide" : "Record payment"}
                  </button>
                </div>
                {showPayment && (
                  <form onSubmit={recordPayment}>
                    <div className="ptx-form-grid">
                      <div className="ptx-field">
                        <label className="ptx-field-label">Payment date</label>
                        <IndianDateInput className="ptx-input" value={payment.paymentDate} onChange={(v) => setPayment({ ...payment, paymentDate: v })} aria-label="Payment date" />
                        {paymentErrors.paymentDate && <span className="ptx-field-error">{paymentErrors.paymentDate}</span>}
                      </div>
                      <div className="ptx-field">
                        <label className="ptx-field-label">Payment amount</label>
                        <input className="ptx-input" inputMode="decimal" placeholder="0.00" value={payment.amount} onChange={(e) => setPayment({ ...payment, amount: e.target.value })} />
                        {paymentErrors.amount && <span className="ptx-field-error">{paymentErrors.amount}</span>}
                      </div>
                      <div className="ptx-field">
                        <label className="ptx-field-label">Payment method</label>
                        <select className="ptx-select" value={payment.paymentMethod} onChange={(e) => setPayment({ ...payment, paymentMethod: e.target.value })}>
                          {PAYMENT_METHODS.map((method) => <option key={method} value={method}>{method}</option>)}
                        </select>
                        {paymentErrors.paymentMethod && <span className="ptx-field-error">{paymentErrors.paymentMethod}</span>}
                      </div>
                      <div className="ptx-field">
                        <label className="ptx-field-label">Business account</label>
                        <select className="ptx-select" value={payment.accountId} onChange={(e) => setPayment({ ...payment, accountId: e.target.value })}>
                          <option value="">Select account</option>
                          {accounts.map((account) => (
                            <option key={account.id} value={account.id}>{account.name} ({account.type})</option>
                          ))}
                        </select>
                        {paymentErrors.accountId && <span className="ptx-field-error">{paymentErrors.accountId}</span>}
                      </div>
                      <div className="ptx-field ptx-full">
                        <label className="ptx-field-label">Transaction reference</label>
                        <input className="ptx-input" placeholder="Optional reference" value={payment.transactionReference} onChange={(e) => setPayment({ ...payment, transactionReference: e.target.value })} />
                        {paymentErrors.transactionReference && <span className="ptx-field-error">{paymentErrors.transactionReference}</span>}
                      </div>
                    </div>
                    <div className="ptx-form-footer">
                      <button type="submit" className="ptx-btn ptx-btn-primary" disabled={saving}>
                        {saving && <span className="ptx-spinner" />} Save payment
                      </button>
                    </div>
                  </form>
                )}
              </section>
            )}

            <section className="ptx-panel">
              <div className="ptx-panel-head"><h3 className="ptx-panel-title">Payment history</h3></div>
              <div className="ptx-table-wrap">
                <table className="ptx-table">
                  <thead>
                    <tr>
                      <th>Payment number</th>
                      <th>Date</th>
                      <th>Method</th>
                      <th>Account</th>
                      <th>Reference</th>
                      <th className="ptx-num">Amount</th>
                    </tr>
                  </thead>
                  <tbody>
                    {(transaction.payments || []).length === 0 ? (
                      <tr><td colSpan={6} className="ptx-empty">No payments recorded yet.</td></tr>
                    ) : transaction.payments.map((p) => (
                      <tr key={p.id}>
                        <td className="ptx-primary-text">{p.paymentNumber}</td>
                        <td>{formatDate(p.paymentDate)}</td>
                        <td>{p.paymentMethod}</td>
                        <td>{p.accountName || "-"}</td>
                        <td>{p.transactionReference || "-"}</td>
                        <td className="ptx-num">{formatCurrency(p.amount)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </section>
          </>
        )}
      </div>
    </AdminLayout>
  );
}
