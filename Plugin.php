<?php
/**
 * 极简、可靠的 Typecho 评论邮件提醒。
 *
 * @package CommentToMail
 * @author  歆宋
 * @version 6.0.0
 * @link    https://blog.warhut.cn/
 * @since   1.1.0
 */

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * 手动加载 PHPMailer 6.x 源码（不使用 Composer 自动加载）。
 *
 * 注意：这三个文件的首语句是 namespace 声明，不能在它们顶部插入 guard，
 * 否则会触发 "Namespace declaration statement has to be the very first
 * statement or after any declare call in the script"。它们是纯库文件，
 * 只由本文件 require，guard 由本文件传递保护即可。
 */
require_once __DIR__ . '/lib/PHPMailer/src/PHPMailer.php';
require_once __DIR__ . '/lib/PHPMailer/src/SMTP.php';
require_once __DIR__ . '/lib/PHPMailer/src/Exception.php';

/**
 * 旧类名写法，兼容 Typecho 1.1 / 1.2 / 1.3。
 * 1.2 起通过 __TYPECHO_CLASS_ALIASES__ 与 spl_autoload_register 把
 * Typecho_Plugin_Interface / Typecho_Widget_Helper_Form 等旧名映射到新命名空间；
 * 1.3 的别名表与自动加载器保持同一机制，旧名继续可用。
 */
class CommentToMail_Plugin implements Typecho_Plugin_Interface
{
    /** 当前版本；与文件头 @version 保持一致 */
    const VERSION = '6.0.0';

    /** 更新检查用的固定接口与发布页常量（绝不接受用户输入的 URL） */
    const RELEASE_API  = 'https://api.github.com/repos/OuOumm/CommentToMail/releases/latest';
    const RELEASE_PAGE = 'https://github.com/OuOumm/CommentToMail/releases';

    /** @var array 配置默认值，同时作为「配置从未保存」时的回退值 */
    private static $defaults = array(
        'smtpHost'         => '',
        'smtpPort'         => '465',
        'smtpSecure'       => 'ssl',
        'smtpUser'         => '',
        'smtpPass'         => '',
        'fromMail'         => '',
        'fromName'         => '',
        'ownerMail'        => '',
        'notifyOwner'      => '1',
        'notifyCommenter'  => '1',
        'notifyPending'    => '1',
        'notifyReview'     => '1',
        'asyncEnabled'     => '1',
        'subjectTpl'      => '您在 {site} 的评论有了新回复',
        'subjectOwnerTpl'  => '[{action}] {title} · {site}',
        'subjectReviewTpl' => '[{action}] {title} · {site}',
        'checkUpdate'      => '1',
    );

    /**
     * 激活：挂载三个触发器。
     *
     * 与重构规格的唯一偏离：规格建议挂 Widget_Feedback->comment，但 1.1/1.2
     * 中该钩子是 filter（$comment = pluginHandle()->comment(...)），回调必须
     * 原样返回评论数组，且它在 insert 之前执行，coid / permalink 尚未生成。
     * 故按重构评审的方案 A 改挂 finishComment：评论已入库并 push，$comment 是
     * 带完整字段的 Widget 对象，coid 与永久链接（已含 #comment-{coid} 锚点）
     * 均可用，且不受 filter 返回值约束。该钩子也被旧版长期生产验证过。
     *
     * 审核相关（6.0.0 新增）：
     * - Widget_Comments_Edit->finishComment：后台「回复评论」提交后触发，
     *   让后台回复也能走同一套通知（否则只有前台评论会被通知）。
     * - Widget_Comments_Edit->mark：后台批量「通过 / 标记垃圾 / 待审核」时
     *   触发，用于发送审核结果通知。注意它在 UPDATE 之前执行，传入的
     *   $comment 里 status 仍是旧值，新状态只在 $status 参数里。
     *
     * 跨版本说明（1.1 / 1.2 / 1.3 通用）：
     * 这里只负责「注册」——`$handle->component = callable`，两个大版本的
     * 注册语义（Plugin::__set）一致。调用侧在 1.3 由魔术方法 __call 改成了
     * 显式 call()/filter()/trigger()，__call 仍以 @deprecated shim 形式保留，
     * 但那是框架内部行为，插件无需感知，也不需要改注册写法。
     */
    public static function activate()
    {
        Typecho_Plugin::factory('Widget_Feedback')->finishComment =
            array('CommentToMail_Plugin', 'send');

        Typecho_Plugin::factory('Widget_Comments_Edit')->finishComment =
            array('CommentToMail_Plugin', 'send');

        Typecho_Plugin::factory('Widget_Comments_Edit')->mark =
            array('CommentToMail_Plugin', 'mark');

        return _t('CommentToMail 已启用，请填写 SMTP 配置；未配置时插件将静默跳过发信。');
    }

    /**
     * 停用：留空。
     * Typecho_Plugin::deactivate() 会按 handles 差量自动移除本插件注册的全部
     * 钩子；本插件不建表、不注册 Action/Route/Panel，故停用后零钩子、零残留
     * 数据（仅 Typecho 自身保存的 plugin 配置）。
     */
    public static function deactivate()
    {
    }

    /** 个人配置：不需要 */
    public static function personalConfig(Typecho_Widget_Helper_Form $form)
    {
    }

    /**
     * 配置表单：16 个字段，全部不加 required 规则。
     * SMTP 是否可用在运行时判断；未配置时静默跳过，不阻断评论提交，也避免
     * Options::plugin() 在「配置从未保存」时抛 PluginException。
     */
    public static function config(Typecho_Widget_Helper_Form $form)
    {
        // 设置页顶部的版本更新检查（只读展示）；POST 保存时返回空串，不输出、不联网。
        echo self::updateNotice();

        $smtpHost = new Typecho_Widget_Helper_Form_Element_Text(
            'smtpHost', null, '', _t('SMTP 服务器'),
            _t('例如 smtp.example.com；留空则不发信'));
        $form->addInput($smtpHost);

        $smtpPort = new Typecho_Widget_Helper_Form_Element_Text(
            'smtpPort', null, '465', _t('SMTP 端口'),
            _t('ssl 通常 465，tls 通常 587，none 通常 25'));
        $form->addInput($smtpPort);

        $smtpSecure = new Typecho_Widget_Helper_Form_Element_Select(
            'smtpSecure',
            array('none' => 'none', 'ssl' => 'ssl', 'tls' => 'tls'),
            'ssl', _t('加密方式'));
        $form->addInput($smtpSecure);

        $smtpUser = new Typecho_Widget_Helper_Form_Element_Text(
            'smtpUser', null, '', _t('SMTP 用户名'),
            _t('留空则不启用 SMTPAuth'));
        $form->addInput($smtpUser);

        $smtpPass = new Typecho_Widget_Helper_Form_Element_Password(
            'smtpPass', null, '', _t('SMTP 密码'));
        $form->addInput($smtpPass);

        $fromMail = new Typecho_Widget_Helper_Form_Element_Text(
            'fromMail', null, '', _t('发件邮箱'),
            _t('必填；留空则不发信'));
        $form->addInput($fromMail);

        $fromName = new Typecho_Widget_Helper_Form_Element_Text(
            'fromName', null, '', _t('发件人名称'),
            _t('留空则使用博客标题'));
        $form->addInput($fromName);

        $ownerMail = new Typecho_Widget_Helper_Form_Element_Text(
            'ownerMail', null, '', _t('博主收件邮箱'),
            _t('留空则回退查 users 表 uid=1 的 mail'));
        $form->addInput($ownerMail);

        $notifyOwner = new Typecho_Widget_Helper_Form_Element_Radio(
            'notifyOwner', array('1' => _t('是'), '0' => _t('否')),
            '1', _t('通知博主有新评论'));
        $form->addInput($notifyOwner);

        $notifyCommenter = new Typecho_Widget_Helper_Form_Element_Radio(
            'notifyCommenter', array('1' => _t('是'), '0' => _t('否')),
            '1', _t('通知被回复者'));
        $form->addInput($notifyCommenter);

        $notifyPending = new Typecho_Widget_Helper_Form_Element_Radio(
            'notifyPending', array('1' => _t('是'), '0' => _t('否')),
            '1', _t('待审核评论通知博主'),
            _t('评论进入待审核队列时给博主发一封提醒；关闭则不发'));
        $form->addInput($notifyPending);

        $notifyReview = new Typecho_Widget_Helper_Form_Element_Radio(
            'notifyReview', array('1' => _t('是'), '0' => _t('否')),
            '1', _t('审核结果通知评论者'),
            _t('后台点「通过」或「标记垃圾」时给提交这条评论的人发一封结果通知；'
                . '博主自己操作后台，不再重复收信'));
        $form->addInput($notifyReview);

        $asyncEnabled = new Typecho_Widget_Helper_Form_Element_Radio(
            'asyncEnabled', array('1' => _t('是'), '0' => _t('否')),
            '1', _t('启用异步发送'),
            _t('FPM 下用 fastcgi_finish_request + register_shutdown_function；关闭则同步发送，便于排查'));
        $form->addInput($asyncEnabled);

        $subjectTpl = new Typecho_Widget_Helper_Form_Element_Text(
            'subjectTpl', null, '您在 {site} 的评论有了新回复', _t('回复通知主题模板'),
            _t('用于发给被回复者；支持 {site} {title} {author}'));
        $form->addInput($subjectTpl);

        $subjectOwnerTpl = new Typecho_Widget_Helper_Form_Element_Text(
            'subjectOwnerTpl', null, '[{action}] {title} · {site}', _t('博主通知主题模板'),
            _t('用于发给博主；支持 {action} {site} {title} {author}，{action} 为 新评论/待审核/审核通过/审核未通过'));
        $form->addInput($subjectOwnerTpl);

        $subjectReviewTpl = new Typecho_Widget_Helper_Form_Element_Text(
            'subjectReviewTpl', null, '[{action}] {title} · {site}', _t('审核结果主题模板'),
            _t('用于发给评论者；支持 {action} {site} {title} {author}，'
                . '{action} 为 已通过审核/未通过审核'));
        $form->addInput($subjectReviewTpl);

        $checkUpdate = new Typecho_Widget_Helper_Form_Element_Radio(
            'checkUpdate', array('1' => _t('是'), '0' => _t('否')),
            '1', _t('检查版本更新'),
            _t('开启后进入本设置页会向 GitHub 查询最新发布版本（只读展示、短超时）；关闭则不联网'));
        $form->addInput($checkUpdate);
    }

    /**
     * 评论完成回调（触发器，返回值被 Typecho 忽略）。
     * 前台评论走 Widget_Feedback->finishComment，后台「回复评论」走
     * Widget_Comments_Edit->finishComment，两者都会到达这里。
     *
     * - status = approved：新评论已公开 → 通知博主 + 通知被回复者；
     * - status = waiting：等待审核 → 只给博主发待审核提醒，暂不打扰被回复者。
     *
     * 审核结果（通过 / 未通过）不在这里发：那条路径走 mark() 钩子。
     *
     * 全程 try/catch(\Throwable)，任何异常只写 error_log，绝不向 Typecho
     * 抛错，绝不影响评论入库与页面响应。
     *
     * @param Typecho_Widget $comment insert + push 之后的评论 Widget 对象
     */
    public static function send($comment)
    {
        try {
            $cfg = self::cfg();
            if (!self::smtpReady($cfg)) {
                return;
            }

            $status = (string) self::field($comment, 'status');
            if ($status !== 'approved' && $status !== 'waiting') {
                return;
            }

            $ctx = self::context($cfg, $comment);

            if ($status === 'approved') {
                self::notifyNewComment($cfg, $ctx);
            } else {
                self::notifyPending($cfg, $ctx);
            }
        } catch (\Throwable $e) {
            self::logError(0, '', 'hook: ' . $e->getMessage());
        }
    }

    /**
     * 审核状态变更回调（触发器）。
     *
     * Typecho 1.2 / 1.3 的 Widget_Comments_Edit::mark() 顺序是：
     *   fetchRow → pluginHandle()->mark($comment, $this, $status) → UPDATE
     * 也就是说钩子触发时数据库里的 status 仍是旧值，新状态只存在于
     * $status 参数里；状态没变时框架自己也会提前 return，但为了不重复发信，
     * 这里再比对一次旧值。
     *
     * @param array          $comment 数据库原始行（数组，未 push）
     * @param Typecho_Widget $edit    已 push 该行的 Edit 实例，字段用 -> 取
     * @param string         $status  目标状态 approved / spam / waiting
     */
    public static function mark($comment, $edit, $status)
    {
        try {
            $cfg = self::cfg();
            if (!self::smtpReady($cfg)) {
                return;
            }

            $new = (string) $status;
            $old = is_array($comment)
                ? (isset($comment['status']) ? (string) $comment['status'] : '')
                : (string) self::field($comment, 'status');
            if ($new === '' || $new === $old) {
                return;
            }

            $ctx = self::context($cfg, $edit);

            if ($new === 'approved') {
                // 从待审核 → 通过：评论者收到结果通知，被回复者这时才第一次收到回复通知。
                self::notifyApproved($cfg, $ctx, $old === 'waiting');
            } elseif ($new === 'spam') {
                self::notifyRejected($cfg, $ctx);
            } elseif ($new === 'waiting') {
                // 从已通过 / 垃圾 退回待审核：重新提醒博主去审。
                self::notifyPending($cfg, $ctx);
            }
        } catch (\Throwable $e) {
            self::logError(0, '', 'mark: ' . $e->getMessage());
        }
    }

    /** 新评论已公开：博主 + 被回复者 */
    private static function notifyNewComment($cfg, $ctx)
    {
        $tasks = array(
            self::ownerTask(
                $cfg, $ctx, self::on($cfg['notifyOwner']),
                _t('新评论'),
                _t('您的博客收到了一条新评论'),
                '',
                _t('查看并回复')
            ),
            self::guestTask(
                $cfg, $ctx, self::on($cfg['notifyCommenter']),
                _t('您的评论有了新回复'),
                ''
            ),
        );
        self::dispatch($cfg, $tasks);
    }

    /** 待审核：只提醒博主去审 */
    private static function notifyPending($cfg, $ctx)
    {
        $admin = self::adminCommentsUrl();
        $tasks = array(
            self::ownerTask(
                $cfg, $ctx, self::on($cfg['notifyPending']),
                _t('待审核'),
                _t('有一条评论等待审核'),
                _t('该评论尚未公开显示，审核通过后才会出现在前台。'),
                _t('去后台审核'),
                $admin !== '' ? $admin : ''
            ),
        );
        self::dispatch($cfg, $tasks);
    }

    /**
     * 审核通过：结果通知评论者；若此前是待审核，被回复者这时才收到回复通知。
     *
     * 结果通知发给评论者而不是博主：博主刚在后台亲手点的「通过」，
     * 再给自己发一封结果信属于重复打扰；在等结果的只有评论者。
     */
    private static function notifyApproved($cfg, $ctx, $fromWaiting)
    {
        $tasks = array(
            self::commenterTask(
                $cfg, $ctx, self::on($cfg['notifyReview']),
                _t('已通过审核'),
                _t('您的评论已通过审核'),
                _t('评论已公开显示，其他读者现在可以看到它。'),
                _t('查看评论'),
                $ctx['commentLink']
            ),
        );
        if ($fromWaiting) {
            $tasks[] = self::guestTask(
                $cfg, $ctx, self::on($cfg['notifyCommenter']),
                _t('您的评论有了新回复'),
                ''
            );
        }
        self::dispatch($cfg, $tasks);
    }

    /** 审核未通过（标记为垃圾）：结果通知评论者 */
    private static function notifyRejected($cfg, $ctx)
    {
        $tasks = array(
            self::commenterTask(
                $cfg, $ctx, self::on($cfg['notifyReview']),
                _t('未通过审核'),
                _t('您的评论未通过审核'),
                _t('这条评论不会在前台显示。如有疑问，可通过站点联系方式与博主沟通。'),
                _t('返回文章'),
                $ctx['postLink']
            ),
        );
        self::dispatch($cfg, $tasks);
    }

    /**
     * 构建博主任务。$enabled 由调用方按场景开关传入（notifyOwner /
     * notifyPending / notifyReview），这样三种博主邮件可以分别关闭。
     * 博主自己发的评论一律不通知自己（邮箱与 authorId 双重判断）。
     */
    private static function ownerTask($cfg, $ctx, $enabled, $action, $lead, $note, $buttonText, $link = '')
    {
        if (!$enabled
            || $ctx['ownerMail'] === ''
            || !self::validMail($ctx['ownerMail'])
            || $ctx['isOwnerByMail']
            || $ctx['isOwnerById']) {
            return null;
        }

        $vars    = self::bodyVars($ctx, $lead, $note, $buttonText, $link !== '' ? $link : $ctx['commentLink']);
        $subject = self::actionSubject($cfg['subjectOwnerTpl'], $ctx, $action);

        return self::task($ctx['ownerMail'], _t('博主'), $subject, $vars, true, $ctx['coid'], $ctx['smtp']);
    }

    /**
     * 构建被回复者任务。父评论邮箱必须有效、且不等于当前评论者与博主，
     * 避免自己回复自己、以及和博主通知重复。
     */
    private static function guestTask($cfg, $ctx, $enabled, $lead, $note)
    {
        if (!$enabled || $ctx['parent'] <= 0) {
            return null;
        }

        $p = self::parentInfo($ctx['parent']);
        if ($p === null || $p['mail'] === '' || !self::validMail($p['mail'])) {
            return null;
        }
        if (self::sameMail($p['mail'], $ctx['mail'])) {
            return null;
        }
        if ($ctx['ownerMail'] !== '' && self::sameMail($p['mail'], $ctx['ownerMail'])) {
            return null;
        }

        $vars    = self::bodyVars($ctx, $lead, $note, _t('查看并回复'), $ctx['commentLink']);
        $subject = self::subject($cfg['subjectTpl'], $ctx['site'], $ctx['title'], $ctx['author']);

        return self::task($p['mail'], $p['name'], $subject, $vars, false, $ctx['coid'], $ctx['smtp']);
    }

    /**
     * 构建评论者任务：审核结果通知提交这条评论的人。
     *
     * 跳过的情形：开关关闭、评论者没留邮箱或邮箱非法、评论者就是博主
     * 本人（他自己在后台点的通过，不需要再收一封信）。
     */
    private static function commenterTask($cfg, $ctx, $enabled, $action, $lead, $note, $buttonText, $link)
    {
        if (!$enabled
            || $ctx['mail'] === ''
            || !self::validMail($ctx['mail'])
            || $ctx['isOwnerByMail']
            || $ctx['isOwnerById']) {
            return null;
        }

        $vars    = self::bodyVars($ctx, $lead, $note, $buttonText, $link, $action);
        $subject = self::actionSubject($cfg['subjectReviewTpl'], $ctx, $action);

        return self::task($ctx['mail'], $ctx['author'], $subject, $vars, false, $ctx['coid'], $ctx['smtp']);
    }

    /** 发送策略：异步时先释放客户端连接，再逐封发送；否则同步逐封发送 */
    private static function dispatch($cfg, $tasks)
    {
        $tasks = array_values(array_filter($tasks));
        if (empty($tasks)) {
            return;
        }

        if (self::on($cfg['asyncEnabled']) && function_exists('fastcgi_finish_request')) {
            register_shutdown_function(function () use ($tasks) {
                if (function_exists('fastcgi_finish_request')) {
                    @fastcgi_finish_request();
                }
                foreach ($tasks as $t) {
                    self::sendOne($t);
                }
            });
        } else {
            foreach ($tasks as $t) {
                self::sendOne($t);
            }
        }
    }

    /**
     * 发送单封邮件。独立 new PHPMailer、失败不影响后续任务。
     * 捕获 PHPMailer\PHPMailer\Exception 与 \Throwable，只写 error_log。
     *
     * @param array $task toMail/toName/subject/htmlBody/coid/smtp
     */
    public static function sendOne($task)
    {
        $mailer = null;
        $coid   = isset($task['coid']) ? (int) $task['coid'] : 0;
        $toMail = isset($task['toMail']) ? (string) $task['toMail'] : '';
        try {
            $s = $task['smtp'];

            $mailer            = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mailer->CharSet   = 'UTF-8';
            $mailer->isSMTP();
            $mailer->Host      = $s['host'];
            $mailer->Port      = (int) $s['port'];
            $mailer->Timeout   = 15;

            $user             = (string) $s['user'];
            $mailer->SMTPAuth = ($user !== '');
            if ($mailer->SMTPAuth) {
                $mailer->Username = $user;
                $mailer->Password = (string) $s['pass'];
            }

            if ($s['secure'] === 'ssl') {
                $mailer->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
            } elseif ($s['secure'] === 'tls') {
                $mailer->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            }
            // none：保持默认 ''，不设置 SMTPSecure。
            // 不关闭 TLS 证书校验（不设置 verify_peer=false 的 SMTPOptions）。

            $mailer->setFrom($s['fromMail'], self::cleanHeader($s['fromName']));
            $mailer->addAddress($toMail, self::cleanHeader($task['toName']));
            $mailer->isHTML(true);
            $mailer->Subject = $task['subject'];
            $mailer->Body    = $task['htmlBody'];
            $mailer->AltBody = self::plainText($task['htmlBody']);

            $mailer->send();
        } catch (\PHPMailer\PHPMailer\Exception $e) {
            self::logError($coid, $toMail, self::failInfo($mailer, $e));
        } catch (\Throwable $e) {
            self::logError($coid, $toMail, self::failInfo($mailer, $e));
        } finally {
            if ($mailer !== null) {
                try {
                    $mailer->clearAddresses();
                } catch (\Throwable $ignored) {
                }
            }
        }
    }

    /**
     * 供其它插件复用的发信入口。
     *
     * sendOne() 要求调用方自带完整的 smtp 数组，而 SMTP 配置只在本插件内部
     * 解析；外部插件无法安全取得，复制一份读取逻辑又会与这里产生配置漂移。
     * 因此开放这个方法：调用方只提供收件人与正文，SMTP 由本插件自己的
     * cfg()/smtpOf() 决定，发送策略（异步 / 同步）沿用 dispatch()。
     *
     * 用法：
     *
     *     CommentToMail_Plugin::pushMail(array(
     *         'toMail'   => 'owner@example.com',   // 留空则发给博主
     *         'toName'   => '博主',
     *         'subject'  => '收到新的友链申请',
     *         'htmlBody' => '<p>...</p>',
     *         'coid'     => 0,                     // 仅用于错误日志定位
     *     ));
     *
     * 返回 bool：true 表示已交给发送流程；false 表示 SMTP 未配置、收件人
     * 非法或已跳过。发信本身的失败只写 error_log，不抛异常，不影响调用方。
     *
     * @param array $mail toMail/toName/subject/htmlBody/coid
     * @return bool
     */
    public static function pushMail($mail)
    {
        try {
            if (!is_array($mail)) {
                return false;
            }

            $cfg = self::cfg();
            if (!self::smtpReady($cfg)) {
                return false;
            }

            $toMail = trim((string) (isset($mail['toMail']) ? $mail['toMail'] : ''));
            if ($toMail === '') {
                $toMail = trim((string) $cfg['ownerMail']);
            }
            if ($toMail === '') {
                $toMail = self::ownerMailFromDb();
            }
            if ($toMail === '' || !self::validMail($toMail)) {
                return false;
            }

            $subject  = self::cleanHeader(isset($mail['subject']) ? $mail['subject'] : '');
            $htmlBody = (string) (isset($mail['htmlBody']) ? $mail['htmlBody'] : '');
            if ($subject === '' || $htmlBody === '') {
                return false;
            }

            $task = array(
                'toMail'   => $toMail,
                'toName'   => self::cleanHeader(isset($mail['toName']) ? $mail['toName'] : ''),
                'subject'  => $subject,
                'htmlBody' => $htmlBody,
                'coid'     => isset($mail['coid']) ? (int) $mail['coid'] : 0,
                'smtp'     => self::smtpOf($cfg),
            );

            self::dispatch($cfg, array($task));
            return true;
        } catch (\Throwable $e) {
            self::logError(0, '', '[pushMail] ' . $e->getMessage());
            return false;
        }
    }

    /** 构造一条自包含任务 */
    private static function task($toMail, $toName, $subject, $vars, $isOwner, $coid, $smtp)
    {
        return array(
            'toMail'   => $toMail,
            'toName'   => self::cleanHeader($toName),
            'subject'  => $subject,
            'htmlBody' => self::body($vars, $isOwner),
            'coid'     => $coid,
            'smtp'     => $smtp,
        );
    }

    /**
     * 汇总模板变量；$link 为空时回退评论永久链接。
     * $role 是评论者名牌下的那行小字（发表了评论 / 回复了您的评论 /
     * 已通过审核 / 未通过审核），留空时由 body() 按收件人类型给默认值。
     */
    private static function bodyVars($ctx, $lead, $note, $buttonText, $link, $role = '')
    {
        return array(
            'site'        => $ctx['site'],
            'title'       => $ctx['title'],
            'postLink'    => $ctx['postLink'],
            'author'      => $ctx['author'],
            'text'        => $ctx['text'],
            'commentLink' => ($link !== '' ? $link : $ctx['commentLink']),
            'lead'        => $lead,
            'note'        => $note,
            'buttonText'  => $buttonText,
            'role'        => $role,
        );
    }

    /**
     * 邮件正文：读取 templates/{owner,guest}.html 并替换占位符。
     *
     * 模板是磁盘上的纯静态 HTML，用户可直接编辑（插件不提供在线编辑器）。
     * 文件缺失 / 不可读 / 内容为空时回退到内置模板，绝不因模板问题丢通知。
     * 所有动态值先 esc() 再替换，模板本身视为可信 HTML。
     *
     * 用 strtr() 而不是 str_replace()：strtr 单趟替换，替换进去的值不会再被
     * 后续占位符扫描命中（评论里出现 "{footer}" 这类文本不会被替换掉）。
     */
    private static function body($v, $isOwner)
    {
        $note = trim((string) $v['note']);
        $noteHtml = $note === ''
            ? ''
            : '<div style="font-size:13px;line-height:1.6;color:#8a9199;padding-top:6px;">'
                . self::esc($note) . '</div>';

        $role = trim((string) (isset($v['role']) ? $v['role'] : ''));
        if ($role === '') {
            $role = $isOwner ? _t('发表了评论') : _t('回复了您的评论');
        }

        $map = array(
            '{site}'        => self::esc($v['site']),
            '{title}'       => self::esc($v['title']),
            '{postLink}'    => self::esc($v['postLink']),
            '{author}'      => self::esc($v['author']),
            '{text}'        => nl2br(self::esc($v['text'])),
            '{commentLink}' => self::esc($v['commentLink']),
            '{lead}'        => self::esc($v['lead']),
            '{note}'        => $noteHtml,
            '{buttonText}'  => self::esc($v['buttonText']),
            '{role}'        => self::esc($role),
            '{footer}'      => self::esc(self::footerText($v['site'])),
        );

        $tpl = self::template($isOwner ? 'owner' : 'guest');
        return strtr($tpl, $map);
    }

    /**
     * 页脚文案：站点名取自 Helper::options()->title。
     * 站点名为空时退化为「本站」，避免出现「由 自动发送」。
     */
    private static function footerText($site)
    {
        $site = trim((string) $site);
        if ($site === '') {
            return '本邮件由本站自动发送，请勿直接回复。';
        }
        return '本邮件由 ' . $site . ' 自动发送，请勿直接回复。';
    }

    /**
     * 读取模板文件。固定白名单 owner|guest，文件名不来自任何用户输入，
     * 不存在路径穿越可能。按请求缓存，避免同一请求多条任务重复读盘。
     */
    private static function template($name)
    {
        static $cache = array();
        $name = ($name === 'guest') ? 'guest' : 'owner';
        if (isset($cache[$name])) {
            return $cache[$name];
        }

        $html = '';
        $file = __DIR__ . '/templates/' . $name . '.html';
        if (is_readable($file)) {
            $raw = @file_get_contents($file);
            if (is_string($raw) && trim($raw) !== '') {
                $html = $raw;
            }
        }
        if ($html === '') {
            $html = self::fallbackTemplate($name);
        }

        $cache[$name] = $html;
        return $html;
    }

    /** 模板文件缺失时的内置兜底，占位符与随附模板一致。 */
    private static function fallbackTemplate($name)
    {
        return '<div style="max-width:600px;margin:0 auto;padding:16px;'
            . 'font:14px/1.7 -apple-system,BlinkMacSystemFont,Segoe UI,Helvetica,Arial,sans-serif;color:#333">'
            . '<div style="font-size:12px;letter-spacing:1px;color:#999">{site}</div>'
            . '<h2 style="font-size:17px;margin:6px 0">{lead}</h2>'
            . '{note}'
            . '<p style="margin:12px 0 0">文章：<a href="{postLink}">{title}</a></p>'
            . '<p>评论者：<strong>{author}</strong>'
            . '<span style="color:#999;font-size:12px"> · {role}</span></p>'
            . '<blockquote style="margin:12px 0;padding:10px 14px;'
            . 'border-left:3px solid #ddd;background:#f7f7f7">{text}</blockquote>'
            . '<p><a href="{commentLink}">{buttonText}</a></p>'
            . '<hr style="border:0;border-top:1px solid #eee;margin:18px 0 8px">'
            . '<p style="color:#999;font-size:12px">{footer}</p>'
            . '</div>';
    }

    /**
     * 回复通知主题：支持 {site} {title} {author}。
     * 替换值与最终主题都过 cleanHeader，防止邮件头注入。
     */
    private static function subject($tpl, $site, $title, $author)
    {
        return self::cleanHeader(strtr((string) $tpl, array(
            '{site}'   => self::cleanHeader($site),
            '{title}'  => self::cleanHeader($title),
            '{author}' => self::cleanHeader($author),
        )));
    }

    /**
     * 带 {action} 的主题模板渲染，博主通知与审核结果通知共用。
     * 支持 {action} {site} {title} {author}；{action} 区分场景
     * （新评论 / 待审核 / 已通过审核 / 未通过审核）。
     */
    private static function actionSubject($tpl, $ctx, $action)
    {
        return self::cleanHeader(strtr((string) $tpl, array(
            '{action}' => self::cleanHeader($action),
            '{site}'   => self::cleanHeader($ctx['site']),
            '{title}'  => self::cleanHeader($ctx['title']),
            '{author}' => self::cleanHeader($ctx['author']),
        )));
    }

    /**
     * 插件设置页顶部的版本更新检查（只读信息块）。
     *
     * - 只在后台 GET 设置页运行：保存设置（POST）、前台评论、异步发信均不触发。
     * - 固定请求 GitHub releases/latest，短超时，开启 TLS 证书校验（旧版把
     *   CURLOPT_SSL_VERIFYPEER 关掉了，这里不关）。
     * - 任何失败只显示一行友好提示 + 发布页链接，绝不抛异常、绝不阻断表单。
     * - 6.0.0 是重构后的当前版本线，GitHub 上更高的 v5.x 标签属于上一代代码，
     *   因此只做信息展示，不用 version_compare 下「请更新」的结论。
     * - 不新增 Action / Route / Panel，不需要 API key，不写数据库、不写文件。
     */
    private static function updateNotice()
    {
        static $rendered = false;
        if ($rendered) {
            return '';
        }
        $rendered = true;

        $cfg = self::cfg();
        if (!self::on($cfg['checkUpdate'])) {
            return '';
        }
        $method = isset($_SERVER['REQUEST_METHOD'])
            ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'CLI';
        if (PHP_SAPI === 'cli' || $method !== 'GET') {
            return '';
        }

        $html = '<div style="margin:10px 0;padding:10px 12px;background:#f0f8ff;'
            . 'border-left:4px solid #12addb;border-radius:3px;font-size:13px;line-height:1.7">'
            . '<strong>CommentToMail 版本检查</strong><br>'
            . '当前版本：<code>' . self::esc(self::VERSION) . '</code><br>';

        $release = self::fetchLatestRelease();
        if ($release === null) {
            $html .= '暂时无法获取发布信息（网络超时或 cURL 不可用）。'
                . '<a href="' . self::esc(self::RELEASE_PAGE)
                . '" target="_blank" rel="noopener">前往发布页查看</a>';
        } else {
            $html .= 'GitHub 最新发布：<code>' . self::esc($release['tag']) . '</code>'
                . ($release['date'] !== '' ? '（' . self::esc($release['date']) . '）' : '')
                . '　<a href="' . self::esc($release['url'])
                . '" target="_blank" rel="noopener">查看该版本</a>';
        }
        $html .= '<br><span style="color:#888">6.0.0 为重构后的当前版本线；'
            . 'GitHub 上更高的 v5.x 标签属于上一代代码，是否升级请以发布页说明为准。</span>'
            . '</div>';
        return $html;
    }

    /**
     * 取 GitHub 最新 release。返回 array(tag, date, url) 或 null。
     * 固定 URL、连接 3 秒 / 总 5 秒超时、开启 TLS 校验、不跟随重定向。
     * 优先 cURL，不可用时回退 file_get_contents；任何异常都吞掉返回 null。
     */
    private static function fetchLatestRelease()
    {
        $raw = null;
        try {
            if (function_exists('curl_init')) {
                $ch = curl_init();
                if ($ch !== false) {
                    curl_setopt($ch, CURLOPT_URL, self::RELEASE_API);
                    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
                    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
                    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
                    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
                    curl_setopt($ch, CURLOPT_USERAGENT, 'CommentToMail/' . self::VERSION);
                    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
                        'Accept: application/vnd.github+json',
                    ));
                    $body = curl_exec($ch);
                    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    if ($body !== false && $code >= 200 && $code < 300) {
                        $raw = (string) $body;
                    }
                }
            } elseif (ini_get('allow_url_fopen')) {
                // 回退路径同样开启 TLS 校验（PHP 5.6+ 的 https 流默认开启，这里显式写清）。
                $ctx = stream_context_create(array(
                    'http' => array(
                        'timeout' => 5,
                        'header'  => "User-Agent: CommentToMail/" . self::VERSION . "\r\n"
                            . "Accept: application/vnd.github+json\r\n",
                    ),
                    'ssl' => array(
                        'verify_peer'       => true,
                        'verify_peer_name'  => true,
                        'allow_self_signed' => false,
                    ),
                ));
                $body = @file_get_contents(self::RELEASE_API, false, $ctx);
                if ($body !== false) {
                    $raw = (string) $body;
                }
            }
        } catch (\Throwable $e) {
            return null;
        }

        if ($raw === null || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }

        // 远端字段一律按标量清洗：is_scalar 挡住异常 JSON 里的数组/对象，
        // text() 去标签 / 去 CRLF / 限长，输出时再由 updateNotice() 统一 esc()。
        $tag = (isset($data['tag_name']) && is_scalar($data['tag_name']))
            ? self::text($data['tag_name'], 40) : '';
        if ($tag === '') {
            $tag = '未知';
        }
        $published = (isset($data['published_at']) && is_scalar($data['published_at']))
            ? (string) $data['published_at'] : '';
        $date = preg_match('/^\d{4}-\d{2}-\d{2}/', $published)
            ? substr($published, 0, 10) : '';
        // 只信任 GitHub 站内链接，否则回退到固定发布页常量。
        $url = (isset($data['html_url']) && is_scalar($data['html_url']))
            ? self::text($data['html_url'], 200) : self::RELEASE_PAGE;
        if (strpos($url, 'https://github.com/') !== 0) {
            $url = self::RELEASE_PAGE;
        }
        return array('tag' => $tag, 'date' => $date, 'url' => $url);
    }

    /** 单行纯文本清洗：去标签、去 CRLF、限长，供后台展示与 HTML 转义前使用 */
    private static function text($v, $max = 60)
    {
        return substr(self::cleanHeader($v), 0, (int) $max);
    }

    /** 读取插件配置；配置从未保存时 Options::plugin() 抛异常，回退整套默认值 */
    private static function cfg()
    {
        try {
            $config = Helper::options()->plugin('CommentToMail');
        } catch (\Throwable $e) {
            return self::$defaults;
        }

        // smtpHost/smtpPort/fromMail 这三个字段决定「是否发信」。用户显式清空
        // 其中任意一个时必须保持为空，绝不回退默认值（默认端口 465 会绕过
        // 「未配置则静默跳过」判定）。其它字段的空值回退默认更友好（如主题模板）。
        $required = array('smtpHost', 'smtpPort', 'fromMail');
        $out = array();
        foreach (self::$defaults as $key => $def) {
            // Typecho_Config::__get 在 1.1 / 1.2 / 1.3 缺失键均返回 null
            $v = $config->{$key};
            if ($v === null) {
                $out[$key] = $def;                                   // 键缺失：用默认
            } elseif ($v === '' && in_array($key, $required, true)) {
                $out[$key] = '';                                     // 必填字段显式清空：保持空
            } elseif ($v === '') {
                $out[$key] = $def;                                   // 其它字段空值：回退默认
            } else {
                $out[$key] = $v;
            }
        }
        return $out;
    }

    /** SMTP 三个必填项都非空才发信，否则静默跳过（不影响评论入库） */
    private static function smtpReady($cfg)
    {
        return trim((string) $cfg['smtpHost']) !== ''
            && trim((string) $cfg['smtpPort']) !== ''
            && trim((string) $cfg['fromMail']) !== '';
    }

    /**
     * 汇总一封评论的公共上下文：字段、链接、站点名、博主邮箱、SMTP 设置。
     * $comment 可以是 Widget 对象（前台 / 后台 finishComment、mark 的 $edit），
     * 也可以是数组（mark 的 $comment），field() 两者都能取。
     */
    private static function context($cfg, $comment)
    {
        try {
            $site = (string) Helper::options()->title;
        } catch (\Throwable $e) {
            $site = '';
        }

        $ownerMail = trim((string) $cfg['ownerMail']);
        if ($ownerMail === '') {
            $ownerMail = self::ownerMailFromDb();
        }
        if ($ownerMail !== '' && !self::validMail($ownerMail)) {
            $ownerMail = '';
        }

        $mail     = trim(self::field($comment, 'mail'));
        $authorId = (int) self::field($comment, 'authorId');
        $ownerId  = (int) self::field($comment, 'ownerId');

        // permalink 已含 #comment-{coid} 锚点（评论分页也已处理）。
        $permalink = self::field($comment, 'permalink');
        $postLink  = preg_replace('/#.*$/', '', $permalink);

        return array(
            'coid'          => (int) self::field($comment, 'coid'),
            'mail'          => $mail,
            'author'        => self::field($comment, 'author'),
            // 取 text 原始文本而不是 content（content 会经过 markdown/autoP + stripTags）
            'text'          => self::field($comment, 'text'),
            'parent'        => (int) self::field($comment, 'parent'),
            // title 在 1.1 / 1.2 / 1.3 已被 Contents::filter htmlspecialchars 过，
            // 先解码回纯文本，随后统一 esc()，避免双重实体（&amp;amp;）。
            'title'         => html_entity_decode(self::field($comment, 'title'), ENT_QUOTES, 'UTF-8'),
            'permalink'     => $permalink,
            'postLink'      => $postLink,
            'commentLink'   => $permalink !== '' ? $permalink : $postLink,
            'site'          => $site,
            'ownerMail'     => $ownerMail,
            'isOwnerByMail' => ($mail !== '' && $ownerMail !== '' && self::sameMail($mail, $ownerMail)),
            'isOwnerById'   => ($authorId > 0 && $ownerId > 0 && $authorId == $ownerId),
            'smtp'          => self::smtpOf($cfg),
        );
    }

    /**
     * 组装 sendOne() 需要的 SMTP 参数。
     *
     * 抽成独立方法是因为 context() 与 pushMail() 都要用：跨插件调用时没有
     * 评论上下文，但仍需要同一套 smtp 数组，复制一份必然产生配置漂移。
     */
    private static function smtpOf($cfg)
    {
        try {
            $fromName = trim((string) $cfg['fromName']);
            if ($fromName === '') {
                $fromName = (string) Helper::options()->title;
            }
        } catch (\Throwable $e) {
            $fromName = trim((string) $cfg['fromName']);
        }

        return array(
            'host'     => trim((string) $cfg['smtpHost']),
            'port'     => trim((string) $cfg['smtpPort']),
            'secure'   => (string) $cfg['smtpSecure'],
            'user'     => (string) $cfg['smtpUser'],
            'pass'     => (string) $cfg['smtpPass'],
            'fromMail' => trim((string) $cfg['fromMail']),
            'fromName' => $fromName,
        );
    }

    /** 博主邮箱回退：users 表 uid=1 的 mail（参数绑定） */
    private static function ownerMailFromDb()
    {
        try {
            $db  = Typecho_Db::get();
            $row = $db->fetchRow(
                $db->select('mail')->from('table.users')
                    ->where('uid = ?', 1)->limit(1));
            return ($row && isset($row['mail'])) ? trim((string) $row['mail']) : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** 父评论的 mail / author（参数绑定） */
    private static function parentInfo($parentId)
    {
        try {
            $db  = Typecho_Db::get();
            $row = $db->fetchRow(
                $db->select('mail', 'author')->from('table.comments')
                    ->where('coid = ?', (int) $parentId)->limit(1));
            if (!$row) {
                return null;
            }
            return array(
                'mail' => isset($row['mail']) ? trim((string) $row['mail']) : '',
                'name' => isset($row['author']) ? (string) $row['author'] : '',
            );
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** 后台评论管理页地址；取不到就返回空串，让调用方回退评论永久链接 */
    private static function adminCommentsUrl()
    {
        try {
            $o     = Helper::options();
            $site  = (string) $o->siteUrl;
            $admin = (string) $o->adminUrl;
        } catch (\Throwable $e) {
            return '';
        }
        if ($admin === '') {
            // 1.1 / 1.2 / 1.3 都缺 adminUrl 时按默认路径补
            $admin = '/admin/';
        }

        // Typecho 1.1 / 1.2 的 adminUrl 是相对路径（如 /admin/），
        // 1.3 起改存完整 URL（如 https://example.com/admin/）。两种都要能拼对。
        if (preg_match('#^https?://#i', $admin)) {
            return rtrim($admin, '/') . '/manage-comments.php';
        }

        if ($site === '') {
            return '';
        }

        return rtrim($site, '/') . '/' . ltrim($admin, '/') . 'manage-comments.php';
    }

    /**
     * 安全读取字段：支持 Widget 对象（->）与数组（[]）。
     * ___permalink / ___title 等魔术属性内部会查库，单个失败只返回空串，
     * 不让一条评论的整体通知被牵连（绝不向外抛错）。
     */
    private static function field($obj, $name, $default = '')
    {
        try {
            if (is_array($obj)) {
                $v = isset($obj[$name]) ? $obj[$name] : null;
            } elseif (is_object($obj)) {
                $v = $obj->{$name};
            } else {
                return $default;
            }
            return (null === $v || is_array($v) || is_object($v)) ? $default : (string) $v;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    /** 从内置 HTML 生成可读的纯文本备用正文 */
    private static function plainText($html)
    {
        $s = preg_replace('/<br\s*\/?>/i', "\n", $html);
        $s = preg_replace('/<\/(p|h[1-6]|blockquote|div)>/i', "\n", $s);
        $s = preg_replace('/<[^>]+>/', '', $s);
        return trim(html_entity_decode($s, ENT_QUOTES, 'UTF-8'));
    }

    /** 头注入过滤：去标签、去 CRLF、trim */
    private static function cleanHeader($v)
    {
        return trim(preg_replace('/[\r\n]+/', ' ', strip_tags((string) $v)));
    }

    /** HTML 转义 */
    private static function esc($v)
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    private static function validMail($v)
    {
        return (bool) filter_var(trim((string) $v), FILTER_VALIDATE_EMAIL);
    }

    private static function sameMail($a, $b)
    {
        return strcasecmp(trim((string) $a), trim((string) $b)) === 0;
    }

    private static function on($v)
    {
        return !in_array(
            strtolower((string) $v),
            array('', '0', 'no', 'off', 'false', 'null'),
            true
        );
    }

    /** PHPMailer ErrorInfo 优先，否则用异常消息 */
    private static function failInfo($mailer, $e)
    {
        if ($mailer instanceof \PHPMailer\PHPMailer\PHPMailer
            && (string) $mailer->ErrorInfo !== '') {
            return (string) $mailer->ErrorInfo;
        }
        return $e->getMessage();
    }

    /** 失败日志：时间、coid、收件邮箱、ErrorInfo */
    private static function logError($coid, $toMail, $info)
    {
        $info = str_replace(array("\r", "\n"), ' ', (string) $info);
        error_log(sprintf(
            '[CommentToMail] %s | coid=%d | to=%s | %s',
            date('Y-m-d H:i:s'),
            (int) $coid,
            $toMail,
            $info
        ));
    }
}
