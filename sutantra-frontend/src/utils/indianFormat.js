// SUTANTRA regional formatting (single source of truth for India conventions).
//
// API values stay as YYYY-MM-DD / UTC ISO strings. Every conversion below is
// presentation-only, performed in Asia/Kolkata so a business date never shifts
// because the server stores timestamps in UTC.

const IST = "Asia/Kolkata";

function toDate(value) {
  if (value === null || value === undefined || value === "") return null;
  const date = value instanceof Date ? value : new Date(value);
  return Number.isNaN(date.getTime()) ? null : date;
}

function istParts(value) {
  const parts = new Intl.DateTimeFormat("en-GB", {
    timeZone: IST,
    day: "2-digit",
    month: "2-digit",
    year: "numeric"
  }).formatToParts(value);
  const part = (type) => parts.find((item) => item.type === type)?.value || "";
  return { day: part("day"), month: part("month"), year: part("year") };
}

/** 18/11/2026 */
export function formatDate(value) {
  const date = toDate(value);
  if (!date) return "";
  const { day, month, year } = istParts(date);
  return `${day}/${month}/${year}`;
}

/** 18/11/2026, 05:30 PM (IST) */
export function formatDateTime(value) {
  const date = toDate(value);
  if (!date) return "";
  const time = new Intl.DateTimeFormat("en-US", {
    timeZone: IST,
    hour: "2-digit",
    minute: "2-digit",
    hour12: true
  }).format(date);
  return `${formatDate(date)}, ${time}`;
}

/** IST calendar date as YYYY-MM-DD for API payloads and native date state. */
export function todayIso() {
  const { year, month, day } = istParts(new Date());
  return `${year}-${month}-${day}`;
}

/** ₹1,00,000.00 */
export function formatCurrency(value, fractionDigits = 2) {
  return new Intl.NumberFormat("en-IN", {
    style: "currency",
    currency: "INR",
    minimumFractionDigits: fractionDigits,
    maximumFractionDigits: fractionDigits
  }).format(Number(value) || 0);
}

/** YYYY-MM-DD (or an ISO timestamp) -> DD/MM/YYYY for a text date control. */
export function formatDateInput(value) {
  if (!value) return "";
  const match = String(value).slice(0, 10).match(/^(\d{4})-(\d{2})-(\d{2})$/);
  return match ? `${match[3]}/${match[2]}/${match[1]}` : "";
}

/** DD/MM/YYYY -> YYYY-MM-DD, rejecting impossible calendar dates. */
export function parseIndianDate(value) {
  const match = String(value ?? "").trim().match(/^(\d{2})\/(\d{2})\/(\d{4})$/);
  if (!match) return null;

  const [, dd, mm, yyyy] = match;
  const day = Number(dd);
  const month = Number(mm);
  const year = Number(yyyy);
  if (month < 1 || month > 12 || day < 1 || day > 31) return null;

  const check = new Date(Date.UTC(year, month - 1, day));
  if (
    check.getUTCFullYear() !== year ||
    check.getUTCMonth() !== month - 1 ||
    check.getUTCDate() !== day
  ) {
    return null;
  }

  return `${yyyy}-${mm}-${dd}`;
}

/** FY containing a date, labelled like "2026-27" (1 April – 31 March). */
export function financialYearLabel(value) {
  const date = toDate(value) || new Date();
  const { year, month } = istParts(date);
  const start = Number(month) >= 4 ? Number(year) : Number(year) - 1;
  return `${start}-${String((start + 1) % 100).padStart(2, "0")}`;
}

/** Boundaries of an Indian FY, optionally narrowed to quarter 1–4. */
export function financialYearRange(financialYear, quarter) {
  const startYear = Number(String(financialYear ?? "").slice(0, 4));
  if (!Number.isFinite(startYear)) return { from: "", to: "" };

  const startMonthIndex = quarter ? 3 + (Number(quarter) - 1) * 3 : 3;
  const monthCount = quarter ? 3 : 12;
  const from = new Date(Date.UTC(startYear, startMonthIndex, 1));
  const to = new Date(Date.UTC(startYear, startMonthIndex + monthCount, 0));

  return {
    from: from.toISOString().slice(0, 10),
    to: to.toISOString().slice(0, 10)
  };
}
