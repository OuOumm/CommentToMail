<div align="center">

<a id="top"></a>

# 📬 CommentToMail

**极简、可靠的 Typecho 评论邮件提醒插件**

[![Release](https://img.shields.io/badge/release-6.0.0-2f6fed?style=flat-square&logo=github)](https://github.com/OuOumm/CommentToMail/releases)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D%207.4-777bb3?style=flat-square&logo=php&logoColor=white)](https://www.php.net/)
[![Typecho](https://img.shields.io/badge/Typecho-1.1%20%7C%201.2%20%7C%201.3-12b886?style=flat-square)](https://github.com/typecho/typecho)
[![Transport](https://img.shields.io/badge/transport-SMTP%20only-2f6fed?style=flat-square)](#config)
[![Tests](https://img.shields.io/badge/tests-php%20tests%2Fpush__check.php-12b886?style=flat-square)](#testing)
[![License](https://img.shields.io/badge/license-MIT-2f6fed?style=flat-square)](LICENSE)

**新评论通知博主 · 回复通知被回复者 · 审核结果通知评论者**

By [歆宋](https://blog.warhut.cn/) · [文档](#toc) · [反馈问题](https://github.com/OuOumm/CommentToMail/issues)

</div>

---

> [!IMPORTANT]
> **6.0.0 是一条全新的版本线**，从零重写，与仓库里旧的 `v5.x` 标签不是同一套代码。旧配置键全部替换，升级后需要重填 SMTP。详见[与旧版差异](#diff-v5)。

## ✨ 特性

| | |
|---|---|
| 📮 **SMTP 直发** | 只用 SMTP + PHPMailer，不走 `mail()` / Sendmail，不建队列表、不依赖 Cron |
| ⚡ **异步不阻塞** | `fastcgi_finish_request()` + `register_shutdown_function()`，浏览器先拿到响应；非 FPM 自动回退同步 |
| 🔔 **审核流程完整** | 待审核提醒博主、通过 / 未通过通知评论者、通过后补发被回复者 |
| 🎨 **模板即文件** | `templates/owner.html` 与 `templates/guest.html` 两个独立 HTML，直接编辑即可换皮肤 |
| 🧩 **一份代码跑三代** | Typecho 1.1 / 1.2 / 1.3 通用，无需按版本切换文件 |
| 🛡️ **失败静默** | 发信全程 `try/catch(\Throwable)`，只写 `error_log`，绝不阻断评论入库与页面响应 |
| 🔌 **开放接口** | `pushMail()` 供同站点其它插件复用同一份 SMTP 配置 |

<a id="toc"></a>

## 📑 目录

- [🚀 快速开始](#quickstart)
- [⚙️ 配置项](#config)
- [📨 通知场景](#scenarios)
- [🔧 工作原理](#internals)
- [🎨 邮件模板](#templates)
- [🔄 更新检查](#update-check)
- [🔌 供其它插件调用](#api)
- [🧪 测试](#testing)
- [📄 许可](#license)
- <details><summary>更多技术细节</summary>

  - [🧩 版本兼容（1.1 / 1.2 / 1.3）](#compat)
  - [⚠️ 已知限制](#limits)
  - [🆚 与旧版（v5.x）的差异](#diff-v5)
  - [🚫 明确不做的事](#non-goals)
  - [🔒 安全说明](#security)
  - [✅ 验收清单](#checklist)

  </details>

---

<a id="quickstart"></a>

## 🚀 快速开始

**目标环境**：Typecho 1.1 / 1.2 / 1.3 · PHP 7.4+ · 优先 PHP-FPM

1. 把整个目录放到 `usr/plugins/CommentToMail/`：

   ```text
   CommentToMail/
   ├── Plugin.php
   ├── README.md
   ├── templates/
   │   ├── owner.html          # 发给博主
   │   └── guest.html          # 发给评论者 / 被回复者
   ├── lib/PHPMailer/src/
   │   ├── PHPMailer.php
   │   ├── SMTP.php
   │   └── Exception.php
   └── tests/push_check.php
   ```

2. 后台 **「控制台 → 插件」** 启用 **CommentToMail**。
3. 进入 **「设置」** 填写 SMTP 服务器、端口、加密方式、账号、密码、发件邮箱。

> [!TIP]
> `smtpHost` / `smtpPort` / `fromMail` 任一为空时插件**静默跳过发信**，不报错、不影响评论提交——所以刚启用、还没保存配置也不会把评论搞挂。

> [!WARNING]
> **从 v5.x 及更早版本升级**：新旧配置键完全不兼容（旧键 `host` / `port` / `mail` / `key` 等已全部替换），覆盖后 SMTP 会显示为空。推荐流程：
>
> 1. 备份数据库与旧插件目录；
> 2. 停用旧版，让其 `deactivate()` 删掉 `typecho_mail` 队列表并移除 Action / Route / Panel。若后台停用报错，可离线清理 `typecho_options` 中的 `plugins`（去掉 `activated` 项与对应 `handles`）、`actionTable`、`routingTable`、`panelTable` 里的旧条目；
> 3. 用本版文件整体覆盖目录；
> 4. 重新启用并重填配置。
>
> 本插件自身不建任何数据表，停用后不留残留数据。

---

<a id="config"></a>

## ⚙️ 配置项

| 字段 | 类型 | 默认值 | 说明 |
|---|---|---|---|
| `smtpHost` | text | 空 | SMTP 服务器 |
| `smtpPort` | text | `465` | 端口；ssl 通常 465、tls 通常 587、none 通常 25 |
| `smtpSecure` | select | `ssl` | `none` / `ssl` / `tls` |
| `smtpUser` | text | 空 | SMTP 用户名；留空则不启用 SMTPAuth |
| `smtpPass` | password | 空 | SMTP 密码 |
| `fromMail` | text | 空 | 发件邮箱 |
| `fromName` | text | 空 | 发件人名称，留空用博客标题 |
| `ownerMail` | text | 空 | 博主收件邮箱；留空回退查 `users` 表 `uid=1` 的 `mail` |
| `notifyOwner` | radio | `1` | 是否通知博主有新评论 |
| `notifyCommenter` | radio | `1` | 是否通知被回复者 |
| `notifyPending` | radio | `1` | 待审核评论是否通知博主 |
| `notifyReview` | radio | `1` | 审核结果是否通知**评论者**（通过 / 未通过） |
| `asyncEnabled` | radio | `1` | 启用异步；关闭则同步发送（用于排查） |
| `subjectTpl` | text | `您在 {site} 的评论有了新回复` | 回复通知主题，支持 `{site}` `{title}` `{author}` |
| `subjectOwnerTpl` | text | `[{action}] {title} · {site}` | 博主通知主题（新评论 / 待审核），额外支持 `{action}` |
| `subjectReviewTpl` | text | `[{action}] {title} · {site}` | 审核结果主题（发给评论者），额外支持 `{action}` |
| `checkUpdate` | radio | `1` | 是否在设置页检查 GitHub 最新 release；关闭则不联网 |

共 **17 个配置项**，全部不加 `required` 规则。`checkUpdate` 只影响后台设置页的展示，与发信链路完全隔离。

**分场景开关**：两封给博主的邮件（新评论 / 待审核）分别由 `notifyOwner`、`notifyPending` 控制；审核结果邮件由 `notifyReview` 控制，但收件人是**评论者**。`{action}` 在四个场景下分别是「新评论」「待审核」「已通过审核」「未通过审核」。

---

<a id="scenarios"></a>

## 📨 通知场景

| 场景 | 触发条件 | 收件人 | 模板 | 开关 |
|---|---|---|---|---|
| 新评论 | 评论 `status=approved` | 博主（非博主本人所发） | `owner.html` | `notifyOwner` |
| 回复通知 | 评论 `approved` 且 `parent>0` | 被回复者 | `guest.html` | `notifyCommenter` |
| 待审核提醒 | 评论 `status=waiting` | 博主 | `owner.html` | `notifyPending` |
| 审核通过 | `mark` 目标状态 `approved` | 评论者 | `guest.html` | `notifyReview` |
| 通过后补发回复 | 待审核 → 通过，且 `parent>0` | 被回复者 | `guest.html` | `notifyCommenter` |
| 审核未通过 | `mark` 目标状态 `spam` | 评论者 | `guest.html` | `notifyReview` |

**去重规则**

- 博主自己发的评论不通知自己（比对 `mail` 与 `authorId == ownerId` 两重判断）；
- 被回复者邮箱为空 / 非法 / 等于当前评论者 / 等于博主邮箱时不发，避免与博主通知重复；
- `mark()` 钩子在数据库 UPDATE **之前**触发，代码会自己比对旧状态与目标状态，状态没变就不发信；
- **审核结果发给评论者，不发给博主**：通过 / 标记垃圾都是博主在后台亲手点的，再给自己发一封结果信属于重复打扰；在等结果的只有提交评论的人。评论者本身是博主时不发。

---

<a id="internals"></a>

## 🔧 工作原理

评论写入 / 状态变更时，钩子构建邮件任务，异步（或同步）用 PHPMailer 经 SMTP 发出。整个发信过程被 `try/catch(\Throwable)` 包住，任何失败只写 `error_log`。

### 钩子与触发时机

| 钩子 | 触发点 | 用途 |
|---|---|---|
| `Widget_Feedback->finishComment` | 前台提交评论 | 新评论 / 待审核通知 |
| `Widget_Comments_Edit->finishComment` | 后台「回复评论」提交 | 让后台回复也走同一套通知 |
| `Widget_Comments_Edit->mark` | 后台批量「通过 / 标记垃圾 / 待审核」 | 审核结果通知 |

<details>
<summary><b>为什么挂 <code>finishComment</code> 而不是规格里写的 <code>comment</code></b></summary>

`Widget_Feedback->comment` 在 Typecho 1.1 / 1.2 / 1.3 里都是**过滤器**：

```php
// 1.1 / 1.2
$comment = $this->pluginHandle()->comment($comment, $this->content);
// 1.3
$comment = self::pluginHandle()->filter('comment', $comment, $this->content);
```

回调必须原样返回评论数组，否则 `$comment` 变成 `null`，紧接着的 `insert(array $comment)` 会因类型约束抛 `TypeError`，评论直接 500；而且该过滤器在 `insert` **之前**执行，此时 `coid` 与评论永久链接都还没生成。

`finishComment` 是触发器，拿到的 `$comment` 是已入库并 `push` 过的 Widget 对象：`coid`、`permalink`（已含 `#comment-{coid}` 锚点）、`title`、`text`、`parent`、`mail`、`authorId`、`ownerId` 全部就绪，且没有 filter 返回值约束。这个钩子也是旧版长期使用的成熟挂载点。

</details>

### 异步原理

`asyncEnabled=1` 且 PHP-FPM 提供 `fastcgi_finish_request()` 时，钩子内注册一个 `register_shutdown_function`：

```php
register_shutdown_function(function () use ($tasks) {
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();   // 先把响应刷给客户端并关闭连接
    }
    foreach ($tasks as $t) {
        self::sendOne($t);           // 再在当前 FPM worker 里发信
    }
});
```

先 `fastcgi_finish_request()` 再发信，而不是在钩子内提前关闭连接，能避免抢在 Typecho 写 `Location` 跳转头之前断连。发信任务（含全部 SMTP 设置与渲染好的正文）在钩子阶段就构建完成，shutdown 回调自包含，不依赖请求末期可能已失效的 Typecho 全局对象。

**非 FPM 环境**（无 `fastcgi_finish_request`）或 `asyncEnabled=0` 时，自动回退为同步 `foreach` 逐封发送。后台「批量审核」一次处理多条评论时，每条评论各自注册一份任务，互不影响。

---

<a id="templates"></a>

## 🎨 邮件模板

正文由两个独立 HTML 文件渲染，**直接编辑文件即可自定义**，插件不提供在线编辑器：

```text
templates/owner.html   # 发给博主（新评论 / 待审核）   蓝色卡片 #2f6fed
templates/guest.html   # 发给评论者（回复 / 审核结果） 绿色卡片 #12b886
```

**11 个占位符**（两边完全一致）：

| 占位符 | 含义 |
|---|---|
| `{site}` | 博客名称，取自 `Helper::options()->title` |
| `{title}` | 文章标题 |
| `{postLink}` | 文章链接（已去掉评论锚点） |
| `{author}` | 评论者昵称 |
| `{text}` | 评论内容，已转义并保留换行 |
| `{commentLink}` | 按钮链接：评论永久链接（含 `#comment-{coid}`），审核场景下可能是后台评论管理页 |
| `{lead}` | 主标题文案，随场景变化 |
| `{note}` | 补充说明，随场景变化；无说明时为空串（整块消失，不留空行） |
| `{buttonText}` | 按钮文字，随场景变化 |
| `{role}` | 名牌下的小字，随场景变化（如「发表了评论」「已通过审核」） |
| `{footer}` | 页脚，自动生成「本邮件由 &lt;博客名&gt; 自动发送，请勿直接回复。」 |

<details>
<summary><b>编辑注意</b></summary>

- 表格布局 + 内联样式，兼容 Gmail / Outlook / Apple Mail；改样式请继续用内联 `style`，不要依赖 `<style>` 标签或外部 CSS。
- 所有动态值在替换前已由插件转义，模板本身视为可信 HTML——请勿在模板里插入 `<?php`、`<script>` 或用户可控制的标签。
- 替换用 `strtr()` 单趟完成：评论里出现 `{footer}` 这类文本不会被二次替换。
- 模板是纯静态文件，改完刷新即生效（`opcache.validate_timestamps=On` 时无需重启 FPM）。
- 两个文件都缺失也能正常发信：回退到 `Plugin.php` 里的内置简化模板，但样式朴素。
- 文件属主保持 `root:www-data`、权限 `644`，否则 PHP-FPM 读不到。

</details>

---

<a id="update-check"></a>

## 🔄 更新检查

在「设置」页顶部显示一块只读信息：当前版本、GitHub 仓库最新 release 的标签与发布日期、发布页链接。

- 由 `checkUpdate` 控制（默认开启），关闭后设置页不发任何网络请求。
- 只在后台 **GET** 设置页运行；保存设置（POST）、前台评论、异步发信阶段都不会触发。
- 固定请求 `https://api.github.com/repos/OuOumm/CommentToMail/releases/latest`，连接 3 秒 / 总 5 秒超时；优先 cURL，不可用时回退 `file_get_contents`。**两条路径都开启 TLS 证书校验**（旧版关闭了 `CURLOPT_SSL_VERIFYPEER`，这里不关），不跟随重定向。
- 接口限流、网络不通、JSON 异常、cURL 缺失都只显示「暂时无法获取发布信息」与发布页链接，不抛异常、不刷错误日志、不影响表单保存。
- 全部远端字段先按标量取值、去标签 / 去 CRLF / 限长，再 `htmlspecialchars` 输出；`html_url` 必须以 `https://github.com/` 开头，否则回退到固定发布页常量。
- **不做版本大小结论**：只展示「当前版本」与「仓库最新 release」两个事实，不判断是否过期、不弹「请更新」提示，也不做自动下载 / 自动升级。`6.0.0` 是从零重写的新版本线，与仓库里旧的 `v5.x` 标签不是同一套代码，单纯比较数字没有意义。
- 不新增 Action / Route / Panel，不需要 API key，不写数据库、不写文件。

> [!NOTE]
> 若服务器到 `api.github.com` 较慢，开启时设置页最多多等约 5 秒；把 `checkUpdate` 设为「否」即可完全关闭。

---

<a id="api"></a>

## 🔌 供其它插件调用

除评论钩子外，本插件开放一个方法给同站点的其它插件发信：

```php
CommentToMail_Plugin::pushMail(array(
    'toMail'   => '',                         // 留空则发给博主
    'toName'   => '博主',
    'subject'  => '收到新的友链申请',
    'htmlBody' => '<p>...</p>',
    'coid'     => 0,                          // 仅用于错误日志定位
));
```

- SMTP 参数、发件人、异步策略全部取自本插件的设置，调用方不需要（也无法）自己保存一份 SMTP 配置。
- 返回 `true` 表示已交给发送流程，`false` 表示 SMTP 未配置、收件人非法或已跳过；发信失败只写 `error_log`，不抛异常。
- 典型调用方：[ErcerLink](https://github.com/OuOumm/ErcerLink) 的友链申请通知。

---

<a id="testing"></a>

## 🧪 测试

```bash
php tests/push_check.php
```

CLI 验证脚本，覆盖入参校验、收件人回退链、SMTP 就绪判定、`smtpOf` 组装与 `context` 复用（22 项断言）。脚本不发起真实网络连接：SMTP 指向 `127.0.0.1:1`，连接被立即拒绝，因此断言的是「是否进入发送流程」而非投递结果。

---

<details>

<a id="compat"></a>

<summary><h2>🧩 版本兼容（1.1 / 1.2 / 1.3）</h2></summary>

同一份 `Plugin.php` 直接跑在 Typecho 1.1、1.2、1.3 上，无需分支判断、无需按版本切换文件。

| 关注点 | 1.1 / 1.2 | 1.3 | 本插件的处理 |
|---|---|---|---|
| 钩子注册 | `Plugin::__set`，`$handle->component = callable` | 同左（语义未变，新增 `component_数字` 权重后缀） | 只用 `finishComment` / `mark` 这类不含下划线的组件名，两边写法一字不改 |
| 钩子调用 | 魔术方法 `__call` | 显式 `call()` / `filter()` / `trigger()`；`__call` 保留为 `@deprecated` shim | 调用侧由框架负责，插件不直接调用框架钩子，因此无需适配 |
| 旧类名 | `Typecho_Plugin_Interface` 等经别名表解析 | 别名表机制不变（`__TYPECHO_CLASS_ALIASES__` + `spl_autoload_register`） | 保持旧类名写法，两个大版本都能加载 |
| 表单 API | `Element::__construct($name,$options,$value,$label,$description)` | 签名相同（仅加类型声明） | 17 个 Element 全用五参写法，跨版本安全 |
| `mark` 时机 | UPDATE 之前触发，`$comment` 里是旧状态 | 同左（`call('mark', $comment, $this, $status)` 在 UPDATE 前） | 回调里自行比对旧值与 `$status`，状态没变不发信 |
| 评论永久链接 | `commentsPageBreak && status==='approved'` 才走分页 URL | 去掉了 status 判断，`commentsPageBreak` 开启时待审核评论也走分页 URL | 只取 `permalink` 去 fragment 得文章链接，不自己拼路由，两种行为都能用 |
| 配置存储 | `serialize()` | 读写优先 JSON（`tryDeserialize` 兼容旧的 `a:` 序列化） | 只经 `Options::plugin()` / 表单读写，不直接操作存储格式，两种编码都正常 |
| 后台地址 | `adminUrl` 是相对路径（`/admin/`） | 1.3 存完整 URL（`https://example.com/admin/`） | 用 `preg_match('#^https?://#i', $admin)` 判断，两种格式都能拼对 |
| 依赖声明 | 不校验 | `Plugin::checkDependence()` 读文件头 `@since` | 头部声明 `@since 1.1.0`，1.3 后台不会因依赖判定禁用本插件 |

> [!WARNING]
> 1.3 后台插件设置页会遍历数据库里已存的配置键，逐个 `$form->getInput($key)->value($val)`。若升级后配置里存在当前 `config()` 未注册的旧键，`getInput()` 返回 `null` 会触发致命错误（框架行为，插件无法拦截）。本插件 17 个键是增量的、从未删键，正常升级不会遇到；若手工改过数据库，删掉多余键即可。

> [!TIP]
> **实测过的环境**：Typecho 1.3.0 + PHP 8.2 独立实例，CLI 安装、激活插件、发真实评论、打真实 `mark`，四条通知链路（新评论 → 博主、回复 → 被回复者、待审核 → 博主、通过 / 未通过 → 评论者）都在 1.3 的显式 `call()` / `filter()` 路径下正常出信。

</details>

<details>

<a id="limits"></a>

<summary><h2>⚠️ 已知限制</h2></summary>

- 邮件发送仍占用一个 FPM worker 直至完成（异步只是让浏览器先拿到响应，不释放 worker）。
- 进程被强杀 / FPM 超时时，shutdown 阶段可能丢信；没有重试、没有落库。
- 审核结果是「事件通知」而非「状态同步」：若评论在后台之外被改动状态（直接改库、其它插件代劳），本插件收不到通知。
- 待审核评论的前台链接对访客不可见，因此待审核提醒的按钮指向后台评论管理页。
- 审核未通过的通知会明确告知评论者「不会在前台显示」，但不会编造审核理由——后台没有理由字段。
- `tls` 常用端口是 587 而默认填 465，用 tls 时请手动改端口。
- 异步是否生效取决于 PHP 运行方式（需 PHP-FPM）。
- 开启「检查版本更新」时设置页会同步请求一次 GitHub API（最长约 5 秒）；`api.github.com` 不可达时静默降级。
- 模板文件缺失、不可读或内容为空时自动回退到内置模板；回退版样式简单。

</details>

<details>

<a id="diff-v5"></a>

<summary><h2>🆚 与旧版（v5.x）的差异</h2></summary>

| 维度 | 旧版 | 本版 6.0.0 |
|---|---|---|
| 发信链路 | 评论序列化入 `typecho_mail` 表 → 外部 HTTP 触发 → 反序列化 → 发信 | 钩子内直接构建任务并发送 |
| 数据表 | 自建队列表（Mysql.sql / SQLite.sql） | 不建任何表 |
| 触发方式 | Cron / 定时 URL / `deliverMail key` | 仅评论钩子，无外部触发入口 |
| 发信方式 | SMTP / `mail()` / Sendmail 三模式 | 仅 SMTP |
| 审核通知 | 依赖队列表 + `status` 多选，等待审核靠定时任务补发 | 直接挂 `mark` 钩子，即时通知 |
| 模板 | 磁盘 `owner.html` / `guest.html`，后台在线编辑 + 实时预览 | 磁盘 `templates/*.html`，直接改文件自定义；无在线编辑器 |
| 后台 | 控制台页面 + 队列统计面板 | 只有标准配置表单 |
| 更新检查 | 请求 GitHub API 检查新版本，关闭 TLS 证书校验 | 只读展示 + 开启 TLS 校验 + 短超时 + 可关闭 |
| HTTP 端点 | Action / Route / Panel（曾出现任意文件覆写漏洞） | 零新端点 |
| 配置键 | `host` / `port` / `mail` / `key` / `titleForOwner` / `status` / `other` … | 全新 17 键 |
| 安全细节 | 关闭 TLS 证书校验（`verify_peer=false`） | 不关闭证书校验；全部动态值转义 + 头注入过滤 |
| 版本号 | 1.x → 5.x 延续旧代码线 | 6.0.0 重新起算，与旧的 v5.x tag 不是同一条线 |
| 代码量 | ~9665 行 | 单 `Plugin.php` + 2 个 HTML 模板 + 3 个 vendored PHPMailer 文件 |

</details>

<details>

<a id="non-goals"></a>

<summary><h2>🚫 明确不做的事</h2></summary>

- 不做数据库邮件队列；
- 不做 Cron / 定时 URL 触发；
- 不支持 `mail()` / Sendmail；
- 不做后台模板编辑界面与实时预览；
- 不做发送日志页面、统计面板；
- 更新检查不做自动下载 / 自动升级，也不新增 HTTP 端点；
- 不做「自己回复自己是否通知」等边缘开关；
- 不建任何数据表，不暴露任何 HTTP 端点，不需要 API key。

</details>

<details>

<a id="security"></a>

<summary><h2>🔒 安全说明</h2></summary>

- 查询父评论与博主邮箱用 `Typecho_Db` 的 `select` + `where('coid = ?', ...)` / `where('uid = ?', ...)` 参数绑定，不拼接 SQL。
- 所有进入邮件的用户输入（昵称、标题、评论内容）都经 `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`，评论内容再 `nl2br` 保留换行；标题先 `html_entity_decode` 再统一转义，避免 Typecho 已转义字段被双重编码。
- 主题、发件人名称、收件人名称都过 `cleanHeader()`（去标签、去 `\r\n`）防头注入；收件邮箱用 `filter_var(..., FILTER_VALIDATE_EMAIL)` 校验。
- 模板替换用 `strtr()` 一次扫描完成，插入值不会被再次当作占位符解析。
- 密码字段用 `Password` 类型；不关闭 TLS 证书校验。
- 更新检查只请求固定常量 URL（不接受任何用户输入的地址），开启 TLS 校验、短超时、关闭重定向跟随；远端内容全部清洗转义后才输出，且不参与发信链路。
- 后台评论管理页地址由 `Helper::options()->siteUrl` + `adminUrl` 拼出，不来自任何请求参数。
- 模板文件名固定白名单 `owner` / `guest` 且来自插件自身 `__DIR__`，不接受用户输入，无路径穿越；读取失败只回退内置模板，不抛错。
- 所有入口 `Plugin.php` 顶部有 `if (!defined('__TYPECHO_ROOT_DIR__')) exit;`；vendored PHPMailer 文件由该 guard 通过 `require` 传递保护（它们的首语句必须是 `namespace`，不能插 guard）。

</details>

<details>

<a id="checklist"></a>

<summary><h2>✅ 验收清单</h2></summary>

1. 未配置 SMTP 时，评论正常提交，无报错、无邮件。
2. 博主收到新评论通知；博主自己发的评论不通知自己。
3. 回复他人评论时，被回复者收到通知；回复博主时只发博主通知，不重复。
4. `asyncEnabled=1` 且 FPM 环境下，评论响应明显快于 SMTP 发送耗时；关闭异步后变为同步。
5. SMTP 密码错误时，评论仍成功，`error_log` 有记录。
6. 邮件正文中的评论内容、昵称、标题均正确转义，无 XSS、无头注入。
7. 停用插件后不再触发任何钩子。
8. 开启评论审核后：提交评论只给博主发「待审核」提醒，被回复者此时收不到信；后台点「通过」后**评论者**收到「已通过审核」，被回复者收到回复通知；点「标记垃圾」后**评论者**收到「未通过审核」，博主不再收审核结果信。
9. 修改 `templates/owner.html` 后新评论通知立即使用新样式；把两个模板文件临时改名，通知仍能正常发出（回退内置模板）。
10. 开启「检查版本更新」时设置页顶部显示当前版本与 GitHub 最新版本；关闭后不再联网。

</details>

---

<a id="license"></a>

## 📄 许可

本项目采用 [MIT License](LICENSE) 开源。

```text
Copyright (c) 2026 歆宋 (OuOumm)
```

你可以自由使用、复制、修改、合并、出版、分发、再授权或出售本软件的副本，只需在所有副本或实质性部分中保留上述版权声明与本许可声明。软件按「原样」提供，不含任何形式的担保。

> [!NOTE]
> 随附的 `lib/PHPMailer/src/` 三个文件来自 [PHPMailer 6.6.0](https://github.com/PHPMailer/PHPMailer)，采用 **LGPL-2.1** 授权，并保留其文件顶部的原始许可头。它们作为独立的第三方库被本插件 `require` 引入，**不受本项目的 MIT 许可覆盖**；分发时请一并遵守其 LGPL-2.1 条款。

---

<div align="center">

**CommentToMail 6.0.0** · Made with 💙 by [歆宋](https://blog.warhut.cn/)

[⬆ 回到顶部](#top)

</div>
