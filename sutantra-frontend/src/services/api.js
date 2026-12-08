// Sutantra Foods API client (Laravel backend, bearer-token auth).
//
// The backend returns Laravel resource payloads wrapped as { data: ... };
// this client unwraps them so components receive plain arrays/objects
// (the same shape the legacy Java frontend used).

const API_BASE_URL = (import.meta.env.VITE_API_BASE_URL || "").replace(/\/$/, "");

const TOKEN_KEY = "sutantra_token";

export function getToken() {
  return localStorage.getItem(TOKEN_KEY) || "";
}

export function setToken(token) {
  if (token) {
    localStorage.setItem(TOKEN_KEY, token);
  } else {
    localStorage.removeItem(TOKEN_KEY);
  }
}

/**
 * Build a URL for a media file. Database rows store relative references like
 * "products/abc.webp"; files are served through /api/media/{reference}.
 * Segments are encoded individually so slashes stay literal (some production
 * proxies reject %2F).
 */
export function mediaUrl(path) {
  if (!path) return "";
  if (/^https?:\/\//i.test(path) || path.startsWith("data:")) return path;
  const normalized = path.replace(/^\/+/, "").replace(/^api\/media\//, "");
  const encoded = normalized.split("/").map((segment) => encodeURIComponent(segment)).join("/");
  return `${API_BASE_URL}/api/media/${encoded}`;
}

async function request(path, options = {}) {
  const { unwrapData = true, ...fetchOptions } = options;
  const isFormData = typeof FormData !== "undefined" && fetchOptions.body instanceof FormData;

  let response;
  try {
    response = await fetch(`${API_BASE_URL}${path}`, {
      ...fetchOptions,
      headers: {
        Accept: "application/json",
        ...(fetchOptions.body && !isFormData ? { "Content-Type": "application/json" } : {}),
        ...(getToken() ? { Authorization: `Bearer ${getToken()}` } : {}),
        ...fetchOptions.headers
      }
    });
  } catch {
    throw new Error(
      "Could not connect to the Sutantra Foods service. Check that the backend is running and try again."
    );
  }

  const text = await response.text();
  let payload = null;
  if (text) {
    try {
      payload = JSON.parse(text);
    } catch {
      payload = null;
    }
  }

  if (!response.ok) {
    const statusMessages = {
      400: "Please check the information you entered.",
      401: "Please log in to continue.",
      403: "You do not have permission to perform this action.",
      404: "The requested resource could not be found.",
      405: "This action is not available right now.",
      409: "Email or phone number is already registered.",
      422: "Please check the information you entered.",
      429: "Too many requests. Please wait a moment and try again.",
      500: "The service encountered a problem. Please try again.",
      502: "The service could not complete the request. Please try again.",
      503: "The service is temporarily unavailable. Please try again.",
      504: "The service took too long to respond. Please try again."
    };

    const firstValidationError = Object.values(payload?.errors || {})[0]?.[0];
    const message =
      payload?.message ||
      firstValidationError ||
      statusMessages[response.status] ||
      "The request could not be completed. Please try again.";

    throw Object.assign(new Error(message), { status: response.status, payload });
  }

  // Unwrap the standard Laravel resource envelope, when present. Paginated
  // collections opt out so their current_page/last_page/total metadata is not
  // discarded along with the envelope.
  if (
    unwrapData &&
    payload &&
    typeof payload === "object" &&
    !Array.isArray(payload) &&
    "data" in payload
  ) {
    return payload.data;
  }
  return payload;
}

// ── Authentication ────────────────────────────────────────────────
// Password-only login; the identifier is a registered email OR phone number.

export function loginUser(identifier, password) {
  return request("/api/auth/login", {
    method: "POST",
    body: JSON.stringify({ identifier, password })
  });
}

// Step 1 of the two-step login flow ("Get Verification Code"). Validates that
// the identifier belongs to a registered account. No code is delivered yet;
// real OTP delivery will replace this call later.
export function requestVerificationCode(identifier) {
  return request("/api/auth/request-code", {
    method: "POST",
    body: JSON.stringify({ identifier })
  });
}

// Step 2: verify the WhatsApp OTP and obtain the Sanctum login token.
export function verifyOtpLogin(identifier, verificationCode) {
  return request("/api/auth/verify-otp", {
    method: "POST",
    body: JSON.stringify({ identifier, verification_code: verificationCode })
  });
}

export function registerUser(user) {
  return request("/api/auth/register", {
    method: "POST",
    body: JSON.stringify(user)
  });
}

export function getCurrentUser() {
  return request("/api/auth/me").then((payload) => payload?.user ?? payload);
}

export function updateProfile(profile) {
  return request("/api/auth/profile", {
    method: "PUT",
    body: JSON.stringify(profile)
  }).then((payload) => payload?.user ?? payload);
}

export function logoutUser() {
  return request("/api/auth/logout", { method: "POST" });
}

// ── Public catalog & homepage ─────────────────────────────────────

export function getProductCategories() {
  return request("/api/catalog/categories");
}

export function getActiveBanners() {
  return request("/api/catalog/banners");
}

export function getActiveOffers() {
  return request("/api/catalog/offers");
}

export function getVision() {
  return request("/api/catalog/vision");
}

export function getLogo() {
  return request("/api/catalog/logo");
}

export function getActiveTeamMembers() {
  return request("/api/catalog/team");
}

export function getPublishedPolicies() {
  return request("/api/catalog/policies");
}

export function getPublishedPolicy(slug) {
  return request(`/api/catalog/policies/${encodeURIComponent(slug)}`);
}

export function getProducts() {
  return request("/api/catalog/products");
}

export function getProductsByCategory(categoryId) {
  return request(`/api/catalog/products?category_id=${encodeURIComponent(categoryId)}`);
}

// Public read-only status masters (DB-driven display)
export function getCatalogOrderStatuses() {
  return request("/api/catalog/order-statuses");
}

export function getCatalogPaymentStatuses() {
  return request("/api/catalog/payment-statuses");
}

// ── Cart (planned phase; endpoints land with the orders/phase work) ─

export function getCart() {
  return request("/api/cart");
}

export function addToCart(productId, quantity = 1) {
  return request(`/api/cart/items?productId=${productId}&quantity=${quantity}`, {
    method: "POST"
  });
}

export function increaseCartItemQuantity(itemId) {
  return request(`/api/cart/items/${itemId}/increase`, { method: "PATCH" });
}

export function decreaseCartItemQuantity(itemId) {
  return request(`/api/cart/items/${itemId}/decrease`, { method: "PATCH" });
}

export function removeCartItem(itemId) {
  return request(`/api/cart/items/${itemId}`, { method: "DELETE" });
}

export function clearCart() {
  return request("/api/cart", { method: "DELETE" });
}

// ── Checkout ──────────────────────────────────────────────────────
//
// Only the PIN code / address is sent; prices, delivery charges and totals
// are always calculated by the backend.

export function getCheckoutQuote(pincode, offerCode = "") {
  return request("/api/checkout/quote", {
    method: "POST",
    body: JSON.stringify({ pincode, offer_code: offerCode || undefined })
  });
}

export function createOrder(fields) {
  return request("/api/orders", {
    method: "POST",
    body: JSON.stringify(fields)
  });
}

export function payCheckout(payload) {
  return request("/api/checkout/pay", {
    method: "POST",
    body: JSON.stringify(payload)
  });
}

export function getOrders(params = {}) {
  const query = new URLSearchParams();
  if (params.page) query.set("page", params.page);
  const qs = query.toString();
  return request(`/api/orders${qs ? `?${qs}` : ""}`);
}

export function cancelCustomerOrder(orderId) {
  return request(`/api/orders/${encodeURIComponent(orderId)}/cancel`, {
    method: "POST",
    unwrapData: false
  });
}

// Admin Orders
function adminOrderQuery(params = {}) {
  const query = new URLSearchParams();
  if (params.search) query.set("search", params.search);
  if (params.status) query.set("status", params.status);
  if (params.date) query.set("date", params.date);
  if (params.period) query.set("period", params.period);
  if (params.anchor) query.set("anchor", params.anchor);
  if (params.dateFrom) query.set("date_from", params.dateFrom);
  if (params.dateTo) query.set("date_to", params.dateTo);
  if (params.page) query.set("page", params.page);
  if (params.perPage) query.set("per_page", params.perPage);
  return query.toString();
}

export function getAdminOrders(params = {}) {
  const qs = adminOrderQuery(params);
  return request(`/api/admin/orders${qs ? `?${qs}` : ""}`, { unwrapData: false });
}

export function getAdminOrdersAnalytics(params = {}) {
  const qs = adminOrderQuery(params);
  return request(`/api/admin/orders/analytics${qs ? `?${qs}` : ""}`);
}

export function getAdminOrder(id) {
  return request(`/api/admin/orders/${id}`);
}

export function updateAdminOrderStatus(id, status) {
  return request(`/api/admin/orders/${id}/status`, {
    method: "PATCH",
    body: JSON.stringify({ status })
  });
}

// Admin Order Statuses (DB-driven master: order_status_master)
function statusQuery(params = {}) {
  const query = new URLSearchParams();
  if (params.search) query.set("search", params.search);
  if (params.active !== undefined && params.active !== null && params.active !== "") query.set("active", params.active);
  if (params.page) query.set("page", params.page);
  if (params.perPage) query.set("per_page", params.perPage);
  return query.toString();
}

export function getAdminOrderStatuses(params = {}) {
  const qs = statusQuery(params);
  return request(`/api/admin/order-statuses${qs ? `?${qs}` : ""}`, { unwrapData: !params.perPage });
}

export function getAdminOrderStatus(id) {
  return request(`/api/admin/order-statuses/${id}`);
}

export function createAdminOrderStatus(fields) {
  return request("/api/admin/order-statuses", {
    method: "POST",
    body: JSON.stringify(fields)
  });
}

export function updateAdminOrderStatusDefinition(id, fields) {
  return request(`/api/admin/order-statuses/${id}`, {
    method: "PUT",
    body: JSON.stringify(fields)
  });
}

export function setAdminOrderStatusActive(id, isActive) {
  return request(`/api/admin/order-statuses/${id}/active`, {
    method: "PATCH",
    body: JSON.stringify({ is_active: !!isActive })
  });
}

export function deleteAdminOrderStatus(id) {
  return request(`/api/admin/order-statuses/${id}`, { method: "DELETE" });
}

// Admin Payment Statuses (DB-driven master: payment_status_master)
export function getAdminPaymentStatuses(params = {}) {
  const qs = statusQuery(params);
  return request(`/api/admin/payment-statuses${qs ? `?${qs}` : ""}`, { unwrapData: !params.perPage });
}

export function getAdminPaymentStatus(id) {
  return request(`/api/admin/payment-statuses/${id}`);
}

export function createAdminPaymentStatus(fields) {
  return request("/api/admin/payment-statuses", {
    method: "POST",
    body: JSON.stringify(fields)
  });
}

export function updateAdminPaymentStatus(id, fields) {
  return request(`/api/admin/payment-statuses/${id}`, {
    method: "PUT",
    body: JSON.stringify(fields)
  });
}

export function setAdminPaymentStatusActive(id, isActive) {
  return request(`/api/admin/payment-statuses/${id}/active`, {
    method: "PATCH",
    body: JSON.stringify({ is_active: !!isActive })
  });
}

// ── User addresses ────────────────────────────────────────────────

export function getAddresses() {
  return request("/api/addresses").then((payload) => payload?.data ?? payload ?? []);
}

export function createAddress(fields) {
  return request("/api/addresses", {
    method: "POST",
    body: JSON.stringify(fields)
  }).then((payload) => payload?.data ?? payload);
}

export function updateAddress(id, fields) {
  return request(`/api/addresses/${id}`, {
    method: "PUT",
    body: JSON.stringify(fields)
  }).then((payload) => payload?.data ?? payload);
}

export function deleteAddress(id) {
  return request(`/api/addresses/${id}`, { method: "DELETE" });
}

// ── Admin: catalogue management (ADMIN + SUPER_ADMIN) ─────────────
//
// Writes are sent as multipart/form-data so image files can travel alongside
// the fields. Boolean fields are serialised as "1"/"0" for Laravel's boolean
// rule; `image` is only appended when the admin picked a new file.

function buildFormData(fields, imageFile, fileField = "image") {
  const data = new FormData();
  Object.entries(fields).forEach(([key, value]) => {
    if (value === undefined || value === null) return;
    if (typeof value === "boolean") {
      data.append(key, value ? "1" : "0");
    } else {
      data.append(key, value);
    }
  });
  if (imageFile) {
    data.append(fileField, imageFile);
  }
  return data;
}

function adminWrite(path, fields, imageFile, method = "POST", fileField = "image") {
  return request(path, { method, body: buildFormData(fields, imageFile, fileField) });
}

// Products
export function getAdminProducts() {
  return request("/api/admin/products");
}

export function createProduct(fields, imageFile) {
  return adminWrite("/api/admin/products", fields, imageFile);
}

export function updateProduct(id, fields, imageFile) {
  return adminWrite(`/api/admin/products/${id}`, fields, imageFile);
}

export function deleteProduct(id) {
  return request(`/api/admin/products/${id}`, { method: "DELETE" });
}

// Categories
export function getAdminCategories() {
  return request("/api/admin/categories");
}

export function createCategory(fields, imageFile) {
  return adminWrite("/api/admin/categories", fields, imageFile);
}

export function updateCategory(id, fields, imageFile) {
  return adminWrite(`/api/admin/categories/${id}`, fields, imageFile);
}

export function deleteCategory(id) {
  return request(`/api/admin/categories/${id}`, { method: "DELETE" });
}

// Banners
export function getAdminBanners() {
  return request("/api/admin/banners");
}

export function createBanner(fields, imageFile) {
  return adminWrite("/api/admin/banners", fields, imageFile);
}

export function updateBanner(id, fields, imageFile) {
  return adminWrite(`/api/admin/banners/${id}`, fields, imageFile);
}

export function deleteBanner(id) {
  return request(`/api/admin/banners/${id}`, { method: "DELETE" });
}

// Homepage vision (singleton)
export function getAdminVision() {
  return request("/api/admin/vision");
}

export function updateVision(fields) {
  return request("/api/admin/vision", { method: "PUT", body: JSON.stringify(fields) });
}

// Policies
export function getAdminPolicies() {
  return request("/api/admin/policies");
}

export function createPolicy(fields) {
  return request("/api/admin/policies", { method: "POST", body: JSON.stringify(fields) });
}

export function updatePolicy(id, fields) {
  return request(`/api/admin/policies/${id}`, { method: "PUT", body: JSON.stringify(fields) });
}

export function deletePolicy(id) {
  return request(`/api/admin/policies/${id}`, { method: "DELETE" });
}

// Users (ADMIN + SUPER_ADMIN; the controller enforces finer rules)
export function getAdminUsers(search = "") {
  const query = search ? `?search=${encodeURIComponent(search)}` : "";
  return request(`/api/admin/users${query}`);
}

export function getAdminAvailableRoles() {
  return request("/api/admin/users/available-roles");
}

export function createUser(fields) {
  return request("/api/admin/users", { method: "POST", body: JSON.stringify(fields) });
}

export function updateUser(id, fields) {
  return request(`/api/admin/users/${id}`, { method: "PUT", body: JSON.stringify(fields) });
}

export function deleteUser(id) {
  return request(`/api/admin/users/${id}`, { method: "DELETE" });
}

// ── Admin: business profiles ───────────────────────────────────────
// Customer and employee profiles are separate from login accounts and from
// partner identities managed in Financial Management.

function withQuery(path, params) {
  const query = new URLSearchParams();
  Object.entries(params || {}).forEach(([key, value]) => {
    if (value !== "" && value !== null && value !== undefined) {
      query.set(key, String(value));
    }
  });
  const suffix = query.toString();
  return suffix ? `${path}?${suffix}` : path;
}

export function getAdminCustomers(params = {}) {
  return request(withQuery("/api/admin/customers", params));
}

export function getCustomer(id) {
  return request(`/api/admin/customers/${id}`);
}

export function createCustomer(fields) {
  return request("/api/admin/customers", {
    method: "POST",
    body: JSON.stringify(fields),
  });
}

export function updateCustomer(id, fields) {
  return request(`/api/admin/customers/${id}`, {
    method: "PUT",
    body: JSON.stringify(fields),
  });
}

export function setCustomerStatus(id, status) {
  return request(`/api/admin/customers/${id}/status`, {
    method: "PATCH",
    body: JSON.stringify({ status }),
  });
}

export function getAdminEmployees(params = {}) {
  return request(withQuery("/api/admin/employees", params));
}

export function getEmployee(id) {
  return request(`/api/admin/employees/${id}`);
}

export function createEmployee(fields) {
  return request("/api/admin/employees", {
    method: "POST",
    body: JSON.stringify(fields),
  });
}

export function updateEmployee(id, fields) {
  return request(`/api/admin/employees/${id}`, {
    method: "PUT",
    body: JSON.stringify(fields),
  });
}

export function changeEmployeeStatus(id, fields) {
  return request(`/api/admin/employees/${id}/status`, {
    method: "POST",
    body: JSON.stringify(fields),
  });
}

export function getEmployeeHistory(id) {
  return request(`/api/admin/employees/${id}/history`);
}

export function changeEmployeeDesignation(id, designationId) {
  return request(`/api/admin/employees/${id}/designation`, {
    method: "PATCH",
    body: JSON.stringify({ designation_id: designationId })
  });
}

// ── Admin: database-driven access control ──────────────────────────
// These helpers are additive. users.role remains the legacy gate; the new
// role/permission tables only refine access on the endpoints that declare the
// `permission` middleware. The UI never decides authorization by itself.

export function getAdminDesignations(params = {}) {
  return request(withQuery("/api/admin/designations", params));
}

export function getAdminDesignation(id) {
  return request(`/api/admin/designations/${id}`);
}

export function createDesignation(fields) {
  return request("/api/admin/designations", {
    method: "POST",
    body: JSON.stringify(fields)
  });
}

export function updateDesignation(id, fields) {
  return request(`/api/admin/designations/${id}`, {
    method: "PUT",
    body: JSON.stringify(fields)
  });
}

export function setDesignationActive(id, isActive) {
  return request(`/api/admin/designations/${id}/active`, {
    method: "PATCH",
    body: JSON.stringify({ is_active: isActive })
  });
}

export function getAdminRoles(params = {}) {
  return request(withQuery("/api/admin/roles", params));
}

export function getAdminRole(id) {
  return request(`/api/admin/roles/${id}`);
}

export function createRole(fields) {
  return request("/api/admin/roles", {
    method: "POST",
    body: JSON.stringify(fields)
  });
}

export function updateRole(id, fields) {
  return request(`/api/admin/roles/${id}`, {
    method: "PUT",
    body: JSON.stringify(fields)
  });
}

export function setRoleActive(id, isActive) {
  return request(`/api/admin/roles/${id}/active`, {
    method: "PATCH",
    body: JSON.stringify({ is_active: isActive })
  });
}

export function getRolePermissions(id) {
  return request(`/api/admin/roles/${id}/permissions`);
}

export function assignRolePermissions(id, permissionIds) {
  return request(`/api/admin/roles/${id}/permissions`, {
    method: "PUT",
    body: JSON.stringify({ permissions: permissionIds })
  });
}

export function getRoleUsers(id) {
  return request(`/api/admin/roles/${id}/users`);
}

export function getAdminPermissions(params = {}) {
  return request(withQuery("/api/admin/permissions", params));
}

export function createPermission(fields) {
  return request("/api/admin/permissions", {
    method: "POST",
    body: JSON.stringify(fields)
  });
}

export function updatePermission(id, fields) {
  return request(`/api/admin/permissions/${id}`, {
    method: "PUT",
    body: JSON.stringify(fields)
  });
}

export function setPermissionActive(id, isActive) {
  return request(`/api/admin/permissions/${id}/active`, {
    method: "PATCH",
    body: JSON.stringify({ is_active: isActive })
  });
}

export function getUserRoles(id) {
  return request(`/api/admin/users/${id}/roles`);
}

export function assignUserRoles(id, roleIds) {
  return request(`/api/admin/users/${id}/roles`, {
    method: "PUT",
    body: JSON.stringify({ roles: roleIds })
  });
}

// ── Admin: Home Page Administration (SUPER_ADMIN only) ────────────
//
// The Logo and "Our Team" tabs. Banners, vision and policies reuse the
// functions above; the logo/team writes are multipart so images travel
// alongside the fields (the team photo field is named "photo").

export function getAdminLogo() {
  return request("/api/admin/home-page/logo");
}

// Multipart uploads use POST (matching the existing banner/product pattern);
// PHP does not populate uploaded files for PUT requests.
export function updateLogo(imageFile) {
  return adminWrite("/api/admin/home-page/logo", {}, imageFile);
}

export function getAdminTeam() {
  return request("/api/admin/home-page/team");
}

export function createTeamMember(fields, photoFile) {
  return adminWrite("/api/admin/home-page/team", fields, photoFile, "POST", "photo");
}

export function updateTeamMember(id, fields, photoFile) {
  return adminWrite(`/api/admin/home-page/team/${id}`, fields, photoFile, "POST", "photo");
}

export function deleteTeamMember(id) {
  return request(`/api/admin/home-page/team/${id}`, { method: "DELETE" });
}

// ── Admin: Offer Codes (ADMIN + SUPER_ADMIN) ──────────────────────
//
// Phase 1 is management only. Writes travel as JSON (offers carry no uploads);
// there is deliberately no delete endpoint, so offers are deactivated instead
// of removed, preserving their history.

export function getAdminOffers(search = "", status = "") {
  const params = new URLSearchParams();
  if (search) params.set("search", search);
  if (status) params.set("status", status);
  const query = params.toString();
  return request(`/api/admin/offers${query ? `?${query}` : ""}`);
}

export function getAdminOffer(id) {
  return request(`/api/admin/offers/${id}`);
}

export function createOffer(fields) {
  return request("/api/admin/offers", { method: "POST", body: JSON.stringify(fields) });
}

export function updateOffer(id, fields) {
  return request(`/api/admin/offers/${id}`, { method: "PUT", body: JSON.stringify(fields) });
}

export function activateOffer(id) {
  return request(`/api/admin/offers/${id}/activate`, { method: "PATCH" });
}

export function deactivateOffer(id) {
  return request(`/api/admin/offers/${id}/deactivate`, { method: "PATCH" });
}

// ── Admin: additive financial management (Phase 2) ─────────────────
//
// Finance responses keep their { success, message, data, meta } envelope so
// list metadata and replay flags remain available to the UI.

function financeRequest(path, options = {}) {
  return request(path, { ...options, unwrapData: false });
}

function financeQuery(params = {}) {
  const query = new URLSearchParams();
  Object.entries(params).forEach(([key, value]) => {
    if (value !== undefined && value !== null && value !== "") {
      // Laravel's boolean rule accepts 1/0, not the JS strings "true"/"false".
      query.set(key, typeof value === "boolean" ? (value ? "1" : "0") : String(value));
    }
  });
  return query.toString();
}

function financeWrite(path, fields, method = "POST") {
  return financeRequest(path, { method, body: JSON.stringify(fields) });
}

export function getFinanceOverview(params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/overview${qs ? `?${qs}` : ""}`);
}

export function getFinancePartners(params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/partners${qs ? `?${qs}` : ""}`);
}

export function createFinancePartner(fields) {
  return financeWrite("/api/admin/finance/partners", fields);
}

export function updateFinancePartner(id, fields) {
  return financeWrite(`/api/admin/finance/partners/${id}`, fields, "PUT");
}

export function setFinancePartnerStatus(id, status) {
  return financeWrite(`/api/admin/finance/partners/${id}/status`, { status }, "PATCH");
}

export function getFinanceAccounts(params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/accounts${qs ? `?${qs}` : ""}`);
}

export function createFinanceAccount(fields) {
  return financeWrite("/api/admin/finance/accounts", fields);
}

export function updateFinanceAccount(id, fields) {
  return financeWrite(`/api/admin/finance/accounts/${id}`, fields, "PUT");
}

export function setFinanceAccountActive(id, isActive) {
  return financeWrite(`/api/admin/finance/accounts/${id}/active`, { is_active: !!isActive }, "PATCH");
}

export function getFinanceTransactions(params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/transactions${qs ? `?${qs}` : ""}`);
}

// The existing Transactions endpoint serves the consolidated Partner Ledger.
export function getPartnerLedger(params = {}) {
  return getFinanceTransactions(params);
}

export function getFinanceTransaction(id) {
  return financeRequest(`/api/admin/finance/transactions/${id}`);
}

export function createFinanceTransaction(fields) {
  return financeWrite("/api/admin/finance/transactions", fields);
}

export function reverseFinanceTransaction(id, reason) {
  return financeWrite(`/api/admin/finance/transactions/${id}/reverse`, { reason });
}

// Categories are read from expense_categories, not hardcoded in the form.
export function getFinanceExpenseCategories() {
  return financeRequest("/api/admin/finance/partner-expense-categories");
}

export function getFinancePartnerExpenses(params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/partner-expenses${qs ? `?${qs}` : ""}`);
}

// Used for the WhatsApp deep link so the exact expense opens even when the
// default list page/filters do not include it.
export function getFinancePartnerExpense(id) {
  return financeRequest(`/api/admin/finance/partner-expenses/${id}`);
}

// TEMPORARY finance testing controls. The write request is Super-Admin-only.
export function getFinanceTestingSettings() {
  return financeRequest("/api/admin/finance/testing-settings");
}

export function updateFinanceTestingSettings(fields) {
  return financeWrite("/api/admin/finance/testing-settings", fields, "PATCH");
}

export function createFinancePartnerExpense(fields, attachmentFile) {
  const body = buildFormData(fields, attachmentFile, "bill_attachment");
  return financeRequest("/api/admin/finance/partner-expenses", { method: "POST", body });
}

export function approveFinancePartnerExpense(id, comment = "") {
  return financeWrite(`/api/admin/finance/partner-expenses/${id}/approve`, comment ? { comment } : {});
}

export function rejectFinancePartnerExpense(id, reason) {
  return financeWrite(`/api/admin/finance/partner-expenses/${id}/reject`, { reason });
}

export function settleFinancePartnerExpense(id, fields) {
  return financeWrite(`/api/admin/finance/partner-expenses/${id}/settle`, fields);
}

export function cancelFinancePartnerExpense(id, reason) {
  return financeWrite(`/api/admin/finance/partner-expenses/${id}/cancel`, reason ? { reason } : {});
}

export function reverseFinancePartnerExpenseSettlement(settlementId, reason) {
  return financeWrite(`/api/admin/finance/partner-expense-settlements/${settlementId}/reverse`, { reason });
}

export function reverseFinancePartnerExpenseLegacy(id, reason) {
  return financeWrite(`/api/admin/finance/partner-expenses/${id}/reverse`, { reason });
}

export async function downloadPartnerExpensesExcel(params = {}) {
  const qs = financeQuery(params);
  const response = await fetch(`${API_BASE_URL}/api/admin/finance/partner-expenses/export${qs ? `?${qs}` : ""}`, {
    headers: {
      Accept: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
      ...(getToken() ? { Authorization: `Bearer ${getToken()}` } : {})
    }
  });

  if (!response.ok) {
    let message = "The expense Excel file could not be downloaded. Please try again.";
    try {
      const data = await response.json();
      message = data?.message || message;
    } catch {
      // ignore
    }
    throw new Error(message);
  }

  const blob = await response.blob();
  const disposition = response.headers.get("Content-Disposition") || "";
  const match = disposition.match(/filename="?([^";]+)"?/i);
  const filename = match ? match[1] : "SUTANTRA-Expenses.xlsx";
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  link.remove();
  URL.revokeObjectURL(url);
}

export async function previewPartnerExpensesImport(file) {
  const form = new FormData();
  form.append("file", file);
  const response = await fetch(`${API_BASE_URL}/api/admin/finance/partner-expenses/import-preview`, {
    method: "POST",
    headers: {
      Accept: "application/json",
      ...(getToken() ? { Authorization: `Bearer ${getToken()}` } : {})
    },
    body: form
  });
  const data = await response.json().catch(() => ({}));
  if (!response.ok) {
    throw new Error(data?.message || data?.errors?.file?.[0] || "The Excel file could not be validated. Please try again.");
  }
  return data;
}

export function confirmPartnerExpensesImport(token) {
  return financeWrite("/api/admin/finance/partner-expenses/import-confirm", { token });
}

export async function downloadPartnerExpensesImportErrorReport(token) {
  const response = await fetch(`${API_BASE_URL}/api/admin/finance/partner-expenses/import-error-report/${encodeURIComponent(token)}`, {
    headers: {
      Accept: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
      ...(getToken() ? { Authorization: `Bearer ${getToken()}` } : {})
    }
  });
  if (!response.ok) {
    throw new Error("The error report could not be downloaded. Please try again.");
  }
  const blob = await response.blob();
  const disposition = response.headers.get("Content-Disposition") || "";
  const match = disposition.match(/filename="?([^";]+)"?/i);
  const filename = match ? match[1] : "SUTANTRA-Expense-Import-Errors.xlsx";
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  link.remove();
  URL.revokeObjectURL(url);
}

// Expense Payments module helpers. These use expense_payments only; expenses
// are read for identification, approval status and amount.
export function getExpensePayments(params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/expense-payments${qs ? `?${qs}` : ""}`);
}

export function getExpensePaymentExpense(id) {
  return financeRequest(`/api/admin/finance/expense-payments/expenses/${id}`);
}

export function createExpensePayment(fields) {
  return financeWrite("/api/admin/finance/expense-payments", fields);
}

export function reverseExpensePayment(id, reason) {
  return financeWrite(`/api/admin/finance/expense-payments/${id}/reverse`, { reason });
}

// Partner Transactions: one module with contribution, withdrawal and
// reimbursement workflows. All identifiers are generated by the Laravel API.
export function getPartnerTransactions(params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/partner-transactions${qs ? `?${qs}` : ""}`);
}

export function getPartnerTransactionOptions() {
  return financeRequest("/api/admin/finance/partner-transactions/options");
}

export function getPartnerTransactionEligibleExpenses(params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/partner-transactions/eligible-expenses${qs ? `?${qs}` : ""}`);
}

export function getPartnerTransactionHistory(params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/partner-transactions/partner-history${qs ? `?${qs}` : ""}`);
}

export function getPartnerReimbursementSummary(params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/partner-transactions/reimbursement-summary${qs ? `?${qs}` : ""}`);
}

export function getPartnerReimbursementPayments(params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/partner-transactions/reimbursements/payments${qs ? `?${qs}` : ""}`);
}

export function cancelPartnerReimbursementPayment(id, reason) {
  return financeWrite(`/api/admin/finance/partner-transactions/reimbursements/payments/${id}/cancel`, { reason });
}

export function getPartnerTransaction(id) {
  return financeRequest(`/api/admin/finance/partner-transactions/${id}`);
}

export function getPartnerTransactionPayments(id) {
  return financeRequest(`/api/admin/finance/partner-transactions/${id}/payments`);
}

export function createPartnerContribution(fields) {
  return financeWrite("/api/admin/finance/partner-transactions/contributions", fields);
}

export function createPartnerWithdrawal(fields) {
  return financeWrite("/api/admin/finance/partner-transactions/withdrawals", fields);
}

export function createPartnerReimbursement(fields) {
  return financeWrite("/api/admin/finance/partner-transactions/reimbursements", fields);
}

export function approvePartnerWithdrawal(id, comment = "") {
  return financeWrite(`/api/admin/finance/partner-transactions/${id}/approve`, comment ? { comment } : {});
}

export function rejectPartnerWithdrawal(id, reason) {
  return financeWrite(`/api/admin/finance/partner-transactions/${id}/reject`, { reason });
}

export function recordPartnerTransactionPayment(id, fields) {
  return financeWrite(`/api/admin/finance/partner-transactions/${id}/payments`, fields);
}

// Order Refunds module. Refund numbers are generated by the backend and are
// never submitted from the form.
export function getOrderRefunds(params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/order-refunds${qs ? `?${qs}` : ""}`);
}

export function getOrderRefundOrders(params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/order-refunds/orders${qs ? `?${qs}` : ""}`);
}

export function getOrderRefundOrder(order) {
  return financeRequest(`/api/admin/finance/order-refunds/orders/${encodeURIComponent(order)}`);
}

export function createOrderRefund(fields) {
  return financeWrite("/api/admin/finance/order-refunds", fields);
}

export function completeOrderRefund(id) {
  return financeWrite(`/api/admin/finance/order-refunds/${encodeURIComponent(id)}/complete`);
}

export function failOrderRefund(id, reason) {
  return financeWrite(`/api/admin/finance/order-refunds/${encodeURIComponent(id)}/fail`, { reason });
}

export function cancelOrderRefund(id, reason) {
  return financeWrite(`/api/admin/finance/order-refunds/${encodeURIComponent(id)}/cancel`, { reason });
}

// Backward-compatible aliases for earlier uncommitted Path A helpers.
export function reimburseFinancePartnerExpense(id, fields) {
  return settleFinancePartnerExpense(id, fields);
}

export function reverseFinancePartnerExpense(id, reason) {
  return reverseFinancePartnerExpenseLegacy(id, reason);
}

export function getFinanceLoans(params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/loans${qs ? `?${qs}` : ""}`);
}

export function getFinanceLoan(id) {
  return financeRequest(`/api/admin/finance/loans/${id}`);
}

export function createFinanceLoan(fields) {
  return financeWrite("/api/admin/finance/loans", fields);
}

export function getFinanceShareRules(params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/share-rules${qs ? `?${qs}` : ""}`);
}

export function createFinanceShareRule(fields) {
  return financeWrite("/api/admin/finance/share-rules", fields);
}

export function retireFinanceShareRule(ruleKey, effectiveTo) {
  return financeWrite(
    `/api/admin/finance/share-rules/${encodeURIComponent(ruleKey)}/retire`,
    { effective_to: effectiveTo },
    "PATCH"
  );
}

export function getFinanceAllocations(params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/allocations${qs ? `?${qs}` : ""}`);
}

export function getFinanceAllocation(id) {
  return financeRequest(`/api/admin/finance/allocations/${id}`);
}

export function createFinanceAllocation(fields) {
  return financeWrite("/api/admin/finance/allocations", fields);
}

export function finalizeFinanceAllocation(id, accountId) {
  return financeWrite(`/api/admin/finance/allocations/${id}/finalize`, { account_id: accountId });
}

export function reverseFinanceAllocation(id, reason) {
  return financeWrite(`/api/admin/finance/allocations/${id}/reverse`, { reason });
}

export function deleteFinanceAllocation(id) {
  return financeRequest(`/api/admin/finance/allocations/${id}`, { method: "DELETE" });
}

// Reports return the { success, ... } envelope for JSON.
export function getFinanceReport(report, params = {}) {
  const qs = financeQuery(params);
  return financeRequest(`/api/admin/finance/reports/${report}${qs ? `?${qs}` : ""}`);
}

/**
 * Streams an Excel-compatible CSV report and saves it using the filename from
 * the server's Content-Disposition header. Uses the same bearer token as the
 * JSON client, but never routes the binary through the JSON parser.
 */
export async function downloadFinanceReportCsv(report, params = {}) {
  const qs = financeQuery({ ...params, format: "csv" });
  const response = await fetch(`${API_BASE_URL}/api/admin/finance/reports/${report}${qs ? `?${qs}` : ""}`, {
    headers: {
      Accept: "text/csv",
      ...(getToken() ? { Authorization: `Bearer ${getToken()}` } : {})
    }
  });

  if (!response.ok) {
    throw new Error(response.status === 403
      ? "You do not have permission to export this report."
      : "The report could not be downloaded. Please try again.");
  }

  const blob = await response.blob();
  const disposition = response.headers.get("Content-Disposition") || "";
  const match = disposition.match(/filename="?([^";]+)"?/i);
  const filename = match ? match[1] : `SUTANTRA-${report}.csv`;
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  link.remove();
  URL.revokeObjectURL(url);
}