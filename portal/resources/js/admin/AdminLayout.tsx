import { NavLink, Outlet, useNavigate } from 'react-router-dom';
import { Building2, History, LayoutDashboard, LogOut, ShieldCheck } from 'lucide-react';
import { ThemeToggle } from '../components/ThemeToggle';
import { useAdminAuth } from './lib/auth';
import { cn } from '../lib/cn';

const NAV = [
    { to: '/dashboard', label: 'Dashboard', icon: LayoutDashboard },
    { to: '/organizations', label: 'Workspaces', icon: Building2 },
    { to: '/activity', label: 'Activity', icon: History },
] as const;

/**
 * Deliberately a different silhouette from the tenant app's left rail: a solid
 * plate top bar, so the master can never mistake one panel for the other.
 */
export default function AdminLayout() {
    const { master, logout } = useAdminAuth();
    const navigate = useNavigate();

    const signOut = async () => {
        await logout();
        navigate('/', { replace: true });
    };

    return (
        <div className="flex min-h-screen flex-col bg-surface-sunken">
            <header className="sticky top-0 z-30 border-b-2 border-line-strong bg-plate">
                <div className="flex h-14 items-center gap-3 px-3 sm:px-5">
                    <span className="flex shrink-0 items-center gap-2 text-plate-ink">
                        <ShieldCheck className="size-5" aria-hidden="true" />
                        <span className="text-sm font-bold tracking-tight">StockPilot</span>
                    </span>
                    <span className="sp-code shrink-0 border border-plate-ink/40 px-1.5 py-0.5 text-[10px] font-bold tracking-widest text-plate-ink">
                        MASTER CONTROL
                    </span>

                    <nav className="ml-2 hidden min-w-0 flex-1 items-center gap-1 md:flex" aria-label="Master">
                        {NAV.map(({ to, label, icon: Icon }) => (
                            <NavLink
                                key={to}
                                to={to}
                                className={({ isActive }) =>
                                    cn(
                                        'flex h-8 items-center gap-1.5 px-2.5 text-xs font-semibold whitespace-nowrap transition-colors',
                                        isActive
                                            ? 'bg-plate-ink text-plate'
                                            : 'text-plate-ink/80 hover:bg-plate-ink/10 hover:text-plate-ink',
                                    )
                                }
                            >
                                <Icon className="size-3.5" aria-hidden="true" />
                                {label}
                            </NavLink>
                        ))}
                    </nav>

                    <div className="ml-auto flex shrink-0 items-center gap-1.5">
                        <span className="sp-code hidden max-w-56 truncate text-plate-ink/70 sm:block">
                            {master?.email}
                        </span>
                        <ThemeToggle />
                        <button
                            type="button"
                            onClick={signOut}
                            className="flex h-8 items-center gap-1.5 px-2 text-xs font-semibold text-plate-ink/80 hover:bg-plate-ink/10 hover:text-plate-ink"
                        >
                            <LogOut className="size-3.5" aria-hidden="true" />
                            <span className="hidden sm:inline">Sign out</span>
                        </button>
                    </div>
                </div>

                <nav className="flex items-center gap-1 border-t border-plate-ink/20 px-3 py-1.5 md:hidden" aria-label="Master">
                    {NAV.map(({ to, label, icon: Icon }) => (
                        <NavLink
                            key={to}
                            to={to}
                            className={({ isActive }) =>
                                cn(
                                    'flex h-8 items-center gap-1.5 px-2 text-xs font-semibold',
                                    isActive ? 'bg-plate-ink text-plate' : 'text-plate-ink/80',
                                )
                            }
                        >
                            <Icon className="size-3.5" aria-hidden="true" />
                            {label}
                        </NavLink>
                    ))}
                </nav>
            </header>

            <main className="min-w-0 flex-1 px-3 py-5 sm:px-5 sm:py-6">
                <div className="mx-auto w-full max-w-screen-2xl">
                    <Outlet />
                </div>
            </main>
        </div>
    );
}
