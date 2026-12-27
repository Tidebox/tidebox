/**
 * Settings > Backups: the shapes the page gets from BackupsController and
 * the dialogs get back from BackupDestinationsController.
 */

export type DestinationKind = 'disk' | 'sftp' | 's3';

export type DestinationState =
    | 'ok'
    | 'warning'
    | 'failed'
    | 'stale'
    | 'never'
    | 'off';

export interface Destination {
    id: number;
    kind: DestinationKind;
    name: string;
    location: string;
    enabled: boolean;
    state: DestinationState;
    created_at: string | null;
    has_backups: boolean;
    space: { free: number; total: number; at: string } | null;
    last_ok_at: string | null;
    last_run: {
        status: 'ok' | 'warning' | 'failed';
        started_at: string;
        finished_at: string | null;
        snapshot_id: string | null;
        files_new: number | null;
        files_changed: number | null;
        bytes_added: number | null;
        bytes_total: number | null;
        files_total: number | null;
        error_code: string | null;
        error: string | null;
    } | null;
    check: {
        state: 'never' | 'ok' | 'damaged' | 'failed' | 'warning' | 'running';
        at: string | null;
        error: string | null;
    };
}

export interface Run {
    id: number;
    kind: 'backup' | 'check';
    status: 'running' | 'ok' | 'warning' | 'failed';
    trigger: string;
    destination: string | null;
    destination_kind: DestinationKind | null;
    started_at: string | null;
    finished_at: string | null;
    files_new: number | null;
    files_changed: number | null;
    bytes_added: number | null;
    error_code: string | null;
    error: string | null;
}

export interface Keep {
    daily: number;
    weekly: number;
    monthly: number;
}

export interface Schedule {
    time: string;
    timezone: string;
    next_at: string;
    check_time: string;
    keep: Keep;
}

export interface Progress {
    kind?: 'backup' | 'check' | 'recover';
    /** What a recovery is doing (kind "recover"). */
    step?: 'list' | 'open' | 'recover';
    phase?: 'dump' | 'connect' | 'upload' | 'retention' | 'check';
    trigger?: string;
    started_at?: string;
    index?: number;
    count?: number;
    destination_id?: number;
    destination?: string;
    percent?: number;
    files_done?: number;
    files_total?: number;
    bytes_done?: number;
    bytes_total?: number;
    seconds_remaining?: number | null;
    at?: string;
}

export interface Activity {
    state: 'idle' | 'queued' | 'running';
    queued_at: string | null;
    queued_kind: 'backup' | 'recover' | null;
    progress: Progress | null;
}

export interface DiskInfo {
    /** terminal: Docker, the disk is chosen with ./tidebox backup disk. */
    managed: 'terminal' | 'web';
    state: 'unset' | 'missing' | 'ready' | null;
    path: string | null;
}

/** The recovery key as the server sends it right after a first destination. */
export interface RecoveryKeySheet {
    key: string;
    sheet: string;
    filename: string;
}

export interface AddedDestination {
    ok: true;
    id: number;
    name: string;
    recovery_key: RecoveryKeySheet | null;
}

/** What went wrong, from a dialog's request: {code, message}. */
export interface ActionError {
    code: string;
    message: string;
}

// ── Recovering files (BackupFilesController) ────────────────────────────────

/** A destination files can be recovered from, and the backups seen there. */
export interface RecoverySource {
    id: number;
    kind: DestinationKind;
    name: string;
    /** Newest first; null when nobody has looked yet. */
    backups: { id: string; time: string }[] | null;
}

type WorkState = 'queued' | 'running' | 'done' | 'failed';

/** What the backup service reads for the page: the backups, or one's files. */
export interface ReadingState {
    /** Tells this request from the ones before and after it. */
    id: string;
    state: WorkState;
    destination_id: number;
    /** Null while the list of backups is read. */
    snapshot_id: string | null;
    code: string | null;
    error: string | null;
    since: string;
}

/** The recovery in progress, or the last one until it is put away. */
export interface RecoveryStatus {
    state: WorkState;
    destination_id: number;
    snapshot_id: string;
    backup_time: string | null;
    files_total: number;
    bytes_total: number;
    files_done: number;
    bytes_done: number;
    media?: number;
    skipped?: number;
    skipped_names?: string[];
    folder_id?: string;
    folder_name?: string;
    code: string | null;
    error: string | null;
    since: string;
}

export interface RecoverStatus {
    reading: ReadingState | null;
    recovery: RecoveryStatus | null;
    activity: Activity;
}

/** A file or folder of a backup. */
export interface BackupEntry {
    id: string;
    name: string;
    type: 'file' | 'folder';
    /** Of a folder: everything in it. */
    size: number;
    files: number;
    modified_at: string | null;
    mime: string | null;
    media: boolean;
    /** What became of it since the backup. */
    now: 'same' | 'changed' | 'trash' | 'gone';
    /** The folders it was in, for a search and for what is gone. */
    path: string[] | null;
}

export interface BackupEntries {
    entries: BackupEntry[];
    total: number;
    crumbs: { id: string; name: string }[];
    summary: { files: number; folders: number; bytes: number; gone: number };
}
