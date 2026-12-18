import DOMPurify from 'dompurify';
import { Marked } from 'marked';

/**
 * HTML made from a user's file (Markdown, Word) before it is put into the
 * page with v-html. Never imported statically: the viewers load this
 * module, and with it marked and DOMPurify, only when such a file is
 * opened.
 *
 * The content is shown inside the application's own origin, on the owner's
 * pages and on public share pages, so the rules are strict:
 *  - DOMPurify with the HTML profile (no SVG, no MathML), and no tags that
 *    run, submit, embed or restyle anything (style, form, input, button,
 *    iframe, object, embed and the media tags);
 *  - no style, class or legacy presentation attributes, so a document
 *    cannot draw over the page (a "fixed inset-0" class or an inline
 *    position:fixed would otherwise use the application's own CSS); the
 *    only classes kept are the ones the renderers below write themselves;
 *  - nothing is loaded from elsewhere: images keep only data: sources
 *    (what Word files carry), other images become a link or their text, so
 *    the page CSP (img-src 'self' data: blob:) is never violated;
 *  - links open in a new tab without referrer or opener.
 */

const FORBID_TAGS = [
    'style',
    'form',
    'input',
    'button',
    'select',
    'textarea',
    'iframe',
    'frame',
    'frameset',
    'object',
    'embed',
    'video',
    'audio',
    'source',
    'track',
    'picture',
    'link',
    'meta',
    'base',
];

const FORBID_ATTR = [
    'style',
    'background',
    'srcset',
    'sizes',
    'poster',
    'formaction',
];

/** Classes written by the renderers below (and fenced code languages). */
const KEPT_CLASS =
    /^(?:language-[\w+#.-]+|cs-(?:task|image-link|image-missing))$/;

const DATA_IMAGE = /^data:image\/[a-z0-9.+-]+[;,]/i;

const purify = DOMPurify(window);

purify.addHook('afterSanitizeAttributes', (node) => {
    if (node.nodeType !== 1) {
        return;
    }

    const element = node as Element;
    const classes = element.getAttribute('class');

    if (classes !== null) {
        const kept = classes
            .split(/\s+/)
            .filter((name) => KEPT_CLASS.test(name))
            .join(' ');

        if (kept === '') {
            element.removeAttribute('class');
        } else {
            element.setAttribute('class', kept);
        }
    }

    switch (element.tagName) {
        case 'A': {
            const href = element.getAttribute('href');

            if (href === null) {
                break;
            }

            // In-page anchors stay in the document; anything else would
            // otherwise replace the application (or the share page).
            if (!href.startsWith('#')) {
                element.setAttribute('target', '_blank');
                element.setAttribute('rel', 'noopener noreferrer');
            }

            element.setAttribute('referrerpolicy', 'no-referrer');
            break;
        }

        case 'IMG': {
            const src = element.getAttribute('src') ?? '';

            if (!DATA_IMAGE.test(src)) {
                // Relative paths cannot be resolved to sibling files and
                // remote ones are blocked by the CSP: never request them.
                element.removeAttribute('src');
                element.setAttribute('data-unloaded', '');
            }

            element.setAttribute('loading', 'lazy');
            element.setAttribute('decoding', 'async');
            element.setAttribute('referrerpolicy', 'no-referrer');
            break;
        }
    }
});

export function sanitizeHtml(html: string): string {
    return purify.sanitize(html, {
        USE_PROFILES: { html: true },
        FORBID_TAGS,
        FORBID_ATTR,
        SANITIZE_NAMED_PROPS: true,
    });
}

function escapeHtml(text: string): string {
    return text
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

const markdown = new Marked({
    gfm: true,
    renderer: {
        // GitHub task lists: drawn by CSS, since <input> is not allowed.
        checkbox({ checked }) {
            return `<span class="cs-task" data-checked="${checked ? 'true' : 'false'}"></span> `;
        },
        image({ href, text }) {
            if (DATA_IMAGE.test(href)) {
                return false;
            }

            const label = escapeHtml(text.trim() !== '' ? text : href);

            if (/^https?:\/\//i.test(href)) {
                return `<a class="cs-image-link" href="${escapeHtml(href)}">${label}</a>`;
            }

            return `<span class="cs-image-missing">${label}</span>`;
        },
    },
});

/** Markdown (GitHub flavour) to sanitised HTML. */
export function renderMarkdown(source: string): string {
    return sanitizeHtml(markdown.parse(source, { async: false }));
}
