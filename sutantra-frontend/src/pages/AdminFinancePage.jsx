import { useEffect, useState } from "react";
import AdminLayout from "../components/AdminLayout";
import { useAuth } from "../contexts/AuthContext";
import {
  createFinanceAccount,
  createFinanceLoan,
  createFinancePartner,
  createFinanceShareRule,
  createFinanceTransaction,
  getFinanceAccounts,
  getFinanceLoans,
  getFinanceOverview,
  getFinancePartners,
  getFinanceShareRules,
  getFinanceTransactions,
  retireFinanceShareRule,
  reverseFinanceTransaction,
  setFinanceAccountActive,
  setFinancePartnerStatus,
  updateFinanceAccount,
  updateFinancePartner
} from "../services/api";

const TABS = [
  { id: "overview", label: "Overview" },
  { id: "transactions", label: "Transactions" },
  { id: "partners", label: "Partners" },
  { id: "accounts", label: "Accounts" },
  { id: "loans", label: "Partner Loans" },
  { id: "shares", label: "Profit Share" }
];

const CATEGORIES = [
  ["REVENUE_RECEIPT", "Revenue receipt"],
  ["REFUND", "Refund"],
  ["CAPITAL_CONTRIBUTION", "Capital contribution"],
  ["OPERATING_EXPENSE", "Operating expense"],
  ["PARTNER_REIMBURSEMENT", "Partner reimbursement"],
  ["PARTNER_WITHDRAWAL", "Partner withdrawal"],
  ["PARTNER_LOAN_IN", "Loan received from partner"],
  ["PARTNER_LOAN_OUT", "Loan given to partner"],
  ["PARTNER_LOAN_REPAYMENT", "Loan repayment"],
  ["PROFIT_DISTRIBUTION", "Profit distribution"],
  ["ADJUSTMENT", "Adjustment"]
];

const ACCOUNT_TYPES = ["BANK", "CASH", "UPI", "WALLET", "OTHER"];

function today() {
  return new Date().toISOString().slice(0, 10);
}

function idempotencyKey() {
  if (typeof crypto !== "undefined" && crypto.randomUUID) {
    return crypto.randomUUID();
  }
  return `tx-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

function labelize(key) {
  return key
    .replace(/([A-Z])/g, " $1")
    .replace(/^./, (character) => character.toUpperCase())
    .replace(/Of/g, "of");
}

export default function AdminFinancePage() {
  const { user } = useAuth();
  const isSuper = user?.role === "SUPER_ADMIN";

  const [tab, setTab] = useState("overview");
  const [overview, setOverview] = useState(null);
  const [partners, setPartners] = useState([]);
  const [accounts, setAccounts] = useState([]);
  const [transactions, setTransactions] = useState([]);
  const [transactionMeta, setTransactionMeta] = useState(null);
  const [loans, setLoans] = useState([]);
  const [shareRules, setShareRules] = useState([]);
  const [txFilters, setTxFilters] = useState({ search: "", category: "", from: "", to: "", page: 1 });
  const [loading, setLoading] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [form, setForm] = useState(null);

  useEffect(() => {
    refreshOptions();
  }, []);

  useEffect(() => {
    load(tab);
  }, [tab]);

  async function refreshOptions() {
    try {
      const [partnerResponse, accountResponse] = await Promise.all([
        getFinancePartners({ per_page: 100 }),
        getFinanceAccounts({ include_inactive: true })
      ]);
      setPartners(partnerResponse.data || []);
      setAccounts(accountResponse.data || []);
    } catch {
      // The active tab reports its own errors; options can retry on next load.
    }
  }

  async function load(nextTab = tab, params = {}) {
    setLoading(true);
    setError("");
    try {
      if (nextTab === "overview") {
        const response = await getFinanceOverview();
        setOverview(response.data || null);
      } else if (nextTab === "transactions") {
        const response = await getFinanceTransactions({
          search: params.search || txFilters.search,
          category: params.category || txFilters.category,
          from: params.from || txFilters.from,
          to: params.to || txFilters.to,
          page: params.page || txFilters.page,
          per_page: 20
        });
        setTransactions(response.data || []);
        setTransactionMeta(response.meta || null);
      } else if (nextTab === "partners") {
        const response = await getFinancePartners({ per_page: 100 });
        setPartners(response.data || []);
      } else if (nextTab === "accounts") {
        const response = await getFinanceAccounts({ include_inactive: true });
        setAccounts(response.data || []);
      } else if (nextTab === "loans") {
        const response = await getFinanceLoans({ per_page: 100 });
        setLoans(response.data || []);
      } else if (nextTab === "shares") {
        const [ruleResponse, partnerResponse] = await Promise.all([
          getFinanceShareRules({ include_inactive: true }),
          getFinancePartners({ per_page: 100 })
        ]);
        setShareRules(ruleResponse.data || []);
        setPartners(partnerResponse.data || []);
      }
    } catch (loadError) {
      setError(loadError.message || "Unable to load finance data.");
    } finally {
      setLoading(false);
    }
  }

  function openPartnerForm(partner = null) {
    setError("");
    setNotice("");
    setForm({
      kind: "partner",
      id: partner?.id || null,
      name: partner?.name || "",
      phone: partner?.phone || "",
      email: partner?.email || "",
      joined_on: partner?.joined_on || "",
      notes: partner?.notes || ""
    });
  }

  function openAccountForm(account = null) {
    setError("");
    setNotice("");
    setForm({
      kind: "account",
      id: account?.id || null,
      name: account?.name || "",
      type: account?.type || "BANK",
      account_number_last4: account?.account_number_last4 || "",
      ifsc: account?.ifsc || "",
      opening_balance: account?.opening_balance || "0.00"
    });
  }

  function openTransactionForm() {
    setError("");
    setNotice("");

    if (loans.length === 0) {
      getFinanceLoans({ per_page: 100 })
        .then((response) => setLoans(response.data || []))
        .catch(() => setError("Unable to load loans for repayment selection."));
    }

    setForm({
      kind: "transaction",
      account_id: accounts.find((account) => account.isActive)?.id || accounts[0]?.id || "",
      partner_id: "",
      category: "OPERATING_EXPENSE",
      loan_id: "",
      direction: "DEBIT",
      amount: "",
      transaction_date: today(),
      description: "",
      idempotency_key: idempotencyKey()
    });
  }

  function openLoanForm() {
    setError("");
    setNotice("");
    setForm({
      kind: "loan",
      partner_id: partners.find((partner) => partner.status === "ACTIVE")?.id || "",
      account_id: accounts.find((account) => account.isActive)?.id || "",
      direction: "IN",
      principal: "",
      started_on: today(),
      due_on: "",
      reference: ""
    });
  }

  function openShareForm() {
    setError("");
    setNotice("");
    setForm({
      kind: "share",
      effective_from: today(),
      effective_to: "",
      percentages: {}
    });
  }

  function setField(key, value) {
    setForm((current) => ({ ...current, [key]: value }));
  }

  function setPercentage(partnerId, value) {
    setForm((current) => ({
      ...current,
      percentages: { ...current.percentages, [partnerId]: value }
    }));
  }

  function payloadForForm() {
    if (form.kind === "partner") {
      return {
        name: form.name.trim(),
        phone: form.phone.trim() || null,
        email: form.email.trim() || null,
        joined_on: form.joined_on || null,
        notes: form.notes.trim() || null
      };
    }

    if (form.kind === "account") {
      return {
        name: form.name.trim(),
        type: form.type,
        account_number_last4: form.account_number_last4.trim() || null,
        ifsc: form.ifsc.trim() || null,
        opening_balance: form.opening_balance || "0.00"
      };
    }

    if (form.kind === "transaction") {
      return {
        account_id: Number(form.account_id),
        partner_id: form.partner_id ? Number(form.partner_id) : null,
        category: form.category,
        loan_id: form.category === "PARTNER_LOAN_REPAYMENT" && form.loan_id ? Number(form.loan_id) : null,
        direction: form.category === "ADJUSTMENT" ? form.direction : undefined,
        amount: form.amount,
        transaction_date: form.transaction_date,
        description: form.description.trim(),
        idempotency_key: form.idempotency_key.trim() || null
      };
    }

    if (form.kind === "loan") {
      return {
        partner_id: Number(form.partner_id),
        account_id: form.account_id ? Number(form.account_id) : null,
        direction: form.direction,
        principal: form.principal,
        started_on: form.started_on,
        due_on: form.due_on || null,
        reference: form.reference.trim() || null
      };
    }

    return {
      effective_from: form.effective_from,
      effective_to: form.effective_to || null,
      partners: partners
        .filter((partner) => partner.status === "ACTIVE" && form.percentages[partner.id] !== undefined && form.percentages[partner.id] !== "")
        .map((partner) => ({
          partner_id: partner.id,
          share_percentage: form.percentages[partner.id]
        }))
    };
  }

  async function submit(event) {
    event.preventDefault();
    setBusy(true);
    setError("");
    setNotice("");

    try {
      const fields = payloadForForm();

      if (form.kind === "partner") {
        if (form.id) {
          await updateFinancePartner(form.id, fields);
          setNotice("Partner updated.");
        } else {
          await createFinancePartner(fields);
          setNotice("Partner created.");
        }
      } else if (form.kind === "account") {
        if (form.id) {
          await updateFinanceAccount(form.id, fields);
          setNotice("Account updated.");
        } else {
          await createFinanceAccount(fields);
          setNotice("Account created.");
        }
      } else if (form.kind === "transaction") {
        const response = await createFinanceTransaction(fields);
        setNotice(response.replayed ? "Duplicate request ignored; original transaction shown." : "Transaction posted.");
      } else if (form.kind === "loan") {
        await createFinanceLoan(fields);
        setNotice("Partner loan created.");
      } else if (form.kind === "share") {
        await createFinanceShareRule(fields);
        setNotice("Profit share rule saved.");
      }

      setForm(null);
      await Promise.all([refreshOptions(), load(tab)]);
    } catch (submitError) {
      setError(submitError.message || "Unable to save the finance record.");
    } finally {
      setBusy(false);
    }
  }

  async function togglePartner(partner) {
    const nextStatus = partner.status === "ACTIVE" ? "INACTIVE" : "ACTIVE";
    if (!window.confirm(`Set ${partner.name} to ${nextStatus}?`)) return;
    setBusy(true);
    setError("");
    try {
      await setFinancePartnerStatus(partner.id, nextStatus);
      setNotice(`Partner set to ${nextStatus}.`);
      await Promise.all([refreshOptions(), load(tab), load("shares")]);
    } catch (toggleError) {
      setError(toggleError.message || "Unable to update the partner.");
    } finally {
      setBusy(false);
    }
  }

  async function toggleAccount(account) {
    setBusy(true);
    setError("");
    try {
      await setFinanceAccountActive(account.id, !account.isActive);
      setNotice("Account status updated.");
      await Promise.all([refreshOptions(), load(tab)]);
    } catch (toggleError) {
      setError(toggleError.message || "Unable to update the account.");
    } finally {
      setBusy(false);
    }
  }

  async function reverse(transaction) {
    const reason = window.prompt("Reason for reversing this transaction:");
    if (!reason || !reason.trim()) return;
    setBusy(true);
    setError("");
    try {
      await reverseFinanceTransaction(transaction.id, reason.trim());
      setNotice("Transaction reversed.");
      await load(tab);
    } catch (reverseError) {
      setError(reverseError.message || "Unable to reverse the transaction.");
    } finally {
      setBusy(false);
    }
  }

  async function retire(rule) {
    if (!window.confirm(`Retire the ${rule.sharePercentage}% rule for ${rule.partnerName || "this partner"}?`)) return;
    setBusy(true);
    setError("");
    try {
      await retireFinanceShareRule(rule.ruleKey, today());
      setNotice("Share rule retired.");
      await load(tab);
    } catch (retireError) {
      setError(retireError.message || "Unable to retire the share rule.");
    } finally {
      setBusy(false);
    }
  }

  function applyFilters(event) {
    event.preventDefault();
    setTxFilters((current) => ({ ...current, page: 1 }));
    load("transactions", { ...txFilters, page: 1 });
  }

  function changePage(direction) {
    const nextPage = Math.max(1, (txFilters.page || 1) + direction);
    setTxFilters((current) => ({ ...current, page: nextPage }));
    load("transactions", { ...txFilters, page: nextPage });
  }

  function actionButton() {
    if (tab === "transactions") {
      return <button className="button button-primary" type="button" onClick={openTransactionForm}>+ New transaction</button>;
    }
    if (tab === "loans") {
      return <button className="button button-primary" type="button" onClick={openLoanForm}>+ New loan</button>;
    }
    if (tab === "partners" && isSuper) {
      return <button className="button button-primary" type="button" onClick={() => openPartnerForm()}>+ New partner</button>;
    }
    if (tab === "accounts" && isSuper) {
      return <button className="button button-primary" type="button" onClick={() => openAccountForm()}>+ New account</button>;
    }
    if (tab === "shares" && isSuper) {
      return <button className="button button-primary" type="button" onClick={openShareForm}>+ New share rule</button>;
    }
    return null;
  }

  return (
    <AdminLayout
      title="Financial Management"
      subtitle="Partner ledger, cash movements and effective-dated profit sharing. Calculations are performed by the server."
      actions={actionButton()}
    >
      <div className="admin-tabs fin-tabs" role="tablist" aria-label="Finance sections">
        {TABS.map((item) => (
          <button
            key={item.id}
            type="button"
            role="tab"
            aria-selected={tab === item.id}
            className={`admin-tab ${tab === item.id ? "active" : ""}`}
            onClick={() => {
              setForm(null);
              setError("");
              setNotice("");
              setTab(item.id);
            }}
          >
            {item.label}
          </button>
        ))}
      </div>

      {error && <div className="notice error" role="alert">{error}</div>}
      {notice && <div className="notice success" role="status">{notice}</div>}

      {form && (
        <form className="admin-panel admin-form fin-form" onSubmit={submit}>
          <h2>
            {form.kind === "partner" && (form.id ? "Edit partner" : "New partner")}
            {form.kind === "account" && (form.id ? "Edit account" : "New finance account")}
            {form.kind === "transaction" && "Post transaction"}
            {form.kind === "loan" && "New partner loan"}
            {form.kind === "share" && "New profit share rule"}
          </h2>

          <div className="admin-form-grid">
            {form.kind === "partner" && (
              <>
                <label className="admin-label">Name
                  <input type="text" required maxLength={120} value={form.name} onChange={(event) => setField("name", event.target.value)} />
                </label>
                <label className="admin-label">Phone
                  <input type="tel" maxLength={20} value={form.phone} onChange={(event) => setField("phone", event.target.value)} />
                </label>
                <label className="admin-label">Email
                  <input type="email" maxLength={150} value={form.email} onChange={(event) => setField("email", event.target.value)} />
                </label>
                <label className="admin-label">Joined on
                  <input type="date" value={form.joined_on} onChange={(event) => setField("joined_on", event.target.value)} />
                </label>
                <label className="admin-label admin-span-2">Notes
                  <textarea maxLength={1000} value={form.notes} onChange={(event) => setField("notes", event.target.value)} />
                </label>
              </>
            )}

            {form.kind === "account" && (
              <>
                <label className="admin-label">Account name
                  <input type="text" required maxLength={120} value={form.name} onChange={(event) => setField("name", event.target.value)} />
                </label>
                <label className="admin-label">Type
                  <select value={form.type} onChange={(event) => setField("type", event.target.value)}>
                    {ACCOUNT_TYPES.map((type) => <option key={type} value={type}>{type}</option>)}
                  </select>
                </label>
                <label className="admin-label">Opening balance
                  <input type="text" pattern="^\d{1,12}(\.\d{1,2})?$" value={form.opening_balance} onChange={(event) => setField("opening_balance", event.target.value)} />
                </label>
                <label className="admin-label">Last 4 digits
                  <input type="text" inputMode="numeric" maxLength={4} value={form.account_number_last4} onChange={(event) => setField("account_number_last4", event.target.value)} />
                </label>
                <label className="admin-label">IFSC
                  <input type="text" maxLength={20} value={form.ifsc} onChange={(event) => setField("ifsc", event.target.value)} />
                </label>
              </>
            )}

            {form.kind === "transaction" && (
              <>
                <label className="admin-label">Account
                  <select required value={form.account_id} onChange={(event) => setField("account_id", event.target.value)}>
                    <option value="">Select account</option>
                    {accounts.map((account) => (
                      <option key={account.id} value={account.id}>{account.name}{!account.isActive ? " (inactive)" : ""}</option>
                    ))}
                  </select>
                </label>
                <label className="admin-label">Category
                  <select required value={form.category} onChange={(event) => setField("category", event.target.value)}>
                    {CATEGORIES.filter(([value]) => isSuper || value !== "PROFIT_DISTRIBUTION").map(([value, label]) => (
                      <option key={value} value={value}>{label}</option>
                    ))}
                  </select>
                </label>
                {["CAPITAL_CONTRIBUTION", "PARTNER_REIMBURSEMENT", "PARTNER_WITHDRAWAL", "PROFIT_DISTRIBUTION", "PARTNER_LOAN_IN", "PARTNER_LOAN_OUT"].includes(form.category) && (
                  <label className="admin-label">Partner
                    <select required value={form.partner_id} onChange={(event) => setField("partner_id", event.target.value)}>
                      <option value="">Select partner</option>
                      {partners.map((partner) => <option key={partner.id} value={partner.id}>{partner.name}</option>)}
                    </select>
                  </label>
                )}
                {form.category === "PARTNER_LOAN_REPAYMENT" && (
                  <label className="admin-label">Loan
                    <select required value={form.loan_id} onChange={(event) => setField("loan_id", event.target.value)}>
                      <option value="">Select loan</option>
                      {loans.map((loan) => (
                        <option key={loan.id} value={loan.id}>{loan.loanNumber} — {loan.partnerName}</option>
                      ))}
                    </select>
                  </label>
                )}
                {form.category === "ADJUSTMENT" && (
                  <label className="admin-label">Direction
                    <select value={form.direction} onChange={(event) => setField("direction", event.target.value)}>
                      <option value="DEBIT">Money in (DEBIT)</option>
                      <option value="CREDIT">Money out (CREDIT)</option>
                    </select>
                  </label>
                )}
                <label className="admin-label">Amount
                  <input type="text" required pattern="^\d{1,12}(\.\d{1,2})?$" value={form.amount} onChange={(event) => setField("amount", event.target.value)} />
                </label>
                <label className="admin-label">Date
                  <input type="date" required value={form.transaction_date} onChange={(event) => setField("transaction_date", event.target.value)} />
                </label>
                <label className="admin-label admin-span-2">Description
                  <input type="text" required maxLength={255} value={form.description} onChange={(event) => setField("description", event.target.value)} />
                </label>
                <label className="admin-label admin-span-2">Idempotency key
                  <input type="text" maxLength={100} value={form.idempotency_key} onChange={(event) => setField("idempotency_key", event.target.value)} />
                </label>
              </>
            )}

            {form.kind === "loan" && (
              <>
                <label className="admin-label">Partner
                  <select required value={form.partner_id} onChange={(event) => setField("partner_id", event.target.value)}>
                    <option value="">Select partner</option>
                    {partners.map((partner) => <option key={partner.id} value={partner.id}>{partner.name}</option>)}
                  </select>
                </label>
                <label className="admin-label">Account
                  <select value={form.account_id} onChange={(event) => setField("account_id", event.target.value)}>
                    <option value="">None</option>
                    {accounts.map((account) => <option key={account.id} value={account.id}>{account.name}</option>)}
                  </select>
                </label>
                <label className="admin-label">Direction
                  <select value={form.direction} onChange={(event) => setField("direction", event.target.value)}>
                    <option value="IN">Partner lent money to the business</option>
                    <option value="OUT">Business lent money to the partner</option>
                  </select>
                </label>
                <label className="admin-label">Principal
                  <input type="text" required pattern="^\d{1,12}(\.\d{1,2})?$" value={form.principal} onChange={(event) => setField("principal", event.target.value)} />
                </label>
                <label className="admin-label">Start date
                  <input type="date" required value={form.started_on} onChange={(event) => setField("started_on", event.target.value)} />
                </label>
                <label className="admin-label">Due date
                  <input type="date" min={form.started_on} value={form.due_on} onChange={(event) => setField("due_on", event.target.value)} />
                </label>
                <label className="admin-label">Reference
                  <input type="text" maxLength={100} value={form.reference} onChange={(event) => setField("reference", event.target.value)} />
                </label>
              </>
            )}

            {form.kind === "share" && (
              <>
                <label className="admin-label">Effective from
                  <input type="date" required value={form.effective_from} onChange={(event) => setField("effective_from", event.target.value)} />
                </label>
                <label className="admin-label">Effective to
                  <input type="date" min={form.effective_from} value={form.effective_to} onChange={(event) => setField("effective_to", event.target.value)} />
                </label>
                <div className="admin-span-2 fin-share-grid">
                  {partners.filter((partner) => partner.status === "ACTIVE").map((partner) => (
                    <label className="admin-label" key={partner.id}>
                      {partner.name} (%)
                      <input
                        type="text"
                        inputMode="decimal"
                        pattern="^\d{1,3}(\.\d{1,2})?$"
                        placeholder="0.00"
                        value={form.percentages[partner.id] || ""}
                        onChange={(event) => setPercentage(partner.id, event.target.value)}
                      />
                    </label>
                  ))}
                  {partners.filter((partner) => partner.status === "ACTIVE").length === 0 && (
                    <p className="fin-muted">Create active partners before saving a share rule.</p>
                  )}
                </div>
              </>
            )}
          </div>

          <div className="fin-form-actions">
            <button className="button button-primary" type="submit" disabled={busy}>
              {busy ? "Saving…" : form.kind === "transaction" ? "Post transaction" : "Save"}
            </button>
            <button className="button button-outline" type="button" onClick={() => setForm(null)}>Cancel</button>
          </div>
        </form>
      )}

      {tab === "overview" && (
        <div className="admin-tab-panel">
          {loading && !overview ? <p className="fin-muted">Loading overview…</p> : overview && (
            <>
              <section className="admin-panel">
                <h2>Summary</h2>
                <div className="fin-summary-grid">
                  {Object.entries(overview.summary || {}).map(([key, value]) => (
                    <div className="fin-summary-card" key={key}>
                      <span>{labelize(key)}</span>
                      <strong>{overview.currency} {value}</strong>
                    </div>
                  ))}
                </div>
                <p className="fin-note">{overview.basisNote}</p>
              </section>

              <section className="admin-panel">
                <h2>Account balances</h2>
                <div className="admin-table-wrap">
                  <table className="admin-table">
                    <thead><tr><th>Account</th><th>Type</th><th>Opening</th><th>Balance</th><th>Status</th></tr></thead>
                    <tbody>
                      {(overview.accountBalances || []).map((account) => (
                        <tr key={account.id}>
                          <td>{account.name}</td>
                          <td>{account.type}</td>
                          <td>{account.openingBalance}</td>
                          <td><strong>{account.balance}</strong></td>
                          <td>{account.isActive ? "Active" : "Inactive"}</td>
                        </tr>
                      ))}
                      {(overview.accountBalances || []).length === 0 && <tr><td colSpan="5" className="fin-muted">No accounts yet.</td></tr>}
                    </tbody>
                  </table>
                </div>
              </section>

              <section className="admin-panel">
                <h2>Current profit share</h2>
                <div className="admin-table-wrap">
                  <table className="admin-table">
                    <thead><tr><th>Partner</th><th>Share</th><th>Rule</th></tr></thead>
                    <tbody>
                      {(overview.activeProfitShares || []).map((rule, index) => (
                        <tr key={`${rule.ruleKey}-${rule.partnerId}-${index}`}>
                          <td>{rule.partnerName}</td>
                          <td>{rule.sharePercentage}%</td>
                          <td>{rule.ruleKey}</td>
                        </tr>
                      ))}
                      {(overview.activeProfitShares || []).length === 0 && <tr><td colSpan="3" className="fin-muted">No active share rule.</td></tr>}
                    </tbody>
                  </table>
                </div>
              </section>

              <section className="admin-panel">
                <h2>Recent transactions</h2>
                <div className="admin-table-wrap">
                  <table className="admin-table">
                    <thead><tr><th>Date</th><th>Number</th><th>Category</th><th>Partner</th><th>Direction</th><th>Amount</th></tr></thead>
                    <tbody>
                      {(overview.recentTransactions || []).map((transaction) => (
                        <tr key={transaction.id}>
                          <td>{transaction.transactionDate}</td>
                          <td>{transaction.transactionNumber}</td>
                          <td>{transaction.isReversal ? "Reversal" : labelize(transaction.category)}</td>
                          <td>{transaction.partnerName || "—"}</td>
                          <td>{transaction.direction}</td>
                          <td>{transaction.amount}</td>
                        </tr>
                      ))}
                      {(overview.recentTransactions || []).length === 0 && <tr><td colSpan="6" className="fin-muted">No transactions yet.</td></tr>}
                    </tbody>
                  </table>
                </div>
              </section>
            </>
          )}
        </div>
      )}

      {tab === "transactions" && (
        <div className="admin-tab-panel">
          <section className="admin-panel">
            <h2>Filter transactions</h2>
            <form className="admin-form-grid fin-filter-grid" onSubmit={applyFilters}>
              <label className="admin-label">Search
                <input type="text" value={txFilters.search} placeholder="Number or description" onChange={(event) => setTxFilters({ ...txFilters, search: event.target.value })} />
              </label>
              <label className="admin-label">Category
                <select value={txFilters.category} onChange={(event) => setTxFilters({ ...txFilters, category: event.target.value })}>
                  <option value="">All categories</option>
                  {CATEGORIES.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                </select>
              </label>
              <label className="admin-label">From
                <input type="date" value={txFilters.from} onChange={(event) => setTxFilters({ ...txFilters, from: event.target.value })} />
              </label>
              <label className="admin-label">To
                <input type="date" min={txFilters.from} value={txFilters.to} onChange={(event) => setTxFilters({ ...txFilters, to: event.target.value })} />
              </label>
              <div className="admin-label admin-label-inline">
                <button className="button button-outline" type="submit">Apply filters</button>
              </div>
            </form>
          </section>

          <section className="admin-panel">
            <div className="fin-panel-head">
              <h2>Ledger</h2>
              <div className="fin-pager">
                <button className="button button-light" type="button" disabled={(txFilters.page || 1) <= 1} onClick={() => changePage(-1)}>Previous</button>
                <span>Page {txFilters.page || 1}{transactionMeta?.lastPage ? ` of ${transactionMeta.lastPage}` : ""}</span>
                <button
                  className="button button-light"
                  type="button"
                  disabled={!!transactionMeta?.lastPage && (txFilters.page || 1) >= transactionMeta.lastPage}
                  onClick={() => changePage(1)}
                >
                  Next
                </button>
              </div>
            </div>
            <div className="admin-table-wrap">
              <table className="admin-table">
                <thead><tr><th>Date</th><th>Number</th><th>Category</th><th>Account</th><th>Partner</th><th>Direction</th><th>Amount</th>{isSuper && <th>Action</th>}</tr></thead>
                <tbody>
                  {transactions.map((transaction) => (
                    <tr key={transaction.id}>
                      <td>{transaction.transaction_date}</td>
                      <td>{transaction.transaction_number}</td>
                      <td>{transaction.category === "REVERSAL" ? "Reversal" : labelize(transaction.category)}</td>
                      <td>{transaction.account?.name || "—"}</td>
                      <td>{transaction.partner?.name || "—"}</td>
                      <td>{transaction.direction}</td>
                      <td>{transaction.amount}</td>
                      {isSuper && (
                        <td>
                          {transaction.category !== "REVERSAL" && !transaction.reversals?.length ? (
                            <button className="button button-outline button-small" type="button" disabled={busy} onClick={() => reverse(transaction)}>Reverse</button>
                          ) : <span className="fin-muted">—</span>}
                        </td>
                      )}
                    </tr>
                  ))}
                  {transactions.length === 0 && <tr><td colSpan={isSuper ? 8 : 7} className="fin-muted">No transactions found.</td></tr>}
                </tbody>
              </table>
            </div>
          </section>
        </div>
      )}

      {tab === "partners" && (
        <div className="admin-tab-panel">
          <section className="admin-panel">
            <h2>Partners</h2>
            <div className="admin-table-wrap">
              <table className="admin-table">
                <thead><tr><th>Name</th><th>Phone</th><th>Email</th><th>Joined</th><th>Status</th>{isSuper && <th>Actions</th>}</tr></thead>
                <tbody>
                  {partners.map((partner) => (
                    <tr key={partner.id}>
                      <td>{partner.name}</td>
                      <td>{partner.phone || "—"}</td>
                      <td>{partner.email || "—"}</td>
                      <td>{partner.joined_on || "—"}</td>
                      <td>{partner.status}</td>
                      {isSuper && (
                        <td className="fin-actions">
                          <button className="button button-light button-small" type="button" onClick={() => openPartnerForm(partner)}>Edit</button>
                          <button className="button button-outline button-small" type="button" disabled={busy} onClick={() => togglePartner(partner)}>
                            {partner.status === "ACTIVE" ? "Deactivate" : "Activate"}
                          </button>
                        </td>
                      )}
                    </tr>
                  ))}
                  {partners.length === 0 && <tr><td colSpan={isSuper ? 6 : 5} className="fin-muted">No partners yet.</td></tr>}
                </tbody>
              </table>
            </div>
          </section>
        </div>
      )}

      {tab === "accounts" && (
        <div className="admin-tab-panel">
          <section className="admin-panel">
            <h2>Finance accounts</h2>
            <div className="admin-table-wrap">
              <table className="admin-table">
                <thead><tr><th>Name</th><th>Type</th><th>Last 4</th><th>Opening</th><th>Balance</th><th>Status</th>{isSuper && <th>Actions</th>}</tr></thead>
                <tbody>
                  {accounts.map((account) => (
                    <tr key={account.id}>
                      <td>{account.name}</td>
                      <td>{account.type}</td>
                      <td>{account.accountNumberLast4 || "—"}</td>
                      <td>{account.openingBalance}</td>
                      <td><strong>{account.balance}</strong></td>
                      <td>{account.isActive ? "Active" : "Inactive"}</td>
                      {isSuper && (
                        <td className="fin-actions">
                          <button className="button button-light button-small" type="button" onClick={() => openAccountForm(account)}>Edit</button>
                          <button className="button button-outline button-small" type="button" disabled={busy} onClick={() => toggleAccount(account)}>
                            {account.isActive ? "Deactivate" : "Activate"}
                          </button>
                        </td>
                      )}
                    </tr>
                  ))}
                  {accounts.length === 0 && <tr><td colSpan={isSuper ? 7 : 6} className="fin-muted">No finance accounts yet.</td></tr>}
                </tbody>
              </table>
            </div>
          </section>
        </div>
      )}

      {tab === "loans" && (
        <div className="admin-tab-panel">
          <section className="admin-panel">
            <h2>Partner loans</h2>
            <p className="fin-note">Loan principal is tracked separately and never counted as an operating expense.</p>
            <div className="admin-table-wrap">
              <table className="admin-table">
                <thead><tr><th>Number</th><th>Partner</th><th>Direction</th><th>Principal</th><th>Outstanding</th><th>Status</th><th>Start</th></tr></thead>
                <tbody>
                  {loans.map((loan) => (
                    <tr key={loan.id}>
                      <td>{loan.loanNumber}</td>
                      <td>{loan.partnerName}</td>
                      <td>{loan.direction === "IN" ? "From partner" : "To partner"}</td>
                      <td>{loan.principal}</td>
                      <td>{loan.outstandingPrincipal}</td>
                      <td>{loan.status}</td>
                      <td>{loan.startedOn}</td>
                    </tr>
                  ))}
                  {loans.length === 0 && <tr><td colSpan="7" className="fin-muted">No partner loans yet.</td></tr>}
                </tbody>
              </table>
            </div>
          </section>
        </div>
      )}

      {tab === "shares" && (
        <div className="admin-tab-panel">
          <section className="admin-panel">
            <h2>Effective-dated profit share rules</h2>
            <p className="fin-note">Rule sets are stored in the database. Each set must total exactly 100.00; percentages are not hardcoded in the application.</p>
            <div className="admin-table-wrap">
              <table className="admin-table">
                <thead><tr><th>Rule</th><th>Partner</th><th>Share</th><th>From</th><th>To</th><th>Status</th>{isSuper && <th>Action</th>}</tr></thead>
                <tbody>
                  {shareRules.map((rule) => (
                    <tr key={`${rule.ruleKey}-${rule.partnerId}-${rule.id}`}>
                      <td>{rule.ruleKey}</td>
                      <td>{rule.partnerName}</td>
                      <td>{rule.sharePercentage}%</td>
                      <td>{rule.effectiveFrom}</td>
                      <td>{rule.effectiveTo || "Open ended"}</td>
                      <td>{rule.isActive ? "Active" : "Retired"}</td>
                      {isSuper && (
                        <td>
                          {rule.isActive ? (
                            <button className="button button-outline button-small" type="button" disabled={busy} onClick={() => retire(rule)}>Retire</button>
                          ) : <span className="fin-muted">—</span>}
                        </td>
                      )}
                    </tr>
                  ))}
                  {shareRules.length === 0 && <tr><td colSpan={isSuper ? 7 : 6} className="fin-muted">No share rules yet.</td></tr>}
                </tbody>
              </table>
            </div>
          </section>
        </div>
      )}
    </AdminLayout>
  );
}
