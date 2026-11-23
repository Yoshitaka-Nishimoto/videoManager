// 「本文を貼り付ける」のリッチテキストの入力欄に貼る HTML を整える（情報源の詳細）。
//
// ページから写した HTML には、スタイル・クラス・スクリプト・data: の画像などが付いてくる。送る量を減らし、
// 入力欄の中で何も動かないよう、文章の構造・リンク・画像に要るタグと属性（href・src・alt）だけを残す。
// 保存のときに、サーバーでさらに文章にする（app/Services/Web/PastedHtmlConverter.php）。

const DROP_TAGS = new Set(['SCRIPT', 'STYLE', 'NOSCRIPT', 'TEMPLATE', 'SVG', 'IFRAME', 'OBJECT', 'EMBED', 'BUTTON', 'INPUT', 'SELECT', 'TEXTAREA', 'HEAD', 'TITLE', 'META', 'LINK', 'CANVAS', 'VIDEO', 'AUDIO']);

const KEEP_TAGS = new Set([
    'A', 'IMG', 'BR', 'HR', 'P', 'DIV', 'SECTION', 'ARTICLE', 'MAIN', 'HEADER', 'FOOTER', 'BLOCKQUOTE', 'PRE', 'CODE',
    'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'UL', 'OL', 'LI', 'DL', 'DT', 'DD',
    'TABLE', 'THEAD', 'TBODY', 'TFOOT', 'TR', 'TH', 'TD', 'CAPTION', 'FIGURE', 'FIGCAPTION', 'STRONG', 'B', 'EM', 'I',
]);

const SAFE_URL = /^(https?:|mailto:|\/|\.{0,2}\/|[^:]*$)/i;

/**
 * @param {string} html
 * @returns {string}
 */
export function cleanPastedHtml(html) {
    const doc = new DOMParser().parseFromString(html, 'text/html');
    clean(doc.body);

    return doc.body.innerHTML;
}

/** @param {Element} parent */
function clean(parent) {
    for (const node of [...parent.childNodes]) {
        if (node.nodeType === Node.COMMENT_NODE) {
            node.remove();
            continue;
        }

        if (node.nodeType !== Node.ELEMENT_NODE) {
            continue;
        }

        const tag = node.tagName.toUpperCase();

        if (DROP_TAGS.has(tag)) {
            node.remove();
            continue;
        }

        clean(node);

        if (!KEEP_TAGS.has(tag)) {
            // span・font など、見た目だけのタグは中身だけ残す。
            node.replaceWith(...node.childNodes);
            continue;
        }

        const href = node.getAttribute('href');
        const src = node.getAttribute('src') || node.getAttribute('data-src');
        const alt = node.getAttribute('alt');

        for (const attribute of [...node.attributes]) {
            node.removeAttribute(attribute.name);
        }

        if (tag === 'A' && href && SAFE_URL.test(href.trim())) {
            node.setAttribute('href', href.trim());
            node.setAttribute('target', '_blank');
            node.setAttribute('rel', 'noopener noreferrer');
        }

        if (tag === 'IMG') {
            // data: の画像は大きく、元のページにもないので、説明だけにする。
            if (!src || !SAFE_URL.test(src.trim()) || /^data:/i.test(src.trim())) {
                node.replaceWith(alt ? `［画像：${alt}］` : '');
                continue;
            }

            node.setAttribute('src', src.trim());
            node.setAttribute('referrerpolicy', 'no-referrer');

            if (alt) {
                node.setAttribute('alt', alt);
            }
        }
    }
}
