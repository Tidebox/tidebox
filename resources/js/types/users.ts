/** One account on Settings > Users (App\Services\Users\UserDirectory). */
export type UserAccount = {
    id: number;
    name: string;
    email: string;
    /** First letter of the name, for the avatar. */
    initial: string;
    is_admin: boolean;
    /** The admin looking at the page. */
    is_self: boolean;
    status: 'active' | 'disabled' | 'deleting';
    /** Bytes stored, versions and trash included. */
    used: number;
    /** Personal quota in bytes; null: no limit. */
    quota: number | null;
    /** ISO 8601. */
    created_at: string | null;
    disabled_at: string | null;
};

/** An invite nobody used yet. */
export type UserInvite = {
    id: string;
    email: string | null;
    name: string | null;
    is_admin: boolean;
    quota: number | null;
    /** ISO 8601. */
    expires_at: string;
    expired: boolean;
    created_at: string | null;
};

export type UsersSummary = {
    accounts: number;
    active: number;
    /** Bytes stored by every account together. */
    used: number;
    /** Server allocation in bytes (tidebox.storage_quota); 0: none. */
    allocation: number;
};

/**
 * Flashed once (`flash.accountLink`) right after an invite or a password
 * reset link was made: the only time the link leaves the server.
 */
export type CreatedAccountLink = {
    kind: 'invite' | 'password_reset';
    url: string;
    /** ISO 8601. */
    expires_at: string;
    name: string | null;
    email: string | null;
    /** A reset link that also signed out the phones and app passwords. */
    devices_signed_out: boolean;
    /** Whether the link was e-mailed to `email`; null: not asked for. */
    mail: 'sent' | 'failed' | null;
};
