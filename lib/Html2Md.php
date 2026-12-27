<?php
/**
 * HTML → Markdown
 *
 * 针对 WordPress 正文做了几处专门处理：
 *  - 去掉 Gutenberg 区块注释 <!-- wp:xxx -->
 *  - 去掉 [caption]/[gallery]/[embed] 等短代码外壳，保留内部内容
 *  - <figure>/<figcaption> 转成 Markdown 图片 + 斜体说明
 *  - 复杂表格退化为原始 HTML，避免表格结构被破坏
 */

namespace TypechoPlugin\WxrImporter;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class Html2Md
{
    const BLOCK = array(
        'address', 'article', 'aside', 'div', 'section', 'header', 'footer', 'main',
        'figure', 'figcaption', 'dl', 'dt', 'dd', 'center', 'details', 'summary',
    );

    /** @var array */
    private static $listStack = array();

    public static function convert($html)
    {
        $html = (string) $html;
        if ('' === trim($html)) {
            return '';
        }

        $html = self::cleanup($html);

        $doc = new \DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        $loaded = $doc->loadHTML(
            '<?xml encoding="UTF-8"><div id="wxr-root">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_PARSEHUGE
        );
        libxml_clear_errors();

        if (!$loaded) {
            // 解析失败就退回纯文本
            return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        // XML 处理指令节点（loadHTML 时自动插入的那段）
        foreach ($doc->childNodes as $node) {
            if ($node->nodeType === XML_PI_NODE) {
                $doc->removeChild($node);
                break;
            }
        }

        $root = $doc->getElementById('wxr-root');
        if (!$root && $doc->documentElement && 'div' === strtolower($doc->documentElement->nodeName)) {
            $root = $doc->documentElement;
        }
        if (!$root) {
            foreach ($doc->childNodes as $node) {
                if ($node->nodeType === XML_ELEMENT_NODE && 'div' === strtolower($node->nodeName)) {
                    $root = $node;
                    break;
                }
            }
        }
        if (!$root) {
            return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        self::$listStack = array();
        $md = self::renderChildren($root);

        return self::tidy($md);
    }

    /**
     * 结构性清理：区块注释、短代码、WordPress 特有的垃圾
     */
    private static function cleanup($html)
    {
        // Gutenberg 注释块
        $html = preg_replace('/<!--\s*\/?wp:.*?-->/s', '', $html);
        // 其余 HTML 注释（保留条件注释之外的都清掉）
        $html = preg_replace('/<!--(?!\[if).*?-->/s', '', $html);

        // [caption id=".." align=".." width=".."]图片 说明[/caption]
        $html = preg_replace_callback(
            '/\[caption[^\]]*\](.*?)\[\/caption\]/is',
            function ($m) {
                return $m[1] . "\n";
            },
            $html
        );

        // [gallery ...] / [embed]..[/embed] / [video]..[/video] 之类
        $html = preg_replace('/\[gallery[^\]]*\]/i', '', $html);
        $html = preg_replace('/\[\/?(embed|video|audio|playlist|wp_caption)[^\]]*\]/i', '', $html);

        // 未知短代码统一剥离标签，保留内部文本
        $html = preg_replace('/\[([a-z0-9_\-]+)((?:\s+[^\]]*)?)\]/i', '', $html);
        $html = preg_replace('/\[\/([a-z0-9_\-]+)\]/i', '', $html);

        // 空段落
        $html = preg_replace('/<p[^>]*>\s*(&nbsp;|\s)*<\/p>/i', '', $html);
        // script / style / noscript
        $html = preg_replace('/<(script|style|noscript)\b[^>]*>.*?<\/\1>/is', '', $html);

        return $html;
    }

    private static function renderChildren(\DOMNode $node)
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            $out .= self::renderNode($child);
        }
        return $out;
    }

    private static function renderNode(\DOMNode $node)
    {
        if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
            return self::escapeText($node->nodeValue);
        }
        if ($node->nodeType !== XML_ELEMENT_NODE) {
            return '';
        }

        /** @var DOMElement $node */
        $tag = strtolower($node->nodeName);
        $inner = self::renderChildren($node);

        switch ($tag) {
            case 'p':
                return "\n\n" . trim($inner) . "\n\n";

            case 'br':
                return "  \n";

            case 'hr':
                return "\n\n---\n\n";

            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
                $level = (int) substr($tag, 1);
                return "\n\n" . str_repeat('#', $level) . ' ' . trim(strip_tags($inner)) . "\n\n";

            case 'strong':
            case 'b':
                $text = trim($inner);
                return '' === $text ? '' : '**' . $text . '**';

            case 'em':
            case 'i':
                $text = trim($inner);
                return '' === $text ? '' : '*' . $text . '*';

            case 'del':
            case 's':
            case 'strike':
                $text = trim($inner);
                return '' === $text ? '' : '~~' . $text . '~~';

            case 'code':
                if ($node->parentNode && 'pre' === strtolower($node->parentNode->nodeName)) {
                    return $node->textContent;
                }
                return '`' . trim($node->textContent) . '`';

            case 'pre':
                $code = rtrim($node->textContent);
                $lang = '';
                if (preg_match('/lang(?:uage)?-([a-z0-9+#]+)/i', (string) $node->getAttribute('class'), $m)) {
                    $lang = $m[1];
                }
                return "\n\n```" . $lang . "\n" . $code . "\n```\n\n";

            case 'blockquote':
                $lines = preg_split('/\n{1,}/', trim($inner));
                $quoted = array();
                foreach ($lines as $line) {
                    $quoted[] = '> ' . rtrim($line);
                }
                return "\n\n" . implode("\n", $quoted) . "\n\n";

            case 'a':
                $href = trim($node->getAttribute('href'));
                $text = trim($inner);
                if ('' === $href || 0 === strpos($href, 'javascript:')) {
                    return $text;
                }
                if ('' === $text) {
                    $text = $href;
                }
                return '[' . $text . '](' . self::escapeUrl($href) . ')';

            case 'img':
                return self::renderImage($node);

            case 'ul':
            case 'ol':
                self::$listStack[] = ('ol' === $tag);
                $body = self::renderChildren($node);
                array_pop(self::$listStack);
                return "\n\n" . rtrim($body) . "\n\n";

            case 'li':
                $depth = max(0, count(self::$listStack) - 1);
                $ordered = !empty(self::$listStack) ? self::$listStack[count(self::$listStack) - 1] : false;
                $prefix = str_repeat('  ', $depth) . ($ordered ? '1. ' : '- ');
                // 嵌套列表自己带缩进，这里只把多余空行收掉
                $content = preg_replace('/\n{2,}/', "\n", trim($inner));
                return "\n" . $prefix . $content;

            case 'table':
                return self::renderTable($node);

            case 'figure':
                return "\n\n" . trim($inner) . "\n\n";

            case 'figcaption':
                $text = trim(strip_tags($inner));
                return '' === $text ? '' : "\n\n*" . $text . "*\n\n";

            case 'iframe':
            case 'video':
            case 'audio':
            case 'embed':
            case 'object':
                // 媒体嵌入保留 HTML，Markdown 无能为力
                $raw = $node->ownerDocument->saveHTML($node);
                return "\n\n" . $raw . "\n\n";

            case 'sup':
            case 'sub':
            case 'kbd':
            case 'mark':
            case 'span':
                return $inner;

            case 'dl':
                return "\n\n" . trim($inner) . "\n\n";

            case 'dt':
                return "\n\n**" . trim($inner) . "**\n";

            case 'dd':
                return ': ' . trim($inner) . "\n";

            default:
                if (in_array($tag, self::BLOCK, true)) {
                    return "\n\n" . trim($inner) . "\n\n";
                }
                return $inner;
        }
    }

    private static function renderImage(\DOMElement $node)
    {
        $src = trim($node->getAttribute('src'));
        if ('' === $src) {
            // 懒加载图片
            foreach (array('data-src', 'data-lazy-src', 'data-original') as $attr) {
                if ($node->hasAttribute($attr)) {
                    $src = trim($node->getAttribute($attr));
                    break;
                }
            }
        }
        if ('' === $src) {
            return '';
        }

        $alt = trim($node->getAttribute('alt'));
        // 刻意不输出 "title" 语法：Typecho 自带 Markdown 解析器会把 title 写坏到 alt 里
        $md = '![' . $alt . '](' . self::escapeUrl($src) . ')';

        // WordPress 的 <a><img></a> 灯箱链接：外链指向图片本身时丢掉外层链接
        $parent = $node->parentNode;
        if ($parent && 'a' === strtolower($parent->nodeName) && trim($parent->getAttribute('href')) === $src) {
            return $md;
        }

        return $md;
    }

    private static function renderTable(\DOMElement $table)
    {
        // 含合并单元格、嵌套表格的直接保留 HTML，避免结构被毁
        $raw = $table->ownerDocument->saveHTML($table);
        if ($table->getElementsByTagName('table')->length > 0
            || false !== strpos($raw, 'rowspan')
            || false !== strpos($raw, 'colspan')) {
            return "\n\n" . trim($raw) . "\n\n";
        }

        $rows = array();
        foreach ($table->getElementsByTagName('tr') as $tr) {
            $cells = array();
            foreach ($tr->childNodes as $cell) {
                if ($cell->nodeType === XML_ELEMENT_NODE
                    && in_array(strtolower($cell->nodeName), array('td', 'th'), true)) {
                    $cells[] = trim(preg_replace('/\s+/u', ' ', strip_tags(self::renderChildren($cell))));
                }
            }
            if ($cells) {
                $rows[] = $cells;
            }
        }

        if (!$rows) {
            return '';
        }

        $width = max(array_map('count', $rows));
        $out = "\n\n";
        foreach ($rows as $i => $cells) {
            $cells = array_pad($cells, $width, '');
            $out .= '| ' . implode(' | ', $cells) . " |\n";
            if (0 === $i) {
                $out .= '|' . str_repeat(' --- |', $width) . "\n";
            }
        }

        return $out . "\n";
    }

    private static function escapeText($text)
    {
        // HTML 实体已由 DOM 解码，这里只处理会被 Markdown 吃掉的字符
        $text = str_replace(array("\r\n", "\r"), "\n", $text);
        return $text;
    }

    private static function escapeUrl($url)
    {
        return str_replace(array(' ', ')'), array('%20', '%29'), $url);
    }

    private static function tidy($md)
    {
        $md = str_replace("\r\n", "\n", $md);
        // 保护 Markdown 硬换行（行尾两个空格），避免被行尾清理吃掉
        $md = str_replace("  \n", "\x02HARDBR\x02", $md);
        $md = preg_replace('/[ \t]+$/m', '', $md);
        $md = preg_replace('/\n{3,}/', "\n\n", $md);
        $md = str_replace("\x02HARDBR\x02", "  \n", $md);

        return trim($md) . "\n";
    }
}
