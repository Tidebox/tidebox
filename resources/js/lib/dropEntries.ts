/**
 * Reading what a drag-and-drop or a folder picker hands the page, down to
 * single files with their folder path.
 *
 * A drop of folders arrives as `FileSystemEntry` objects (the "entries"
 * API, supported by Chrome, Edge, Firefox and Safari). They are only
 * reachable while the drop event runs: `collectDropped()` takes them
 * synchronously and reads the folders afterwards.
 */

/** A file to upload and the folder path it sits in ("a/b"), null at the top. */
export interface DroppedSource {
    file: File;
    relativePath: string | null;
}

export interface CollectedDrop {
    /** Every file, top-level files first, then each folder walked in name order. */
    sources: DroppedSource[];
    /**
     * Every folder met on the way, the dropped ones included ("Holiday",
     * "Holiday/day 1"), empty ones too: the folder picker cannot report
     * empty folders, a drop can.
     */
    dirs: string[];
    /** Files or folders the browser would not let us read. */
    unreadable: number;
}

/**
 * Files an operating system writes into folders by itself (Finder view
 * settings, Explorer thumbnail caches and folder settings). Matched by
 * the exact name; Windows names are compared without case because its
 * file systems ignore case.
 */
const OS_JUNK = new Set(['.ds_store', 'thumbs.db', 'desktop.ini']);

export function isOsJunk(name: string): boolean {
    return OS_JUNK.has(name.toLowerCase());
}

/** Folders nested deeper than this are not read (protects against link loops). */
const MAX_DEPTH = 64;

/** `entry.file()` calls in flight at the same time. */
const FILE_PARALLEL = 16;

function hasEntryApi(item: DataTransferItem): boolean {
    return typeof item.webkitGetAsEntry === 'function';
}

/** All entries of a directory: the browser hands them out in pages (100 in Chrome). */
async function readAll(
    directory: FileSystemDirectoryEntry,
): Promise<FileSystemEntry[]> {
    const reader = directory.createReader();
    const all: FileSystemEntry[] = [];

    for (;;) {
        const page = await new Promise<FileSystemEntry[]>((resolve, reject) =>
            reader.readEntries(resolve, reject),
        );

        if (!page.length) {
            return all;
        }

        all.push(...page);
    }
}

function fileOf(entry: FileSystemFileEntry): Promise<File> {
    return new Promise<File>((resolve, reject) => entry.file(resolve, reject));
}

const byName = (a: FileSystemEntry, b: FileSystemEntry) =>
    a.name < b.name ? -1 : a.name > b.name ? 1 : 0;

/** Resolve file entries a few at a time, keeping their order. */
async function filesOf(
    entries: FileSystemFileEntry[],
): Promise<(File | null)[]> {
    const result: (File | null)[] = new Array(entries.length).fill(null);
    let next = 0;

    const worker = async () => {
        while (next < entries.length) {
            const index = next++;

            try {
                result[index] = await fileOf(entries[index]);
            } catch {
                result[index] = null;
            }
        }
    };

    await Promise.all(
        Array.from({ length: Math.min(FILE_PARALLEL, entries.length) }, worker),
    );

    return result;
}

async function walkDirectory(
    directory: FileSystemDirectoryEntry,
    path: string,
    depth: number,
    result: CollectedDrop,
): Promise<void> {
    if (depth > MAX_DEPTH) {
        result.unreadable++;

        return;
    }

    let children: FileSystemEntry[];

    try {
        children = await readAll(directory);
    } catch {
        result.unreadable++;

        return;
    }

    // Only folders that could be read are made: a folder the browser
    // refused would otherwise turn up empty on the server.
    result.dirs.push(path);

    children.sort(byName);

    const fileEntries = children.filter(
        (child): child is FileSystemFileEntry => child.isFile,
    );
    const files = await filesOf(fileEntries);

    files.forEach((file) => {
        if (file) {
            result.sources.push({ file, relativePath: path });
        } else {
            result.unreadable++;
        }
    });

    for (const child of children) {
        if (child.isDirectory) {
            await walkDirectory(
                child as FileSystemDirectoryEntry,
                `${path}/${child.name}`,
                depth + 1,
                result,
            );
        }
    }
}

/**
 * Everything a drop carries: plain files, and dropped folders read down
 * to their files and empty subfolders.
 *
 * MUST be called inside the drop handler, before any `await`: the item
 * list of a DataTransfer is emptied as soon as the event returns. The
 * entries are taken right away; only the folder reading is asynchronous.
 *
 * Browsers without the entries API fall back to `dataTransfer.files`
 * (folders are then lost, files arrive without a path).
 */
export function collectDropped(transfer: DataTransfer): Promise<CollectedDrop> {
    const result: CollectedDrop = { sources: [], dirs: [], unreadable: 0 };
    const items = Array.from(transfer.items ?? []).filter(
        (item) => item.kind === 'file',
    );

    if (!items.length || !items.some(hasEntryApi)) {
        for (const file of Array.from(transfer.files ?? [])) {
            result.sources.push({ file, relativePath: null });
        }

        return Promise.resolve(result);
    }

    const directories: FileSystemDirectoryEntry[] = [];
    const topFiles: FileSystemFileEntry[] = [];

    for (const item of items) {
        const entry = hasEntryApi(item) ? item.webkitGetAsEntry() : null;

        if (entry?.isDirectory) {
            directories.push(entry as FileSystemDirectoryEntry);

            continue;
        }

        // A plain file: take it now, it is the cheapest and surest way.
        const file = item.getAsFile();

        if (file) {
            result.sources.push({ file, relativePath: null });
        } else if (entry?.isFile) {
            topFiles.push(entry as FileSystemFileEntry);
        } else {
            result.unreadable++;
        }
    }

    if (!directories.length && !topFiles.length) {
        return Promise.resolve(result);
    }

    return (async () => {
        const files = await filesOf(topFiles);

        files.forEach((file) => {
            if (file) {
                result.sources.push({ file, relativePath: null });
            } else {
                result.unreadable++;
            }
        });

        directories.sort(byName);

        for (const directory of directories) {
            await walkDirectory(directory, directory.name, 0, result);
        }

        return result;
    })();
}

/**
 * Files chosen with `<input type="file" webkitdirectory>`: each carries
 * its path inside the chosen folder, the folder itself included
 * ("Holiday/day 1/a.jpg"), which becomes the relative path "Holiday/day 1".
 */
export function sourcesFromPicker(files: ArrayLike<File>): DroppedSource[] {
    return Array.from(files).map((file) => {
        const path = (file.webkitRelativePath || '').replace(/\\/g, '/');
        const cut = path.lastIndexOf('/');

        return {
            file,
            relativePath: cut > 0 ? path.slice(0, cut) : null,
        };
    });
}

/** Whether this browser offers a folder picker at all. */
export function supportsFolderPicker(): boolean {
    return (
        typeof HTMLInputElement !== 'undefined' &&
        'webkitdirectory' in HTMLInputElement.prototype
    );
}

/**
 * The OS files removed from a list of sources, and how many there were.
 * A folder that only held such files still counts as a folder (see
 * foldersToEnsure).
 */
export function withoutOsJunk(sources: DroppedSource[]): {
    kept: DroppedSource[];
    skipped: number;
} {
    const kept = sources.filter((source) => !isOsJunk(source.file.name));

    return { kept, skipped: sources.length - kept.length };
}

/**
 * The folders that must be created by path because no uploaded file will
 * create them: folders with nothing left to upload below them. Only the
 * deepest ones are returned (creating "a/b/c" creates "a" and "a/b").
 */
export function foldersToEnsure(
    dirs: string[],
    sources: DroppedSource[],
): string[] {
    const ancestorsOf = (path: string): string[] => {
        const parts = path.split('/');

        return parts.map((_, index) => parts.slice(0, index + 1).join('/'));
    };

    // Folders an uploaded file creates anyway, with all their parents.
    const covered = new Set<string>();

    for (const { relativePath } of sources) {
        if (relativePath) {
            ancestorsOf(relativePath).forEach((path) => covered.add(path));
        }
    }

    const needed = Array.from(new Set(dirs)).filter(
        (path) => path !== '' && !covered.has(path),
    );

    // Parents of another needed folder are made with it.
    const parents = new Set<string>();

    for (const path of needed) {
        ancestorsOf(path)
            .slice(0, -1)
            .forEach((parent) => parents.add(parent));
    }

    return needed.filter((path) => !parents.has(path));
}
