<?php
/**
 * 导入动作入口：/action/wxr-import
 *
 * 前端用 AJAX 反复调用，每次推进一小步并返回进度，避免大站点一次请求超时。
 */

namespace TypechoPlugin\WxrImporter;

use Widget\Base;
use Widget\ActionInterface;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/lib/Job.php';
require_once __DIR__ . '/lib/Splitter.php';
require_once __DIR__ . '/lib/Html2Md.php';
require_once __DIR__ . '/lib/Importer.php';
require_once __DIR__ . '/lib/ImageCheck.php';

class Action extends Base implements ActionInterface
{
    public function action()
    {
        @set_time_limit(120);
        @ini_set('memory_limit', '512M');
        @ignore_user_abort(true);

        try {
            $this->assertAdmin();
            $this->assertToken();

            $do = (string) $this->request->get('do');

            switch ($do) {
                case 'start':
                    $this->start();
                    break;
                case 'step':
                    $this->step();
                    break;
                case 'status':
                    $this->status();
                    break;
                case 'clean':
                    $this->clean();
                    break;
                case 'check':
                    $this->check();
                    break;
                default:
                    throw new ImportException(_t('未知的操作'));
            }
        } catch (\Throwable $e) {
            $this->json(array('ok' => false, 'error' => $e->getMessage()));
        }
    }

    /* ------------------------------------------------------------------ */

    private function assertAdmin()
    {
        if (!$this->user->hasLogin() || !$this->user->pass('administrator', true)) {
            throw new ImportException(_t('只有管理员可以执行导入'));
        }
    }

    private function assertToken()
    {
        $token = (string) $this->request->get('_');
        if ('' === $token) {
            throw new ImportException(_t('缺少安全校验参数，请刷新页面重试'));
        }

        $referer = (string) $this->request->getReferer();
        $expected = $this->security->getToken($referer);

        // 部分环境 Referer 会被浏览器裁掉，再比一次面板地址
        $panelUrl = (string) \Utils\Helper::url('WxrImporter/panel.php');
        $alt = $this->security->getToken($panelUrl);

        if (!hash_equals($expected, $token) && !hash_equals($alt, $token)) {
            throw new ImportException(_t('安全校验失败，请刷新页面重试'));
        }
    }

    /* ------------------------------------------------------------------ */

    private function start()
    {
        if (!$this->request->isPost()) {
            throw new ImportException(_t('请求方式不正确'));
        }

        if (empty($_FILES['file']) || !isset($_FILES['file']['error'])) {
            throw new ImportException(_t('没有收到文件'));
        }

        $file = $_FILES['file'];
        switch ((int) $file['error']) {
            case UPLOAD_ERR_OK:
                break;
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                throw new ImportException(_t('文件超过服务器允许的上传大小（当前上限 %s）', ini_get('upload_max_filesize')));
            case UPLOAD_ERR_NO_FILE:
                throw new ImportException(_t('没有选择文件'));
            default:
                throw new ImportException(_t('上传失败，错误码 %d', $file['error']));
        }

        if (!is_uploaded_file($file['tmp_name'])) {
            throw new ImportException(_t('非法的上传文件'));
        }

        $head = (string) file_get_contents($file['tmp_name'], false, null, 0, 2048);
        if (false === stripos($head, '<rss') && false === stripos($head, '<channel')) {
            throw new ImportException(_t('这不像 WordPress 导出的 WXR 文件，请确认是从「工具 → 导出」下载的 XML'));
        }

        $job = Job::create($this->user->uid);

        if (!move_uploaded_file($file['tmp_name'], $job->dir . '/source.xml')) {
            throw new ImportException(_t('无法保存上传的文件，请检查 usr/uploads 权限'));
        }

        $options = \Utils\Helper::options()->plugin('WxrImporter');

        $settings = array(
            'markdown'        => $this->boolParam('markdown', '1' === $options->markdown),
            'download'        => $this->boolParam('download', !empty($options->download)),
            'import_comments' => $this->boolParam('import_comments', !empty($options->import_comments)),
            'on_exists'       => (string) $this->request->get('on_exists', $options->on_exists),
            'author_mode'     => (string) $this->request->get('author_mode', $options->author_mode),
        );

        if (!in_array($settings['on_exists'], array('skip', 'update', 'insert'), true)) {
            $settings['on_exists'] = 'skip';
        }
        if (!in_array($settings['author_mode'], array('match', 'current', 'create'), true)) {
            $settings['author_mode'] = 'match';
        }

        $job->state['options'] = $settings;
        $job->log(_t('开始解析：%s（%.1f MB）', $file['name'], $file['size'] / 1048576));
        $job->save();

        $this->json(array('ok' => true, 'job' => $job->id));
    }

    private function step()
    {
        $job = Job::load((string) $this->request->get('job'), $this->user->uid);

        if (!empty($job->state['done'])) {
            $importer = new Importer($job, $job->state['options'], $this->user->uid);
            $this->json(array('ok' => true, 'progress' => $importer->snapshot()));
            return;
        }

        $importer = new Importer($job, $job->state['options'], $this->user->uid);
        $progress = $importer->step(10.0);

        $this->json(array('ok' => true, 'progress' => $progress));
    }

    private function status()
    {
        $job = Job::load((string) $this->request->get('job'), $this->user->uid);
        $importer = new Importer($job, $job->state['options'], $this->user->uid);

        $this->json(array('ok' => true, 'progress' => $importer->snapshot()));
    }

    private function clean()
    {
        $job = Job::load((string) $this->request->get('job'), $this->user->uid);
        $job->destroy();

        $this->json(array('ok' => true));
    }

    /**
     * 图片可达性检查：reset=1 重新开始，否则推进一小步
     */
    private function check()
    {
        $db = \Typecho\Db::get();
        $siteUrl = $this->options->siteUrl;
        $rootDir = __TYPECHO_ROOT_DIR__;
        $uid = (int) $this->user->uid;

        if ('1' === (string) $this->request->get('reset')) {
            $check = ImageCheck::reset($db, $siteUrl, $rootDir, $uid);
            $this->json(array('ok' => true, 'progress' => $check->snapshot()));
        }

        $check = ImageCheck::open($db, $siteUrl, $rootDir, $uid);
        if (!$check->exists()) {
            throw new ImportException(_t('还没有检查记录，请先点「开始检查」'));
        }

        $this->json(array('ok' => true, 'progress' => $check->step()));
    }

    /* ------------------------------------------------------------------ */

    private function boolParam($name, $default)
    {
        $value = $this->request->get($name);
        if (null === $value) {
            return (bool) $default;
        }

        return in_array((string) $value, array('1', 'on', 'true', 'yes'), true);
    }

    private function json(array $data)
    {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store');
        }

        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
