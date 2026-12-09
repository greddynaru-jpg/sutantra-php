import { Navigate, Route, Routes, useLocation } from "react-router-dom";
import { roleHome, useAuth } from "./contexts/AuthContext";
import AdminBannersPage from "./pages/AdminBannersPage";
import AdminBulkOrderDetailPage from "./pages/AdminBulkOrderDetailPage";
import AdminBulkOrderFormPage from "./pages/AdminBulkOrderFormPage";
import AdminBulkOrdersPage from "./pages/AdminBulkOrdersPage";
import AdminCategoriesPage from "./pages/AdminCategoriesPage";
import AdminCustomersPage from "./pages/AdminCustomersPage";
import AdminDashboardPage from "./pages/AdminDashboardPage";
import AdminDesignationsPage from "./pages/AdminDesignationsPage";
import AdminEmployeesPage from "./pages/AdminEmployeesPage";
import AdminExpensePaymentsPage from "./pages/AdminExpensePaymentsPage";
import AdminFinancePage from "./pages/AdminFinancePage";
import AdminHomePage from "./pages/AdminHomePage";
import AdminOffersPage from "./pages/AdminOffersPage";
import AdminOrdersPage from "./pages/AdminOrdersPage";
import AdminOrderRefundDetailPage from "./pages/AdminOrderRefundDetailPage";
import AdminOrderRefundsPage from "./pages/AdminOrderRefundsPage";
import AdminPartnerTransactionsPage from "./pages/AdminPartnerTransactionsPage";
import AdminPartnerTransactionFormPage from "./pages/AdminPartnerTransactionFormPage";
import AdminPartnerTransactionDetailPage from "./pages/AdminPartnerTransactionDetailPage";
import AdminOrderStatusPage from "./pages/AdminOrderStatusPage";
import AdminPaymentStatusPage from "./pages/AdminPaymentStatusPage";
import AdminPermissionsPage from "./pages/AdminPermissionsPage";
import AdminPoliciesPage from "./pages/AdminPoliciesPage";
import AdminProductsPage from "./pages/AdminProductsPage";
import AdminRolesPage from "./pages/AdminRolesPage";
import AdminUserRolesPage from "./pages/AdminUserRolesPage";
import AdminUsersPage from "./pages/AdminUsersPage";
import AdminVisionPage from "./pages/AdminVisionPage";
import CartPage from "./pages/CartPage";
import CheckoutPage from "./pages/CheckoutPage";
import HomePage from "./pages/HomePage";
import LoginPage from "./pages/LoginPage";
import MyOrdersPage from "./pages/MyOrdersPage";
import PolicyDetailPage from "./pages/PolicyDetailPage";
import ProfilePage from "./pages/ProfilePage";
import ProductsPage from "./pages/ProductsPage";
import RegisterPage from "./pages/RegisterPage";
import SuperAdminDashboardPage from "./pages/SuperAdminDashboardPage";
import { withRedirect } from "./utils/navigation";

function RequireAuth({ children, roles = null, signInTo = "/login" }) {
  const { user, loading } = useAuth();
  const location = useLocation();
  if (loading) {
    return <main className="auth-page"><p role="status">Loading your account…</p></main>;
  }
  if (!user) {
    // Keep the intended destination (including the WhatsApp expense deep link)
    // so LoginPage can return there after a successful sign-in. Checkout already
    // supplies its own redirect, so do not nest another one.
    const returnTo = `${location.pathname}${location.search}`;
    const destination = signInTo.includes("redirect=")
      ? signInTo
      : withRedirect(signInTo, returnTo);
    return <Navigate to={destination} replace />;
  }
  if (roles && !roles.includes(user.role)) {
    return <Navigate to={roleHome(user.role)} replace />;
  }
  return children;
}

export default function App() {
  return (
    <Routes>
      <Route path="/" element={<HomePage />} />
      <Route path="/login" element={<LoginPage />} />
      <Route path="/register" element={<RegisterPage />} />
      {/* Product listing is PUBLIC (browse without login); cart/checkout need auth. */}
      <Route path="/products" element={<ProductsPage />} />
      <Route path="/profile" element={<RequireAuth><ProfilePage /></RequireAuth>} />
      <Route path="/orders" element={<RequireAuth><MyOrdersPage /></RequireAuth>} />
      <Route path="/cart" element={<RequireAuth><CartPage /></RequireAuth>} />
      <Route
        path="/checkout"
        element={
          <RequireAuth signInTo="/register?redirect=/checkout">
            <CheckoutPage />
          </RequireAuth>
        }
      />
      <Route
        path="/admin"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminDashboardPage /></RequireAuth>}
      />
      <Route
        path="/admin/products"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminProductsPage /></RequireAuth>}
      />
      <Route
        path="/admin/categories"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminCategoriesPage /></RequireAuth>}
      />
      {/* Offer Codes is available to both administrators (matching the
          catalogue modules); enforcement happens on the API too. */}
      <Route
        path="/admin/offers"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminOffersPage /></RequireAuth>}
      />
      <Route
        path="/admin/finance"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminFinancePage /></RequireAuth>}
      />
      <Route
        path="/admin/expense-payments"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminExpensePaymentsPage /></RequireAuth>}
      />
      <Route
        path="/admin/order-refunds"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminOrderRefundsPage /></RequireAuth>}
      />
      <Route
        path="/admin/order-refunds/:orderId"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminOrderRefundDetailPage /></RequireAuth>}
      />
      {/* Partner Transactions: contributions, withdrawals and reimbursements. */}
      <Route
        path="/admin/partner-transactions"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminPartnerTransactionsPage /></RequireAuth>}
      />
      <Route
        path="/admin/partner-transactions/reimbursements"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminPartnerTransactionsPage mode="reimbursements" /></RequireAuth>}
      />
      <Route
        path="/admin/partner-transactions/new"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminPartnerTransactionFormPage /></RequireAuth>}
      />
      <Route
        path="/admin/partner-transactions/:id"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminPartnerTransactionDetailPage /></RequireAuth>}
      />
      {/* Business profiles are separate from users.role and partner identities. */}
      <Route
        path="/admin/customers"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminCustomersPage /></RequireAuth>}
      />
      <Route
        path="/admin/employees"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminEmployeesPage /></RequireAuth>}
      />
      {/* Dynamic access-control screens. API permission checks remain the
          authority; these routes only decide what is visible in the UI. */}
      <Route
        path="/admin/designations"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminDesignationsPage /></RequireAuth>}
      />
      <Route
        path="/admin/roles"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminRolesPage /></RequireAuth>}
      />
      <Route
        path="/admin/permissions"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminPermissionsPage /></RequireAuth>}
      />
      <Route
        path="/admin/user-roles"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminUserRolesPage /></RequireAuth>}
      />
      <Route
        path="/admin/orders"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminOrdersPage /></RequireAuth>}
      />
      {/* Bulk Orders: corporate orders entered manually by staff. They are
          fully separate from customer checkout orders. */}
      <Route
        path="/admin/bulk-orders"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminBulkOrdersPage /></RequireAuth>}
      />
      <Route
        path="/admin/bulk-orders/new"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminBulkOrderFormPage /></RequireAuth>}
      />
      <Route
        path="/admin/bulk-orders/:id"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminBulkOrderDetailPage /></RequireAuth>}
      />
      <Route
        path="/admin/bulk-orders/:id/edit"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminBulkOrderFormPage /></RequireAuth>}
      />
      <Route
        path="/admin/order-statuses"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminOrderStatusPage /></RequireAuth>}
      />
      <Route
        path="/admin/payment-statuses"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminPaymentStatusPage /></RequireAuth>}
      />
      {/* Banners, vision and policies are SUPER_ADMIN-only; they are managed
          from Home Page Administration. Enforcement happens on the API too. */}
      <Route
        path="/admin/banners"
        element={<RequireAuth roles={["SUPER_ADMIN"]}><AdminBannersPage /></RequireAuth>}
      />
      <Route
        path="/admin/vision"
        element={<RequireAuth roles={["SUPER_ADMIN"]}><AdminVisionPage /></RequireAuth>}
      />
      <Route
        path="/admin/policies"
        element={<RequireAuth roles={["SUPER_ADMIN"]}><AdminPoliciesPage /></RequireAuth>}
      />
      {/* Users is available to both administrators; an ADMIN sees only the
          customer-management actions (enforced on the API too). */}
      <Route
        path="/admin/users"
        element={<RequireAuth roles={["ADMIN", "SUPER_ADMIN"]}><AdminUsersPage /></RequireAuth>}
      />
      <Route
        path="/admin/home-page"
        element={<RequireAuth roles={["SUPER_ADMIN"]}><AdminHomePage /></RequireAuth>}
      />
      <Route
        path="/super-admin"
        element={<RequireAuth roles={["SUPER_ADMIN"]}><SuperAdminDashboardPage /></RequireAuth>}
      />
      <Route path="/policies/:slug" element={<PolicyDetailPage />} />
      <Route path="*" element={<Navigate to="/" replace />} />
    </Routes>
  );
}