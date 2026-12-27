<?php
/**
 * 后台面板：上传 WXR + 显示导入进度
 */

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

$adminDir = defined('__TYPECHO_ADMIN_DIR__') ? __TYPECHO_ADMIN_DIR__ : '/admin/';
require_once __TYPECHO_ROOT_DIR__ . $adminDir . 'header.php';
require_once __TYPECHO_ROOT_DIR__ . $adminDir . 'menu.php';

$pluginOptions = \Utils\Helper::options()->plugin('WxrImporter');
$actionUrl = \Typecho\Common::url('/action/wxr-import', $options->index);
$token = $security->getToken(\Utils\Helper::url('WxrImporter/panel.php'));
$maxUpload = ini_get('upload_max_filesize');
$maxPost = ini_get('post_max_size');
?>

<style>
/* 覆盖后台 .typecho-page-title 的 flex 横向布局，避免标题与说明并排挤压 */
.typecho-page-title { flex-direction: column; align-items: flex-start; gap: 6px; }
.typecho-page-title p { margin: 0; color: #6b7280; font-size: .92857em; line-height: 1.6; }

.wxr-wrap { max-width: 860px; }
.wxr-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; padding: 22px 24px; margin-bottom: 18px; }
.wxr-card h3 { margin: 0 0 6px; font-size: 15px; }
.wxr-hint { color: #6b7280; font-size: 12px; line-height: 1.8; margin: 0 0 16px; }
.wxr-field { margin-bottom: 14px; }
.wxr-field > label { display: block; font-weight: 600; margin-bottom: 6px; font-size: 13px; }
.wxr-field select { min-width: 300px; height: 28px; padding: 0 8px; border: 1px solid #d9d9d6; border-radius: 2px; background: #fff; box-sizing: border-box; }
.wxr-opt { display: block; margin: 4px 0; font-size: 13px; color: #374151; }
.wxr-opt input { margin-right: 6px; vertical-align: middle; }
.wxr-drop { display: block; border: 2px dashed #d1d5db; border-radius: 10px; padding: 26px; text-align: center; color: #6b7280; cursor: pointer; transition: .15s; }
.wxr-drop:hover, .wxr-drop.is-over { border-color: #4f46e5; background: #f5f5ff; color: #4f46e5; }
.wxr-drop strong { display: block; color: #111827; margin-bottom: 4px; }
.wxr-drop span { display: block; }
.wxr-file { margin-top: 10px; font-size: 13px; color: #111827; }
.wxr-bar { height: 10px; background: #eef0f4; border-radius: 999px; overflow: hidden; margin: 12px 0 8px; }
.wxr-bar > i { display: block; height: 100%; width: 0; background: linear-gradient(90deg,#6366f1,#8b5cf6); transition: width .4s; }
.wxr-stage { font-size: 13px; color: #374151; display: flex; justify-content: space-between; }
.wxr-counts { display: flex; flex-wrap: wrap; gap: 8px; margin: 14px 0 4px; }
.wxr-counts span { background: #f3f4f6; border-radius: 6px; padding: 4px 10px; font-size: 12px; color: #374151; }
.wxr-counts b { color: #111827; }
.wxr-log { margin-top: 12px; max-height: 180px; overflow: auto; font-size: 12px; color: #4b5563; background: #fafafa; border-radius: 8px; padding: 10px 12px; }
.wxr-log div { padding: 2px 0; }
.wxr-log .err { color: #dc2626; }
.wxr-actions { margin-top: 16px; display: flex; gap: 10px; align-items: center; }
.wxr-hidden { display: none; }
.wxr-tip { font-size: 12px; color: #b45309; background: #fffbeb; border: 1px solid #fde68a; border-radius: 8px; padding: 10px 12px; margin-top: 14px; }
</style>

<div class="main">
    <div class="body container">
        <div class="typecho-page-title">
            <h2>从 WordPress 导入</h2>
            <p>把 WordPress 导出的 WXR 文件迁移成 Typecho 的文章、独立页面、分类、标签、评论和图片。</p>
        </div>

        <div class="row typecho-page-main wxr-wrap">
            <div class="col-mb-12">

                <div class="wxr-card" id="wxr-upload-card">
                    <h3>1. 选择导出的 XML</h3>
                    <p class="wxr-hint">
                        WordPress 后台 → 工具 → 导出 → 选择「所有内容」→ 下载导出文件。<br>
                        服务器上传上限：单文件 <?php echo htmlspecialchars($maxUpload); ?>，单次请求 <?php echo htmlspecialchars($maxPost); ?>。
                        文件更大时可以把 <code>wp-content/uploads</code> 单独用 FTP 传，正文里的图片地址仍然会被自动重写。
                    </p>

                    <label class="wxr-drop" id="wxr-drop">
                        <strong>点击选择，或把 .xml 文件拖到这里</strong>
                        <span>只接受 WordPress 导出的 WXR 文件</span>
                        <input type="file" id="wxr-file" accept=".xml,text/xml,application/xml" class="wxr-hidden">
                    </label>
                    <div class="wxr-file" id="wxr-file-name"></div>

                    <div style="margin-top:18px">
                        <div class="wxr-field">
                            <label>正文格式</label>
                            <select id="wxr-markdown">
                                <option value="1" <?php if ('1' === $pluginOptions->markdown) echo 'selected'; ?>>转成 Markdown（推荐）</option>
                                <option value="0" <?php if ('1' !== $pluginOptions->markdown) echo 'selected'; ?>>保留 HTML</option>
                            </select>
                        </div>

                        <div class="wxr-field">
                            <label>已存在的文章</label>
                            <select id="wxr-on-exists">
                                <option value="skip" <?php if ('skip' === $pluginOptions->on_exists) echo 'selected'; ?>>跳过（可重复导入不产生副本）</option>
                                <option value="update" <?php if ('update' === $pluginOptions->on_exists) echo 'selected'; ?>>覆盖更新</option>
                                <option value="insert" <?php if ('insert' === $pluginOptions->on_exists) echo 'selected'; ?>>再插入一份</option>
                            </select>
                        </div>

                        <div class="wxr-field">
                            <label>作者归属</label>
                            <select id="wxr-author">
                                <option value="match" <?php if ('match' === $pluginOptions->author_mode) echo 'selected'; ?>>按用户名匹配，找不到归到管理员</option>
                                <option value="current" <?php if ('current' === $pluginOptions->author_mode) echo 'selected'; ?>>全部归到当前管理员</option>
                                <option value="create" <?php if ('create' === $pluginOptions->author_mode) echo 'selected'; ?>>找不到就新建用户</option>
                            </select>
                        </div>

                        <div class="wxr-field">
                            <label>其他</label>
                            <label class="wxr-opt"><input type="checkbox" id="wxr-download" <?php if (!empty($pluginOptions->download)) echo 'checked'; ?>> 下载附件到 usr/uploads 并重写正文图片地址</label>
                            <label class="wxr-opt"><input type="checkbox" id="wxr-comments" <?php if (!empty($pluginOptions->import_comments)) echo 'checked'; ?>> 导入评论（含嵌套回复）</label>
                        </div>
                    </div>

                    <div class="wxr-actions">
                        <button type="button" class="btn primary" id="wxr-start">开始导入</button>
                        <span class="description" id="wxr-start-hint">导入会写入当前站点，建议先备份数据库</span>
                    </div>

                    <div class="wxr-tip">
                        导入前请确认：文章 ID 会重新分配，原站固定链接如需保留，请自行在「设置 → 永久链接」调整；WordPress 的自定义字段、小工具、菜单不会迁移。
                    </div>
                </div>

                <div class="wxr-card" id="wxr-check-card">
                    <h3>2. 图片体检（可选）</h3>
                    <p class="wxr-hint">
                        扫一遍全站文章正文里引用到的图片：本站图片看文件在不在，外链图片实际请求一次。
                        迁移完跑一遍，能立刻发现哪些图没下载下来、哪些还指向已经关掉的旧站。
                    </p>

                    <div class="wxr-actions">
                        <button type="button" class="btn" id="wxr-check">开始检查</button>
                        <span class="description" id="wxr-check-hint">全站扫描，图片多时会分批进行</span>
                    </div>

                    <div class="wxr-bar" id="wxr-check-bar-wrap" style="display:none"><i id="wxr-check-bar"></i></div>
                    <div class="wxr-stage" id="wxr-check-stage" style="display:none">
                        <span id="wxr-check-msg"></span>
                        <span id="wxr-check-percent"></span>
                    </div>
                    <div class="wxr-counts" id="wxr-check-counts"></div>
                    <div class="wxr-log" id="wxr-check-report" style="display:none"></div>
                </div>

                <div class="wxr-card wxr-hidden" id="wxr-progress-card">
                    <h3>3. 导入进度</h3>
                    <div class="wxr-bar"><i id="wxr-bar"></i></div>
                    <div class="wxr-stage">
                        <span id="wxr-stage">准备中…</span>
                        <span id="wxr-percent">0%</span>
                    </div>

                    <div class="wxr-counts" id="wxr-counts"></div>
                    <div class="wxr-log" id="wxr-log"></div>

                    <div class="wxr-actions">
                        <button type="button" class="btn primary" id="wxr-open-posts" style="display:none">查看文章列表</button>
                        <button type="button" class="btn" id="wxr-again" style="display:none">再导入一份</button>
                    </div>
                </div>

            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var actionUrl = <?php echo json_encode($actionUrl); ?>;
    var token = <?php echo json_encode($token); ?>;
    var adminUrl = <?php echo json_encode($options->adminUrl); ?>;

    var fileInput = document.getElementById('wxr-file');
    var drop = document.getElementById('wxr-drop');
    var fileName = document.getElementById('wxr-file-name');
    var startBtn = document.getElementById('wxr-start');
    var hint = document.getElementById('wxr-start-hint');
    var progressCard = document.getElementById('wxr-progress-card');
    var bar = document.getElementById('wxr-bar');
    var stageEl = document.getElementById('wxr-stage');
    var percentEl = document.getElementById('wxr-percent');
    var countsEl = document.getElementById('wxr-counts');
    var logEl = document.getElementById('wxr-log');
    var openPosts = document.getElementById('wxr-open-posts');
    var again = document.getElementById('wxr-again');

    var checkBtn = document.getElementById('wxr-check');
    var checkHint = document.getElementById('wxr-check-hint');
    var checkBarWrap = document.getElementById('wxr-check-bar-wrap');
    var checkBar = document.getElementById('wxr-check-bar');
    var checkStage = document.getElementById('wxr-check-stage');
    var checkMsg = document.getElementById('wxr-check-msg');
    var checkPercent = document.getElementById('wxr-check-percent');
    var checkCounts = document.getElementById('wxr-check-counts');
    var checkReport = document.getElementById('wxr-check-report');

    var running = false;
    var checking = false;

    var labels = {
        post: '文章', page: '独立页面', category: '分类', tag: '标签',
        comment: '评论', attachment: '附件', skip: '跳过', fail: '失败'
    };

    function pickFile(files) {
        if (!files || !files.length) return;
        fileInput.files = files;
        fileName.textContent = files[0].name + '（' + (files[0].size / 1048576).toFixed(1) + ' MB）';
    }

    drop.addEventListener('click', function () { fileInput.click(); });
    fileInput.addEventListener('change', function () { pickFile(fileInput.files); });
    ['dragenter', 'dragover'].forEach(function (ev) {
        drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); });
    });
    ['dragleave', 'drop'].forEach(function (ev) {
        drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('is-over'); });
    });
    drop.addEventListener('drop', function (e) { pickFile(e.dataTransfer.files); });

    function post(params, body) {
        var qs = '_=' + encodeURIComponent(token);
        Object.keys(params || {}).forEach(function (k) {
            qs += '&' + k + '=' + encodeURIComponent(params[k]);
        });
        return fetch(actionUrl + '?' + qs, {
            method: 'POST',
            credentials: 'same-origin',
            body: body || null
        }).then(function (r) { return r.json(); });
    }

    function paint(p) {
        progressCard.classList.remove('wxr-hidden');
        var percent = p.percent || 0;
        bar.style.width = percent + '%';
        percentEl.textContent = percent + '%';
        stageEl.textContent = p.message || '';

        var html = '';
        Object.keys(p.counts || {}).forEach(function (k) {
            if (!labels[k]) return;
            var v = p.counts[k] || 0;
            if (!v) return;
            html += '<span>' + labels[k] + ' <b>' + v + '</b></span>';
        });
        countsEl.innerHTML = html;

        if (p.log && p.log.length) {
            logEl.innerHTML = p.log.map(function (item) {
                return '<div>' + (item.m || '') + '</div>';
            }).join('');
        }
        if (p.errors && p.errors.length) {
            logEl.innerHTML += p.errors.map(function (msg) {
                return '<div class="err">' + msg + '</div>';
            }).join('');
        }
        if (p.done) {
            running = false;
            startBtn.disabled = false;
            openPosts.style.display = '';
            again.style.display = '';
        }
    }

    function loop(job) {
        if (!running) return;
        post({ do: 'step', job: job }).then(function (res) {
            if (!res.ok) {
                throw new Error(res.error || '导入失败');
            }
            paint(res.progress);
            if (!res.progress.done) {
                loop(job);
            }
        }).catch(function (err) {
            running = false;
            startBtn.disabled = false;
            stageEl.textContent = '出错了：' + err.message;
            logEl.innerHTML += '<div class="err">' + err.message + '</div>';
        });
    }

    startBtn.addEventListener('click', function () {
        if (running) return;
        if (!fileInput.files || !fileInput.files.length) {
            hint.textContent = '请先选择一个 WXR 文件';
            return;
        }

        running = true;
        startBtn.disabled = true;
        hint.textContent = '导入过程中请不要关闭页面';
        progressCard.classList.remove('wxr-hidden');
        logEl.innerHTML = '';
        bar.style.width = '0';
        stageEl.textContent = '正在上传…';
        percentEl.textContent = '0%';

        var fd = new FormData();
        fd.append('file', fileInput.files[0]);
        fd.append('markdown', document.getElementById('wxr-markdown').value);
        fd.append('on_exists', document.getElementById('wxr-on-exists').value);
        fd.append('author_mode', document.getElementById('wxr-author').value);
        fd.append('download', document.getElementById('wxr-download').checked ? '1' : '0');
        fd.append('import_comments', document.getElementById('wxr-comments').checked ? '1' : '0');

        post({ do: 'start' }, fd).then(function (res) {
            if (!res.ok) throw new Error(res.error || '上传失败');
            hint.textContent = '处理中…';
            loop(res.job);
        }).catch(function (err) {
            running = false;
            startBtn.disabled = false;
            stageEl.textContent = '出错了：' + err.message;
            logEl.innerHTML += '<div class="err">' + err.message + '</div>';
        });
    });

    function esc(str) {
        return String(str).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    var checkLabels = {
        local: '本站图片', localBad: '本站丢失',
        remote: '外链图片', remoteBad: '外链不可达', unknown: '超出上限未查'
    };

    function paintCheck(p) {
        checkBarWrap.style.display = '';
        checkStage.style.display = '';
        var percent = p.percent || 0;
        checkBar.style.width = percent + '%';
        checkPercent.textContent = percent + '%';
        checkMsg.textContent = p.message || '';

        var html = '';
        Object.keys(p.counts || {}).forEach(function (k) {
            var v = p.counts[k] || 0;
            if (!v || !checkLabels[k]) return;
            html += '<span>' + checkLabels[k] + ' <b>' + v + '</b></span>';
        });
        checkCounts.innerHTML = html;

        var bad = (p.counts && (p.counts.localBad + p.counts.remoteBad)) || 0;
        if (p.report && p.report.length) {
            checkReport.style.display = '';
            checkReport.innerHTML = '<div>失效图片（最多列出 300 条）：</div>' + p.report.map(function (item) {
                return '<div class="err">' + esc(item.url) + ' — ' + esc(item.reason) + '</div>';
            }).join('');
        } else if (p.done && !bad) {
            checkReport.style.display = 'none';
        }

        if (p.done) {
            checking = false;
            checkBtn.disabled = false;
            checkBtn.textContent = '重新检查';
            checkHint.textContent = bad ? '发现 ' + bad + ' 张有问题的图片，详见下方清单' : '全部图片可访问';
        }
    }

    function checkLoop() {
        if (!checking) return;
        post({ do: 'check' }).then(function (res) {
            if (!res.ok) throw new Error(res.error || '检查失败');
            paintCheck(res.progress);
            if (!res.progress.done) {
                checkLoop();
            }
        }).catch(function (err) {
            checking = false;
            checkBtn.disabled = false;
            checkMsg.textContent = '出错了：' + err.message;
            checkReport.style.display = '';
            checkReport.innerHTML += '<div class="err">' + esc(err.message) + '</div>';
        });
    }

    checkBtn.addEventListener('click', function () {
        if (checking) return;
        checking = true;
        checkBtn.disabled = true;
        checkHint.textContent = '检查中，请勿关闭页面';
        checkCounts.innerHTML = '';
        checkReport.style.display = 'none';
        checkReport.innerHTML = '';
        checkBar.style.width = '0';
        checkMsg.textContent = '准备中…';

        post({ do: 'check', reset: '1' }).then(function (res) {
            if (!res.ok) throw new Error(res.error || '检查失败');
            paintCheck(res.progress);
            checkLoop();
        }).catch(function (err) {
            checking = false;
            checkBtn.disabled = false;
            checkMsg.textContent = '出错了：' + err.message;
        });
    });

    openPosts.addEventListener('click', function () {
        window.location.href = adminUrl + 'manage-posts.php';
    });

    again.addEventListener('click', function () {
        window.location.reload();
    });
})();
</script>

<?php require_once __TYPECHO_ROOT_DIR__ . $adminDir . 'footer.php'; ?>
