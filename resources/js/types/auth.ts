export type User = {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    two_factor_enabled?: boolean;
    /** Runs the installation (storage allocation, backups, server settings). */
    is_admin: boolean;
    /** Personal storage quota in bytes; null: none. */
    storage_quota: number | null;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

/** How the owner's avatar looks (App\Services\Avatars::payload). */
export type AvatarLook = {
    icon: string | null;
    color: string | null;
    /** URL of the picture, when a picture is the avatar. */
    image: string | null;
};

export type Auth = {
    user: User;
    avatar?: AvatarLook | null;
};

/* @chisel-passkeys */
export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    /** ISO 8601. */
    created_at: string | null;
    last_used_at: string | null;
    /** English "3 days ago" from the server; kept for older callers. */
    created_at_diff: string | null;
    last_used_at_diff: string | null;
};
/* @end-chisel-passkeys */

/** One entry of the list on Settings > Connections. The secret is never part of it. */
export type AppPassword = {
    id: number;
    name: string;
    /** The first characters of the secret, to tell entries apart. */
    hint: string;
    /** ISO 8601. */
    created_at: string | null;
    last_used_at: string | null;
    last_used_ip: string | null;
    last_used_agent: string | null;
};

/**
 * Flashed once by the server right after an app password was created
 * (`flash.appPassword`); the only time the secret leaves the server.
 */
export type CreatedAppPassword = {
    id: number;
    name: string;
    /** Five groups of five characters, e.g. "abcde-fghij-klmno-pqrst-uvwxy". */
    secret: string;
};

/** What a WebDAV client needs to connect, and whether the server answers. */
export type DavConnection = {
    url: string;
    username: string;
    /** `tidebox.dav.enabled`. */
    enabled: boolean;
    /** A route answers under /dav. */
    available: boolean;
    /** The address is https. */
    secure: boolean;
};

export type TwoFactorConfigContent = {
    title: string;
    description: string;
    buttonText: string;
};

/** The latest published Android app (Settings > Connections), for a manual install. */
export type AndroidAppRelease = {
    version_name: string;
    version_code: number;
    /** Bytes. */
    size: number;
    sha256: string;
    published_at: string | null;
    notes: { it: string; en: string };
    /** Same-origin path of the APK download. */
    download_url: string;
};
