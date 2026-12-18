/**
 * Binary data PDF.js asks for while reading a document: the CMaps of CJK
 * text and the standard fonts (Symbol, ZapfDingbats and those a document
 * names without embedding them). Vite copies the files of pdfjs-dist into
 * the build with hashed names, so PDF.js gets this lookup instead of base
 * URLs. Loaded only together with the PDF viewer.
 *
 * Files under the asset inline limit come back as data: URLs, which the
 * page CSP does not allow to fetch (connect-src 'self'): those are decoded
 * here instead.
 */
const CMAPS = import.meta.glob<string>(
    '/node_modules/pdfjs-dist/cmaps/*.bcmap',
    { query: '?url', import: 'default', eager: true },
);

const STANDARD_FONTS = import.meta.glob<string>(
    '/node_modules/pdfjs-dist/standard_fonts/*.{pfb,ttf}',
    { query: '?url', import: 'default', eager: true },
);

function byFileName(files: Record<string, string>): Map<string, string> {
    const map = new Map<string, string>();

    for (const [path, url] of Object.entries(files)) {
        map.set(path.slice(path.lastIndexOf('/') + 1), url);
    }

    return map;
}

const LOOKUP: Record<string, Map<string, string>> = {
    cMapUrl: byFileName(CMAPS),
    standardFontDataUrl: byFileName(STANDARD_FONTS),
};

function decodeDataUrl(url: string): Uint8Array {
    const comma = url.indexOf(',');
    const meta = url.slice(5, comma);
    const payload = url.slice(comma + 1);

    if (meta.endsWith(';base64')) {
        const binary = atob(payload);
        const out = new Uint8Array(binary.length);

        for (let i = 0; i < binary.length; i++) {
            out[i] = binary.charCodeAt(i);
        }

        return out;
    }

    return new TextEncoder().encode(decodeURIComponent(payload));
}

/**
 * Passed to getDocument() as `BinaryDataFactory`: PDF.js constructs it and
 * calls fetch({ kind, filename }) from the main thread.
 */
export class PdfAssetFactory {
    async fetch({
        kind,
        filename,
    }: {
        kind: string;
        filename: string;
    }): Promise<Uint8Array> {
        const url = LOOKUP[kind]?.get(filename);

        if (!url) {
            throw new Error(`No bundled ${kind} file ${filename}`);
        }

        if (url.startsWith('data:')) {
            return decodeDataUrl(url);
        }

        const response = await fetch(url, { credentials: 'same-origin' });

        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        return new Uint8Array(await response.arrayBuffer());
    }
}
