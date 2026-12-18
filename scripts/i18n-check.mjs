#!/usr/bin/env node
/**
 * i18n consistency check. Plain Node, no npm dependencies; PHP (already
 * needed by the application) is used once to read the lang/*.php arrays.
 *
 *   node scripts/i18n-check.mjs            exit 1 on errors
 *   node scripts/i18n-check.mjs --strict   exit 1 on errors and on warnings
 *
 * Errors:
 *   - the en and it key sets of a client namespace differ
 *     (resources/js/i18n/locales/{en,it}/<namespace>.json)
 *   - the key sets of lang/en/<ns>.php and lang/it/<ns>.php differ
 *   - a value is empty (client JSON, lang PHP files, lang/it.json)
 *   - a literal key used in t('...') (also $t, te, tm, v-t, keypath and
 *     somethingKey: 'ns.key') does not exist
 *   - a __('ns.key') used under app/ or resources/views/ is not defined in
 *     lang/en/<ns>.php
 *   - a sentence-style __('Some sentence.') under app/ or resources/views/ is
 *     not in the baseline lang/it.json. New server messages go into a
 *     namespace pair lang/en/<ns>.php + lang/it/<ns>.php and are used as
 *     __('<ns>.key'). The only other sentences in the baseline are those of
 *     the vendor files listed in VENDOR_SENTENCE_SOURCES.
 *
 * Warnings: unused keys, placeholders that differ between en and it,
 * untranslated baseline sentences, translation keys built by concatenation.
 *
 * A source line that contains the marker "i18n-check-ignore" is not scanned.
 */
import { execFileSync } from 'node:child_process';
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const LOCALES = ['en', 'it'];
const SOURCE_LOCALE = 'en';
const CLIENT_LOCALES_DIR = 'resources/js/i18n/locales';
const CLIENT_SOURCE_DIR = 'resources/js';
const CLIENT_SOURCE_EXTENSIONS = ['.vue', '.ts', '.tsx', '.js', '.mjs'];
// Generated code and the locale files themselves are not scanned for usage.
const CLIENT_SOURCE_SKIP = [
    'resources/js/i18n/locales',
    'resources/js/actions',
    'resources/js/routes',
    'resources/js/wayfinder',
];
// PHP code that hands client keys to the pages as data (breadcrumb labels
// such as FileData::rootCrumb('files.myFiles')): a quoted string there that
// equals a client key counts as a use of that key.
const CLIENT_KEYS_FROM_SERVER_DIRS = ['app'];
const SERVER_LANG_DIR = 'lang';
const SERVER_BASELINE = 'lang/it.json';
const SERVER_SOURCE_DIRS = ['app', 'resources/views'];
// Vendor code whose English JSON sentences reach the user (validation and
// login errors). They are translated in the baseline lang/it.json like the
// application's own; a sentence these files use that is missing there is an
// error, so a package update that adds one is noticed.
const VENDOR_SENTENCE_SOURCES = [
    'vendor/laravel/fortify/src/Http/Responses/FailedPasswordConfirmationResponse.php',
    'vendor/laravel/fortify/src/Http/Responses/FailedTwoFactorLoginResponse.php',
    'vendor/laravel/fortify/src/Actions/ConfirmTwoFactorAuthentication.php',
    'vendor/laravel/passkeys/src/Http/Requests/PasskeyVerificationRequest.php',
    'vendor/laravel/passkeys/src/Http/Requests/PasskeyRegistrationRequest.php',
];
const IGNORE_MARKER = 'i18n-check-ignore';

const strict = process.argv.includes('--strict');
const errors = [];
const warnings = [];

const error = (message) => errors.push(message);
const warn = (message) => warnings.push(message);
const abs = (path) => join(ROOT, path);

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function listFiles(dir, extensions, skip = []) {
    const found = [];

    if (!existsSync(abs(dir))) {
        return found;
    }

    for (const entry of readdirSync(abs(dir), { withFileTypes: true })) {
        const path = `${dir}/${entry.name}`;

        if (skip.includes(path) || entry.name === 'node_modules') {
            continue;
        }

        if (entry.isDirectory()) {
            found.push(...listFiles(path, extensions, skip));
        } else if (extensions.some((ext) => entry.name.endsWith(ext))) {
            found.push(path);
        }
    }

    return found.sort();
}

function readJson(path) {
    try {
        return JSON.parse(readFileSync(abs(path), 'utf8'));
    } catch (e) {
        error(`${path}: not valid JSON (${e.message})`);

        return null;
    }
}

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

/**
 * Flatten a message tree into Map<dotted key, string>. Reports every leaf
 * that is not a non-empty string and every empty container. vue-i18n reads
 * a dot in a key as nesting, so client keys must not contain one; Laravel
 * allows it (validation attributes such as 'ids.*').
 */
function flatten(tree, file, dotsAllowed, prefix = '', out = new Map()) {
    const entries = Array.isArray(tree)
        ? tree.map((value, index) => [String(index), value])
        : Object.entries(tree);

    if (entries.length === 0) {
        error(
            `${file}: ${prefix ? `"${prefix.slice(0, -1)}"` : 'the file'} is empty`,
        );
    }

    for (const [key, value] of entries) {
        const path = prefix + key;

        if (!dotsAllowed && key.includes('.')) {
            error(
                `${file}: key "${path}" contains a dot; nest the keys instead`,
            );
        }

        if (typeof value === 'string') {
            if (value.trim() === '') {
                error(`${file}: value of "${path}" is empty`);
            }

            out.set(path, value);
        } else if (isPlainObject(value) || Array.isArray(value)) {
            flatten(value, file, dotsAllowed, `${path}.`, out);
        } else {
            error(`${file}: value of "${path}" must be a string`);
        }
    }

    return out;
}

function compareKeySets(label, fileOf, keysByLocale) {
    for (const locale of LOCALES) {
        for (const other of LOCALES) {
            if (other === locale) {
                continue;
            }

            for (const key of keysByLocale[locale].keys()) {
                if (!keysByLocale[other].has(key)) {
                    error(
                        `${fileOf(other, key)}: ${label} key "${key}" is missing (it exists in ${fileOf(locale, key)})`,
                    );
                }
            }
        }
    }
}

function lineOf(text, index) {
    let line = 1;

    for (
        let i = text.indexOf('\n');
        i !== -1 && i < index;
        i = text.indexOf('\n', i + 1)
    ) {
        line++;
    }

    return line;
}

/** Blank out every line that carries the ignore marker (offsets are kept). */
function withoutIgnoredLines(text) {
    if (!text.includes(IGNORE_MARKER)) {
        return text;
    }

    return text
        .split('\n')
        .map((line) =>
            line.includes(IGNORE_MARKER) ? ' '.repeat(line.length) : line,
        )
        .join('\n');
}

function placeholders(value, pattern) {
    return [
        ...new Set([...value.matchAll(pattern)].map((m) => m[1].toLowerCase())),
    ]
        .sort()
        .join(',');
}

function escapeRegExp(text) {
    return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

// ---------------------------------------------------------------------------
// 1. Client namespaces: resources/js/i18n/locales/{en,it}/<namespace>.json
// ---------------------------------------------------------------------------

/** locale -> Map<"namespace.dotted.key", value> */
const clientKeys = Object.fromEntries(
    LOCALES.map((locale) => [locale, new Map()]),
);
const clientNamespaces = new Set();

function checkClientNamespaces() {
    if (!existsSync(abs(CLIENT_LOCALES_DIR))) {
        error(`${CLIENT_LOCALES_DIR}: directory not found`);

        return;
    }

    for (const entry of readdirSync(abs(CLIENT_LOCALES_DIR), {
        withFileTypes: true,
    })) {
        if (!entry.isDirectory() || !LOCALES.includes(entry.name)) {
            error(
                `${CLIENT_LOCALES_DIR}/${entry.name}: unexpected entry, only the locale directories ${LOCALES.join(', ')} are loaded`,
            );
        }
    }

    const namespacesOf = {};

    for (const locale of LOCALES) {
        const dir = `${CLIENT_LOCALES_DIR}/${locale}`;
        const files = existsSync(abs(dir)) ? readdirSync(abs(dir)).sort() : [];

        namespacesOf[locale] = new Set();

        for (const name of files) {
            if (!name.endsWith('.json')) {
                error(
                    `${dir}/${name}: unexpected file, only <namespace>.json files are loaded`,
                );

                continue;
            }

            const namespace = name.slice(0, -'.json'.length);
            const file = `${dir}/${name}`;
            const tree = readJson(file);

            namespacesOf[locale].add(namespace);
            clientNamespaces.add(namespace);

            if (namespace.includes('.')) {
                error(`${file}: a namespace file name must not contain a dot`);
            }

            if (tree === null) {
                continue;
            }

            if (!isPlainObject(tree)) {
                error(`${file}: the top level must be an object`);

                continue;
            }

            for (const [key, value] of flatten(tree, file, false)) {
                clientKeys[locale].set(`${namespace}.${key}`, value);
            }
        }
    }

    for (const namespace of clientNamespaces) {
        for (const locale of LOCALES) {
            if (!namespacesOf[locale].has(namespace)) {
                error(
                    `${CLIENT_LOCALES_DIR}/${locale}/${namespace}.json: namespace file is missing (it exists for another locale)`,
                );
            }
        }
    }

    compareKeySets(
        'client',
        (locale, key) =>
            `${CLIENT_LOCALES_DIR}/${locale}/${key.split('.')[0]}.json`,
        Object.fromEntries(
            LOCALES.map((locale) => [
                locale,
                // A namespace file missing as a whole is reported once above.
                new Map(
                    [...clientKeys[locale]].filter(([key]) =>
                        LOCALES.every((l) =>
                            namespacesOf[l].has(key.split('.')[0]),
                        ),
                    ),
                ),
            ]),
        ),
    );

    for (const [key, value] of clientKeys[SOURCE_LOCALE]) {
        for (const locale of LOCALES) {
            const other = clientKeys[locale].get(key);

            if (
                other !== undefined &&
                placeholders(value, /\{\s*([\w.]+)\s*\}/g) !==
                    placeholders(other, /\{\s*([\w.]+)\s*\}/g)
            ) {
                warn(
                    `client key "${key}": the {placeholders} differ between ${SOURCE_LOCALE} and ${locale}`,
                );
            }
        }
    }
}

// ---------------------------------------------------------------------------
// 2. Client usage: literal keys in resources/js must exist
// ---------------------------------------------------------------------------

const KEY_SHAPE = /^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)+$/;
// t('key'), $t("key"), te(`key`), tm('key'), i18n.global.t('key') ...
const T_CALL =
    /(?<![\w$])\$?(?:t|te|tm)\(\s*(['"`])((?:\\.|(?!\1)[^\\\n])*)\1\s*(\+)?/g;
// v-t="'key'" and <i18n-t keypath="key">
const V_T = /\bv-t="'([^'"\n]+)'"/g;
const KEYPATH = /\bkeypath="([^"\n]+)"/g;
// labelKey: 'ns.key', titleKey = "ns.key", label-key="ns.key"
const KEY_PROPERTY =
    /(?<![\w$-])(?:[A-Za-z_$][\w$]*Key|[a-z][a-z0-9-]*-key)\s*[:=]\s*(['"])([^'"\n]+)\1/g;
// any quoted string, used to find keys that are passed around as data
const ANY_STRING = /(['"`])((?:\\.|(?!\1)[^\\\n])*)\1/g;
// linked messages inside values: @:ns.key or @.lower:ns.key
const LINKED = /@(?:\.[a-z]+)?:\(?([A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)+)\)?/g;

function checkClientUsage() {
    const known = clientKeys[SOURCE_LOCALE];
    const used = new Set();
    const isPrefix = (key) =>
        [...known.keys()].some((k) => k.startsWith(`${key}.`));

    const requireKey = (key, where, how) => {
        if (known.has(key)) {
            used.add(key);
        } else if (isPrefix(key)) {
            error(
                `${where}: ${how} uses "${key}", which is a group of keys and not a message`,
            );
        } else {
            error(
                `${where}: ${how} uses the key "${key}", which is missing in ${CLIENT_LOCALES_DIR}/${SOURCE_LOCALE}`,
            );
        }
    };

    // t(`files.kind.${kind}`) or t('files.kind.' + kind): every key that the
    // static parts can match counts as used; matching nothing is an error.
    const requirePattern = (parts, where, raw) => {
        if (parts.every((part) => part === '')) {
            return;
        }

        const pattern = new RegExp(`^${parts.map(escapeRegExp).join('.+')}$`);
        const matches = [...known.keys()].filter((key) => pattern.test(key));

        if (matches.length === 0) {
            error(
                `${where}: t(${raw}) cannot match any key in ${CLIENT_LOCALES_DIR}/${SOURCE_LOCALE}`,
            );
        }

        matches.forEach((key) => used.add(key));
    };

    for (const file of listFiles(
        CLIENT_SOURCE_DIR,
        CLIENT_SOURCE_EXTENSIONS,
        CLIENT_SOURCE_SKIP,
    )) {
        const text = withoutIgnoredLines(readFileSync(abs(file), 'utf8'));

        for (const match of text.matchAll(T_CALL)) {
            const [, quote, body, concatenated] = match;
            const where = `${file}:${lineOf(text, match.index)}`;

            if (quote === '`' && body.includes('${')) {
                requirePattern(body.split(/\$\{[^}]*\}/), where, `\`${body}\``);
            } else if (concatenated) {
                requirePattern([body, ''], where, `'${body}' + ...`);
            } else {
                requireKey(body, where, 't()');
            }
        }

        for (const [pattern, how] of [
            [V_T, 'v-t'],
            [KEYPATH, 'keypath'],
        ]) {
            for (const match of text.matchAll(pattern)) {
                requireKey(
                    match[1],
                    `${file}:${lineOf(text, match.index)}`,
                    how,
                );
            }
        }

        for (const match of text.matchAll(KEY_PROPERTY)) {
            const key = match[2];

            if (
                KEY_SHAPE.test(key) &&
                clientNamespaces.has(key.split('.')[0])
            ) {
                requireKey(
                    key,
                    `${file}:${lineOf(text, match.index)}`,
                    'a ...Key property',
                );
            }
        }

        // Keys handed around as plain strings ({ label: 'nav.files' } and
        // later t(item.label)) count as used. Such a key cannot be told
        // apart from other dotted strings (a route name, share.id in a
        // template expression), so a missing one is not reported here:
        // name the property ...Key to have it checked.
        for (const match of text.matchAll(ANY_STRING)) {
            if (known.has(match[2])) {
                used.add(match[2]);
            }
        }
    }

    for (const file of CLIENT_KEYS_FROM_SERVER_DIRS.flatMap((dir) =>
        listFiles(dir, ['.php']),
    )) {
        const text = withoutIgnoredLines(readFileSync(abs(file), 'utf8'));

        for (const match of text.matchAll(ANY_STRING)) {
            if (known.has(match[2])) {
                used.add(match[2]);
            }
        }
    }

    for (const locale of LOCALES) {
        for (const [key, value] of clientKeys[locale]) {
            for (const match of value.matchAll(LINKED)) {
                if (clientKeys[locale].has(match[1])) {
                    used.add(match[1]);
                } else {
                    error(
                        `${CLIENT_LOCALES_DIR}/${locale}: "${key}" links to "@:${match[1]}", which is missing`,
                    );
                }
            }
        }
    }

    const unused = new Map();

    for (const key of known.keys()) {
        if (!used.has(key)) {
            const [namespace, ...rest] = key.split('.');

            unused.set(namespace, [
                ...(unused.get(namespace) ?? []),
                rest.join('.'),
            ]);
        }
    }

    for (const [namespace, keys] of unused) {
        warn(
            `${keys.length} unused client key(s) in namespace "${namespace}": ${keys.join(', ')}`,
        );
    }

    return { usedCount: used.size };
}

// ---------------------------------------------------------------------------
// 3. Server namespaces: lang/en/<ns>.php and lang/it/<ns>.php
// ---------------------------------------------------------------------------

/** locale -> Map<"ns.dotted.key", value> */
const serverKeys = Object.fromEntries(
    LOCALES.map((locale) => [locale, new Map()]),
);
const serverNamespaces = new Set();

const PHP_DUMP = `
$root = $argv[1];
$out = [];
foreach (array_slice($argv, 2) as $locale) {
    $out[$locale] = [];
    foreach (glob("$root/lang/$locale/*.php") ?: [] as $file) {
        $out[$locale][basename($file, '.php')] = require $file;
    }
    $out[$locale] = (object) $out[$locale];
}
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
`;

function checkServerNamespaces() {
    let dump;

    try {
        dump = JSON.parse(
            execFileSync('php', ['-r', PHP_DUMP, '--', ROOT, ...LOCALES], {
                encoding: 'utf8',
                maxBuffer: 64 * 1024 * 1024,
            }),
        );
    } catch (e) {
        error(
            `${SERVER_LANG_DIR}: cannot read the PHP language files (${e.code === 'ENOENT' ? 'php was not found on the PATH' : e.message.trim()})`,
        );

        return;
    }

    const namespacesOf = {};

    for (const locale of LOCALES) {
        namespacesOf[locale] = new Set(Object.keys(dump[locale]));

        if (namespacesOf[locale].size === 0) {
            error(`${SERVER_LANG_DIR}/${locale}: no language files found`);
        }

        for (const [namespace, tree] of Object.entries(dump[locale])) {
            const file = `${SERVER_LANG_DIR}/${locale}/${namespace}.php`;

            serverNamespaces.add(namespace);

            if (!isPlainObject(tree) && !Array.isArray(tree)) {
                error(`${file}: the file must return an array`);

                continue;
            }

            for (const [key, value] of flatten(tree, file, true)) {
                serverKeys[locale].set(`${namespace}.${key}`, value);
            }
        }
    }

    for (const namespace of serverNamespaces) {
        for (const locale of LOCALES) {
            if (!namespacesOf[locale].has(namespace)) {
                error(
                    `${SERVER_LANG_DIR}/${locale}/${namespace}.php: language file is missing (it exists for another locale)`,
                );
            }
        }
    }

    compareKeySets(
        'server',
        (locale, key) =>
            `${SERVER_LANG_DIR}/${locale}/${key.split('.')[0]}.php`,
        Object.fromEntries(
            LOCALES.map((locale) => [
                locale,
                new Map(
                    [...serverKeys[locale]].filter(([key]) =>
                        LOCALES.every((l) =>
                            namespacesOf[l].has(key.split('.')[0]),
                        ),
                    ),
                ),
            ]),
        ),
    );

    for (const [key, value] of serverKeys[SOURCE_LOCALE]) {
        for (const locale of LOCALES) {
            const other = serverKeys[locale].get(key);

            if (
                other !== undefined &&
                placeholders(value, /:([A-Za-z_]+)/g) !==
                    placeholders(other, /:([A-Za-z_]+)/g)
            ) {
                warn(
                    `server key "${key}": the :placeholders differ between ${SOURCE_LOCALE} and ${locale}`,
                );
            }
        }
    }
}

// ---------------------------------------------------------------------------
// 4. Server usage: __() strings under app/ and the baseline lang/it.json
// ---------------------------------------------------------------------------

// __('...'), trans("..."), trans_choice('...'), Lang::get('...'), Lang::choice('...')
const PHP_CALL =
    /(?:(?<![\w>:$\\])(?:__|trans|trans_choice)|\bLang::(?:get|choice))\s*\(\s*(?:'((?:\\.|[^'\\])*)'|"((?:\\.|[^"\\])*)")\s*(\.)?/g;

function phpString(single, double) {
    if (single !== undefined) {
        return single.replace(/\\(['\\])/g, '$1');
    }

    // A double-quoted string with a variable in it is not a literal.
    if (/(?<!\\)\$|\{\$/.test(double)) {
        return null;
    }

    return double
        .replace(/\\n/g, '\n')
        .replace(/\\t/g, '\t')
        .replace(/\\(["\\$])/g, '$1');
}

function checkServerUsage() {
    let baseline = new Map();

    if (!existsSync(abs(SERVER_BASELINE))) {
        error(`${SERVER_BASELINE}: file not found`);
    } else {
        const tree = readJson(SERVER_BASELINE);

        if (tree !== null && !isPlainObject(tree)) {
            error(`${SERVER_BASELINE}: the top level must be an object`);
        } else if (tree !== null) {
            for (const [sentence, translation] of Object.entries(tree)) {
                if (
                    typeof translation !== 'string' ||
                    translation.trim() === ''
                ) {
                    error(
                        `${SERVER_BASELINE}: value of "${sentence}" is empty`,
                    );
                } else if (translation === sentence) {
                    warn(
                        `${SERVER_BASELINE}: "${sentence}" is not translated (same text as the English source)`,
                    );
                }
            }

            baseline = new Map(Object.entries(tree));
        }
    }

    const usedSentences = new Set();
    const files = SERVER_SOURCE_DIRS.flatMap((dir) => listFiles(dir, ['.php']));

    for (const file of VENDOR_SENTENCE_SOURCES) {
        if (existsSync(abs(file))) {
            files.push(file);
        } else {
            warn(
                `${file}: vendor file listed in VENDOR_SENTENCE_SOURCES not found (package updated or removed?)`,
            );
        }
    }

    for (const file of files) {
        const text = withoutIgnoredLines(readFileSync(abs(file), 'utf8'));
        const isVendor = file.startsWith('vendor/');

        for (const match of text.matchAll(PHP_CALL)) {
            const where = `${file}:${lineOf(text, match.index)}`;
            const key = phpString(match[1], match[2]);

            if (key === null) {
                continue;
            }

            if (match[3]) {
                if (isVendor) {
                    continue;
                }

                warn(
                    `${where}: translation key built by concatenation cannot be checked`,
                );

                continue;
            }

            if (key.includes('::')) {
                // vendor::file.key belongs to a package
                continue;
            }

            if (KEY_SHAPE.test(key)) {
                if (isVendor) {
                    continue;
                }

                if (
                    !serverKeys[SOURCE_LOCALE].has(key) &&
                    ![...serverKeys[SOURCE_LOCALE].keys()].some((k) =>
                        k.startsWith(`${key}.`),
                    )
                ) {
                    error(
                        `${where}: __('${key}') is not defined in ${SERVER_LANG_DIR}/${SOURCE_LOCALE}/${key.split('.')[0]}.php`,
                    );
                }

                continue;
            }

            usedSentences.add(key);

            if (!baseline.has(key)) {
                error(
                    `${where}: sentence-style string __('${key}') is not in the baseline ${SERVER_BASELINE}; add a key to ${SERVER_LANG_DIR}/en/<ns>.php and ${SERVER_LANG_DIR}/it/<ns>.php and use __('<ns>.key')`,
                );
            }
        }
    }

    for (const sentence of baseline.keys()) {
        if (!usedSentences.has(sentence)) {
            warn(
                `${SERVER_BASELINE}: "${sentence}" is not used under ${SERVER_SOURCE_DIRS.join(', ')}/ or by the vendor files in VENDOR_SENTENCE_SOURCES any more`,
            );
        }
    }

    return { baselineCount: baseline.size };
}

// ---------------------------------------------------------------------------

checkClientNamespaces();

const { usedCount } = checkClientUsage();

checkServerNamespaces();

const { baselineCount } = checkServerUsage();

const rel = relative(process.cwd(), ROOT) || '.';

console.log(
    `i18n-check (${rel}): ${clientNamespaces.size} client namespaces with ${clientKeys[SOURCE_LOCALE].size} keys (${usedCount} referenced), ` +
        `${serverNamespaces.size} server namespaces with ${serverKeys[SOURCE_LOCALE].size} keys, ${baselineCount} baseline sentences`,
);

for (const message of warnings) {
    console.warn(`  warning  ${message}`);
}

for (const message of errors) {
    console.error(`  error    ${message}`);
}

const failed = errors.length > 0 || (strict && warnings.length > 0);

console.log(
    `i18n-check: ${failed ? 'FAILED' : 'OK'} - ${errors.length} error(s), ${warnings.length} warning(s)${strict ? ' (strict)' : ''}`,
);

process.exit(failed ? 1 : 0);
