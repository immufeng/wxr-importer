# WxrImporter —— WordPress 数据迁移到 Typecho

一个 Typecho 插件：读 WordPress 后台「工具 → 导出」生成的 WXR（XML）文件，把文章、页面、分类、标签、评论、附件搬进 Typecho。**不需要数据库直连，不需要两台服务器互通，不需要给 WordPress 开远程权限**。

- 版本：1.1.0
- 适配：Typecho **1.2.x / 1.3.x**（PHP 8.0+）
- 作者：夏一礼

---

## 为什么不用老插件

GitHub 上流传的 `WordpressToTypecho`（Typecho 官方插件 `Wordpress to Typecho v1.0.3 Beta`，作者 qining）思路是：在 Typecho 后台填 WordPress 的 MySQL 地址、账号、密码，直接读 `wp_posts` 等表。它有三个硬伤：

| 问题 | 老插件 | 本项目 |
| --- | --- | --- |
| 迁移通道 | 必须直连 WP 的 MySQL，WP 与 Typecho 常常不在同一台机器、同一内网 | 只读一个 XML 文件，跨机器、跨云、跨面板都能用 |
| 站点数据 | 写入前先 `DELETE` 全站 contents / comments / metas / relationships | 增量导入，永不清空；可重复执行 |
| 图片附件 | 整段附件转换代码被注释掉了，正文里的图片全部指向旧站 | 下载到 `usr/uploads/YYYY/MM/` 并重写正文地址 |
| 正文 | HTML 原样灌入，Gutenberg 的 `<!-- wp:paragraph -->` 注释一起带进编辑器 | 可选转 Markdown，并剥掉区块注释、短代码残留 |
| 中断恢复 | 一次性执行，超时/内存溢出就半途而废 | 分阶段流水线，按时间预算推进，可断点续跑 |
| 迁移后验收 | 没有，图片死没死只能自己点 | 内置「图片体检」，扫全站正文图片，本站看文件在不在、外链真发请求验活 |

老插件最后更新停在 WordPress 4.x 时代，Typecho 1.2 之后已经跑不动了。

---

## 安装

1. 解压，把整个 `WxrImporter` 目录放到 `usr/plugins/` 下，得到 `usr/plugins/WxrImporter/Plugin.php`。
2. 后台 → 控制台 → 插件 → 启用「从 WordPress 导入」。
3. 启用时会检查环境，任一不满足会直接报错并阻止启用：
   - `usr/uploads` 目录存在且可写（导入任务的工作目录放在这里）
   - PHP 扩展 `dom`、`xml`、`mbstring` 已安装
   - PHP ≥ 8.0（插件使用了 Typecho 1.2 的命名空间 API）

启用后，左侧菜单「控制台」下会多出一项 **从 WordPress 导入**。

---

## 从 WordPress 导出

WordPress 后台 → 工具 → 导出 → 选择「全部内容」→ 下载导出文件，得到一个 `.xml`。

> 建议导出前把媒体库文件保留在原站可访问的状态，否则附件下载会失败（失败不会中断导入，只是图片仍指向旧地址）。

如果 XML 很大（几百 MB），不用切分，插件是流式解析的。

---

## 导入

打开 **控制台 → 从 WordPress 导入**：

1. 把 XML 拖到虚线框里（或点击选择文件）。
2. 确认选项（默认值取自插件设置，可单次覆盖）：
   - **正文格式**：转成 Markdown（推荐）/ 保留 HTML
   - **已存在的文章**：跳过 / 覆盖更新 / 再插入一份
   - **作者归属**：按用户名匹配 / 全部归到当前管理员 / 找不到就新建用户
   - **下载附件**：勾选后把图片下载到本站并重写地址
   - **导入评论**：含嵌套回复
3. 点「开始导入」，页面会显示阶段、进度条、分类计数和日志。

导入过程中请不要关闭页面；即使关掉了，任务文件仍在 `usr/uploads/.wxr-import/<任务号>/`，重新上传同一份 XML 会走「跳过」逻辑，不会产生重复文章。

### 图片体检

面板里第二张卡片「2. 图片体检」，随时可以点，不必等导入结束：

- **本站图片**（`usr/uploads/...`）：直接检查文件是否存在，不打网络，几秒钟扫完上千篇
- **外链图片**（还指向旧站、图床）：HEAD 请求验一次，服务器不支持 HEAD 时自动退回 GET 取首字节
- 结果给出本站丢失数、外链不可达数，并列出具体 URL 和原因（`文件不存在` / `HTTP 404` / `连接失败`）
- 同样分步执行，不会一次请求卡死；外链最多验 800 个，避免有人贴了几千张外链图

典型用法：`download` 关掉导入（或原站已经开始关停）之后跑一次体检，就能知道哪些图还得手动补。

### 流水线阶段

```
scan        切分 XML，统计条目
metas       分类、标签
posts       文章、页面（含作者、slug、状态、置顶、摘要）
attachments 下载附件、重写 URL
comments    评论与嵌套回复、回填评论数
done        收尾计数
```

每个 HTTP 请求只干固定时间预算内的活，然后前端自动发下一次请求，所以大文件不会撞 `max_execution_time`。

---

## 字段映射

| WordPress | Typecho | 说明 |
| --- | --- | --- |
| `post_title` | `contents.title` | |
| `post_name` | `contents.slug` | 全局唯一，撞车自动追加 `-2`、`-3` |
| `post_content` | `contents.text` | 可转 Markdown；转 Markdown 时正文首行写入 `<!--markdown-->` 标记，让 Typecho 1.2+ 按 Markdown 解析 |
| `post_excerpt` | `fields.excerpt` | 有值才写 |
| `is_sticky` | `fields.is_sticky` | 置顶 |
| `post_date` | `contents.created` | 时区按 WP 导出值原样保存 |
| `post_modified` | `contents.modified` | |
| `post_status=publish` | `publish` | |
| `post_status=draft / pending / future` | `post_draft` | 定时、待审统一降级为草稿，避免导入时突然发布 |
| `post_status=private` | `private` | |
| `post_type=post / page` | `post` / `page` | 其他自定义类型跳过 |
| `comment_approved=1` | 已审核 | 其余（待审、垃圾）不导入 |
| `comment_parent` | `comments.parent` | 嵌套回复保留 |
| 分类 / 标签 | `metas` + `relationships` | 父子分类层级保留 |
| 作者 | `users` | 仅 `create` 策略下新建 |

附件：`wp:attachment_url` 对应的文件下载到 `usr/uploads/YYYY/MM/<文件名>`，并按原文件名去重；正文中旧站 `wp-content/uploads/` 的地址统一重写为本站 `usr/uploads/`。

---

## 已知限制

- 只迁 `post` 和 `page` 两种类型；自定义文章类型、小工具、菜单、主题选项不迁移。
- 自定义字段（postmeta）只保留 `is_sticky` 与 `excerpt`。如果你有 ACF 之类的结构化字段，需要额外处理。
- 页面层级：`post_parent` 已解析，但目前统一置 0，所有页面都在顶层。
- 缩略图变体（`xxx-300x200.jpg`）不单独下载，只把地址重写到 `usr/uploads/` 同名路径；如果原站用的是 WP 自动裁剪的尺寸，这些图会 404，正文里的主图不受影响。
- 一个 Typecho 文章只能有一个作者，WP 多作者站点请用「全部归到当前管理员」或「按用户名匹配」。
- 老站仍在线上时，`download` 关掉也能正常显示图片（走原站地址）。

---

## 常见问题

**导入卡在 attachments 阶段？**
附件下载默认超时 15 秒/个，失败的会记进日志但不阻塞后续条目。若是内网图片，检查服务器出网与 DNS。

**导入后正文是一堆 `**`、`##`？**
说明选了「转成 Markdown」，但正文首行的 `<!--markdown-->` 标记被编辑器或某些插件吃掉了。重新导入一次，或手动在正文最前面补上这行注释（Typecho 靠它判断是否按 Markdown 渲染）。

**重复导入会不会有副本？**
默认 `skip` 策略，以 slug 判定身份；分类、标签、评论也都做了存在性检查。实测同一份 XML 连续导入两次，第二次全部 skip。

**体检报一堆外链不可达？**
说明这些图还指向旧站或第三方图床，且现在拉不到。原站若还能开，回到导入页勾上「下载附件」重跑一次 `update` 策略即可把图抓回本地；原站已关停，就只剩从备份里补文件这一条路。

**导入失败了想重来？**
删掉 `usr/uploads/.wxr-import/` 下对应的任务目录即可。已入库的文章不受影响，按 `skip` 再导一次会从剩余条目继续。

---

## 目录结构

```
WxrImporter/
├── Plugin.php           插件注册：面板、动作路由、配置项
├── Action.php           /action/wxr-import 接口：start / step / status / clean
├── panel.php            后台面板：上传、选项、进度、日志
├── lib/
│   ├── Job.php          任务目录、state.json、日志、计数
│   ├── Splitter.php     WXR 字节流切分器
│   ├── Html2Md.php      HTML → Markdown
│   ├── Importer.php     五阶段导入流水线
│   └── ImageCheck.php   图片可达性体检
└── README.md
```

## 许可

MIT。欢迎改，改完记得在真实站点上先备份数据库再跑。
