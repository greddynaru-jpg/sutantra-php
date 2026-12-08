import { useEffect, useRef, useState } from "react";
import { useSearchParams } from "react-router-dom";
import AdminLayout from "../components/AdminLayout";
import IndianDateInput from "../components/IndianDateInput";
import ExpenseActions, { EXPENSE_ACTION_STYLES } from "../components/finance/ExpenseActions";
import ExpenseDetailsDrawer from "../components/finance/ExpenseDetailsDrawer";
import PartnersPanel, { PartnerAddButton } from "../components/finance/PartnersPanel";
import { useAuth } from "../contexts/AuthContext";
import { formatCurrency, formatDate, todayIso } from "../utils/indianFormat";
import {
  createFinanceAccount,
  createFinanceLoan,
  createFinancePartner,
  createFinanceShareRule,
  createFinanceTransaction,
  getFinanceAccounts,
  getFinanceExpenseCategories,
  getFinanceLoans,
  approveFinancePartnerExpense,
  createFinancePartnerExpense,
  getFinanceOverview,
  getFinancePartnerExpenses,
  getFinancePartnerExpense,
  getFinancePartners,
  getFinanceShareRules,
  getFinanceTestingSettings,
  getPartnerLedger,
  retireFinanceShareRule,
  cancelFinancePartnerExpense,
  rejectFinancePartnerExpense,
  reverseFinancePartnerExpenseSettlement,
  settleFinancePartnerExpense,
  setFinanceAccountActive,
  setFinancePartnerStatus,
  updateFinanceAccount,
  updateFinancePartner,
  updateFinanceTestingSettings,
  downloadPartnerExpensesExcel,
  previewPartnerExpensesImport,
  confirmPartnerExpensesImport,
  downloadPartnerExpensesImportErrorReport
} from "../services/api";

const TABS = [
  { id: "overview", label: "Overview" },
  { id: "transactions", label: "Transactions" },
  { id: "expenses", label: "Expenses" },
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
  ["PARTNER_WITHDRAWAL_RETURN", "Partner withdrawal return"],
  ["PARTNER_EXPENSE_SETTLEMENT", "Partner expense settlement"],
  ["PARTNER_LOAN_IN", "Loan received from partner"],
  ["PARTNER_LOAN_OUT", "Loan given to partner"],
  ["PARTNER_LOAN_REPAYMENT", "Loan repayment"],
  ["PROFIT_DISTRIBUTION", "Profit distribution"],
  ["ADJUSTMENT", "Adjustment"],
  ["PARTNER_EXPENSE_ACCRUAL", "Partner expense accrual"],
  ["PARTNER_EXPENSE_PAYABLE", "Partner expense payable"],
  ["PARTNER_EXPENSE_ADVANCE", "Partner advance adjustment"]
];

const PAYMENT_MODES = ["CASH", "BANK", "UPI", "CARD", "OTHER"];

const FUNDED_BY_OPTIONS = [
  ["PARTNER", "Partner paid personally"],
  ["BUSINESS_BANK", "Business bank account"],
  ["BUSINESS_ADVANCE", "Business advance"]
];

const ACCOUNT_TYPES = ["BANK", "CASH", "UPI", "WALLET", "OTHER"];

// Scoped to the Partner Expenses listing only: cards on mobile, compact table
// on desktop. Essential columns stay minimal; details live in the View drawer.
const EXPENSE_LIST_STYLES = `
.expl-cards { display:grid; gap:12px; }
.expl-card { border:1px solid #e6eaf1; border-radius:16px; background:#fff; padding:16px; box-shadow:0 4px 14px rgba(15,23,42,.04); box-sizing:border-box; }
.expl-card-top { display:flex; align-items:flex-start; justify-content:space-between; gap:12px; }
.expl-id { font-size:12px; font-weight:700; color:#667085; }
.expl-amount { margin-top:4px; font-size:21px; font-weight:800; color:#182230; }
.expl-desc { margin:12px 0 0; font-size:14px; line-height:1.45; color:#344054; overflow-wrap:anywhere; }
.expl-meta { margin:6px 0 0; font-size:12px; color:#667085; }
.expl-status { display:inline-block; flex:0 0 auto; padding:5px 10px; border-radius:999px; background:#eef2ff; color:#3b5bdb; font-size:11px; font-weight:800; text-transform:uppercase; }
.expl-status.is-approved, .expl-status.is-settled { background:#eefbf4; color:#0f9960; }
.expl-status.is-rejected, .expl-status.is-cancelled { background:#fff0ee; color:#b42318; }
.expl-test { display:inline-block; margin-top:6px; padding:4px 8px; border-radius:8px; background:#fff7e6; color:#b54708; font-size:10px; font-weight:800; text-transform:uppercase; }
.expl-ref { color:#3b5bdb; font-weight:700; }
.expl-card-actions { display:flex; justify-content:flex-end; margin-top:14px; padding-top:12px; border-top:1px solid #f0f2f6; }
.expl-table { display:none; width:100%; border-collapse:collapse; background:#fff; }
.expl-table th, .expl-table td { padding:12px 10px; border-bottom:1px solid #eef0f4; text-align:left; font-size:13px; vertical-align:middle; }
.expl-table th { color:#667085; font-size:11px; text-transform:uppercase; letter-spacing:.05em; }
.expl-table .expl-desc { margin:0; }
.expl-table td:last-child { text-align:right; }
@media (min-width:900px) {
  .expl-cards { display:none; }
  .expl-table { display:table; }
}
`;

// TEMPORARY testing controls. Scoped `ftc-*` classes keep this isolated from
// permanent finance screens and can be deleted with the temporary controls.
const TESTING_CONTROL_STYLES = `
.ftc-status { display:flex; flex-wrap:wrap; gap:8px; }
.ftc-chip { display:inline-block; padding:5px 10px; border-radius:999px; background:#f2f4f7; color:#475467; font-size:11px; font-weight:800; text-transform:uppercase; }
.ftc-chip.is-testing, .ftc-chip.is-on { background:#fff7e6; color:#b54708; }
.ftc-chip.is-off { background:#f2f4f7; color:#475467; }
.ftc-form { display:grid; gap:12px; margin-top:12px; }
@media (min-width:720px) {
  .ftc-form { grid-template-columns:1fr 1fr auto; align-items:end; }
}
`;

const PARTNER_LEDGER_TYPES = [
  ["EXPENSE", "Expense"],
  ["REFUND", "Refund"],
  ["PAYMENT", "Payment"],
  ["WITHDRAWAL", "Withdrawal"],
  ["PROFIT", "Profit"],
  ["LOSS", "Loss"]
];

// Transactions-only report styles. The table stays a real table on every
// device; narrow screens reflow rows into labelled lines without losing data.
const PARTNER_LEDGER_STYLES = `
.plg-table { width:100%; border-collapse:collapse; background:#fff; }
.plg-table th, .plg-table td { padding:12px 10px; border-bottom:1px solid #eef0f4; text-align:left; font-size:13px; vertical-align:middle; }
.plg-table th { color:#667085; font-size:11px; font-weight:800; letter-spacing:.05em; text-transform:uppercase; }
.plg-table tbody tr:hover { background:#fafbfc; }
.plg-date { white-space:nowrap; font-variant-numeric:tabular-nums; color:#344054; }
.plg-transaction { font-weight:700; color:#182230; overflow-wrap:anywhere; }
.plg-partner { color:#344054; overflow-wrap:anywhere; }
.plg-badge { display:inline-block; padding:4px 9px; border-radius:999px; font-size:11px; font-weight:800; white-space:nowrap; }
.plg-badge.is-expense { background:#eef2ff; color:#3b5bdb; }
.plg-badge.is-refund { background:#fff7e6; color:#b54708; }
.plg-badge.is-payment { background:#eefbf4; color:#067647; }
.plg-badge.is-withdrawal { background:#fef0f6; color:#9e2a62; }
.plg-badge.is-profit { background:#ecfdf3; color:#027a48; }
.plg-badge.is-loss { background:#fff0ee; color:#b42318; }
.plg-amount { font-weight:800; font-variant-numeric:tabular-nums; white-space:nowrap; }
.plg-amount.is-positive { color:#067647; }
.plg-amount.is-negative { color:#b42318; }
.plg-empty { padding:24px 12px; color:#667085; text-align:center; }
.plg-pager { display:flex; align-items:center; justify-content:center; gap:10px; margin-top:14px; }
.plg-page-label { font-size:12px; font-weight:700; color:#667085; }
@media (max-width:640px) {
  .plg-table, .plg-table tbody, .plg-table tr, .plg-table td { display:block; width:100%; }
  .plg-table thead { display:none; }
  .plg-table tr { margin-bottom:12px; padding:8px 12px; border:1px solid #e6eaf1; border-radius:12px; }
  .plg-table td { display:flex; justify-content:space-between; gap:14px; padding:7px 0; border-bottom:1px solid #f0f2f6; text-align:right; }
  .plg-table td:last-child { border-bottom:0; }
  .plg-table td::before { content:attr(data-label); flex:0 0 72px; color:#667085; font-size:11px; font-weight:800; letter-spacing:.04em; text-transform:uppercase; text-align:left; }
  .plg-table td > * { min-width:0; }
  .plg-amount { white-space:normal; overflow-wrap:anywhere; }
}
`;

function today() {
  return todayIso();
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

function statusTone(status) {
  if (status === "APPROVED" || status === "PARTIALLY_SETTLED" || status === "SETTLED" || status === "REIMBURSED") {
    return "is-approved";
  }
  if (status === "REJECTED" || status === "CANCELLED" || status === "REVERSED") {
    return "is-rejected";
  }
  return "";
}

// Same canonical key as the backend: 10-digit local mobile, with an optional
// 91 country code and any separators removed.
function normalizePhoneKey(phone) {
  const digits = String(phone ?? "").replace(/\D+/g, "");
  if (!digits) return null;
  const local = digits.length === 12 && digits.startsWith("91") ? digits.slice(2) : digits;
  return /^[6-9]\d{9}$/.test(local) ? local : null;
}

export default function AdminFinancePage() {
  const { user } = useAuth();
  const isSuper = user?.role === "SUPER_ADMIN";
  const [searchParams] = useSearchParams();
  const requestedTab = searchParams.get("tab");
  const tabFromUrl = TABS.some((item) => item.id === requestedTab) ? requestedTab : "overview";
  const requestedExpenseId = Number(searchParams.get("expense_id"));

  const [tab, setTab] = useState(tabFromUrl);
  const [overview, setOverview] = useState(null);
  const [partners, setPartners] = useState([]);
  const [accounts, setAccounts] = useState([]);
  const [expenseCategories, setExpenseCategories] = useState([]);
  const [transactions, setTransactions] = useState([]);
  const [transactionMeta, setTransactionMeta] = useState(null);
  const [testingSettings, setTestingSettings] = useState(null);
  const [testingForm, setTestingForm] = useState(null);
  const [expenses, setExpenses] = useState([]);
  const [expenseMeta, setExpenseMeta] = useState(null);
  const [expenseLoading, setExpenseLoading] = useState(false);
  const [expenseFilters, setExpenseFilters] = useState({ partner_id: "", status: "", from: "", to: "", page: 1 });
  // Ignore responses from older Partner Expenses filter requests so a slow
  // request cannot overwrite newer results when filters change rapidly.
  const expenseRequestRef = useRef(0);
  const [viewExpenseId, setViewExpenseId] = useState(null);
  const [deepLinkExpense, setDeepLinkExpense] = useState(null);
  const [expenseImport, setExpenseImport] = useState({ open: false, file: null, preview: null, busy: false, confirming: false, error: "" });
  const [loans, setLoans] = useState([]);
  const [shareRules, setShareRules] = useState([]);
  const [txFilters, setTxFilters] = useState({ partner_id: "", type: "", from: "", to: "", page: 1 });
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

  // Sidebar submenu links change ?tab= without unmounting this page.
  useEffect(() => {
    setTab(tabFromUrl);
  }, [tabFromUrl]);

  // WhatsApp opens the website at this URL. After login, the existing Partner
  // Expenses screen opens the referenced expense even if it is outside the
  // current list page or filters. The URL is only a locator, never authority.
  useEffect(() => {
    if (tab !== "expenses" || !Number.isInteger(requestedExpenseId) || requestedExpenseId <= 0) return;
    setViewExpenseId(requestedExpenseId);
    let alive = true;
    getFinancePartnerExpense(requestedExpenseId)
      .then((response) => {
        if (alive) setDeepLinkExpense(response.data || null);
      })
      .catch((loadError) => {
        if (alive) setError(loadError.message || "Unable to open the linked partner expense.");
      });
    return () => { alive = false; };
  }, [tab, requestedExpenseId]);

  // The authoritative link is the authenticated user's registered phone, not
  // users.id or the legacy partners.user_id column.
  const ownPhoneKey = normalizePhoneKey(user?.phone);
  const ownPartner = ownPhoneKey
    ? partners.find(
        (partner) => partner.status === "ACTIVE"
          && normalizePhoneKey(partner.phone || partner.user?.phone) === ownPhoneKey
      ) || null
    : null;

  async function refreshOptions() {
    try {
      const [partnerResponse, accountResponse, categoryResponse] = await Promise.all([
        getFinancePartners({ per_page: 100 }),
        getFinanceAccounts({ include_inactive: true }),
        getFinanceExpenseCategories()
      ]);
      setPartners(partnerResponse.data || []);
      setAccounts(accountResponse.data || []);
      setExpenseCategories(categoryResponse.data || []);
    } catch {
      // The active tab reports its own errors; options can retry on next load.
    }
  }

  async function loadExpenseList(filters) {
    const requestId = ++expenseRequestRef.current;
    setExpenseLoading(true);
    setError("");
    try {
      const response = await getFinancePartnerExpenses({
        partner_id: filters.partner_id,
        status: filters.status,
        from: filters.from,
        to: filters.to,
        page: filters.page,
        per_page: 20
      });
      if (requestId !== expenseRequestRef.current) return;
      setExpenses(response.data || []);
      setExpenseMeta(response.meta || null);
    } catch (loadError) {
      if (requestId !== expenseRequestRef.current) return;
      setError(loadError.message || "Unable to load partner expenses.");
    } finally {
      if (requestId === expenseRequestRef.current) setExpenseLoading(false);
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
        const response = await getPartnerLedger({
          partner_id: params.partner_id ?? txFilters.partner_id,
          type: params.type ?? txFilters.type,
          from: params.from ?? txFilters.from,
          to: params.to ?? txFilters.to,
          page: params.page ?? txFilters.page,
          per_page: 20
        });
        setTransactions(response.data || []);
        setTransactionMeta(response.meta || null);
      } else if (nextTab === "expenses") {
        const nextFilters = {
          partner_id: params.partner_id ?? expenseFilters.partner_id,
          status: params.status ?? expenseFilters.status,
          from: params.from ?? expenseFilters.from,
          to: params.to ?? expenseFilters.to,
          page: params.page ?? expenseFilters.page
        };
        const [, settingsResponse] = await Promise.all([
          loadExpenseList(nextFilters),
          getFinanceTestingSettings()
        ]);
        setTestingSettings(settingsResponse.data || null);
        setTestingForm({
          environment: settingsResponse.data?.environment || "PRODUCTION",
          whatsappEnabled: settingsResponse.data?.whatsappEnabled !== false
        });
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
      partnerCode: partner?.partner_code || "",
      name: partner?.name || "",
      phone: partner?.phone || "",
      email: partner?.email || "",
      joined_on: partner?.joined_on || "",
      userId: partner?.user_id ?? null,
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

  function openExpenseForm() {
    setError("");
    setNotice("");
    if (!ownPartner) {
      setError("Your registered login phone number does not match an active partner record, so you cannot submit a partner expense.");
      return;
    }
    const defaultCategory = expenseCategories.find((category) => category.expense_type === "partner") || expenseCategories[0];
    setForm({
      kind: "expense",
      // Submit the database ID; keep the name for display and older clients.
      category_id: defaultCategory?.id || "",
      expense_category: defaultCategory?.name || "",
      payment_mode: "UPI",
      funded_by: "PARTNER",
      account_id: "",
      amount: "",
      expense_date: today(),
      description: "",
      vendor_name: "",
      reference: "",
      notes: "",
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
        user_id: form.userId ?? null,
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

    if (form.kind === "expense") {
      return {
        category_id: form.category_id ? Number(form.category_id) : null,
        expense_category: form.expense_category,
        payment_mode: form.payment_mode,
        funded_by: form.funded_by,
        account_id: form.funded_by === "PARTNER" ? null : Number(form.account_id || 0) || null,
        amount: form.amount,
        expense_date: form.expense_date,
        description: form.description.trim(),
        vendor_name: form.vendor_name.trim() || null,
        reference: form.reference.trim() || null,
        notes: form.notes.trim() || null,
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
      } else if (form.kind === "expense") {
        const response = await createFinancePartnerExpense(fields);
        setNotice(response.replayed ? "Duplicate request ignored; original expense shown." : "Partner expense submitted for review by the other partner.");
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

  function applyExpenseUpdate(response) {
    const updated = response?.data;
    if (updated?.id === viewExpenseId) setDeepLinkExpense(updated);
  }

  async function downloadExpenseExcel() {
    setError("");
    setNotice("");
    try {
      await downloadPartnerExpensesExcel({
        partner_id: expenseFilters.partner_id,
        status: expenseFilters.status,
        from: expenseFilters.from,
        to: expenseFilters.to
      });
      setNotice("Expense Excel downloaded.");
    } catch (downloadError) {
      setError(downloadError.message || "Unable to download expense Excel.");
    }
  }

  function openExpenseImport() {
    setExpenseImport({ open: true, file: null, preview: null, busy: false, confirming: false, error: "" });
  }

  function closeExpenseImport() {
    setExpenseImport({ open: false, file: null, preview: null, busy: false, confirming: false, error: "" });
  }

  async function previewExpenseImport(file) {
    if (!file) return;
    setExpenseImport((current) => ({ ...current, file, busy: true, error: "", preview: null }));
    try {
      const response = await previewPartnerExpensesImport(file);
      setExpenseImport((current) => ({ ...current, busy: false, preview: response.data, error: "" }));
    } catch (previewError) {
      setExpenseImport((current) => ({ ...current, busy: false, error: previewError.message || "Unable to validate the Excel file." }));
    }
  }

  async function confirmExpenseImport() {
    const token = expenseImport.preview?.token;
    if (!token) return;
    setExpenseImport((current) => ({ ...current, confirming: true, error: "" }));
    try {
      const response = await confirmPartnerExpensesImport(token);
      closeExpenseImport();
      setNotice(`Imported ${response.data?.imported_count || 0} expense record(s) successfully.`);
      await Promise.all([refreshOptions(), load("expenses", { ...expenseFilters, page: 1 })]);
    } catch (confirmError) {
      setExpenseImport((current) => ({ ...current, confirming: false, error: confirmError.message || "Unable to import expenses." }));
    }
  }

  async function downloadExpenseImportErrorReport() {
    const token = expenseImport.preview?.token;
    if (!token) return;
    try {
      await downloadPartnerExpensesImportErrorReport(token);
    } catch (reportError) {
      setExpenseImport((current) => ({ ...current, error: reportError.message || "Unable to download the error report." }));
    }
  }

  async function approveExpense(expense) {
    if (!window.confirm(`Approve the expense "${expense.description}"?`)) return;
    setBusy(true);
    setError("");
    setNotice("");
    try {
      const response = await approveFinancePartnerExpense(expense.id);
      applyExpenseUpdate(response);
      setNotice("Partner expense approved.");
      await load(tab);
    } catch (approveError) {
      setError(approveError.message || "Unable to approve the partner expense.");
    } finally {
      setBusy(false);
    }
  }

  async function rejectExpense(expense) {
    const reason = window.prompt("Reason for rejecting this partner expense:");
    if (!reason || !reason.trim()) return;
    if (!window.confirm(`Reject the expense "${expense.description}"?`)) return;
    setBusy(true);
    setError("");
    setNotice("");
    try {
      const response = await rejectFinancePartnerExpense(expense.id, reason.trim());
      applyExpenseUpdate(response);
      setNotice("Partner expense rejected.");
      await load(tab);
    } catch (rejectError) {
      setError(rejectError.message || "Unable to reject the partner expense.");
    } finally {
      setBusy(false);
    }
  }

  async function settleExpense(expense) {
    const activeAccounts = accounts.filter((account) => account.isActive);
    if (!activeAccounts.length) {
      setError("Create an active finance account before settling a partner expense.");
      return;
    }

    const outstanding = Number(expense.outstandingAmount || 0);
    const input = window.prompt(
      `Settlement amount (outstanding ${formatCurrency(outstanding)}):`,
      Number(expense.outstandingAmount || 0).toFixed(2)
    );
    if (input === null) return;

    const amount = input.trim();
    if (!/^\d{1,12}(\.\d{1,2})?$/.test(amount) || Number(amount) <= 0 || Number(amount) > outstanding) {
      setError(`Enter an amount between 0.01 and ${formatCurrency(outstanding)}.`);
      return;
    }

    const preferred = activeAccounts.find((account) => account.id === expense.accountId) || activeAccounts[0];
    if (!window.confirm(`Settle ${formatCurrency(amount)} from ${preferred.name} to ${expense.partnerName || "this partner"}?`)) {
      return;
    }

    setBusy(true);
    setError("");
    setNotice("");
    try {
      const response = await settleFinancePartnerExpense(expense.id, {
        account_id: preferred.id,
        amount,
        settlement_date: today()
      });
      applyExpenseUpdate(response);
      setNotice("Partner expense settled. Cash reduced without a second expense.");
      await load(tab);
    } catch (settleError) {
      setError(settleError.message || "Unable to settle the partner expense.");
    } finally {
      setBusy(false);
    }
  }

  async function reverseSettlement(expense) {
    const active = (expense.settlements || []).filter((settlement) => !settlement.reversedAt);
    const latest = active[active.length - 1];
    if (!latest) {
      setError("This expense has no active settlement to reverse.");
      return;
    }
    const reason = window.prompt(`Reason for reversing the ${formatCurrency(latest.amount)} settlement on ${formatDate(latest.settlementDate)}:`);
    if (!reason || !reason.trim()) return;

    setBusy(true);
    setError("");
    setNotice("");
    try {
      const response = await reverseFinancePartnerExpenseSettlement(latest.id, reason.trim());
      applyExpenseUpdate(response);
      setNotice("Settlement reversed; the payable is restored.");
      await load(tab);
    } catch (reverseError) {
      setError(reverseError.message || "Unable to reverse the settlement.");
    } finally {
      setBusy(false);
    }
  }

  async function cancelExpense(expense) {
    const reason = window.prompt("Reason for cancelling this partner expense (optional):") ?? "";
    if (!window.confirm(`Cancel the expense "${expense.description}"?`)) return;

    setBusy(true);
    setError("");
    setNotice("");
    try {
      const response = await cancelFinancePartnerExpense(expense.id, reason.trim());
      applyExpenseUpdate(response);
      setNotice("Partner expense cancelled.");
      await load(tab);
    } catch (cancelError) {
      setError(cancelError.message || "Unable to cancel the partner expense.");
    } finally {
      setBusy(false);
    }
  }

  function updateExpenseFilters(patch) {
    const next = { ...expenseFilters, ...patch, page: 1 };
    setExpenseFilters(next);
    loadExpenseList(next);
  }

  // The shared date control never emits an empty value, so Reset is the only
  // way to clear date filters and refresh the list.
  function resetExpenseFilters() {
    updateExpenseFilters({ partner_id: "", status: "", from: "", to: "" });
  }

  function changeExpensePage(direction) {
    const next = {
      ...expenseFilters,
      page: Math.max(1, (expenseFilters.page || 1) + direction)
    };
    setExpenseFilters(next);
    loadExpenseList(next);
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

  async function saveTestingSettings(event) {
    event.preventDefault();
    if (!testingForm) return;
    setBusy(true);
    setError("");
    try {
      const response = await updateFinanceTestingSettings({
        environment: testingForm.environment,
        whatsapp_enabled: testingForm.whatsappEnabled,
        reason: "Temporary finance testing control updated"
      });
      setTestingSettings(response.data || null);
      setNotice(response.message || "Testing controls updated.");
    } catch (settingsError) {
      setError(settingsError.message || "Unable to update testing controls.");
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
    if (tab === "expenses") {
      return <button className="button button-primary" type="button" onClick={openExpenseForm}>+ New partner expense</button>;
    }
    if (tab === "loans") {
      return <button className="button button-primary" type="button" onClick={openLoanForm}>+ New loan</button>;
    }
    if (tab === "partners" && isSuper) {
      return <PartnerAddButton onClick={() => openPartnerForm()} />;
    }
    if (tab === "accounts" && isSuper) {
      return <button className="button button-primary" type="button" onClick={() => openAccountForm()}>+ New account</button>;
    }
    if (tab === "shares" && isSuper) {
      return <button className="button button-primary" type="button" onClick={openShareForm}>+ New share rule</button>;
    }
    return null;
  }

  const activeExpense = expenses.find((expense) => expense.id === viewExpenseId)
    || (deepLinkExpense?.id === viewExpenseId ? deepLinkExpense : null);

  const hasActiveExpenseFilters = Boolean(
    expenseFilters.partner_id
      || expenseFilters.status
      || expenseFilters.from
      || expenseFilters.to
      || (expenseFilters.page || 1) > 1
  );

  return (
    <AdminLayout
      title={tab === "expenses" ? "Expenses" : "Financial Management"}
      actions={actionButton()}
    >
      {error && <div className="notice error" role="alert">{error}</div>}
      {notice && <div className="notice success" role="status">{notice}</div>}

      {/* Partner add/edit is rendered by the dedicated Partners panel below so
          the rest of the finance forms stay untouched. */}
      {form && form.kind !== "partner" && (
        <form className="admin-panel admin-form fin-form" onSubmit={submit}>
          <h2>
            {form.kind === "account" && (form.id ? "Edit account" : "New finance account")}
            {form.kind === "transaction" && "Post transaction"}
            {form.kind === "expense" && "New partner expense"}
            {form.kind === "loan" && "New partner loan"}
            {form.kind === "share" && "New profit share rule"}
          </h2>

          <div className="admin-form-grid">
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
                  <IndianDateInput required value={form.transaction_date} onChange={(value) => setField("transaction_date", value)} />
                </label>
                <label className="admin-label admin-span-2">Description
                  <input type="text" required maxLength={255} value={form.description} onChange={(event) => setField("description", event.target.value)} />
                </label>
                <label className="admin-label admin-span-2">Idempotency key
                  <input type="text" maxLength={100} value={form.idempotency_key} onChange={(event) => setField("idempotency_key", event.target.value)} />
                </label>
              </>
            )}

            {form.kind === "expense" && (
              <>
                <label className="admin-label">Submitted by
                  <input type="text" readOnly value={ownPartner?.name || "No active partner linked"} />
                </label>
                <label className="admin-label">Expense category
                  <select
                    required
                    value={form.category_id}
                    onChange={(event) => {
                      const selected = expenseCategories.find((category) => String(category.id) === String(event.target.value));
                      setField("category_id", selected?.id ?? "");
                      setField("expense_category", selected?.name ?? "");
                    }}
                  >
                    {expenseCategories.map((category) => <option key={category.id} value={category.id}>{category.name}</option>)}
                  </select>
                </label>
                <label className="admin-label">Paid by
                  <select required value={form.funded_by} onChange={(event) => setField("funded_by", event.target.value)}>
                    {FUNDED_BY_OPTIONS.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                  </select>
                </label>
                <label className="admin-label">Payment method
                  <select required value={form.payment_mode} onChange={(event) => setField("payment_mode", event.target.value)}>
                    {PAYMENT_MODES.map((mode) => <option key={mode} value={mode}>{mode}</option>)}
                  </select>
                </label>
                {form.funded_by !== "PARTNER" && (
                  <label className="admin-label">Business account
                    <select required value={form.account_id} onChange={(event) => setField("account_id", event.target.value)}>
                      <option value="">Select account</option>
                      {accounts.filter((account) => account.isActive !== false).map((account) => (
                        <option key={account.id} value={account.id}>{account.name}</option>
                      ))}
                    </select>
                  </label>
                )}
                <label className="admin-label">Amount
                  <input type="text" required pattern="^\d{1,12}(\.\d{1,2})?$" value={form.amount} onChange={(event) => setField("amount", event.target.value)} />
                </label>
                <label className="admin-label">Expense date
                  <IndianDateInput required value={form.expense_date} onChange={(value) => setField("expense_date", value)} />
                </label>
                <label className="admin-label">Vendor
                  <input type="text" maxLength={150} value={form.vendor_name} onChange={(event) => setField("vendor_name", event.target.value)} />
                </label>
                <label className="admin-label">Reference / bill no.
                  <input type="text" maxLength={100} value={form.reference} onChange={(event) => setField("reference", event.target.value)} />
                </label>
                <label className="admin-label admin-span-2">Description
                  <input type="text" required maxLength={255} value={form.description} onChange={(event) => setField("description", event.target.value)} />
                </label>
                <label className="admin-label admin-span-2">Notes
                  <textarea maxLength={2000} value={form.notes} onChange={(event) => setField("notes", event.target.value)} />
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
                  <IndianDateInput required value={form.started_on} onChange={(value) => setField("started_on", value)} />
                </label>
                <label className="admin-label">Due date
                  <IndianDateInput min={form.started_on} value={form.due_on} onChange={(value) => setField("due_on", value)} />
                </label>
                <label className="admin-label">Reference
                  <input type="text" maxLength={100} value={form.reference} onChange={(event) => setField("reference", event.target.value)} />
                </label>
              </>
            )}

            {form.kind === "share" && (
              <>
                <label className="admin-label">Effective from
                  <IndianDateInput required value={form.effective_from} onChange={(value) => setField("effective_from", value)} />
                </label>
                <label className="admin-label">Effective to
                  <IndianDateInput min={form.effective_from} value={form.effective_to} onChange={(value) => setField("effective_to", value)} />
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
                      <strong>{formatCurrency(value)}</strong>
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
                          <td>{formatCurrency(account.openingBalance)}</td>
                          <td><strong>{formatCurrency(account.balance)}</strong></td>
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
                          <td>{formatDate(transaction.transactionDate)}</td>
                          <td>{transaction.transactionNumber}</td>
                          <td>{transaction.isReversal ? "Reversal" : labelize(transaction.category)}</td>
                          <td>{transaction.partnerName || "—"}</td>
                          <td>{transaction.direction}</td>
                          <td>{formatCurrency(transaction.amount)}</td>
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
          <style>{PARTNER_LEDGER_STYLES}</style>

          <section className="admin-panel">
            <div className="fin-panel-head">
              <div>
                <h2>Partner Ledger</h2>
                <p className="fin-muted">Consolidated financial transactions of both partners.</p>
              </div>
            </div>
          </section>

          <section className="admin-panel">
            <h2>Filter transactions</h2>
            <form className="admin-form-grid fin-filter-grid" onSubmit={applyFilters}>
              <label className="admin-label">Partner
                <select value={txFilters.partner_id} onChange={(event) => setTxFilters({ ...txFilters, partner_id: event.target.value })}>
                  <option value="">All partners</option>
                  {partners.map((partner) => <option key={partner.id} value={partner.id}>{partner.name}</option>)}
                </select>
              </label>
              <label className="admin-label">Transaction Type
                <select value={txFilters.type} onChange={(event) => setTxFilters({ ...txFilters, type: event.target.value })}>
                  <option value="">All types</option>
                  {PARTNER_LEDGER_TYPES.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                </select>
              </label>
              <label className="admin-label">From
                <IndianDateInput max={txFilters.to || undefined} value={txFilters.from} onChange={(value) => setTxFilters({ ...txFilters, from: value })} />
              </label>
              <label className="admin-label">To
                <IndianDateInput min={txFilters.from || undefined} value={txFilters.to} onChange={(value) => setTxFilters({ ...txFilters, to: value })} />
              </label>
              <div className="admin-label admin-label-inline">
                <button className="button button-outline" type="submit">Apply filters</button>
              </div>
            </form>
          </section>

          <section className="admin-panel">
            <div className="admin-table-wrap">
              <table className={`admin-table plg-table`}>
                <thead>
                  <tr>
                    <th>Date</th>
                    <th>Transaction</th>
                    <th>Partner</th>
                    <th>Type</th>
                    <th>Amount</th>
                  </tr>
                </thead>
                <tbody>
                  {transactions.map((row) => {
                    const negative = Number(row.sign) < 0;
                    const typeLabel = PARTNER_LEDGER_TYPES.find(([value]) => value === row.type)?.[1] || labelize(row.type);
                    return (
                      <tr key={row.id}>
                        <td className="plg-date" data-label="Date">{formatDate(row.date)}</td>
                        <td className="plg-transaction" data-label="Transaction">{row.transaction}</td>
                        <td className="plg-partner" data-label="Partner">{row.partner || "—"}</td>
                        <td data-label="Type">
                          <span className={`plg-badge is-${String(row.type).toLowerCase()}`}>{typeLabel}</span>
                        </td>
                        <td data-label="Amount">
                          <span className={`plg-amount ${negative ? "is-negative" : "is-positive"}`}>
                            {negative ? "−" : "+"}{formatCurrency(row.amount)}
                          </span>
                        </td>
                      </tr>
                    );
                  })}
                  {transactions.length === 0 && (
                    <tr><td colSpan={5} className="plg-empty">{loading ? "Loading partner ledger…" : "No posted partner transactions found."}</td></tr>
                  )}
                </tbody>
              </table>
            </div>

            <div className="plg-pager">
              <button className="button button-light" type="button" disabled={(txFilters.page || 1) <= 1} onClick={() => changePage(-1)}>Previous</button>
              <span className="plg-page-label">Page {txFilters.page || 1}{transactionMeta?.lastPage ? ` of ${transactionMeta.lastPage}` : ""}</span>
              <button
                className="button button-light"
                type="button"
                disabled={!!transactionMeta?.lastPage && (txFilters.page || 1) >= transactionMeta.lastPage}
                onClick={() => changePage(1)}
              >
                Next
              </button>
            </div>
          </section>
        </div>
      )}

      {tab === "expenses" && (
        <div className="admin-tab-panel">
          <section className="admin-panel fin-expense-filter-panel">
            <div className="fin-expense-filter-head">
              <h2>Filter partner expenses</h2>
              <div className="fin-expense-filter-head-actions">
                {expenseLoading ? (
                  <span className="fin-muted" role="status" aria-live="polite">Updating…</span>
                ) : null}
                <button className="button button-light button-small" type="button" disabled={!hasActiveExpenseFilters} onClick={resetExpenseFilters}>Reset</button>
              </div>
            </div>
            <div className="admin-form-grid fin-filter-grid fin-expense-filter-grid">
              <label className="admin-label">Partner
                <select value={expenseFilters.partner_id} onChange={(event) => updateExpenseFilters({ partner_id: event.target.value })}>
                  <option value="">All partners</option>
                  {partners.map((partner) => <option key={partner.id} value={partner.id}>{partner.name}</option>)}
                </select>
              </label>
              <label className="admin-label">Status
                <select value={expenseFilters.status} onChange={(event) => updateExpenseFilters({ status: event.target.value })}>
                  <option value="">All statuses</option>
                  <option value="DRAFT">Draft (legacy)</option>
                  <option value="SUBMITTED">Submitted</option>
                  <option value="PENDING">Pending</option>
                  <option value="APPROVED">Approved</option>
                  <option value="PARTIALLY_SETTLED">Partially settled</option>
                  <option value="SETTLED">Settled</option>
                  <option value="REIMBURSED">Reimbursed (legacy)</option>
                  <option value="REJECTED">Rejected</option>
                  <option value="CANCELLED">Cancelled</option>
                </select>
              </label>
              <label className="admin-label">From
                <div className="fin-expense-date-field">
                  <IndianDateInput max={expenseFilters.to || undefined} value={expenseFilters.from} onChange={(value) => updateExpenseFilters({ from: value })} />
                  {expenseFilters.from ? (
                    <button
                      className="fin-expense-date-clear"
                      type="button"
                      aria-label="Clear from date"
                      title="Clear from date"
                      onClick={() => updateExpenseFilters({ from: "" })}
                    >
                      ×
                    </button>
                  ) : null}
                </div>
              </label>
              <label className="admin-label">To
                <div className="fin-expense-date-field">
                  <IndianDateInput min={expenseFilters.from || undefined} value={expenseFilters.to} onChange={(value) => updateExpenseFilters({ to: value })} />
                  {expenseFilters.to ? (
                    <button
                      className="fin-expense-date-clear"
                      type="button"
                      aria-label="Clear to date"
                      title="Clear to date"
                      onClick={() => updateExpenseFilters({ to: "" })}
                    >
                      ×
                    </button>
                  ) : null}
                </div>
              </label>
            </div>
          </section>

          <section className="admin-panel fin-test-controls">
            <style>{TESTING_CONTROL_STYLES}</style>
            <div className="fin-panel-head">
              <h2>Temporary testing controls</h2>
              <div className="ftc-status">
                <span className={`ftc-chip ${testingSettings?.isTesting ? "is-testing" : ""}`}>
                  {testingSettings?.isTesting ? "Testing" : "Production"}
                </span>
                <span className={`ftc-chip ${testingSettings?.whatsappEnabled ? "is-on" : "is-off"}`}>
                  WhatsApp {testingSettings?.whatsappEnabled ? "Enabled" : "Disabled"}
                </span>
              </div>
            </div>
            <p className="fin-muted">Temporary controls only. Production requires the second partner’s approval.</p>
            {isSuper && testingForm ? (
              <form className="ftc-form" onSubmit={saveTestingSettings}>
                <label className="admin-label">Finance environment
                  <select
                    value={testingForm.environment}
                    onChange={(event) => setTestingForm({ ...testingForm, environment: event.target.value })}
                  >
                    <option value="PRODUCTION">Production</option>
                    <option value="TESTING">Testing</option>
                  </select>
                </label>
                <label className="admin-label">WhatsApp messages
                  <select
                    value={testingForm.whatsappEnabled ? "enabled" : "disabled"}
                    onChange={(event) => setTestingForm({ ...testingForm, whatsappEnabled: event.target.value === "enabled" })}
                  >
                    <option value="enabled">Enabled</option>
                    <option value="disabled">Disabled</option>
                  </select>
                </label>
                <div className="admin-label admin-label-inline">
                  <button className="button button-primary" type="submit" disabled={busy}>Save controls</button>
                </div>
              </form>
            ) : (
              <p className="fin-muted fin-small">Only a Super Admin can change these controls.</p>
            )}
          </section>

          <section className="admin-panel">
            <style>{EXPENSE_LIST_STYLES}</style>
            <style>{EXPENSE_ACTION_STYLES}</style>
            <div className="fin-panel-head">
              <h2>Partner expenses</h2>
              <div className="fin-pager">
                <button className="button button-light" type="button" onClick={downloadExpenseExcel}>Download Excel</button>
                <button className="button button-outline" type="button" onClick={openExpenseImport}>Import Excel</button>
                <button className="button button-light" type="button" disabled={(expenseFilters.page || 1) <= 1} onClick={() => changeExpensePage(-1)}>Previous</button>
                <span>Page {expenseFilters.page || 1}{expenseMeta?.lastPage ? ` of ${expenseMeta.lastPage}` : ""}</span>
                <button
                  className="button button-light"
                  type="button"
                  disabled={!!expenseMeta?.lastPage && (expenseFilters.page || 1) >= expenseMeta.lastPage}
                  onClick={() => changeExpensePage(1)}
                >
                  Next
                </button>
              </div>
            </div>

            {expenseImport.open && (
              <div className="admin-panel" style={{ margin: "12px 0", padding: "16px", border: "1px solid #dbe3ee", borderRadius: "10px", background: "#fbfdff" }}>
                <div className="fin-panel-head" style={{ marginBottom: "10px" }}>
                  <h3 style={{ margin: 0, fontSize: "16px" }}>Import Expenses from Excel</h3>
                  <button className="button button-light" type="button" onClick={closeExpenseImport}>Close</button>
                </div>
                <p className="fin-muted" style={{ marginTop: 0 }}>
                  Download the official Excel file, add new expense rows below existing records, then upload it here. Existing records are read-only.
                </p>
                <div style={{ display: "flex", gap: "8px", flexWrap: "wrap", alignItems: "center", marginBottom: "12px" }}>
                  <input
                    type="file"
                    accept=".xlsx"
                    onChange={(e) => {
                      const file = e.target.files?.[0];
                      if (file) previewExpenseImport(file);
                      e.target.value = "";
                    }}
                  />
                  <button className="button button-light" type="button" onClick={downloadExpenseExcel}>Download official Excel</button>
                  {expenseImport.preview?.error_report_available && (
                    <button className="button button-light" type="button" onClick={downloadExpenseImportErrorReport}>Download Error Report</button>
                  )}
                </div>

                {expenseImport.busy && <p className="fin-muted">Validating Excel file…</p>}
                {expenseImport.error && <p className="fin-error" style={{ marginBottom: "10px" }}>{expenseImport.error}</p>}

                {expenseImport.preview && (
                  <>
                    <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fit, minmax(140px, 1fr))", gap: "8px", marginBottom: "12px" }}>
                      {[
                        ["Total rows", expenseImport.preview.summary?.total_rows],
                        ["Existing unchanged", expenseImport.preview.summary?.existing_unchanged],
                        ["New rows", expenseImport.preview.summary?.new_rows],
                        ["Valid new", expenseImport.preview.summary?.valid_new_rows],
                        ["Invalid", expenseImport.preview.summary?.invalid_rows],
                        ["Duplicates", expenseImport.preview.summary?.duplicate_rows],
                        ["Valid total amount", formatCurrency(expenseImport.preview.summary?.valid_new_total_amount || 0)]
                      ].map(([label, value]) => (
                        <div key={label} style={{ padding: "8px 10px", border: "1px solid #e5e7eb", borderRadius: "8px", background: "#fff" }}>
                          <div style={{ fontSize: "12px", color: "#6b7280" }}>{label}</div>
                          <div style={{ fontWeight: 600 }}>{value}</div>
                        </div>
                      ))}
                    </div>

                    {expenseImport.preview.errors?.length > 0 && (
                      <div style={{ marginBottom: "12px" }}>
                        <p className="fin-error" style={{ marginBottom: "6px" }}>
                          Validation failed. The entire upload was rejected. No records were imported. Correct the errors and upload the file again.
                        </p>
                        <div style={{ maxHeight: "220px", overflow: "auto", border: "1px solid #fecaca", borderRadius: "8px" }}>
                          <table className="fin-table" style={{ margin: 0 }}>
                            <thead><tr><th>Row</th><th>Field</th><th>Submitted value</th><th>Error</th></tr></thead>
                            <tbody>
                              {expenseImport.preview.errors.slice(0, 100).map((err, idx) => (
                                <tr key={`${err.row}-${err.field}-${idx}`}>
                                  <td>{err.row}</td><td>{err.field}</td><td>{err.submitted}</td><td>{err.error}</td>
                                </tr>
                              ))}
                            </tbody>
                          </table>
                        </div>
                      </div>
                    )}

                    {expenseImport.preview.preview_rows?.length > 0 && (
                      <div style={{ marginBottom: "12px" }}>
                        <div style={{ fontWeight: 600, marginBottom: "6px" }}>Preview</div>
                        <div style={{ maxHeight: "260px", overflow: "auto", border: "1px solid #e5e7eb", borderRadius: "8px" }}>
                          <table className="fin-table" style={{ margin: 0 }}>
                            <thead><tr><th>Row</th><th>Date</th><th>Type</th><th>Category</th><th>Partner</th><th>Description</th><th>Amount</th><th>Status</th></tr></thead>
                            <tbody>
                              {expenseImport.preview.preview_rows.slice(0, 100).map((row, idx) => (
                                <tr key={`${row.row}-${idx}`}>
                                  <td>{row.row}</td>
                                  <td>{row.expense_date}</td>
                                  <td>{row.expense_type}</td>
                                  <td>{row.category}</td>
                                  <td>{row.partner}</td>
                                  <td>{row.description}</td>
                                  <td>{row.amount}</td>
                                  <td>{row.status === "VALID_NEW" ? "Valid new" : row.status === "EXISTING_UNCHANGED" ? "Existing" : "Invalid"}</td>
                                </tr>
                              ))}
                            </tbody>
                          </table>
                        </div>
                      </div>
                    )}

                    {expenseImport.preview.can_confirm && (
                      <div style={{ display: "flex", gap: "8px", alignItems: "center", flexWrap: "wrap" }}>
                        <button className="button button-primary" type="button" disabled={expenseImport.confirming} onClick={confirmExpenseImport}>
                          {expenseImport.confirming ? "Importing…" : `Confirm Import (${expenseImport.preview.summary?.valid_new_rows || 0} new)`}
                        </button>
                        <span className="fin-muted">Only new manual expense records will be inserted. Existing records will not be changed.</span>
                      </div>
                    )}
                  </>
                )}
              </div>
            )}

            {expenses.length === 0 ? (
              <p className="fin-muted">No partner expenses found.</p>
            ) : (
              <>
                <div className="expl-cards">
                  {expenses.map((expense) => (
                    <article className="expl-card" key={`card-${expense.id}`}>
                      <div className="expl-card-top">
                        <div>
                          <div className="expl-id">Expense #{expense.id}</div>
                          <div className="expl-amount">{formatCurrency(expense.amount)}</div>
                        </div>
                        <span className={`expl-status ${statusTone(expense.status)}`}>
                          {(expense.approvalResponse || expense.status || "—").replace(/_/g, " ")}
                        </span>
                      </div>
                      {expense.isTest && <div className="expl-test">Test mode · self-approved</div>}
                      <p className="expl-desc">{expense.description || "—"}</p>
                      <p className="expl-meta">
                        {formatDate(expense.expenseDate)} · {expense.partnerName || "—"}
                        {expense.reference && <span className="expl-ref"> · Ref: {expense.reference}</span>}
                      </p>
                      {expense.expectedApproverName && <p className="expl-meta">Approver: {expense.expectedApproverName}</p>}
                      <div className="expl-card-actions">
                        <ExpenseActions
                          expense={expense}
                          busy={busy}
                          canManageSettlements={isSuper}
                          onView={() => setViewExpenseId(expense.id)}
                          onApprove={() => approveExpense(expense)}
                          onReject={() => rejectExpense(expense)}
                          onSettle={() => settleExpense(expense)}
                          onReverse={() => reverseSettlement(expense)}
                          onCancel={() => cancelExpense(expense)}
                        />
                      </div>
                    </article>
                  ))}
                </div>

                <table className="expl-table">
                  <thead>
                    <tr>
                      <th>ID</th><th>Description</th><th>Amount</th><th>Date</th><th>Submitted by</th><th>Approval status</th><th>Actions</th>
                    </tr>
                  </thead>
                  <tbody>
                    {expenses.map((expense) => (
                      <tr key={`row-${expense.id}`}>
                        <td>#{expense.id}</td>
                        <td><div className="expl-desc">{expense.description || "—"}</div></td>
                        <td><strong>{formatCurrency(expense.amount)}</strong></td>
                        <td>{formatDate(expense.expenseDate)}</td>
                        <td>{expense.partnerName || "—"}</td>
                        <td>
                          <span className={`expl-status ${statusTone(expense.status)}`}>
                            {(expense.approvalResponse || expense.status || "—").replace(/_/g, " ")}
                          </span>
                          {expense.isTest && <div className="expl-test">Test mode · self-approved</div>}
                          {expense.expectedApproverName && <div className="fin-muted fin-small">Reviews: {expense.expectedApproverName}</div>}
                        </td>
                        <td>
                          <ExpenseActions
                            expense={expense}
                            busy={busy}
                            canManageSettlements={isSuper}
                            onView={() => setViewExpenseId(expense.id)}
                            onApprove={() => approveExpense(expense)}
                            onReject={() => rejectExpense(expense)}
                            onSettle={() => settleExpense(expense)}
                            onReverse={() => reverseSettlement(expense)}
                            onCancel={() => cancelExpense(expense)}
                          />
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </>
            )}

            <ExpenseDetailsDrawer
              expense={activeExpense}
              onClose={() => setViewExpenseId(null)}
              busy={busy}
              onApprove={() => approveExpense(activeExpense)}
              onReject={() => rejectExpense(activeExpense)}
              onSettle={() => settleExpense(activeExpense)}
              onReverse={() => reverseSettlement(activeExpense)}
              onCancel={() => cancelExpense(activeExpense)}
              canManageSettlements={isSuper}
            />
          </section>
        </div>
      )}

      {tab === "partners" && (
        <div className="admin-tab-panel">
          <PartnersPanel
            partners={partners}
            isSuper={isSuper}
            loading={loading}
            busy={busy}
            form={form && form.kind === "partner" ? form : null}
            onSubmit={submit}
            onCancel={() => setForm(null)}
            onField={setField}
            onEdit={openPartnerForm}
            onToggle={togglePartner}
          />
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
                      <td>{formatCurrency(account.openingBalance)}</td>
                      <td><strong>{formatCurrency(account.balance)}</strong></td>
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
                      <td>{formatCurrency(loan.principal)}</td>
                      <td>{formatCurrency(loan.outstandingPrincipal)}</td>
                      <td>{loan.status}</td>
                      <td>{formatDate(loan.startedOn)}</td>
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
                      <td>{formatDate(rule.effectiveFrom)}</td>
                      <td>{formatDate(rule.effectiveTo) || "Open ended"}</td>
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
