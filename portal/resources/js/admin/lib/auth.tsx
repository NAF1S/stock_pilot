import { createContext, useCallback, useContext, useEffect, useState } from 'react';
import { apiGet, apiPost } from '../../lib/api';
import { getCsrfCookie } from '../../bootstrap';

export interface MasterUser {
    id: number;
    name: string;
    email: string;
    last_login_at: string | null;
}

interface ChallengeResponse {
    challenge_id: number;
    expires_in: number;
    email_masked: string;
}

interface AuthContextValue {
    master: MasterUser | null;
    loading: boolean;
    /** A challenge is open: the password step passed, the code step is pending. */
    challenge: { id: number; emailMasked: string; expiresIn: number } | null;
    startLogin: (email: string, password: string) => Promise<void>;
    verifyOtp: (code: string) => Promise<void>;
    cancelChallenge: () => void;
    logout: () => Promise<void>;
    refresh: () => Promise<void>;
}

const AuthContext = createContext<AuthContextValue | null>(null);

export function AdminAuthProvider({ children }: { children: React.ReactNode }) {
    const [master, setMaster] = useState<MasterUser | null>(null);
    const [loading, setLoading] = useState(true);
    const [challenge, setChallenge] = useState<AuthContextValue['challenge']>(null);

    const refresh = useCallback(async () => {
        try {
            await getCsrfCookie();
            const { master: me } = await apiGet<{ master: MasterUser }>('/admin/auth/me');
            setMaster(me);
        } catch {
            setMaster(null);
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        refresh();
    }, [refresh]);

    const startLogin = useCallback(async (email: string, password: string) => {
        await getCsrfCookie();
        const res = await apiPost<ChallengeResponse>('/admin/auth/login', { email, password });
        setChallenge({
            id: res.challenge_id,
            emailMasked: res.email_masked,
            expiresIn: res.expires_in,
        });
    }, []);

    const verifyOtp = useCallback(async (code: string) => {
        if (!challenge) throw new Error('No sign-in in progress.');
        const { master: me } = await apiPost<{ master: MasterUser }>('/admin/auth/verify', {
            challenge_id: challenge.id,
            code,
        });
        setChallenge(null);
        setMaster(me);
    }, [challenge]);

    const cancelChallenge = useCallback(() => setChallenge(null), []);

    const logout = useCallback(async () => {
        await apiPost('/admin/auth/logout');
        setMaster(null);
        setChallenge(null);
    }, []);

    return (
        <AuthContext.Provider
            value={{ master, loading, challenge, startLogin, verifyOtp, cancelChallenge, logout, refresh }}
        >
            {children}
        </AuthContext.Provider>
    );
}

export function useAdminAuth(): AuthContextValue {
    const ctx = useContext(AuthContext);
    if (!ctx) throw new Error('useAdminAuth must be used within AdminAuthProvider');
    return ctx;
}
