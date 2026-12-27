<?php
/**
 * 从 WordPress (WXR) 导入数据到 Typecho
 *
 * 不直连数据库、不需要服务器之间互通，只需要 WordPress 后台「工具 → 导出」得到的一份 XML。
 *
 * @package WxrImporter
 * @author  夏一礼
 * @version 1.1.0
 * @link    https://typecho.org
 */

namespace TypechoPlugin\WxrImporter;

use Typecho\Plugin\PluginInterface;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class Plugin implements PluginInterface
{
    /** 后台面板挂在「控制台」下 */
    const PANEL_INDEX = 1;

    /** 动作路由名 */
    const ACTION_NAME = 'wxr-import';

    /**
     * 启用
     *
     * @return string
     * @throws Typecho_Plugin_Exception
     */
    public static function activate()
    {
        $dir = __TYPECHO_ROOT_DIR__ . '/usr/uploads';
        if (!is_dir($dir) || !is_writeable($dir)) {
            throw new \Typecho\Plugin\Exception(_t('usr/uploads 目录不存在或不可写，插件需要它来存放临时导入文件'));
        }

        // PHP 环境检查
        foreach (array('dom', 'xml', 'mbstring') as $ext) {
            if (!extension_loaded($ext)) {
                throw new \Typecho\Plugin\Exception(_t('缺少 PHP 扩展：%s', $ext));
            }
        }

        \Utils\Helper::addPanel(
            self::PANEL_INDEX,
            'WxrImporter/panel.php',
            _t('从 WordPress 导入'),
            _t('导入 WordPress 导出的 XML 数据'),
            'administrator'
        );
        \Utils\Helper::addAction(self::ACTION_NAME, Action::class);

        return _t('插件已启用，请到「控制台 → 从 WordPress 导入」开始迁移');
    }

    /**
     * 禁用
     *
     * @return string
     */
    public static function deactivate()
    {
        \Utils\Helper::removePanel(self::PANEL_INDEX, 'WxrImporter/panel.php');
        \Utils\Helper::removeAction(self::ACTION_NAME);

        return _t('插件已禁用，未完成的导入任务可在 usr/uploads/.wxr-import 中手动清理');
    }

    /**
     * 配置面板
     *
     * @param \Typecho\Widget\Helper\Form $form
     */
    public static function config(\Typecho\Widget\Helper\Form $form)
    {
        $markdown = new \Typecho\Widget\Helper\Form\Element\Radio(
            'markdown',
            array('1' => _t('转为 Markdown'), '0' => _t('保留 HTML')),
            '1',
            _t('正文格式默认值'),
            _t('WordPress 正文是 HTML（还夹着 Gutenberg 区块注释），转成 Markdown 后在 Typecho 里编辑更顺手。导入页面上仍可单个任务覆盖这个设置。')
        );
        $form->addInput($markdown);

        $onExists = new \Typecho\Widget\Helper\Form\Element\Select(
            'on_exists',
            array(
                'skip'   => _t('跳过（推荐，可断点续导）'),
                'update' => _t('覆盖更新已有文章'),
                'insert' => _t('再插入一份（会产生重复）'),
            ),
            'skip',
            _t('遇到已存在的文章'),
            _t('以文章 slug 判断是否已存在；slug 撞车时自动加 -2、-3 后缀。跳过模式下重复执行同一份 XML 不会产生副本。')
        );
        $form->addInput($onExists);

        $authorMode = new \Typecho\Widget\Helper\Form\Element\Select(
            'author_mode',
            array(
                'match'   => _t('按邮箱/用户名匹配，找不到归到管理员'),
                'current' => _t('全部归到当前管理员'),
                'create'  => _t('找不到就新建用户'),
            ),
            'match',
            _t('作者归属'),
            _t('Typecho 的一篇文章只能有一个作者，WordPress 的多作者站点请按需选择。')
        );
        $form->addInput($authorMode);

        $download = new \Typecho\Widget\Helper\Form\Element\Checkbox(
            'download',
            array('1' => _t('下载附件到 usr/uploads 并重写正文里的图片地址')),
            array('1'),
            _t('附件处理'),
            _t('需要服务器能访问原站图片。关闭后正文仍会保留原始图片地址（原站还在就能正常显示）。')
        );
        $form->addInput($download);

        $meta = new \Typecho\Widget\Helper\Form\Element\Checkbox(
            'import_comments',
            array('1' => _t('导入评论（含嵌套回复）')),
            array('1'),
            _t('评论'),
            ''
        );
        $form->addInput($meta);
    }

    /**
     * 个人配置（不需要）
     *
     * @param \Typecho\Widget\Helper\Form $form
     */
    public static function personalConfig(\Typecho\Widget\Helper\Form $form)
    {
    }
}
