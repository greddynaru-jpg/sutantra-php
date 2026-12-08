import { useCallback, useEffect, useState } from "react";
import { Link, useLocation, useNavigate, useSearchParams } from "react-router-dom";
import AdminLayout from "../components/AdminLayout";
import IndianDateInput from "../components/IndianDateInput";
import PartnerTransactionIcon from "../components/PartnerTransactionIcon";
import {
  createPartnerContribution,
  createPartnerReimbursement,
  createPartnerWithdrawal,
  getPartnerTransactionOptions,
} from "../services/api";
import { todayIso } from "../utils/indianFormat";
import { fieldErrorsOf, messageOf, PAYMENT_METHODS, typeLabel } from "../utils/partnerTransactions";
import "../styles/partner-transactions.css";

const FIELD_KEYS = {
  partnerId: ["partner_id"],
  amount: ["amount"],
  transactionDate: ["transaction_date"],
  description: ["description"],
  paymentAmount: ["payment_amount"],
  paymentDate: ["payment_date"],
  paymentMethod: ["payment_method"],
  accountId: ["account_id"],
  transactionReference: ["transaction_reference"],
};

function requestId() {
  if (typeof crypto !== "undefined" && typeof crypto.randomUUID === "function") {
    return crypto.randomUUID();
  }
  return `${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

function emptyForm(type) {
  return {
    partnerId: "",
    amount: "",
    transactionDate: todayIso(),
    description: "",
    paymentAmount: "",
    paymentDate: todayIso(),
    paymentMethod: "CASH",
    accountId: "",
    transactionReference: "",
    includePayment: true,
    requestId: type === "REIMBURSEMENT" ? requestId() : "",
  };
}

export default function AdminPartnerTransactionFormPage() {
  const [searchParams] = useSearchParams();
  const navigate = useNavigate();
  const location = useLocation();
  const origin = ["WITHDRAWALS", "CONTRIBUTIONS"].includes(location.state?.origin)
    ? location.state.origin
    : null;
  const rawType = (searchParams.get("type") || "CONTRIBUTION").toUpperCase();
  const type = ["CONTRIBUTION", "WITHDRAWAL", "REIMBURSEMENT"].includes(rawType) ? rawType : "CONTRIBUTION";

  const [options, setOptions] = useState({ partners: [], accounts: [] });
  const [form, setForm] = useState(() => emptyForm(type));
  const [fieldErrors, setFieldErrors] = useState({});
  const [error, setError] = useState("");
  const [errorDetail, setErrorDetail] = useState("");
  const [saving, setSaving] = useState(false);

  const loadOptions = useCallback(async () => {
    try {
      const response = await getPartnerTransactionOptions();
      setOptions(response?.data || { partners: [], accounts: [] });
    } catch (e) {
      setError("Could not load partners and accounts.");
      setErrorDetail(messageOf(e, "Please refresh and try again."));
    }
  }, []);

  useEffect(() => { loadOptions(); }, [loadOptions]);

  function update(key, value) {
    setForm((current) => ({ ...current, [key]: value }));
    setFieldErrors((current) => ({ ...current, [key]: undefined }));
  }

  async function submit(event) {
    event.preventDefault();
    if (saving) return;
    setSaving(true);
    setError("");
    setErrorDetail("");
    setFieldErrors({});

    const payload = {
      partner_id: form.partnerId,
      amount: form.amount,
      transaction_date: form.transactionDate,
      description: form.description,
    };

    if (type === "REIMBURSEMENT") {
      payload.payment_date = form.transactionDate;
      payload.payment_method = form.paymentMethod;
      payload.account_id = form.accountId;
      payload.transaction_reference = form.transactionReference;
      payload.request_id = form.requestId;
    } else if (form.includePayment && type !== "WITHDRAWAL") {
      // Withdrawals are created PENDING; payment is only allowed after approval.
      payload.payment_amount = form.paymentAmount || form.amount;
      payload.payment_date = form.paymentDate;
      payload.payment_method = form.paymentMethod;
      payload.account_id = form.accountId;
      payload.transaction_reference = form.transactionReference;
    }

    try {
      const create = type === "CONTRIBUTION" ? createPartnerContribution
        : type === "WITHDRAWAL" ? createPartnerWithdrawal
          : createPartnerReimbursement;
      const response = await create(payload);
      const id = response?.data?.id;
      if (type === "REIMBURSEMENT") {
        navigate("/admin/partner-transactions/reimbursements", {
          state: { notice: "Reimbursement recorded successfully." },
        });
      } else {
        navigate(id ? `/admin/partner-transactions/${id}` : "/admin/partner-transactions", {
          state: {
            notice: `${typeLabel(type)} recorded successfully.`,
            ...(origin ? { origin } : {}),
          },
        });
      }
    } catch (e) {
      setError(`Could not record the ${typeLabel(type).toLowerCase()}.`);
      setErrorDetail(messageOf(e, "Please review the highlighted fields."));
      setFieldErrors(fieldErrorsOf(e, FIELD_KEYS));
    } finally {
      setSaving(false);
    }
  }

  return (
    <AdminLayout title={`Record ${typeLabel(type)}`} activeGroup="financial">
      <div className="ptx-page">
        <section className="ptx-heading">
          <div>
            <h2 className="ptx-title">Record {typeLabel(type)}</h2>
            <p className="ptx-subtitle">
              {type === "CONTRIBUTION" && "Record money received from a partner."}
              {type === "WITHDRAWAL" && "Submit a withdrawal for the other authorized partner's approval."}
              {type === "REIMBURSEMENT" && "Record a partner-level reimbursement against the outstanding balance."}
            </p>
          </div>
          <Link
            to={type === "REIMBURSEMENT" ? "/admin/partner-transactions/reimbursements" : "/admin/partner-transactions"}
            className="ptx-btn ptx-btn-secondary"
          >
            <PartnerTransactionIcon name="back" /> Back to list
          </Link>
        </section>

        {error && (
          <div className="ptx-alert ptx-alert-error">
            <span>{error}</span>
            {errorDetail && <span className="ptx-alert-detail">{errorDetail}</span>}
          </div>
        )}

        <form onSubmit={submit}>
          <section className="ptx-panel">
            <div className="ptx-panel-head">
              <h3 className="ptx-panel-title">Transaction details</h3>
            </div>
            <div className="ptx-form-grid">
              <div className="ptx-field">
                <label className="ptx-field-label">Partner</label>
                <select
                  className="ptx-select"
                  value={form.partnerId}
                  onChange={(e) => update("partnerId", e.target.value)}
                  required={type === "REIMBURSEMENT"}
                >
                  <option value="">Select partner</option>
                  {(options.partners || []).map((partner) => (
                    <option key={partner.id} value={partner.id}>{partner.name}</option>
                  ))}
                </select>
                {fieldErrors.partnerId && <span className="ptx-field-error">{fieldErrors.partnerId}</span>}
              </div>

              <div className="ptx-field">
                <label className="ptx-field-label">
                  {type === "REIMBURSEMENT" ? "Reimbursement date" : "Transaction date"}
                </label>
                <IndianDateInput
                  className="ptx-input"
                  value={form.transactionDate}
                  onChange={(v) => update("transactionDate", v)}
                  aria-label={type === "REIMBURSEMENT" ? "Reimbursement date" : "Transaction date"}
                  required={type === "REIMBURSEMENT"}
                />
                {fieldErrors.transactionDate && <span className="ptx-field-error">{fieldErrors.transactionDate}</span>}
              </div>

              <div className="ptx-field">
                <label className="ptx-field-label">
                  {type === "REIMBURSEMENT" ? "Reimbursement amount" : `${typeLabel(type)} amount`}
                </label>
                <input
                  className="ptx-input"
                  inputMode="decimal"
                  placeholder="0.00"
                  value={form.amount}
                  onChange={(e) => update("amount", e.target.value)}
                  required={type === "REIMBURSEMENT"}
                />
                {fieldErrors.amount && <span className="ptx-field-error">{fieldErrors.amount}</span>}
              </div>

              <div className="ptx-field">
                <label className="ptx-field-label">{type === "REIMBURSEMENT" ? "Description / notes" : "Description"}</label>
                <input className="ptx-input" placeholder="Optional note" value={form.description} onChange={(e) => update("description", e.target.value)} />
                {fieldErrors.description && <span className="ptx-field-error">{fieldErrors.description}</span>}
              </div>
            </div>
          </section>

          {type !== "WITHDRAWAL" && (
            <section className="ptx-panel" style={{ marginTop: 14 }}>
              <div className="ptx-panel-head">
                <h3 className="ptx-panel-title">Payment details</h3>
                {type !== "REIMBURSEMENT" && (
                  <label style={{ display: "flex", alignItems: "center", gap: 7, fontSize: 12 }}>
                    <input type="checkbox" checked={form.includePayment} onChange={(e) => update("includePayment", e.target.checked)} />
                    Record payment now
                  </label>
                )}
              </div>
              {(type === "REIMBURSEMENT" || form.includePayment) && (
                <div className="ptx-form-grid">
                  {type !== "REIMBURSEMENT" && (
                    <>
                      <div className="ptx-field">
                        <label className="ptx-field-label">Payment date</label>
                        <IndianDateInput className="ptx-input" value={form.paymentDate} onChange={(v) => update("paymentDate", v)} aria-label="Payment date" />
                        {fieldErrors.paymentDate && <span className="ptx-field-error">{fieldErrors.paymentDate}</span>}
                      </div>
                      <div className="ptx-field">
                        <label className="ptx-field-label">Payment amount</label>
                        <input className="ptx-input" inputMode="decimal" placeholder="Defaults to full amount" value={form.paymentAmount} onChange={(e) => update("paymentAmount", e.target.value)} />
                        {fieldErrors.paymentAmount && <span className="ptx-field-error">{fieldErrors.paymentAmount}</span>}
                      </div>
                    </>
                  )}
                  <div className="ptx-field">
                    <label className="ptx-field-label">Payment method</label>
                    <select
                      className="ptx-select"
                      value={form.paymentMethod}
                      onChange={(e) => update("paymentMethod", e.target.value)}
                      required={type === "REIMBURSEMENT"}
                    >
                      {PAYMENT_METHODS.map((method) => <option key={method} value={method}>{method}</option>)}
                    </select>
                    {fieldErrors.paymentMethod && <span className="ptx-field-error">{fieldErrors.paymentMethod}</span>}
                  </div>
                  <div className="ptx-field">
                    <label className="ptx-field-label">Business account</label>
                    <select
                      className="ptx-select"
                      value={form.accountId}
                      onChange={(e) => update("accountId", e.target.value)}
                      required={type === "REIMBURSEMENT"}
                    >
                      <option value="">Select account</option>
                      {(options.accounts || []).map((account) => (
                        <option key={account.id} value={account.id}>{account.name} ({account.type})</option>
                      ))}
                    </select>
                    {fieldErrors.accountId && <span className="ptx-field-error">{fieldErrors.accountId}</span>}
                  </div>
                  <div className="ptx-field ptx-full">
                    <label className="ptx-field-label">Transaction reference</label>
                    <input className="ptx-input" placeholder="Optional reference" value={form.transactionReference} onChange={(e) => update("transactionReference", e.target.value)} />
                    {fieldErrors.transactionReference && <span className="ptx-field-error">{fieldErrors.transactionReference}</span>}
                  </div>
                </div>
              )}
            </section>
          )}

          {type === "WITHDRAWAL" && (
            <section className="ptx-panel" style={{ marginTop: 14 }}>
              <div className="ptx-history-note" style={{ padding: 16 }}>
                The withdrawal is created as <strong>PENDING</strong>. After the other authorized partner approves it, payment can be recorded from the transaction detail page.
              </div>
            </section>
          )}

          <div className="ptx-form-footer">
            <Link
              to={type === "REIMBURSEMENT" ? "/admin/partner-transactions/reimbursements" : "/admin/partner-transactions"}
              className="ptx-btn ptx-btn-secondary"
            >
              Cancel
            </Link>
            <button type="submit" className="ptx-btn ptx-btn-primary" disabled={saving}>
              {saving && <span className="ptx-spinner" />}
              {saving ? "Saving..." : `Record ${typeLabel(type)}`}
            </button>
          </div>
        </form>
      </div>
    </AdminLayout>
  );
}
