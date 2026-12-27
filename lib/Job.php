<?php
/**
 * 导入任务的持久化状态
 *
 * 每个任务一个目录：usr/uploads/.wxr-import/<jobId>/
 *   source.xml   上传的原始 WXR
 *   items/       扫描阶段切出来的单条 <item> 片段（便于分批、可断点）
 *   items.jsonl  轻量索引（一行一条，边扫边追加）
 *   state.json   进度、ID 映射、附件映射、日志
 */

namespace TypechoPlugin\WxrImporter;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class Job
{
    /** @var string */
    public $id;

    /** @var string 绝对路径 */
    public $dir;

    /** @var array */
    public $state;

    /** @var array|null */
    private $items;

    public function __construct($id, $dir, array $state)
    {
        $this->id = $id;
        $this->dir = $dir;
        $this->state = $state;
    }

    public static function baseDir()
    {
        return __TYPECHO_ROOT_DIR__ . '/usr/uploads/.wxr-import';
    }

    public static function create($uid)
    {
        $base = self::baseDir();
        if (!is_dir($base) && !@mkdir($base, 0755, true)) {
            throw new ImportException(_t('无法创建临时目录 %s', $base));
        }

        // 阻止目录被直接访问
        if (!file_exists($base . '/index.html')) {
            @file_put_contents($base . '/index.html', '');
        }

        $id = date('Ymd') . bin2hex(random_bytes(6));
        $dir = $base . '/' . $id;
        if (!@mkdir($dir, 0755, true) || !@mkdir($dir . '/items', 0755, true)) {
            throw new ImportException(_t('无法创建任务目录'));
        }

        $job = new self($id, $dir, array(
            'id'      => $id,
            'uid'     => (int) $uid,
            'created' => time(),
            'updated' => time(),
            'stage'   => 'scan',
            'cursor'       => 0,
            'postCursor'   => 0,
            'attachCursor' => 0,
            'commentCursor' => 0,
            'total'   => 0,
            'bytes'   => 0,
            'counts'  => array(
                'post' => 0, 'page' => 0, 'attachment' => 0, 'comment' => 0,
                'category' => 0, 'tag' => 0, 'user' => 0, 'skip' => 0, 'fail' => 0,
            ),
            'map'     => array('post' => array(), 'comment' => array(), 'meta' => array(), 'user' => array()),
            'attach'  => array(),
            'options' => array(),
            'log'     => array(),
            'errors'  => array(),
            'message' => _t('等待开始'),
            'done'    => false,
        ));

        touch($dir . '/items.jsonl');
        $job->save();

        return $job;
    }

    public static function load($id, $uid = null)
    {
        if (!preg_match('/^[0-9]{8}[0-9a-f]{12}$/', (string) $id)) {
            throw new ImportException(_t('任务编号不合法'));
        }

        $dir = self::baseDir() . '/' . $id;
        if (!is_file($dir . '/state.json')) {
            throw new ImportException(_t('任务不存在或已被清理'));
        }

        $state = json_decode((string) file_get_contents($dir . '/state.json'), true);
        if (!is_array($state)) {
            throw new ImportException(_t('任务状态文件损坏'));
        }

        if (null !== $uid && isset($state['uid']) && (int) $state['uid'] !== (int) $uid) {
            throw new ImportException(_t('不能操作别人的导入任务'));
        }

        return new self($id, $dir, $state);
    }

    public function save()
    {
        $this->state['updated'] = time();
        $tmp = $this->dir . '/state.json.tmp';
        file_put_contents($tmp, json_encode($this->state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        rename($tmp, $this->dir . '/state.json');
    }

    /**
     * @return array 每项：['f' => 片段文件名, 't' => post_type, 'id' => 原 ID, 's' => 状态]
     */
    public function items()
    {
        if (null === $this->items) {
            $this->items = array();
            $fh = @fopen($this->dir . '/items.jsonl', 'rb');
            if ($fh) {
                while (false !== ($line = fgets($fh))) {
                    $line = trim($line);
                    if ('' === $line) {
                        continue;
                    }
                    $item = json_decode($line, true);
                    if (is_array($item)) {
                        $this->items[] = $item;
                    }
                }
                fclose($fh);
            }
        }

        return $this->items;
    }

    public function addItem(array $item)
    {
        $this->items();
        $this->items[] = $item;
        $fh = fopen($this->dir . '/items.jsonl', 'ab');
        fwrite($fh, json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        fclose($fh);
    }

    public function itemPath($file)
    {
        return $this->dir . '/items/' . $file;
    }

    public function log($message, $type = 'info')
    {
        $this->state['log'][] = array('t' => time(), 'type' => $type, 'm' => $message);
        if (count($this->state['log']) > 300) {
            $this->state['log'] = array_slice($this->state['log'], -300);
        }
    }

    public function fail($message)
    {
        $this->state['errors'][] = $message;
        if (count($this->state['errors']) > 200) {
            $this->state['errors'] = array_slice($this->state['errors'], -200);
        }
        $this->state['counts']['fail'] = (int) $this->state['counts']['fail'] + 1;
    }

    public function count($key, $delta = 1)
    {
        if (!isset($this->state['counts'][$key])) {
            $this->state['counts'][$key] = 0;
        }
        $this->state['counts'][$key] += $delta;
    }

    public function destroy()
    {
        if (!preg_match('/^[0-9]{8}[0-9a-f]{12}$/', $this->id)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($this->dir);
    }
}

class ImportException extends \Exception
{
}
