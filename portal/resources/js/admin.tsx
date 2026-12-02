import { createRoot } from 'react-dom/client';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import './bootstrap';
import { ThemeProvider } from './lib/theme';
import { FullPageSpinner } from './components/ui';
import { AdminAuthProvider, useAdminAuth } from './admin/lib/auth';
import AdminLayout from './admin/AdminLayout';
import AdminLogin from './admin/pages/AdminLogin';
import AdminForgotPassword from './admin/pages/AdminForgotPassword';
import AdminResetPassword from './admin/pages/AdminResetPassword';
import AdminDashboard from './admin/pages/AdminDashboard';
import Organizations from './admin/pages/Organizations';
import OrganizationDetail from './admin/pages/OrganizationDetail';
import MasterActivity from './admin/pages/MasterActivity';

const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: 1, refetchOnWindowFocus: false } },
});

function AdminGuard() {
    const { master, loading } = useAdminAuth();
    if (loading) return <FullPageSpinner />;
    if (!master) return <Navigate to="/" replace />;
    return <AdminLayout />;
}

function AdminRoutes() {
    const { master } = useAdminAuth();

    return (
        <Routes>
            <Route path="/" element={master ? <Navigate to="/dashboard" replace /> : <AdminLogin />} />

            {/* Reachable while signed out only; a signed-in master goes to the panel. */}
            <Route path="/forgot" element={master ? <Navigate to="/dashboard" replace /> : <AdminForgotPassword />} />
            <Route path="/reset" element={master ? <Navigate to="/dashboard" replace /> : <AdminResetPassword />} />

            <Route element={<AdminGuard />}>
                <Route path="/dashboard" element={<AdminDashboard />} />
                <Route path="/organizations" element={<Organizations />} />
                <Route path="/organizations/:id" element={<OrganizationDetail />} />
                <Route path="/activity" element={<MasterActivity />} />
            </Route>

            <Route path="*" element={<Navigate to="/" replace />} />
        </Routes>
    );
}

export default function AdminApp() {
    return (
        <QueryClientProvider client={queryClient}>
            <ThemeProvider>
                <BrowserRouter basename="/admin">
                    <AdminAuthProvider>
                        <AdminRoutes />
                    </AdminAuthProvider>
                </BrowserRouter>
            </ThemeProvider>
        </QueryClientProvider>
    );
}

const el = document.getElementById('admin');
if (el) {
    createRoot(el).render(<AdminApp />);
}
