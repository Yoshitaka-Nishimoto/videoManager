<?php

namespace App\Services\Web;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * 「本文を貼り付ける」にリッチテキスト（ページから写した HTML）で貼った本文を、分析に渡せる文章にする。
 *
 * リンクは「[文字](URL)」、画像は 1 行の「![説明](URL)」で残し、表示のとき（<x-source-text>）にリンク・画像に戻す。
 * 見出しは「#」、箇条書きは「- 」、コードは「```」で囲む。太字などの見た目は残さない。
 * URL は http・https（リンクは mailto も）だけを残す。data: の画像（大きく、元のページにない）や blob: は説明だけにする。
 */
class PastedHtmlConverter
{
    /** 中身ごと捨てるタグ。 */
    private const SKIP_TAGS = ['script', 'style', 'noscript', 'template', 'svg', 'iframe', 'object', 'embed', 'button', 'input', 'select', 'textarea', 'head', 'title', 'meta', 'link'];

    /** 前後で改行するタグ。 */
    private const BLOCK_TAGS = ['p', 'div', 'section', 'article', 'main', 'header', 'footer', 'nav', 'aside', 'form', 'ul', 'ol', 'dl', 'dt', 'dd', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'blockquote', 'figure', 'figcaption', 'details', 'summary', 'caption', 'address'];

    /** コードの囲みの中を、行の空白の整理から守るための目印。 */
    private const FENCE = '```';

    public function __construct(private readonly WebPageClient $web) {}

    /**
     * @param  ?string  $baseUrl  相対 URL（/images/a.png など）を解決する、元のページの URL
     */
    public function toText(string $html, ?string $baseUrl = null): string
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><body>'.$html.'</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $body = $document->getElementsByTagName('body')->item(0);

        return $body === null ? '' : $this->normalize($this->children($body, $baseUrl));
    }

    private function children(DOMNode $node, ?string $baseUrl): string
    {
        $text = '';

        foreach ($node->childNodes as $child) {
            $text .= $this->node($child, $baseUrl);
        }

        return $text;
    }

    private function node(DOMNode $node, ?string $baseUrl): string
    {
        if ($node instanceof DOMText) {
            return preg_replace('/\s+/u', ' ', $node->nodeValue);
        }

        if (! $node instanceof DOMElement) {
            return '';
        }

        $tag = strtolower($node->tagName);

        return match (true) {
            in_array($tag, self::SKIP_TAGS, true) => '',
            $tag === 'br' => "\n",
            $tag === 'hr' => "\n\n---\n\n",
            $tag === 'img' => $this->image($node, $baseUrl),
            $tag === 'a' => $this->link($node, $baseUrl),
            $tag === 'pre' => "\n\n".self::FENCE."\n".rtrim($node->textContent)."\n".self::FENCE."\n\n",
            (bool) preg_match('/^h([1-6])$/', $tag, $level) => "\n\n".str_repeat('#', (int) $level[1]).' '.$this->inline($this->children($node, $baseUrl))."\n\n",
            $tag === 'li' => "\n".$this->listMarker($node).trim($this->children($node, $baseUrl))."\n",
            $tag === 'td', $tag === 'th' => ' '.trim($this->children($node, $baseUrl)).' |',
            $tag === 'tr' => "\n|".$this->children($node, $baseUrl)."\n",
            in_array($tag, self::BLOCK_TAGS, true) => "\n".$this->children($node, $baseUrl)."\n",
            default => $this->children($node, $baseUrl),
        };
    }

    private function listMarker(DOMElement $item): string
    {
        $parent = $item->parentNode;

        if (! $parent instanceof DOMElement || strtolower($parent->tagName) !== 'ol') {
            return '- ';
        }

        $number = 1;

        for ($sibling = $item->previousSibling; $sibling !== null; $sibling = $sibling->previousSibling) {
            if ($sibling instanceof DOMElement && strtolower($sibling->tagName) === 'li') {
                $number++;
            }
        }

        return "{$number}. ";
    }

    private function image(DOMElement $img, ?string $baseUrl): string
    {
        $alt = $this->label($img->getAttribute('alt') ?: $img->getAttribute('title'));
        $src = $this->url($img->getAttribute('src') ?: $img->getAttribute('data-src'), $baseUrl, ['http', 'https']);

        if ($src === null) {
            return $alt === '' ? '' : "［画像：{$alt}］";
        }

        return "\n![{$alt}]({$src})\n";
    }

    private function link(DOMElement $a, ?string $baseUrl): string
    {
        $inner = $this->children($a, $baseUrl);
        $href = $this->url($a->getAttribute('href'), $baseUrl, ['http', 'https', 'mailto']);
        $label = $this->label($inner);

        // 画像を包むリンク・ページ内のリンク（#…）・URL のないリンクは、中身だけを残す。
        if ($href === null || str_contains($inner, '![') || $label === '') {
            return $inner;
        }

        return "[{$label}]({$href})";
    }

    /**
     * リンクの文字・画像の説明。改行を詰め、括弧の対応を崩す「[」「]」は全角にする。
     */
    private function label(string $text): string
    {
        return str_replace(['[', ']'], ['［', '］'], trim(preg_replace('/\s+/u', ' ', $text)));
    }

    private function inline(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * @param  list<string>  $schemes
     */
    private function url(string $url, ?string $baseUrl, array $schemes): ?string
    {
        $url = trim($url);

        if ($url === '' || str_starts_with($url, '#')) {
            return null;
        }

        if (! preg_match('/^[a-z][a-z0-9+.-]*:/i', $url) && $baseUrl !== null) {
            $url = $this->web->absoluteUrl($url, $baseUrl);
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if (! in_array($scheme, $schemes, true)) {
            return null;
        }

        // 表示のときに「(URL)」の終わりを見分けられるよう、空白と括弧は % で表す。
        return str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $url);
    }

    /**
     * 行ごとに空白を詰め、空行の連続を 1 行にする。コードの囲みの中はそのまま残す。
     */
    private function normalize(string $text): string
    {
        $lines = [];
        $inFence = false;

        foreach (preg_split('/\R/u', $text) as $line) {
            if (trim($line) === self::FENCE) {
                $inFence = ! $inFence;
                $lines[] = self::FENCE;

                continue;
            }

            $lines[] = $inFence ? rtrim($line) : trim(preg_replace('/[ \t\x{00A0}\x{3000}]+/u', ' ', $line));
        }

        return trim(preg_replace(["/\n{3,}/", "/\n\n(?=(- |\d+\. ))/"], ["\n\n", "\n"], implode("\n", $lines)));
    }
}
