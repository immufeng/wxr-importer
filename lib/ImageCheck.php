<?php
/**
 * 图片可达性检查
 *
 * 扫一遍站内文章正文里引用到的图片，分两类验证：
 *  - 本站图片（usr/uploads/...）：直接看文件在不在，不消耗网络
 *  - 外链图片（还指向旧站或图床）：HEAD 请求一次，失败再试 GET
 *
 * 结果写在自己的 state 文件里，分步执行，避免一次请求检查几百张图超时。
 */

namespace TypechoPlugin\WxrImporter;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class ImageCheck
{
    /** 每批取多少篇文章 */
    const BATCH = 80;

    /** 单次 step 的默认时间预算（秒） */
    const BUDGET = 6.0;

    /** 外链最多检查多少个，避免有人贴了几千张外链图 */
    const REMOTE_LIMIT = 800;

    /** 失效清单最多保留多少条 */
    const REPORT_LIMIT = 300;

    /** @var \Typecho\Db */
    private $db;

    /** @var string */
    private $siteUrl;

    /** @var string */
    private $rootDir;

    /** @var string */
    private $stateFile;

    /** @var array */
    private $state;

    public function __construct($db, $siteUrl, $rootDir, $uid)
    {
        $this->db = $db;
        $this->siteUrl = rtrim((string) $siteUrl, '/') . '/';
        $this->rootDir = rtrim((string) $rootDir, '/');

        $dir = $this->rootDir . '/usr/uploads/.wxr-import';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $this->stateFile = $dir . '/imgcheck-' . (int) $uid . '.json';
        $this->state = $this->load();
    }

    /* ------------------------------------------------------------------ */

    public static function reset($db, $siteUrl, $rootDir, $uid)
    {
        $check = new self($db, $siteUrl, $rootDir, $uid);

        $total = 0;
        $row = $db->fetchObject($db->select(array('COUNT(*)' => 'num'))->from('table.contents')
            ->where('type = ? OR type = ?', 'post', 'page'));
        if ($row) {
            $total = (int) $row->num;
        }

        $check->state = array(
            'cursor'    => 0,
            'total'     => $total,
            'scanned'   => 0,
            'queue'     => array(),
            'seen'      => array(),
            'local'     => 0,
            'localMiss' => 0,
            'remote'    => 0,
            'remoteBad' => 0,
            'unknown'   => 0,
            'report'    => array(),
            'done'      => false,
            'startedAt' => time(),
        );
        $check->save();

        return $check;
    }

    public static function open($db, $siteUrl, $rootDir, $uid)
    {
        return new self($db, $siteUrl, $rootDir, $uid);
    }

    /* ------------------------------------------------------------------ */

    private function load()
    {
        if (is_file($this->stateFile)) {
            $raw = @file_get_contents($this->stateFile);
            if (false !== $raw) {
                $data = json_decode($raw, true);
                if (is_array($data) && isset($data['total'])) {
                    return $data;
                }
            }
        }

        return null;
    }

    private function save()
    {
        @file_put_contents($this->stateFile, json_encode($this->state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function exists()
    {
        return is_array($this->state);
    }

    /* ------------------------------------------------------------------ */

    /**
     * 推进一小步
     *
     * @param float $budget 时间预算（秒）
     * @return array 进度快照
     */
    public function step($budget = self::BUDGET)
    {
        if (!$this->exists()) {
            return $this->snapshot();
        }

        if (!empty($this->state['done'])) {
            return $this->snapshot();
        }

        $deadline = microtime(true) + max(1.0, (float) $budget);

        while (microtime(true) < $deadline) {
            // 队列里有待验的图就先验
            if (!empty($this->state['queue'])) {
                $url = array_shift($this->state['queue']);
                $this->checkOne($url);
                continue;
            }

            // 队列空了，取下一批文章
            $rows = $this->db->fetchAll($this->db->select('cid', 'text')->from('table.contents')
                ->where('cid > ?', $this->state['cursor'])
                ->where('type = ? OR type = ?', 'post', 'page')
                ->order('cid', \Typecho\Db::SORT_ASC)
                ->limit(self::BATCH));

            if (empty($rows)) {
                $this->state['done'] = true;
                $this->state['queue'] = array();
                $this->save();
                return $this->snapshot();
            }

            foreach ($rows as $row) {
                $this->state['cursor'] = (int) $row['cid'];
                $this->state['scanned']++;
                foreach ($this->extract((string) $row['text']) as $url) {
                    // 同一张图只验一次
                    if (isset($this->state['seen'][$url])) {
                        continue;
                    }
                    $this->state['seen'][$url] = 1;
                    $this->state['queue'][] = $url;
                }
            }

            $this->save();
        }

        $this->save();
        return $this->snapshot();
    }

    /* ------------------------------------------------------------------ */

    /**
     * 从正文里抽图片地址
     */
    private function extract($text)
    {
        $urls = array();

        // Markdown: ![alt](url)
        if (preg_match_all('/!\[[^\]]*\]\(\s*(<[^>]+>|[^)\s]+)/u', $text, $m)) {
            foreach ($m[1] as $u) {
                $urls[] = trim($u, '<>');
            }
        }

        // HTML: <img src="...">
        if (preg_match_all('/<img[^>]+src\s*=\s*["\']([^"\']+)["\']/i', $text, $m2)) {
            foreach ($m2[1] as $u) {
                $urls[] = $u;
            }
        }

        return array_values(array_unique(array_filter(array_map('trim', $urls))));
    }

    private function checkOne($url)
    {
        if ('' === $url || 0 === stripos($url, 'data:')) {
            return;
        }

        // 站内图片：直接查文件
        $rel = $this->toLocalPath($url);
        if (null !== $rel) {
            $this->state['local']++;
            if (!is_file($this->rootDir . '/' . ltrim($rel, '/'))) {
                $this->state['localMiss']++;
                $this->addReport($url, '文件不存在');
            }
            return;
        }

        if (!preg_match('#^https?://#i', $url)) {
            // 相对路径但不认得出位置，当作站内相对地址再试一次
            $path = $this->rootDir . '/' . ltrim(parse_url($url, PHP_URL_PATH), '/');
            $this->state['local']++;
            if (!is_file($path)) {
                $this->state['localMiss']++;
                $this->addReport($url, '相对路径文件不存在');
            }
            return;
        }

        if ($this->state['remote'] >= self::REMOTE_LIMIT) {
            $this->state['unknown']++;
            return;
        }

        $this->state['remote']++;
        $code = $this->probe($url);
        if ($code <= 0 || $code >= 400) {
            $this->state['remoteBad']++;
            $this->addReport($url, 0 === $code ? '连接失败' : 'HTTP ' . $code);
        }
    }

    /**
     * 把本站图片地址换成相对路径
     *
     * @return string|null
     */
    private function toLocalPath($url)
    {
        $site = $this->siteUrl;

        if (0 === strpos($url, $site)) {
            return substr($url, strlen($site));
        }

        // http/https、域名大小写差异
        $alt = preg_replace('#^https?://#i', '', $url);
        $altSite = preg_replace('#^https?://#i', '', $site);
        if (0 === stripos($alt, $altSite)) {
            return substr($alt, strlen($altSite));
        }

        if (0 === strpos($url, '/usr/uploads/')) {
            return ltrim($url, '/');
        }

        return null;
    }

    /**
     * HEAD 探测，失败退回 GET 读 1 字节
     *
     * @return int HTTP 状态码，0 表示连不上
     */
    private function probe($url)
    {
        if (!function_exists('curl_init')) {
            return $this->probeStream($url);
        }

        $code = $this->curlStatus($url, true);
        if ($code > 0 && $code < 400) {
            return $code;
        }
        if (0 === $code) {
            return 0;
        }

        // 有的服务器不支持 HEAD，退回 GET
        return $this->curlStatus($url, false);
    }

    private function curlStatus($url, $head)
    {
        $ch = curl_init($url);
        if (!$ch) {
            return 0;
        }

        curl_setopt_array($ch, array(
            CURLOPT_NOBODY         => $head,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; WxrImporter/1.0)',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ));

        if (!$head) {
            // 只取第一个字节，够判断状态码又不浪费流量
            curl_setopt($ch, CURLOPT_RANGE, '0-0');
        }

        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return $code;
    }

    private function probeStream($url)
    {
        $ctx = stream_context_create(array(
            'http' => array('method' => 'HEAD', 'timeout' => 5, 'ignore_errors' => true, 'user_agent' => 'WxrImporter/1.0'),
            'https' => array('method' => 'HEAD', 'timeout' => 5, 'ignore_errors' => true, 'user_agent' => 'WxrImporter/1.0'),
        ));

        $fp = @fopen($url, 'rb', false, $ctx);
        if (!$fp) {
            return 0;
        }

        $meta = stream_get_meta_data($fp);
        fclose($fp);

        if (!empty($meta['wrapper_data']) && is_array($meta['wrapper_data'])) {
            foreach ($meta['wrapper_data'] as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                    return (int) $m[1];
                }
            }
        }

        return 200;
    }

    private function addReport($url, $reason)
    {
        if (count($this->state['report']) >= self::REPORT_LIMIT) {
            return;
        }

        $this->state['report'][] = array('url' => $url, 'reason' => $reason);
    }

    /* ------------------------------------------------------------------ */

    public function snapshot()
    {
        if (!$this->exists()) {
            return array(
                'ready'  => false,
                'stage'  => 'idle',
                'message' => _t('还没有检查记录'),
                'done'   => true,
                'percent' => 0,
                'counts' => array(),
                'report' => array(),
            );
        }

        $s = $this->state;
        $total = max(1, (int) $s['total']);
        $percent = !empty($s['done']) ? 100 : (int) min(99, round($s['scanned'] / $total * 100));

        $pending = count($s['queue']);
        $message = $s['done']
            ? _t('检查完成')
            : _t('已检查 %d / %d 篇文章，待验证图片 %d 张', $s['scanned'], $s['total'], $pending);

        return array(
            'ready'   => true,
            'stage'   => $s['done'] ? 'done' : 'checking',
            'message' => $message,
            'done'    => !empty($s['done']),
            'percent' => $percent,
            'counts'  => array(
                'local'    => (int) $s['local'],
                'localBad' => (int) $s['localMiss'],
                'remote'   => (int) $s['remote'],
                'remoteBad' => (int) $s['remoteBad'],
                'unknown'  => (int) $s['unknown'],
            ),
            'report'  => $s['report'],
        );
    }

    public function destroy()
    {
        @unlink($this->stateFile);
        $this->state = null;
    }
}
