import { createContext, useCallback, useContext, useEffect, useState } from 'react';
import { apiGet, apiPost } from './api';
import { getCsrfCookie } from '../bootstrap';

export type OrgStatus = 'pending' | 'active' | 'on_hold' | 'cancelled';

export interface OrgInfo {
    id: number;
    name: string;
    currency: string;
    timezone: string;
    status?: OrgStatus;
    status_reason?: string | null;
}

export interface AuthUser {
    id: number;
    name: string;
    email: string;
    role: 'admin' | 'manager' | 'staff';
    organization?: OrgInfo;
}

export interface RegisterData {
    name: string;
    email: string;
    password: string;
    organization_name: string;
    currency?: string;
    timezone?: string;
    whatsapp_number?: string;
}

export interface RegisterResult {
    pending_approval?: boolean;
    message?: string;
}

interface AuthContextValue {
    user: AuthUser | null;
    loading: boolean;
    login: (email: string, password: string) => Promise<void>;
    register: (data: RegisterData) => Promise<RegisterResult>;
    logout: () => Promise<void>;
    refresh: () => Promise<void>;
}

const AuthContext = createContext<AuthContextValue | null>(null);

export function AuthProvider({ children }: { children: React.ReactNode }) {
    const [user, setUser] = useState<AuthUser | null>(null);
    const [loading, setLoading] = useState(true);

    const refresh = useCallback(async () => {
        try {
            await getCsrfCookie();
            const { user: me } = await apiGet<{ user: AuthUser }>('/auth/me');
            setUser(me);
        } catch {
            setUser(null);
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        refresh();
    }, [refresh]);

    const login = useCallback(async (email: string, password: string) => {
        await getCsrfCookie();
        const { user: me } = await apiPost<{ user: AuthUser }>('/auth/login', { email, password });
        setUser(me);
    }, []);

    const register = useCallback(async (data: RegisterData): Promise<RegisterResult> => {
        await getCsrfCookie();
        const result = await apiPost<{ pending_approval?: boolean; message?: string; user?: AuthUser }>(
            '/auth/register',
            data,
        );
        // A new workspace is pending approval, so there is no session to adopt.
        if (result.user && !result.pending_approval) setUser(result.user);
        return result;
    }, []);

    const logout = useCallback(async () => {
        await apiPost('/auth/logout');
        setUser(null);
    }, []);

    return (
        <AuthContext.Provider value={{ user, loading, login, register, logout, refresh }}>
            {children}
        </AuthContext.Provider>
    );
}

export function useAuth(): AuthContextValue {
    const ctx = useContext(AuthContext);
    if (!ctx) throw new Error('useAuth must be used within AuthProvider');
    return ctx;
}

export function can(role: AuthUser['role'], ...roles: AuthUser['role'][]): boolean {
    return roles.includes(role);
}
