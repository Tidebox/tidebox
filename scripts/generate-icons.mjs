#!/usr/bin/env node
/**
 * One-off generator of the app icons from resources/brand/icon.svg.
 *
 *   node scripts/generate-icons.mjs
 *
 * Writes (all committed, so neither the build nor the server needs this):
 *   public/icons/icon-192.png           manifest icon, purpose "any"
 *   public/icons/icon-512.png           manifest icon, purpose "any"
 *   public/icons/icon-maskable-512.png  manifest icon, purpose "maskable"
 *   public/apple-touch-icon.png         180x180, opaque (iOS adds its own mask)
 *   public/favicon.svg                  the source SVG, comments stripped
 *   public/favicon.ico                  16, 32 and 48 px PNG frames
 *
 * The SVG is rendered by Playwright's Chromium. The Playwright npm package is
 * not needed: the script runs the headless shell that Playwright downloaded
 * (~/.cache/ms-playwright, or PLAYWRIGHT_BROWSERS_PATH) with --screenshot.
 * Set CHROMIUM=/path/to/chrome to use another Chromium build.
 */
import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { homedir, tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const source = join(root, 'resources/brand/icon.svg');
const publicDir = join(root, 'public');

// ── Chromium ─────────────────────────────────────────────────────────────────

function findChromium() {
    if (process.env.CHROMIUM) {
        return process.env.CHROMIUM;
    }

    const base = process.env.PLAYWRIGHT_BROWSERS_PATH || join(homedir(), '.cache/ms-playwright');

    if (!existsSync(base)) {
        return null;
    }

    // Newest revision first; the headless shell is preferred (smaller, made
    // for exactly this), the full Chromium works too.
    const candidates = readdirSync(base)
        .map((name) => {
            const match = name.match(/^(chromium_headless_shell|chromium)-(\d+)$/);

            return match ? { name, shell: match[1] === 'chromium_headless_shell', revision: Number(match[2]) } : null;
        })
        .filter(Boolean)
        .sort((a, b) => b.revision - a.revision || Number(b.shell) - Number(a.shell));

    const binaries = [
        'chrome-headless-shell-linux64/chrome-headless-shell',
        'chrome-linux/headless_shell',
        'chrome-linux64/chrome',
        'chrome-linux/chrome',
    ];

    for (const candidate of candidates) {
        for (const binary of binaries) {
            const path = join(base, candidate.name, binary);

            if (existsSync(path)) {
                return path;
            }
        }
    }

    return null;
}

const chromium = findChromium();

if (!chromium) {
    console.error('No Chromium found. Run "npx playwright install chromium-headless-shell" or set CHROMIUM.');
    process.exit(1);
}

// ── SVG variants ─────────────────────────────────────────────────────────────

const svg = readFileSync(source, 'utf8').replace(/<!--[\s\S]*?-->\s*/g, '');

if (!/data-part="tile"/.test(svg) || !/data-part="glyph"/.test(svg)) {
    console.error('resources/brand/icon.svg must contain data-part="tile" and data-part="glyph".');
    process.exit(1);
}

/**
 * A square variant without rounded corners, with the artwork scaled around
 * the centre. Maskable icons are cropped by the launcher to any shape inside
 * the full square; their artwork must stay within the central 80% circle.
 */
function fullBleed(scale) {
    return svg
        .replace(/(<rect data-part="tile"[^>]*?)\srx="[^"]*"/, '$1 rx="0"')
        .replace(
            '<g data-part="glyph">',
            `<g data-part="glyph" transform="translate(256 256) scale(${scale}) translate(-256 -256)">`,
        );
}

const variants = {
    any: svg,
    maskable: fullBleed(0.78),
    apple: fullBleed(0.9),
};

// ── Rendering ────────────────────────────────────────────────────────────────

const work = mkdtempSync(join(tmpdir(), 'tidebox-icons-'));

function render(variant, size) {
    const html = join(work, `${variant}-${size}.html`);
    const png = join(work, `${variant}-${size}.png`);
    const data = Buffer.from(variants[variant]).toString('base64');

    writeFileSync(
        html,
        `<!doctype html><html><head><style>html,body{margin:0;padding:0;background:transparent;overflow:hidden}` +
            `img{display:block;width:${size}px;height:${size}px}</style></head>` +
            `<body><img src="data:image/svg+xml;base64,${data}" alt=""></body></html>`,
    );

    const result = spawnSync(
        chromium,
        [
            '--headless',
            '--no-sandbox',
            '--disable-gpu',
            '--hide-scrollbars',
            '--force-device-scale-factor=1',
            '--default-background-color=00000000',
            `--window-size=${size},${size}`,
            `--screenshot=${png}`,
            `file://${html}`,
        ],
        { encoding: 'utf8', timeout: 60_000 },
    );

    if (result.status !== 0 || !existsSync(png)) {
        console.error(result.stderr || result.error);

        throw new Error(`Chromium could not render ${variant} at ${size}px`);
    }

    const buffer = readFileSync(png);
    const [width, height] = [buffer.readUInt32BE(16), buffer.readUInt32BE(20)];

    if (width !== size || height !== size) {
        throw new Error(`${variant} rendered at ${width}x${height}, expected ${size}x${size}`);
    }

    return buffer;
}

/** An ICO file whose frames are PNG images (supported since Windows Vista). */
function ico(frames) {
    const header = Buffer.alloc(6 + frames.length * 16);
    header.writeUInt16LE(0, 0);
    header.writeUInt16LE(1, 2);
    header.writeUInt16LE(frames.length, 4);

    let offset = header.length;

    frames.forEach(({ size, png }, index) => {
        const entry = 6 + index * 16;
        header.writeUInt8(size >= 256 ? 0 : size, entry);
        header.writeUInt8(size >= 256 ? 0 : size, entry + 1);
        header.writeUInt8(0, entry + 2);
        header.writeUInt8(0, entry + 3);
        header.writeUInt16LE(1, entry + 4);
        header.writeUInt16LE(32, entry + 6);
        header.writeUInt32LE(png.length, entry + 8);
        header.writeUInt32LE(offset, entry + 12);
        offset += png.length;
    });

    return Buffer.concat([header, ...frames.map((frame) => frame.png)]);
}

try {
    mkdirSync(join(publicDir, 'icons'), { recursive: true });

    const outputs = {
        'icons/icon-192.png': render('any', 192),
        'icons/icon-512.png': render('any', 512),
        'icons/icon-maskable-512.png': render('maskable', 512),
        'apple-touch-icon.png': render('apple', 180),
        'favicon.ico': ico([16, 32, 48].map((size) => ({ size, png: render('any', size) }))),
        'favicon.svg': Buffer.from(svg.trim() + '\n'),
    };

    for (const [path, content] of Object.entries(outputs)) {
        writeFileSync(join(publicDir, path), content);
        console.log(`public/${path}  ${content.length} bytes`);
    }
} finally {
    rmSync(work, { recursive: true, force: true });
}
