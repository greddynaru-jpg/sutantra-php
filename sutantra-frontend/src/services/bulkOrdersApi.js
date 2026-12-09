// Bulk Orders API helper.
//
// Kept isolated from the shared api.js client so the Bulk Orders module does
// not alter any other module's networking behavior. It reuses the existing
// bearer-token storage only.
import { getToken } from "./api";

const API_BASE_URL = (import.meta.env.VITE_API_BASE_URL || "").replace(/\/$/, "");

function authHeaders(accept = "application/json") {
  const token = getToken();
  return {
    Accept: accept,
    ...(token ? { Authorization: `Bearer ${token}` } : {})
  };
}

async function parseError(response) {
  let message = "The request could not be completed. Please try again.";
  let errors = null;

  try {
    const payload = await response.json();
    if (payload?.message) message = payload.message;
    if (payload?.errors) errors = payload.errors;
  } catch {
    // Non-JSON error body: keep the fallback message.
  }

  throw Object.assign(new Error(message), { status: response.status, errors });
}

function toQuery(params) {
  const search = new URLSearchParams();

  Object.entries(params || {}).forEach(([key, value]) => {
    if (value === null || value === undefined || value === "") return;
    search.set(key, String(value));
  });

  const query = search.toString();
  return query ? `?${query}` : "";
}

async function jsonRequest(path, { method = "GET", body } = {}) {
  let response;

  try {
    response = await fetch(`${API_BASE_URL}${path}`, {
      method,
      headers: {
        ...authHeaders(),
        ...(body !== undefined ? { "Content-Type": "application/json" } : {})
      },
      body: body !== undefined ? JSON.stringify(body) : undefined
    });
  } catch {
    throw new Error("Could not connect to the Sutantra Foods service. Please check the backend and try again.");
  }

  if (!response.ok) {
    await parseError(response);
  }

  if (response.status === 204) return null;

  const text = await response.text();
  return text ? JSON.parse(text) : null;
}

export function getBulkOrders(params = {}) {
  return jsonRequest(`/api/admin/bulk-orders${toQuery(params)}`);
}

export function getBulkOrder(id) {
  return jsonRequest(`/api/admin/bulk-orders/${encodeURIComponent(id)}`);
}

export function createBulkOrder(fields) {
  return jsonRequest("/api/admin/bulk-orders", { method: "POST", body: fields });
}

export function updateBulkOrder(id, fields) {
  return jsonRequest(`/api/admin/bulk-orders/${encodeURIComponent(id)}`, {
    method: "PUT",
    body: fields
  });
}

export function deleteBulkOrder(id) {
  return jsonRequest(`/api/admin/bulk-orders/${encodeURIComponent(id)}`, { method: "DELETE" });
}

export function getBulkOrderInvoice(id) {
  return jsonRequest(`/api/admin/bulk-orders/${encodeURIComponent(id)}/invoice`);
}

async function fetchInvoicePdf(id, action) {
  let response;

  try {
    response = await fetch(
      `${API_BASE_URL}/api/admin/bulk-orders/${encodeURIComponent(id)}/invoice/${action}`,
      { headers: authHeaders("application/pdf") }
    );
  } catch {
    throw new Error("Could not connect to the Sutantra Foods service. Please check the backend and try again.");
  }

  if (!response.ok) {
    await parseError(response);
  }

  return response.blob();
}

export async function downloadBulkOrderInvoice(id, invoiceNumber) {
  const blob = await fetchInvoicePdf(id, "download");
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");

  link.href = url;
  link.download = `BulkOrder-${invoiceNumber || "invoice"}.pdf`;
  document.body.appendChild(link);
  link.click();
  link.remove();

  setTimeout(() => URL.revokeObjectURL(url), 60000);
}

export async function openBulkOrderInvoicePdf(id) {
  const blob = await fetchInvoicePdf(id, "pdf");
  const url = URL.createObjectURL(blob);
  const win = window.open(url, "_blank");

  if (!win) {
    URL.revokeObjectURL(url);
    throw new Error("Your browser blocked the invoice window. Please allow pop-ups and try again.");
  }

  win.opener = null;
  setTimeout(() => URL.revokeObjectURL(url), 120000);
}
