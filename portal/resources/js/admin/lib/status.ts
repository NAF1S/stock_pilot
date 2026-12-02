import type { Tone } from '../../lib/status';

export type OrgStatus = 'pending' | 'active' | 'on_hold' | 'cancelled';

const TONES: Record<OrgStatus, Tone> = {
    pending: 'amber',
    active: 'green',
    on_hold: 'red',
    cancelled: 'gray',
};

const LABELS: Record<OrgStatus, string> = {
    pending: 'Pending',
    active: 'Active',
    on_hold: 'On hold',
    cancelled: 'Cancelled',
};

export function orgStatusTone(status?: string | null): Tone {
    return TONES[(status as OrgStatus) ?? 'pending'] ?? 'gray';
}

export function orgStatusLabel(status?: string | null): string {
    return LABELS[(status as OrgStatus) ?? 'pending'] ?? (status ?? '—');
}

/** Human label for an audit action code like `org.on_hold`. */
export function actionLabel(action: string): string {
    const map: Record<string, string> = {
        'master.login': 'Master signed in',
        'org.active': 'Workspace approved / reactivated',
        'org.on_hold': 'Workspace put on hold',
        'org.cancelled': 'Workspace cancelled',
        'org.pending': 'Workspace returned to pending',
        'user.activated': 'Member re-enabled',
        'user.deactivated': 'Member disabled',
    };
    return map[action] ?? action;
}

export function actionTone(action: string): Tone {
    if (action === 'org.cancelled' || action === 'org.on_hold' || action === 'user.deactivated') return 'red';
    if (action === 'org.active' || action === 'user.activated') return 'green';
    return 'gray';
}
