import { useEffect } from "react";
import { formatCurrency, formatDate } from "../../utils/indianFormat";

/**
 * Read-only view of a posted accounting entry. Scoped `txd-*` classes keep the
 * styling isolated to the existing Ledger Transactions screen.
 */
export const TRANSACTION_DETAILS_STYLES = `
.txd-overlay { position:fixed; inset:0; z-index:1000; display:flex; justify-content:flex-end; background:rgba(15,23,42,.45); }
.txd-panel { width:min(100%,560px); height:100%; overflow-y:auto; background:#fff; box-shadow:-12px 0 32px rgba(15,23,42,.18); display:flex; flex-direction:column; box-sizing:border-box; }
.txd-head { position:sticky; top:0; z-index:1; display:flex; align-items:center; justify-content:space-between; gap:12px; padding:14px 18px; background:#fff; border-bottom:1px solid #e6eaf1; }
.txd-title { margin:0; font-size:17px; font-weight:800; color:#182230; }
.txd-sub { margin:3px 0 0; font-size:12px; color:#667085; }
.txd-close { width:44px; height:44px; flex:0 0 44px; display:grid; place-items:center; border:1px solid #e6eaf1; border-radius:12px; background:#fff; color:#475467; cursor:pointer; font-size:22px; line-height:1; }
.txd-close:hover { background:#f5f7fb; }
.txd-close:focus-visible { outline:2px solid #3b5bdb; outline-offset:2px; }
.txd-body { padding:18px; overflow-wrap:anywhere; }
.txd-section { margin-top:22px; }
.txd-section:first-child { margin-top:0; }
.txd-section h3 { margin:0 0 8px; font-size:12px; letter-spacing:.06em; text-transform:uppercase; color:#667085; }
.txd-row { display:grid; grid-template-columns:minmax(110px,38%) 1fr; gap:12px; padding:9px 0; border-bottom:1px solid #f0f2f6; font-size:14px; }
.txd-row span:first-child { color:#667085; }
.txd-row span:last-child { color:#182230; font-weight:600; }
.txd-entry { border:1px solid #e6eaf1; border-radius:14px; padding:12px; margin-top:10px; }
.txd-entry-head { display:flex; align-items:center; justify-content:space-between; gap:8px; margin-bottom:8px; }
.txd-role { display:inline-block; padding:4px 9px; border-radius:999px; background:#eef2ff; color:#3b5bdb; font-size:11px; font-weight:800; }
.txd-role.is-credit { background:#fff7ed; color:#c4320a; }
.txd-entry-id { font-size:12px; color:#667085; }
.txd-total { display:flex; justify-content:space-between; gap:12px; padding:10px 0; border-bottom:1px solid #e6eaf1; font-size:14px; }
.txd-total strong { font-variant-numeric:tabular-nums; }
.txd-total.is-balanced { color:#0f9960; }
.txd-note { margin:8px 0 0; color:#667085; font-size:13px; line-height:1.5; }
@media (max-width:520px) {
  .txd-overlay { align-items:flex-end; }
  .txd-panel { width:100%; height:auto; max-height:92vh; border-radius:18px 18px 0 0; }
  .txd-row { grid-template-columns:minmax(96px,42%) 1fr; font-size:13px; }
}
`;

function Row({ label, children }) {
  return (
    <div className="txd-row">
      <span>{label}</span>
      <span>{children || "—"}</span>
    </div>
  );
}

export default function TransactionDetailsDrawer({ transaction, onClose }) {
  useEffect(() => {
    if (!transaction) return undefined;
    const onKeyDown = (event) => {
      if (event.key === "Escape") onClose();
    };
    window.addEventListener("keydown", onKeyDown);
    return () => window.removeEventListener("keydown", onKeyDown);
  }, [transaction, onClose]);

  if (!transaction) return null;

  const entries = transaction.journalEntries || [];
  const debit = entries.find((entry) => entry.role === "DEBIT") || transaction;
  const credit = entries.find((entry) => entry.role === "CREDIT") || transaction;
  const balances = transaction.balances || {};
  const balanced = balances.debit && balances.debit === balances.credit;

  return (
    <div className="txd-overlay" role="presentation" onMouseDown={(event) => {
      if (event.target === event.currentTarget) onClose();
    }}>
      <style>{TRANSACTION_DETAILS_STYLES}</style>
      <aside className="txd-panel" role="dialog" aria-modal="true" aria-label="Ledger transaction details">
        <div className="txd-head">
          <div>
            <h2 className="txd-title">{transaction.transaction_number || transaction.transactionNumber}</h2>
            <p className="txd-sub">{formatDate(transaction.transaction_date)} · {transaction.category || "Transaction"}</p>
          </div>
          <button className="txd-close" type="button" aria-label="Close transaction details" onClick={onClose}>×</button>
        </div>

        <div className="txd-body">
          <section className="txd-section">
            <h3>Transaction</h3>
            <Row label="Date">{formatDate(transaction.transaction_date)}</Row>
            <Row label="Description">{transaction.description}</Row>
            <Row label="Transaction type">{(transaction.category || "").replace(/_/g, " ")}</Row>
            <Row label="Original expense reference">{transaction.original_reference || transaction.originalReference}</Row>
            <Row label="Amount">{formatCurrency(transaction.amount)}</Row>
            <Row label="Posting status">{transaction.posting_status || transaction.postingStatus}</Row>
            <Row label="Cash effect">{transaction.is_journal ? (transaction.is_cash_effect ? "Bank movement" : "Non-cash entry") : "Cash/bank movement"}</Row>
          </section>

          {entries.length > 0 && (
            <section className="txd-section">
              <h3>Complete accounting entry</h3>
              {entries.map((entry) => (
                <div className="txd-entry" key={entry.id}>
                  <div className="txd-entry-head">
                    <span className={`txd-role ${entry.role === "CREDIT" ? "is-credit" : ""}`}>{entry.role}</span>
                    <span className="txd-entry-id">{entry.transactionNumber}</span>
                  </div>
                  <Row label="Debit account">{entry.debitAccount}</Row>
                  <Row label="Credit account">{entry.creditAccount}</Row>
                  <Row label="Amount">{formatCurrency(entry.amount)}</Row>
                  <Row label="Type">{String(entry.transactionType || "").replace(/_/g, " ")}</Row>
                  <Row label="Status">{entry.postingStatus}</Row>
                </div>
              ))}
              <div className={`txd-total ${balanced ? "is-balanced" : ""}`}>
                <span>Debit {formatCurrency(balances.debit || "0.00")}</span>
                <strong>Credit {formatCurrency(balances.credit || "0.00")}</strong>
              </div>
              {balanced && <p className="txd-note">Balanced: both legs post the same amount to the linked partner expense.</p>}
            </section>
          )}

          {entries.length === 0 && (
            <section className="txd-section">
              <h3>Ledger account</h3>
              <Row label="Account">{transaction.account?.name}</Row>
              <Row label="Direction">{transaction.direction}</Row>
              <Row label="Debit account">{transaction.debit_account}</Row>
              <Row label="Credit account">{transaction.credit_account}</Row>
            </section>
          )}

          <section className="txd-section">
            <h3>Reference</h3>
            <Row label="Debit account">{debit.debitAccount || debit.debit_account || debit.ledger_account}</Row>
            <Row label="Credit account">{credit.creditAccount || credit.credit_account || credit.ledger_account}</Row>
            <Row label="Linked source">{transaction.reference_type || transaction.sourceType} #{transaction.reference_id || transaction.sourceId || "—"}</Row>
          </section>
        </div>
      </aside>
    </div>
  );
}
