/** What App\Services\Import\ImportReport sends to Settings > Import. */

export type ImportSource = 'google' | 'icloud' | 'zip';

export type ImportStatus =
    | 'checking'
    | 'ready'
    | 'running'
    | 'stopped'
    | 'done'
    | 'failed';

export interface ImportOptions {
    albums: boolean;
    favourites: boolean;
    archived_photos: boolean;
    delete_archives: boolean;
}

/** Counts of a photo library, each photo once. */
export interface PhotoCounts {
    photos: number;
    without_information: number;
    other_files: number;
    albums: number;
    /** Out of sight at the service: in Google's archive, hidden in iCloud. */
    archived: number;
    trashed: number;
    lone_information: number;
    unreadable_information: number;
    /** Of iCloud only: photos of albums that were not found by their names. */
    unsure_in_albums?: number;
    /** Counted in "archived" too: the lists do not say clearly whether they are hidden. */
    maybe_hidden?: number;
    memories?: number;
}

export interface ImportedArchive {
    id: number;
    /** Its file; null once it is gone. */
    file: string | null;
    name: string;
    size: number;
    status: 'waiting' | 'read' | 'done' | 'deleted' | 'failed';
    /** Why it could not be read, or why it was not deleted. */
    error: string | null;
}

export interface ImportView {
    id: string;
    source: ImportSource;
    status: ImportStatus;
    options: ImportOptions;
    target: string;
    /** The folder it went to, when it is there. */
    target_id: string | null;
    /** The archives were read: from here on files are stored. */
    checked: boolean;
    started_at: string | null;
    finished_at: string | null;
    /** What it waits for: the worker, or an import that a command does. */
    waits: 'worker' | 'import' | null;
    /** The archive or the file it is at. */
    current: string | null;
    files: {
        total: number;
        stored: number;
        known: number;
        failed: number;
        ignored: number;
    };
    bytes: { total: number; done: number; stored: number };
    information: { read: number; total: number } | null;
    photos: PhotoCounts | null;
    /** Once it is over: the albums that got something, and whether photos came. */
    came: { albums: number; media: boolean } | null;
    /** Only while it is ready. */
    summary: {
        photos: number;
        albums: number;
        other: number;
        known_photos: number;
        known_other: number;
    } | null;
    error: string | null;
    archives: ImportedArchive[];
    /** Names of parts of the export that seem to be missing. */
    missing: string[];
    incomplete: boolean;
}

export interface ImportRoom {
    /** Null: nothing limits it. */
    free: number | null;
    limit: 'quota' | 'disk' | null;
    needed: Record<
        'all_keep' | 'all_delete' | 'visible_keep' | 'visible_delete',
        number
    >;
}

export interface PastImport {
    id: string;
    source: ImportSource;
    status: 'done' | 'failed';
    finished_at: string | null;
    stored: number;
    failed: number;
}

/** A ZIP file of the account. */
export interface Archive {
    id: string;
    name: string;
    size: number;
    /** The path of its folder ("" at the top). */
    folder: string;
    modified_at: string | null;
}

/** Archives to begin with: those of an import that was called off. */
export interface ImportDraft {
    source: ImportSource;
    archives: Archive[];
}

export type EntryList = 'failed' | 'without_information';

export interface ListedEntry {
    id: number;
    path: string;
    archive: string;
    code: string | null;
}
