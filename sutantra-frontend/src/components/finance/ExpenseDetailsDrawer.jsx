import { useEffect } from "react";
import ExpenseActions, { EXPENSE_ACTION_STYLES } from "./ExpenseActions";
import { mediaUrl } from "../../services/api";
import { formatCurrency, formatDate } from "../../utils/indianFormat";

/**
 * Comprehensive details view for one partner expense.
 * Scoped `expd-*` classes keep this isolation to Partner Expenses only.
 */
export const EXPENSE_DETAILS_STYLES = `
.expd-overlay { position:fixed; inset:0; z-index:1000; display:flex; justify-content:flex-end; background:rgba(15,23,42,.45); }
.expd-panel { width:min(100%,520px); height:100%; overflow-y:auto; background:#fff; box-shadow:-12px 0 32px rgba(15,23,42,.18); display:flex; flex-direction:column; box-sizing:border-box; }
.expd-head { position:sticky; top:0; z-index:1; display:flex; align-items:center; justify-content:space-between; gap:12px; padding:14px 18px; background:#fff; border-bottom:1px solid #e6eaf1; }
.expd-title { margin:0; font-size:17px; line-height:1.25; font-weight:800; color:#182230; }
.expd-sub { margin:3px 0 0; font-size:12px; color:#667085; }
.expd-close { width:44px; height:44px; flex:0 0 44px; display:grid; place-items:center; border:1px solid #e6eaf1; border-radius:12px; background:#fff; color:#475467; cursor:pointer; font-size:22px; line-height:1; }
.expd-close:hover { background:#f5f7fb; }
.expd-close:focus-visible, .expd-link:focus-visible { outline:2px solid #3b5bdb; outline-offset:2px; }
.expd-body { padding:18px; overflow-wrap:anywhere; }
.expd-section { margin-top:22px; }
.expd-section:first-child { margin-top:0; }
.expd-section h3 { margin:0 0 8px; font-size:12px; letter-spacing:.06em; text-transform:uppercase; color:#667085; }
.expd-row { display:grid; grid-template-columns:minmax(92px,38%) 1fr; gap:12px; padding:10px 0; border-bottom:1px solid #f0f2f6; font-size:14px; }
.expd-row span:first-child { color:#667085; }
.expd-row span:last-child { color:#182230; font-weight:600; }
.expd-amount { font-size:22px; font-weight:800; color:#182230; }
.expd-badge { display:inline-block; padding:5px 10px; border-radius:999px; background:#eef2ff; color:#3b5bdb; font-size:12px; font-weight:800; }
.expd-test { display:inline-block; padding:5px 10px; border-radius:8px; background:#fff7e6; color:#b54708; font-size:11px; font-weight:800; text-transform:uppercase; }
.expd-note { margin:8px 0 0; color:#667085; font-size:13px; line-height:1.5; }
.expd-link { display:inline-flex; align-items:center; min-height:44px; padding:10px 14px; border:1px solid #c7d2fe; border-radius:12px; background:#eef2ff; color:#3b5bdb; font-weight:700; text-decoration:none; }
.expd-empty { color:#98a2b3; font-size:14px; }
.expd-foot { margin-top:24px; padding-top:16px; border-top:1px solid #e6eaf1; }
.expd-foot-label { margin:0 0 10px; font-size:12px; font-weight:700; color:#667085; }
@media (max-width:520px) {
  .expd-overlay { align-items:flex-end; }
  .expd-panel { width:100%; height:auto; max-height:92vh; border-radius:18px 18px 0 0; }
  .expd-row { grid-template-columns:minmax(88px,40%) 1fr; font-size:13px; }
}
`;

function Row({ label, children }) {
  return (
    <div className="expd-row">
      <span>{label}</span>
      <span>{children || "—"}</span>
    </div>
  );
}

export default function ExpenseDetailsDrawer({
  expense,
  onClose,
  busy,
  onApprove,
  onReject,
  onSettle,
  onReverse,
  onCancel,
  canManageSettlements = false
}) {
  useEffect(() => {
    if (!expense) return undefined;
    const onKeyDown = (event) => {
      if (event.key === "Escape") onClose();
    };
    window.addEventListener("keydown", onKeyDown);
    return () => window.removeEventListener("keydown", onKeyDown);
  }, [expense, onClose]);

  if (!expense) return null;

  const activeSettlements = (expense.settlements || []).filter((settlement) => !settlement.reversedAt);

  return (
    <div className="expd-overlay" role="presentation" onMouseDown={(event) => {
      if (event.target === event.currentTarget) onClose();
    }}>
      <style>{EXPENSE_ACTION_STYLES}</style>
      <style>{EXPENSE_DETAILS_STYLES}</style>
      <aside className="expd-panel" role="dialog" aria-modal="true" aria-label="Partner expense details">
        <div className="expd-head">
          <div>
            <h2 className="expd-title">Expense #{expense.id}</h2>
            <p className="expd-sub">{expense.partnerName || "Partner"} · {formatDate(expense.expenseDate)}</p>
            {expense.isTest && <span className="expd-test">Test mode · self-approved</span>}
          </div>
          <button className="expd-close" type="button" aria-label="Close expense details" onClick={onClose}>×</button>
        </div>

        <div className="expd-body">
          <section className="expd-section">
            <h3>Expense</h3>
            <div className="expd-amount">{formatCurrency(expense.amount)}</div>
            <Row label="Expense ID">#{expense.id}</Row>
            <Row label="Description">{expense.description}</Row>
            <Row label="Category">{expense.expenseCategory ? expense.expenseCategory.replace(/_/g, " ") : "—"}</Row>
            <Row label="Expense date">{formatDate(expense.expenseDate)}</Row>
            <Row label="Submitted by">{expense.partnerName}</Row>
            <Row label="Reference">{expense.reference}</Row>
            <Row label="Vendor">{expense.vendorName}</Row>
            <Row label="Payment mode">{expense.paymentMode}</Row>
            <Row label="Paid by">{String(expense.fundedBy || "PARTNER").replace(/_/g, " ")}</Row>
            {expense.fundedBy !== "PARTNER" && <Row label="Business account">{expense.accountName}</Row>}
            <Row label="Notes">{expense.notes}</Row>
            <Row label="Submitted at">
              {expense.submittedAt ? new Date(expense.submittedAt).toLocaleString() : "—"}
            </Row>
          </section>

          <section className="expd-section">
            <h3>Approval</h3>
            <span className="expd-badge">{String(expense.status || "").replace(/_/g, " ")}</span>
            <Row label="Response">{expense.approvalResponse}</Row>
            <Row label="Approver">{expense.approverName}</Row>
            <Row label="Approval mode">
              {expense.approvalMode ? String(expense.approvalMode).replace(/_/g, " ") : "—"}
            </Row>
            <Row label="Expected approver">{expense.expectedApproverName}</Row>
            <Row label="Responded at">
              {expense.approvalRespondedAt ? new Date(expense.approvalRespondedAt).toLocaleString() : "—"}
            </Row>
            <Row label="Approved at">
              {expense.approvedAt ? new Date(expense.approvedAt).toLocaleString() : "—"}
            </Row>
            <Row label="Rejected at">
              {expense.rejectedAt ? new Date(expense.rejectedAt).toLocaleString() : "—"}
            </Row>
            <Row label="Comment">{expense.approvalComment || expense.rejectionReason}</Row>
            <Row label="Cancelled by">{expense.cancelledByName}</Row>
            <Row label="Cancelled at">
              {expense.cancelledAt ? new Date(expense.cancelledAt).toLocaleString() : "—"}
            </Row>
          </section>

          <section className="expd-section">
            <h3>Supporting bill</h3>
            {expense.billAttachmentPath ? (
              <a
                className="expd-link"
                href={mediaUrl(expense.billAttachmentPath)}
                target="_blank"
                rel="noreferrer"
              >
                View attachment
              </a>
            ) : (
              <p className="expd-empty">No attachment was added.</p>
            )}
          </section>

          <section className="expd-section">
            <h3>Settlement</h3>
            <Row label="Settled">{formatCurrency(expense.settledAmount)}</Row>
            <Row label="Outstanding">{formatCurrency(expense.outstandingAmount)}</Row>
            {activeSettlements.length === 0 ? (
              <p className="expd-empty">No settlements recorded.</p>
            ) : activeSettlements.map((settlement) => (
              <Row key={settlement.id} label={`${settlement.paymentNumber || "—"} · ${formatDate(settlement.settlementDate)} · ${settlement.accountName || "Account"}`}>
                {formatCurrency(settlement.amount)}
              </Row>
            ))}
          </section>

          <section className="expd-section">
            <h3>Accounting posting</h3>
            <Row label="Posting status">{String(expense.postingStatus || "PENDING").replace(/_/g, " ")}</Row>
            <Row label="Posted at">
              {expense.postedAt ? new Date(expense.postedAt).toLocaleString() : "—"}
            </Row>
            <Row label="Posting error">{expense.postingError}</Row>
            {(expense.journalTransactions || []).length === 0 ? (
              <p className="expd-empty">No ledger entry is linked to this expense.</p>
            ) : expense.journalTransactions.map((entry) => (
              <Row key={entry.id} label={`${entry.role} · ${entry.transactionNumber}`}>
                {formatCurrency(entry.amount)} · {entry.debitAccount} → {entry.creditAccount}
              </Row>
            ))}
          </section>

          <div className="expd-foot">
            <p className="expd-foot-label">Actions</p>
            <ExpenseActions
              expense={expense}
              busy={busy}
              onApprove={onApprove}
              onReject={onReject}
              onSettle={onSettle}
              onReverse={onReverse}
              onCancel={onCancel}
              canManageSettlements={canManageSettlements}
            />
          </div>
        </div>
      </aside>
    </div>
  );
}
