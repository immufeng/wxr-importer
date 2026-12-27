<?php
/**
 * 导入流水线
 *
 * 分阶段推进，每阶段都受时间预算限制，前端轮询反复调用 step()，
 * 因此大站点不会因为一次请求超时而前功尽弃：
 *
 *   scan → metas → posts → attachments → comments → done
 */

namespace TypechoPlugin\WxrImporter;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class Importer
{
    /** @var Job */
    private $job;

    /** @var \Typecho\Db */
    private $db;

    /** @var \Typecho\Config 站点配置 */
    private $options;

    /** @var string */
    private $prefix;

    /** @var array */
    private $settings;

    /** @var int */
    private $tz;

    /** @var int */
    private $uid;

    /** @var array 站点地址 */
    private $siteUrl;

    public function __construct(Job $job, array $settings, $uid)
    {
        $this->job = $job;
        $this->db = \Typecho\Db::get();
        $this->options = \Widget\Options::alloc();
        $this->prefix = $this->db->getPrefix();
        $this->settings = $settings;
        $this->tz = (int) $this->options->timezone;
        $this->uid = (int) $uid;
        $this->siteUrl = rtrim((string) $this->options->siteUrl, '/') . '/';
    }

    /* ------------------------------------------------------------------ */
    /* 调度                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * 推进一小步
     *
     * @param float $budget 本次请求可用的秒数
     * @return array 进度快照
     */
    public function step($budget = 12.0)
    {
        $start = microtime(true);

        while (microtime(true) - $start < $budget) {
            $stage = $this->job->state['stage'];

            switch ($stage) {
                case 'scan':
                    if (!$this->scanStep($start, $budget)) {
                        $this->job->state['stage'] = 'metas';
                        $this->job->state['message'] = _t('解析完成，开始导入分类与标签');
                        $this->job->save();
                        continue 2;
                    }
                    break;

                case 'metas':
                    $this->importMetas();
                    $this->job->state['stage'] = 'posts';
                    $this->job->state['message'] = _t('分类与标签导入完成，开始导入文章');
                    $this->job->save();
                    continue 2;

                case 'posts':
                    if (!$this->importPosts(20)) {
                        $this->job->state['stage'] = 'attachments';
                        $this->job->state['message'] = _t('文章导入完成，开始处理附件');
                        $this->job->save();
                        continue 2;
                    }
                    break;

                case 'attachments':
                    if (!$this->importAttachments(4)) {
                        $this->job->state['stage'] = 'comments';
                        $this->job->state['message'] = _t('附件处理完成，开始导入评论');
                        $this->job->save();
                        continue 2;
                    }
                    break;

                case 'comments':
                    if (!$this->importComments(60)) {
                        $this->finalize();
                        continue 2;
                    }
                    break;

                case 'done':
                    return $this->snapshot();

                default:
                    $this->job->state['stage'] = 'done';
                    $this->job->state['done'] = true;
                    $this->job->save();
                    return $this->snapshot();
            }
        }

        $this->job->save();
        return $this->snapshot();
    }

    public function snapshot()
    {
        $state = $this->job->state;
        return array(
            'id'       => $this->job->id,
            'stage'    => $state['stage'],
            'message'  => $state['message'],
            'done'     => (bool) $state['done'],
            'counts'   => $state['counts'],
            'errors'   => array_slice($state['errors'], -8),
            'log'      => array_slice($state['log'], -6),
            'percent'  => $this->percent(),
        );
    }

    private function percent()
    {
        $total = max(1, (int) $this->job->state['total']);
        $counts = $this->job->state['counts'];

        switch ($this->job->state['stage']) {
            case 'scan':
                $size = max(1, (int) $this->job->state['bytes']);
                return min(20, (int) floor($this->job->state['cursor'] / $size * 20));

            case 'metas':
                return 22;

            case 'posts':
                $done = $counts['post'] + $counts['page'] + $counts['skip'];
                return 25 + (int) floor(min(1, $done / $total) * 45);

            case 'attachments':
                return 72;

            case 'comments':
                $done = $counts['comment'];
                $need = max(1, (int) $this->job->state['commentTotal']);
                return 78 + (int) floor(min(1, $done / $need) * 20);

            case 'done':
                return 100;
        }

        return 0;
    }

    /* ------------------------------------------------------------------ */
    /* 阶段一：扫描切分                                                     */
    /* ------------------------------------------------------------------ */

    /**
     * @return bool 是否还没扫完
     */
    private function scanStep($start, $budget)
    {
        if (empty($this->job->state['header'])) {
            $splitter = new Splitter($this->job->dir . '/source.xml');
            $header = $splitter->header();
            $this->job->state['header'] = $header;
            $this->job->state['bytes'] = $splitter->fileSize();
            $this->job->state['message'] = _t('正在解析 %s', $header['title'] ?: 'WXR');
            $this->job->log(_t('站点：%s（WXR %s）', $header['title'], $header['version'] ?: '?'));

            if ($header['baseSite']) {
                $this->job->state['sourceHost'] = parse_url($header['baseSite'], PHP_URL_HOST);
            }
            $this->job->save();
        }

        $splitter = new Splitter($this->job->dir . '/source.xml', (int) $this->job->state['cursor']);
        $index = count($this->job->items());

        while (microtime(true) - $start < $budget * 0.8) {
            $next = $splitter->next();
            if (null === $next) {
                $this->job->state['cursor'] = $splitter->fileSize();
                $this->job->state['total'] = count($this->job->items());
                $this->job->save();
                return false;
            }

            list($raw, $offset) = $next;

            try {
                $item = self::parseItem($raw);
            } catch (\Exception $e) {
                $this->job->fail(_t('第 %d 条记录解析失败：%s', $index + 1, $e->getMessage()));
                $this->job->state['cursor'] = $offset;
                continue;
            }

            $file = sprintf('%06d.xml', $index);
            file_put_contents($this->job->itemPath($file), $raw);

            $entry = array(
                'f'  => $file,
                't'  => $item['type'],
                'id' => $item['id'],
                's'  => $item['status'],
            );
            $this->job->addItem($entry);

            if ('attachment' === $item['type'] && $item['attachmentUrl']) {
                $this->registerAttachment($item);
                $this->job->count('attachment');
            } elseif (isset($item['comments']) && $item['comments']) {
                $this->job->state['commentTotal'] = (int) ($this->job->state['commentTotal'] ?? 0)
                    + count($item['comments']);
            }

            $index++;
            $this->job->state['cursor'] = $offset;
            $this->job->state['total'] = $index;
        }

        $this->job->state['message'] = _t('已解析 %d 条记录，继续…', $index);
        $this->job->save();

        return true;
    }

    /**
     * 计算附件的落地位置，正文里的 URL 会据此重写
     */
    private function registerAttachment(array $item)
    {
        $url = $item['attachmentUrl'];
        $path = parse_url($url, PHP_URL_PATH);
        if (!$path) {
            return;
        }

        $name = basename(rawurldecode($path));
        $name = preg_replace('/[^\w\.\-\x{4e00}-\x{9fa5}]+/u', '-', $name);
        if ('' === $name || '.' === $name) {
            $name = 'file-' . $item['id'];
        }

        $date = $item['created'] ?: time();
        $year = date('Y', $date + $this->tz);
        $month = date('m', $date + $this->tz);

        $rel = 'usr/uploads/' . $year . '/' . $month . '/' . $name;
        // 同名不同图：加原 ID 前缀
        if (isset($this->job->state['attach'][$rel])) {
            $rel = 'usr/uploads/' . $year . '/' . $month . '/' . $item['id'] . '-' . $name;
        }

        $this->job->state['attach'][$url] = array(
            'rel'  => $rel,
            'file' => $name,
            'dir'  => $year . '/' . $month,
            'ok'   => false,
        );

        // 无协议相对地址也登记一份，方便正文匹配
        if (0 === strpos($url, '//')) {
            $this->job->state['attach']['https:' . $url] = $this->job->state['attach'][$url];
        }
    }

    /* ------------------------------------------------------------------ */
    /* 阶段二：分类 / 标签                                                  */
    /* ------------------------------------------------------------------ */

    private function importMetas()
    {
        $header = $this->job->state['header'];
        $map = &$this->job->state['map']['meta'];

        // 先建父分类，再建子分类
        $categories = $header['categories'];
        usort($categories, function ($a, $b) {
            return strlen($a['parent']) - strlen($b['parent']);
        });

        $pending = $categories;
        $guard = 0;
        while ($pending && $guard++ < 10) {
            $next = array();
            foreach ($pending as $cat) {
                $parentId = 0;
                if ('' !== $cat['parent']) {
                    if (!isset($map['category:' . $cat['parent']])) {
                        $next[] = $cat;
                        continue;
                    }
                    $parentId = (int) $map['category:' . $cat['parent']];
                }

                $isNew = !$this->metaExists('category', $cat['slug']);
                $mid = $this->insertMeta($cat['name'] ?: $cat['slug'], $cat['slug'], 'category', '', $parentId);
                $map['category:' . $cat['slug']] = $mid;
                if ($cat['id']) {
                    $map['category#id:' . $cat['id']] = $mid;
                }
                if ($isNew) {
                    $this->job->count('category');
                }

                if (!empty($cat['name'])) {
                    $this->rememberTermName('category:' . $cat['slug'], $cat['name']);
                }
            }
            $pending = $next;
        }

        foreach ($pending as $cat) {
            // 父分类找不到就挂到根上
            $mid = $this->insertMeta($cat['name'] ?: $cat['slug'], $cat['slug'], 'category', '', 0);
            $map['category:' . $cat['slug']] = $mid;
            $this->job->count('category');
        }

        foreach ($header['tags'] as $tag) {
            if (isset($map['tag:' . $tag['slug']])) {
                continue;
            }
            $isNew = !$this->metaExists('tag', $tag['slug']);
            $mid = $this->insertMeta($tag['name'] ?: $tag['slug'], $tag['slug'], 'tag', '', 0);
            $map['tag:' . $tag['slug']] = $mid;
            if ($isNew) {
                $this->job->count('tag');
            }
        }

        $this->job->save();
    }

    private function metaExists($type, $slug)
    {
        $row = $this->db->fetchRow(
            $this->db->select('mid')->from('table.metas')
                ->where('type = ?', $type)->where('slug = ?', $slug ?: '')->limit(1)
        );

        return (bool) $row;
    }

    private function insertMeta($name, $slug, $type, $description = '', $parent = 0)
    {
        $slug = $slug ?: \Typecho\Common::slugName($name);

        $exists = $this->db->fetchRow(
            $this->db->select('mid')->from('table.metas')
                ->where('type = ?', $type)
                ->where('slug = ?', $slug)
                ->limit(1)
        );
        if ($exists) {
            return (int) $exists['mid'];
        }

        return (int) $this->db->query(
            $this->db->insert('table.metas')->rows(array(
                'name'        => $name,
                'slug'        => $slug,
                'type'        => $type,
                'description' => $description,
                'count'       => 0,
                'order'       => 0,
                'parent'      => (int) $parent,
            ))
        );
    }

    private function rememberTermName($key, $name)
    {
        if (!isset($this->job->state['termNames'])) {
            $this->job->state['termNames'] = array();
        }
        $this->job->state['termNames'][$key] = $name;
    }

    /**
     * 按 nicename / 名称找到分类或标签，没有就建
     */
    private function resolveTerm($domain, $slug, $name)
    {
        $type = ('post_tag' === $domain || 'tag' === $domain) ? 'tag' : 'category';
        $key = $type . ':' . $slug;

        if (isset($this->job->state['map']['meta'][$key])) {
            return (int) $this->job->state['map']['meta'][$key];
        }

        if ('' === $slug) {
            $slug = \Typecho\Common::slugName($name ?: 'term');
        }

        $mid = $this->insertMeta($name ?: $slug, $slug, $type);
        $this->job->state['map']['meta'][$key] = $mid;
        $this->job->count($type);

        return $mid;
    }

    /* ------------------------------------------------------------------ */
    /* 阶段三：文章 / 独立页面                                              */
    /* ------------------------------------------------------------------ */

    /**
     * @return bool 是否还有剩余
     */
    private function importPosts($limit)
    {
        $cursor = (int) ($this->job->state['postCursor'] ?? 0);
        $items = $this->job->items();
        $processed = 0;

        while ($cursor < count($items)) {
            $entry = $items[$cursor];
            $cursor++;

            if (!in_array($entry['t'], array('post', 'page'), true)) {
                continue;
            }

            try {
                $this->importOnePost($entry);
            } catch (\Exception $e) {
                $this->job->fail(sprintf('#%d %s: %s', $entry['id'], $entry['t'], $e->getMessage()));
            }

            if (++$processed >= $limit) {
                break;
            }
        }

        $this->job->state['postCursor'] = $cursor;
        $this->job->state['message'] = _t('已导入 %d 篇内容', $this->job->state['counts']['post'] + $this->job->state['counts']['page']);
        $this->job->save();

        return $cursor < count($items);
    }

    private function importOnePost(array $entry)
    {
        $item = self::parseItem((string) file_get_contents($this->job->itemPath($entry['f'])));
        $isPage = ('page' === $item['type']);

        $title = trim($item['title']);
        if ('' === $title) {
            $title = _t('无标题');
        }

        $slug = $item['slug'];
        if ('' === $slug) {
            $slug = \Typecho\Common::slugName($title);
            if ('' === $slug) {
                $slug = ($isPage ? 'page-' : 'post-') . $item['id'];
            }
        }

        $created = $item['created'] ?: time();

        // Typecho 的 contents.slug 是全局唯一索引，所以用 slug 判断"是不是同一篇"
        $existing = $this->db->fetchRow(
            $this->db->select('cid', 'created')->from('table.contents')
                ->where('slug = ?', $slug)
                ->limit(1)
        );

        $mode = $this->settings['on_exists'];
        if ($existing && 'insert' !== $mode) {
            $cid = (int) $existing['cid'];
            $this->job->state['map']['post'][$item['id']] = $cid;
            if ('update' === $mode) {
                $this->job->count($isPage ? 'page' : 'post');
                $this->updatePost($cid, $item, $title, $slug, $created);
                $this->job->log(_t('更新已有内容：%s', $title));
            } else {
                $this->job->count('skip');
            }
            return;
        }

        // 明确要"再插一份"，或 slug 被别的内容占用了，就另起一个不冲突的 slug
        if ($existing) {
            $slug = $this->uniqueSlug($slug);
        }

        $cid = $this->insertPost($item, $title, $slug, $created);
        if (!$cid) {
            // 极端并发下仍可能撞索引，退一步再试一次
            $slug = $this->uniqueSlug($slug);
            $cid = $this->insertPost($item, $title, $slug, $created);
        }
        if (!$cid) {
            throw new ImportException(_t('写入失败，slug 冲突'));
        }
        $this->job->state['map']['post'][$item['id']] = $cid;
        $this->job->count($isPage ? 'page' : 'post');
    }

    private function insertPost(array $item, $title, $slug, $created)
    {
        list($type, $status) = $this->mapTypeAndStatus($item);

        $cid = (int) $this->db->query(
            $this->db->insert('table.contents')->rows(array(
                'title'        => $title,
                'slug'         => $slug,
                'created'      => $created,
                'modified'     => $item['modified'] ?: $created,
                'text'         => $this->prepareText($item['content']),
                'order'        => (int) $item['menuOrder'],
                'authorId'     => $this->resolveAuthor($item['authorLogin'], $item['authorName']),
                'template'     => null,
                'type'         => $type,
                'status'       => $status,
                'password'     => $item['password'] ?: null,
                'commentsNum'  => 0,
                'allowComment' => $item['commentStatus'] === 'closed' ? '0' : '1',
                'allowPing'    => '1',
                'allowFeed'    => '1',
                'parent'       => 0,
            ))
        );

        $this->attachTerms($cid, $item);
        $this->attachFields($cid, $item, $title);

        return $cid;
    }

    private function updatePost($cid, array $item, $title, $slug, $created)
    {
        list($type, $status) = $this->mapTypeAndStatus($item);

        $this->db->query(
            $this->db->update('table.contents')->rows(array(
                'title'        => $title,
                'created'      => $created,
                'modified'     => $item['modified'] ?: $created,
                'text'         => $this->prepareText($item['content']),
                'type'         => $type,
                'status'       => $status,
                'password'     => $item['password'] ?: null,
                'allowComment' => $item['commentStatus'] === 'closed' ? '0' : '1',
                'authorId'     => $this->resolveAuthor($item['authorLogin'], $item['authorName']),
            ))->where('cid = ?', $cid)
        );

        $this->db->query($this->db->delete('table.relationships')->where('cid = ?', $cid));
        $this->attachTerms($cid, $item);
        $this->attachFields($cid, $item, $title);
    }

    /**
     * 生成一个当前站点上还没被占用的 slug
     */
    private function uniqueSlug($slug)
    {
        for ($i = 2; $i < 100; $i++) {
            $try = $slug . '-' . $i;
            $row = $this->db->fetchRow(
                $this->db->select('cid')->from('table.contents')->where('slug = ?', $try)->limit(1)
            );
            if (!$row) {
                return $try;
            }
        }

        return $slug . '-' . substr(md5(uniqid('', true)), 0, 6);
    }

    private function mapTypeAndStatus(array $item)
    {
        $isPage = ('page' === $item['type']);
        $status = 'publish';
        $type = $isPage ? 'page' : 'post';

        switch ($item['status']) {
            case 'private':
                $status = 'private';
                break;
            case 'draft':
                $type = $isPage ? 'page_draft' : 'post_draft';
                break;
            case 'pending':
            case 'future':
            case 'auto-draft':
                // 待审 / 定时发布 / 自动草稿一律先落成草稿，避免直接出现在前台
                $type = $isPage ? 'page_draft' : 'post_draft';
                break;
        }

        return array($type, $status);
    }

    /**
     * 正文：可选转 Markdown，同时重写附件地址
     */
    private function prepareText($html)
    {
        $html = (string) $html;
        if ('' === trim($html)) {
            return '';
        }

        $html = $this->rewriteAttachmentUrl($html);

        if (!empty($this->settings['markdown'])) {
            // Typecho 1.2+ 靠正文首行的 <!--markdown--> 判定是否按 Markdown 解析
            return "<!--markdown-->" . Html2Md::convert($html);
        }

        // 保留 HTML 也要清掉 Gutenberg 注释，不然在编辑器里没法看
        $html = preg_replace('/<!--\s*\/?wp:.*?-->/s', '', $html);
        return trim($html);
    }

    private function rewriteAttachmentUrl($html)
    {
        if (empty($this->job->state['attach'])) {
            return $html;
        }

        $search = array();
        $replace = array();

        foreach ($this->job->state['attach'] as $url => $info) {
            $search[] = $url;
            $replace[] = $this->siteUrl . $info['rel'];
            // 可能带 http/https 互换
            $alt = preg_replace('#^https?://#i', '//', $url);
            $search[] = $alt;
            $replace[] = $this->siteUrl . $info['rel'];
        }

        $html = str_replace($search, $replace, $html);

        // 附件表里没有的小尺寸图、旧路径，统一按目录重写
        $host = isset($this->job->state['sourceHost']) ? $this->job->state['sourceHost'] : '';
        if ($host) {
            $pattern = '#https?://' . preg_quote($host, '#') . '/wp-content/uploads/#i';
            $html = preg_replace($pattern, $this->siteUrl . 'usr/uploads/', $html);
        }
        $html = str_replace('/wp-content/uploads/', '/usr/uploads/', $html);

        return $html;
    }

    private function attachTerms($cid, array $item)
    {
        foreach ($item['terms'] as $term) {
            $mid = $this->resolveTerm($term['domain'], $term['slug'], $term['name']);
            $exists = $this->db->fetchRow(
                $this->db->select('cid')->from('table.relationships')
                    ->where('cid = ?', $cid)->where('mid = ?', $mid)->limit(1)
            );
            if (!$exists) {
                $this->db->query($this->db->insert('table.relationships')->rows(array(
                    'cid' => $cid,
                    'mid' => $mid,
                )));
            }
        }
    }

    private function attachFields($cid, array $item, $title)
    {
        $fields = array();
        if (!empty($item['sticky'])) {
            $fields['is_sticky'] = '1';
        }
        if ('' !== trim($item['excerpt'])) {
            $fields['excerpt'] = trim($item['excerpt']);
        }

        foreach ($fields as $name => $value) {
            $exists = $this->db->fetchRow(
                $this->db->select('cid')->from('table.fields')
                    ->where('cid = ?', $cid)->where('name = ?', $name)->limit(1)
            );
            if ($exists) {
                $this->db->query(
                    $this->db->update('table.fields')
                        ->rows(array('str_value' => $value, 'type' => 'str'))
                        ->where('cid = ?', $cid)->where('name = ?', $name)
                );
            } else {
                $this->db->query($this->db->insert('table.fields')->rows(array(
                    'cid'       => $cid,
                    'name'      => $name,
                    'type'      => 'str',
                    'str_value' => $value,
                    'int_value' => 0,
                    'float_value' => 0,
                )));
            }
        }
    }

    /* ------------------------------------------------------------------ */
    /* 阶段四：附件下载                                                     */
    /* ------------------------------------------------------------------ */

    /**
     * @return bool 是否还有剩余
     */
    private function importAttachments($limit)
    {
        if (empty($this->settings['download'])) {
            $this->job->state['message'] = _t('已跳过附件下载（插件设置中关闭）');
            return false;
        }

        $keys = array_keys($this->job->state['attach']);
        $cursor = (int) ($this->job->state['attachCursor'] ?? 0);
        $done = 0;
        $seen = array();

        while ($cursor < count($keys) && $done < $limit) {
            $url = $keys[$cursor];
            $cursor++;

            $info = $this->job->state['attach'][$url];
            if (!empty($info['ok']) || isset($seen[$info['rel']])) {
                continue;
            }
            $seen[$info['rel']] = true;
            $done++;

            try {
                $result = $this->download($url, $info['rel']);
                $this->job->state['attach'][$url]['ok'] = $result;
                if (!$result) {
                    $this->job->fail(_t('附件下载失败：%s', $url));
                }
            } catch (\Exception $e) {
                $this->job->fail(_t('附件下载失败：%s（%s）', $url, $e->getMessage()));
            }
        }

        $this->job->state['attachCursor'] = $cursor;
        $this->job->state['message'] = _t('附件进度 %d/%d', min($cursor, count($keys)), count($keys));
        $this->job->save();

        return $cursor < count($keys);
    }

    private function download($url, $rel)
    {
        $target = __TYPECHO_ROOT_DIR__ . '/' . $rel;
        if (is_file($target) && filesize($target) > 0) {
            return true;
        }

        $dir = dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            throw new ImportException(_t('无法创建目录 %s', $dir));
        }

        $data = $this->fetch($url);
        if (null === $data || '' === $data) {
            return false;
        }

        return false !== file_put_contents($target, $data);
    }

    private function fetch($url)
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_USERAGENT      => 'Typecho-WxrImporter/1.0',
            ));
            $data = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if (false === $data || $code >= 400) {
                return null;
            }
            return $data;
        }

        $ctx = stream_context_create(array(
            'http' => array('timeout' => 15, 'user_agent' => 'Typecho-WxrImporter/1.0'),
            'ssl'  => array('verify_peer' => false, 'verify_peer_name' => false),
        ));
        $data = @file_get_contents($url, false, $ctx);

        return false === $data ? null : $data;
    }

    /* ------------------------------------------------------------------ */
    /* 阶段五：评论                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * @return bool 是否还有剩余
     */
    private function importComments($limit)
    {
        if (empty($this->settings['import_comments'])) {
            $this->job->state['message'] = _t('已跳过评论导入');
            return false;
        }

        $items = $this->job->items();
        $cursor = (int) ($this->job->state['commentCursor'] ?? 0);
        $imported = 0;

        while ($cursor < count($items) && $imported < $limit) {
            $entry = $items[$cursor];
            $cursor++;

            if (!in_array($entry['t'], array('post', 'page'), true)) {
                continue;
            }

            $raw = @file_get_contents($this->job->itemPath($entry['f']));
            if (false === $raw) {
                continue;
            }

            try {
                $item = self::parseItem($raw);
            } catch (\Exception $e) {
                continue;
            }

            if (empty($item['comments'])) {
                continue;
            }

            $cid = isset($this->job->state['map']['post'][$item['id']])
                ? (int) $this->job->state['map']['post'][$item['id']]
                : 0;
            if (!$cid) {
                continue;
            }

            // 同一篇文章的评论按 parent 先后顺序插入，保证回复关系能对上
            $pending = $item['comments'];
            $guard = 0;
            while ($pending && $guard++ < 6) {
                $next = array();
                foreach ($pending as $comment) {
                    $parent = (int) $comment['parent'];
                    if ($parent && !isset($this->job->state['map']['comment'][$parent])) {
                        $next[] = $comment;
                        continue;
                    }

                    $this->insertComment($cid, $comment);
                    $imported++;
                }
                $pending = $next;
            }

            // 父评论缺失的，挂到根上
            foreach ($pending as $comment) {
                $comment['parent'] = 0;
                $this->insertComment($cid, $comment);
                $imported++;
            }
        }

        $this->job->state['commentCursor'] = $cursor;
        $this->job->state['message'] = _t('已导入 %d 条评论', $this->job->state['counts']['comment']);
        $this->job->save();

        return $cursor < count($items);
    }

    private function insertComment($cid, array $comment)
    {
        // 重复执行同一份 XML 时，评论也要幂等
        $created = $comment['created'] ?: time();
        $exists = $this->db->fetchRow(
            $this->db->select('coid')->from('table.comments')
                ->where('cid = ?', $cid)
                ->where('created = ?', $created)
                ->where('author = ?', $comment['author'] ?: _t('匿名'))
                ->limit(1)
        );
        if ($exists) {
            $this->job->state['map']['comment'][(int) $comment['id']] = (int) $exists['coid'];
            return;
        }

        $status = 'approved';
        switch (strtolower((string) $comment['approved'])) {
            case '0':
            case 'hold':
                $status = 'waiting';
                break;
            case 'spam':
                $status = 'spam';
                break;
            case 'trash':
                return;
        }

        $type = 'comment';
        if (in_array($comment['type'], array('trackback', 'pingback'), true)) {
            $type = $comment['type'];
        }

        $parentCid = 0;
        if ((int) $comment['parent'] && isset($this->job->state['map']['comment'][(int) $comment['parent']])) {
            $parentCid = (int) $this->job->state['map']['comment'][(int) $comment['parent']];
        }

        $coid = (int) $this->db->query(
            $this->db->insert('table.comments')->rows(array(
                'cid'      => $cid,
                'created'  => $created,
                'author'   => mb_substr($comment['author'] ?: _t('匿名'), 0, 150),
                'authorId' => $this->resolveCommentUser($comment),
                'ownerId'  => $this->postOwner($cid),
                'mail'     => mb_substr($comment['email'], 0, 150),
                'url'      => mb_substr($comment['url'], 0, 255),
                'ip'       => mb_substr($comment['ip'], 0, 64),
                'agent'    => mb_substr($comment['agent'], 0, 255),
                'text'     => $comment['content'],
                'type'     => $type,
                'status'   => $status,
                'parent'   => $parentCid,
            ))
        );

        $this->job->state['map']['comment'][(int) $comment['id']] = $coid;
        $this->job->count('comment');
    }

    private function postOwner($cid)
    {
        if (!isset($this->job->state['ownerCache'])) {
            $this->job->state['ownerCache'] = array();
        }
        if (!isset($this->job->state['ownerCache'][$cid])) {
            $row = $this->db->fetchRow(
                $this->db->select('authorId')->from('table.contents')->where('cid = ?', $cid)->limit(1)
            );
            $this->job->state['ownerCache'][$cid] = $row ? (int) $row['authorId'] : 1;
        }

        return $this->job->state['ownerCache'][$cid];
    }

    private function resolveCommentUser(array $comment)
    {
        if (empty($comment['userId'])) {
            return 0;
        }
        return isset($this->job->state['map']['user'][(int) $comment['userId']])
            ? (int) $this->job->state['map']['user'][(int) $comment['userId']]
            : 0;
    }

    /* ------------------------------------------------------------------ */
    /* 作者                                                                */
    /* ------------------------------------------------------------------ */

    private function resolveAuthor($login, $displayName)
    {
        $mode = $this->settings['author_mode'];

        if ('current' === $mode) {
            return $this->uid;
        }

        $login = trim((string) $login);
        $displayName = trim((string) $displayName);

        $cacheKey = $login . '|' . $displayName;
        if (isset($this->job->state['authorCache'][$cacheKey])) {
            return (int) $this->job->state['authorCache'][$cacheKey];
        }

        $uid = 0;
        if ('' !== $login) {
            $row = $this->db->fetchRow(
                $this->db->select('uid')->from('table.users')->where('name = ?', $login)->limit(1)
            );
            if ($row) {
                $uid = (int) $row['uid'];
            }
        }

        if (!$uid && '' !== $displayName) {
            $row = $this->db->fetchRow(
                $this->db->select('uid')->from('table.users')->where('screenName = ?', $displayName)->limit(1)
            );
            if ($row) {
                $uid = (int) $row['uid'];
            }
        }

        if (!$uid && 'create' === $mode) {
            $uid = $this->createUser($login, $displayName);
        }

        if (!$uid) {
            $uid = $this->uid;
        }

        $this->job->state['authorCache'][$cacheKey] = $uid;
        if (isset($this->job->state['header']['authors'])) {
            foreach ($this->job->state['header']['authors'] as $author) {
                if ($author['login'] === $login) {
                    $this->job->state['map']['user'][$author['id']] = $uid;
                }
            }
        }

        return $uid;
    }

    private function createUser($login, $displayName)
    {
        $name = $login;
        if ('' === $name) {
            $name = 'wp-' . substr(md5($displayName . microtime()), 0, 8);
        }

        $base = $name;
        $i = 1;
        while ($this->db->fetchRow($this->db->select('uid')->from('table.users')->where('name = ?', $name)->limit(1))) {
            $name = $base . '-' . $i++;
            if ($i > 50) {
                $name = $base . '-' . substr(md5(microtime()), 0, 5);
                break;
            }
        }

        $hasher = new \Utils\PasswordHash(8, true);
        $password = $hasher->HashPassword(bin2hex(random_bytes(8)));

        $uid = (int) $this->db->query(
            $this->db->insert('table.users')->rows(array(
                'name'       => $name,
                'password'   => $password,
                'mail'       => '',
                'url'        => '',
                'screenName' => $displayName ?: $name,
                'created'    => time(),
                'activated'  => time(),
                'logged'     => 0,
                'group'      => 'editor',
                'authCode'   => bin2hex(random_bytes(8)),
            ))
        );

        $this->job->log(_t('新建用户：%s', $name), 'warn');

        return $uid;
    }

    /* ------------------------------------------------------------------ */
    /* 收尾                                                                */
    /* ------------------------------------------------------------------ */

    private function finalize()
    {
        // 分类/标签计数（不用表别名，MySQL 与 SQLite 都能跑）
        $this->db->query(
            "UPDATE `{$this->prefix}metas` SET count = (
                SELECT COUNT(*) FROM `{$this->prefix}relationships`
                WHERE `{$this->prefix}relationships`.mid = `{$this->prefix}metas`.mid
            )"
        );

        // 评论计数
        $this->db->query(
            "UPDATE `{$this->prefix}contents` SET commentsNum = (
                SELECT COUNT(*) FROM `{$this->prefix}comments`
                WHERE `{$this->prefix}comments`.cid = `{$this->prefix}contents`.cid
                  AND `{$this->prefix}comments`.status = 'approved'
            ) WHERE `{$this->prefix}contents`.type IN ('post','page')"
        );

        $counts = $this->job->state['counts'];
        $this->job->log(_t(
            '完成：文章 %d、独立页面 %d、分类 %d、标签 %d、评论 %d、跳过 %d、失败 %d',
            $counts['post'], $counts['page'], $counts['category'],
            $counts['tag'], $counts['comment'], $counts['skip'], $counts['fail']
        ));

        $this->job->state['stage'] = 'done';
        $this->job->state['done'] = true;
        $this->job->state['message'] = _t('导入完成');
        $this->job->state['finished'] = time();
        $this->job->save();

        // 原始 XML 和片段占空间，完成后清掉，只留 state.json 供查看
        @unlink($this->job->dir . '/source.xml');
    }

    /* ------------------------------------------------------------------ */
    /* WXR 单条解析                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * @param string $raw 单个 <item> 片段
     * @return array
     */
    public static function parseItem($raw)
    {
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<rss xmlns:wp="http://wordpress.org/export/1.2/"'
            . ' xmlns:dc="http://purl.org/dc/elements/1.1/"'
            . ' xmlns:content="http://purl.org/rss/1.0/modules/content/"'
            . ' xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/">'
            . $raw . '</rss>';

        libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_PARSEHUGE);
        libxml_clear_errors();

        if (false === $doc || !isset($doc->item)) {
            throw new ImportException(_t('无法解析该条目'));
        }

        $item = $doc->item;
        $wp = $item->children('wp', true);
        $dc = $item->children('dc', true);
        $content = $item->children('content', true);
        $excerpt = $item->children('excerpt', true);

        $title = (string) $item->title;
        $type = trim((string) $wp->post_type) ?: 'post';
        $status = trim((string) $wp->status) ?: 'publish';

        $data = array(
            'id'            => (int) $wp->post_id,
            'type'          => $type,
            'status'        => $status,
            'title'         => $title,
            'slug'          => trim((string) $wp->post_name),
            'created'       => self::parseDate((string) $wp->post_date_gmt, (string) $wp->post_date),
            'modified'      => self::parseDate((string) $wp->post_modified_gmt, (string) $wp->post_modified),
            'content'       => (string) $content->encoded,
            'excerpt'       => (string) $excerpt->encoded,
            'authorLogin'   => trim((string) $dc->creator),
            'authorName'    => '',
            'password'      => trim((string) $wp->post_password),
            'commentStatus' => trim((string) $wp->comment_status),
            'menuOrder'     => (int) $wp->menu_order,
            'sticky'        => (string) $wp->is_sticky === '1',
            'attachmentUrl' => trim((string) $wp->attachment_url),
            'thumbnail'     => '',
            'terms'         => array(),
            'comments'      => array(),
        );

        foreach ($item->category as $cat) {
            $domain = (string) $cat['domain'];
            if ('' === $domain) {
                $domain = 'category';
            }
            $data['terms'][] = array(
                'domain' => $domain,
                'slug'   => (string) $cat['nicename'],
                'name'   => trim((string) $cat),
            );
        }

        // 特色图片
        foreach ($wp->postmeta as $meta) {
            $key = trim((string) $meta->meta_key);
            $value = trim((string) $meta->meta_value);
            if ('_thumbnail_id' === $key) {
                $data['thumbnailId'] = (int) $value;
            }
            if ('_wp_attached_file' === $key) {
                $data['attachedFile'] = $value;
            }
        }

        foreach ($wp->comment as $comment) {
            $c = $comment->children('wp', true);
            $data['comments'][] = array(
                'id'       => (int) $c->comment_id,
                'author'   => trim((string) $c->comment_author),
                'email'    => trim((string) $c->comment_author_email),
                'url'      => trim((string) $c->comment_author_url),
                'ip'       => trim((string) $c->comment_author_IP),
                'agent'    => trim((string) $c->comment_agent),
                'created'  => self::parseDate((string) $c->comment_date_gmt, (string) $c->comment_date),
                'content'  => (string) $c->comment_content,
                'approved' => trim((string) $c->comment_approved),
                'type'     => trim((string) $c->comment_type),
                'parent'   => (int) $c->comment_parent,
                'userId'   => (int) $c->comment_user_id,
            );
        }

        return $data;
    }

    /**
     * WXR 里的时间是站点本地时间，GMT 字段是 UTC
     */
    private static function parseDate($gmt, $local)
    {
        $gmt = trim($gmt);
        $local = trim($local);

        if ('' !== $gmt && '0000-00-00 00:00:00' !== $gmt) {
            $ts = strtotime($gmt . ' UTC');
            if ($ts) {
                return $ts + (int) \Widget\Options::alloc()->timezone;
            }
        }

        if ('' !== $local && '0000-00-00 00:00:00' !== $local) {
            $ts = strtotime($local);
            if ($ts) {
                return $ts;
            }
        }

        return 0;
    }
}
