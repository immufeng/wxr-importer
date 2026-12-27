<?php
/**
 * WXR 流式切分器
 *
 * WordPress 导出的 XML 动辄几十上百 MB，直接 SimpleXML 全量解析会爆内存。
 * 这里按字节游标流式读取，把每个 <item> 片段落盘，并记录下次读取的偏移量，
 * 所以扫描阶段可以随时中断、下次从断点继续。
 */

namespace TypechoPlugin\WxrImporter;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class Splitter
{
    const CHUNK = 262144;

    /** @var string */
    private $path;

    /** @var resource */
    private $fh;

    /** @var string 已读入但未消费的缓冲 */
    private $buf = '';

    /** @var int $buf 起始位置在文件中的绝对偏移 */
    private $bufStart;

    /** @var bool */
    private $eof = false;

    /** @var int */
    private $fileSize;

    public function __construct($path, $offset = 0)
    {
        $this->path = $path;
        $this->fh = fopen($path, 'rb');
        if (!$this->fh) {
            throw new ImportException(_t('无法读取上传的文件'));
        }
        $this->fileSize = filesize($path);
        $this->bufStart = max(0, (int) $offset);
        fseek($this->fh, $this->bufStart);
    }

    public function __destruct()
    {
        if (is_resource($this->fh)) {
            fclose($this->fh);
        }
    }

    public function fileSize()
    {
        return $this->fileSize;
    }

    /**
     * 读取 channel 头部（第一个 <item> 之前的部分），拿到作者、分类、标签、站点地址
     *
     * @return array
     */
    public function header()
    {
        $fh = fopen($this->path, 'rb');
        $head = '';
        while (!feof($fh) && strlen($head) < 4194304) {
            $chunk = fread($fh, self::CHUNK);
            if (false === $chunk) {
                break;
            }
            $head .= $chunk;
            if (preg_match('/<item[\s>]/', $head, $m, PREG_OFFSET_CAPTURE)) {
                $head = substr($head, 0, $m[0][1]);
                break;
            }
        }
        fclose($fh);

        if (!preg_match('/<item[\s>]/', $head)) {
            $head = preg_replace('/<\/channel>\s*<\/rss>\s*$/s', '', $head);
        }

        $xml = rtrim($head) . '</channel></rss>';
        $xml = preg_replace('/^\xEF\xBB\xBF/', '', $xml);

        libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_PARSEHUGE);
        if (false === $doc) {
            $err = libxml_get_last_error();
            libxml_clear_errors();
            throw new ImportException(
                _t('不是有效的 WXR 文件：%s', $err ? trim($err->message) : 'XML 解析失败')
            );
        }

        $wp = $doc->channel->children('wp', true);
        $info = array(
            'title'     => trim((string) $doc->channel->title),
            'link'      => trim((string) $doc->channel->link),
            'baseSite'  => trim((string) $wp->base_site_url),
            'baseBlog'  => trim((string) $wp->base_blog_url),
            'version'   => trim((string) $wp->wxr_version),
            'authors'   => array(),
            'categories' => array(),
            'tags'      => array(),
        );

        if (isset($wp->author)) {
            foreach ($wp->author as $author) {
                $a = $author->children('wp', true);
                $info['authors'][] = array(
                    'id'       => (int) $a->author_id,
                    'login'    => trim((string) $a->author_login),
                    'email'    => trim((string) $a->author_email),
                    'name'     => trim((string) $a->author_display_name),
                    'firstName' => trim((string) $a->author_first_name),
                    'lastName' => trim((string) $a->author_last_name),
                );
            }
        }

        if (isset($wp->category)) {
            foreach ($wp->category as $cat) {
                $c = $cat->children('wp', true);
                $info['categories'][] = array(
                    'id'     => (int) $c->term_id,
                    'slug'   => trim((string) $c->category_nicename),
                    'name'   => trim((string) $c->cat_name),
                    'parent' => trim((string) $c->category_parent),
                );
            }
        }

        if (isset($wp->tag)) {
            foreach ($wp->tag as $tag) {
                $t = $tag->children('wp', true);
                $info['tags'][] = array(
                    'id'   => (int) $t->term_id,
                    'slug' => trim((string) $t->tag_slug),
                    'name' => trim((string) $t->tag_name),
                );
            }
        }

        libxml_clear_errors();

        return $info;
    }

    /**
     * 取下一条 <item>
     *
     * @return array|null [原始 XML, 新的文件偏移]
     */
    public function next()
    {
        while (true) {
            if (!preg_match('/<item[\s>]/', $this->buf, $m, PREG_OFFSET_CAPTURE)) {
                if ($this->eof) {
                    return null;
                }
                if (!$this->fill()) {
                    return null;
                }
                continue;
            }

            $start = $m[0][1];
            // 丢掉 item 之前的空白和 channel 尾巴，控制内存
            if ($start > 0) {
                $this->buf = substr($this->buf, $start);
                $this->bufStart += $start;
            }

            $end = strpos($this->buf, '</item>');
            if (false === $end) {
                if (!$this->fill()) {
                    return null;
                }
                continue;
            }

            $end += 7;
            $raw = substr($this->buf, 0, $end);
            $offset = $this->bufStart + $end;

            $this->buf = substr($this->buf, $end);
            $this->bufStart = $offset;

            return array($raw, $offset);
        }
    }

    /**
     * @return bool 是否读到了新数据
     */
    private function fill()
    {
        if ($this->eof) {
            return false;
        }

        $chunk = fread($this->fh, self::CHUNK);
        if (false === $chunk || '' === $chunk) {
            $this->eof = true;
            return false;
        }

        $this->buf .= $chunk;
        return true;
    }
}
