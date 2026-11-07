<?php

/**
 * CommentToMail Plugin
 * 网页监控发送提醒邮件到博主或访客的邮箱
 * 二开：https://blog.warhut.cn/dmbj/1136.html
 *
 * @copyright  Copyright (c) 2020 Byends (https://blog.uniartisan.com)
 * @license    GNU General Public License 3.0
 * @version    5.0.1
 */

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/lib/PHPMailer.php';
require_once __DIR__ . '/lib/SMTP.php';
require_once __DIR__ . '/lib/Exception.php';

class CommentToMail_Action extends Typecho_Widget implements Widget_Interface_Do
{
    /** @var  数据操作对象 */
    private $_db;
    private $_prefix;

    /** @var  插件根目录 */
    private $_dir;

    /** @var  插件配置信息 */
    private $_cfg;

    /** @var  系统配置信息 */
    private $_options;

    /** @var 当前登录用户 */
    private $_user;

    /** @var  邮件内容信息 */
    private $_email;

    /**
     * 校验 key 是否合法
     *
     * [SEC-FIX-1] 原先用宽松比较 `$key != $this->_cfg->key`：
     *  - 类型混淆（数组/布尔值传入时 `!=` 行为不可预期）
     *  - 逐字节比较，存在计时侧信道
     * 修复：强制字符串 + hash_equals 恒定时比较，并拒绝空 key 配置。
     *
     * @param mixed $key
     * @return bool
     */
    private function checkKey($key)
    {
        $expect = (string) $this->_cfg->key;

        if ('' === $expect || !is_string($key)) {
            return false;
        }

        return hash_equals($expect, $key);
    }

    /**
     * 处理邮件队列（后台 / 计划任务入口，需 key）
     *
     * @param string $key
     * @return void
     */
    public function deliverMail($key)
    {
        $this->init();

        if (!$this->checkKey($key)) {
            $this->response->throwJson(array(
                'result' => 0,
                'msg' => 'No permission'
            ));
        }

        $this->processMailQueue();
    }

    /**
     * 无需 key 的队列入口（/commentToMailProcessQueue/）
     *
     * 该方法在 Plugin::activate() 注册了路由，但历史版本里从未实现，
     * 后台「开启不验证 key」选项实际从未生效。此处补齐：
     *  - 只有在后台显式勾选 nonAuth 时才允许匿名触发
     *  - 未勾选时退化为「带 key 校验」，与 deliverMail 一致
     *
     * @return void
     */
    public function processQueue()
    {
        $this->init();

        $nonAuth = is_array($this->_cfg->verify) && in_array('nonAuth', $this->_cfg->verify);

        if (!$nonAuth && !$this->checkKey($this->request->get('key'))) {
            $this->response->throwJson(array(
                'result' => 0,
                'msg' => 'No permission'
            ));
        }

        $this->processMailQueue();
    }

    /**
     * 队列发送主体
     *
     * @return void
     */
    private function processMailQueue()
    {
        try {
            $mailQueue = $this->_db->fetchAll($this->_db->select('id', 'content')->from($this->_prefix . 'mail')
                ->where('sent = ?', 0));

            $success_id = array();
            $fail_id = array();

            foreach ($mailQueue as &$mail) {
                $mailInfo = null;
                $is_success = false;

                try {
                    // 解码邮件信息
                    $mailContent = base64_decode($mail['content'], true);
                    if ($mailContent === false) {
                        array_push($fail_id, $mail['id']);
                        continue;
                    }

                    // [SEC-FIX-2] 队列内容用 unserialize 还原，历史版本没有限制可实例化类，
                    // 一旦队列数据被污染（例如 SQL 注入 / 后台写库）即可构造 POP 链。
                    // 修复：只允许 stdClass（本插件写入队列时就是 (object) 数组）。
                    $mailInfo = unserialize($mailContent, array('allowed_classes' => array('stdClass')));
                    if (!is_object($mailInfo)) {
                        array_push($fail_id, $mail['id']);
                        continue;
                    }

                    // 验证邮件信息完整性
                    if (!isset($mailInfo->cid, $mailInfo->coid, $mailInfo->created, $mailInfo->author, $mailInfo->mail)) {
                        array_push($fail_id, $mail['id']);
                        continue;
                    }

                    // 发送邮件
                    if ($this->processMail($mailInfo)) {
                        $this->_db->query($this->_db->update($this->_prefix . 'mail')
                            ->rows(array('sent' => 1))
                            ->where('id = ?', $mail['id']));
                        $is_success = true;
                    }
                } catch (Exception $e) {
                    $is_success = false;
                }

                /** 记录结果 */
                if ($is_success) {
                    array_push($success_id, $mail['id']);
                } else {
                    array_push($fail_id, $mail['id']);
                }

                /** 排队反垃圾 */
                if (in_array('force_wait', $this->_cfg->other)) {
                    $waitingTime = (int)$this->_cfg->force_waiting_time;
                    if ($waitingTime > 0) {
                        sleep($waitingTime);
                    }
                }
            }

            // 返回结果
            $this->response->throwJson(array(
                'result' => true,
                'amount' => count($mailQueue),
                'success' => array(
                    'amount' => count($success_id),
                    'id' => $success_id
                ),
                'fail' => array(
                    'amount' => count($fail_id),
                    'id' => $fail_id
                )
            ));
        } catch (Typecho_Db_Exception $e) {
            $this->response->throwJson(array(
                'result' => 0,
                'msg' => 'Database error: ' . $e->getMessage()
            ));
        } catch (Exception $e) {
            $this->response->throwJson(array(
                'result' => 0,
                'msg' => 'Error: ' . $e->getMessage()
            ));
        }
    }

    public function processMail($mailInfo)
    {
        $this->_email = $mailInfo;
        $success = false;

        // 初始化邮件配置
        $this->_email->from = $this->_cfg->user;
        $this->_email->fromName = $this->_cfg->fromName ? $this->_cfg->fromName : $this->_email->siteTitle;
        $this->_email->titleForOwner = $this->_cfg->titleForOwner;
        $this->_email->titleForGuest = $this->_cfg->titleForGuest;

        // 验证博主是否接收自己的邮件
        $isSelfComment = ($this->_email->ownerId == $this->_email->authorId);

        // 向博主发信（新评论）
        if (0 == $this->_email->parent) {
            if (
                in_array($this->_email->status, $this->_cfg->status) && in_array('to_owner', $this->_cfg->other)
                && !$isSelfComment
            ) {
                // 获取博主邮箱
                if (empty($this->_cfg->mail)) {
                    $user = Typecho_Widget::widget('Widget_Users_Author@temp' . $this->_email->cid, array('uid' => $this->_email->ownerId))->to($user);
                    $this->_email->to = $user->mail;
                } else {
                    $this->_email->to = $this->_cfg->mail;
                }

                if (!empty($this->_email->to)) {
                    $this->authorMail()->sendMail();
                    $success = true;
                }
            }
        }

        // 向访客发信（回复评论）
        if (0 != $this->_email->parent) {
            if (
                'approved' == $this->_email->status
                && in_array('to_guest', $this->_cfg->other)
            ) {
                // 获取被回复者信息
                $original = $this->_db->fetchRow($this->_db->select('author', 'mail', 'text')
                    ->from('table.comments')
                    ->where('coid = ?', $this->_email->parent));

                if (!empty($original) && !empty($original['mail']) && $this->_email->mail != $original['mail']) {
                    // 获取联系邮箱
                    if (empty($this->_email->contactme)) {
                        $user = Typecho_Widget::widget('Widget_Users_Author@temp' . $this->_email->cid, array('uid' => $this->_email->ownerId))->to($user);
                        $this->_email->contactme = $user->mail;
                    } else {
                        $this->_email->contactme = $this->_cfg->contactme;
                    }

                    // 设置访客邮件信息
                    $this->_email->to = $original['mail'];
                    $this->_email->originalText = $original['text'];
                    $this->_email->originalAuthor = $original['author'];

                    $this->guestMail()->sendMail();
                    $success = true;
                }
            }
        }

        return $success;
    }

    /**
     * 作者邮件信息
     * @return $this
     */
    public function authorMail()
    {
        $this->_email->toName = $this->_email->siteTitle;
        $date = new Typecho_Date($this->_email->created);
        $time = $date->format('Y-m-d H:i:s');
        $status = array(
            "approved" => '通过',
            "waiting"  => '待审',
            "spam"     => '垃圾'
        );

        // 使用关联数组进行更可靠的变量替换
        $variables = array(
            '{siteTitle}' => $this->_email->siteTitle,
            '{title}' => $this->_email->title,
            '{author}' => $this->_email->author,
            '{ip}' => $this->_email->ip,
            '{mail}' => $this->_email->mail,
            '{permalink}' => $this->_email->permalink,
            '{manage}' => $this->_email->manage,
            '{text}' => $this->_email->text,
            '{time}' => $time,
            '{status}' => $status[$this->_email->status]
        );

        // 先替换较长的变量名，再替换较短的变量名
        $template = $this->getTemplate('owner');
        $subject = $this->_email->titleForOwner;

        foreach ($variables as $var => $value) {
            $template = str_replace($var, $value, $template);
            $subject = str_replace($var, $value, $subject);
        }

        $this->_email->msgHtml = $template;
        $this->_email->subject = $subject;
        $this->_email->altBody = "作者：" . $this->_email->author . "\r\n链接：" . $this->_email->permalink . "\r\n评论：\r\n" . $this->_email->text;

        return $this;
    }

    /**
     * 访问邮件信息
     * @return $this
     */
    public function guestMail()
    {
        $this->_email->toName = $this->_email->originalAuthor ? $this->_email->originalAuthor : $this->_email->siteTitle;
        $date    = new Typecho_Date($this->_email->created);
        $time    = $date->format('Y-m-d H:i:s');
        // 使用关联数组进行更可靠的变量替换
        $variables = array(
            '{siteTitle}' => $this->_email->siteTitle,
            '{title}' => $this->_email->title,
            '{author_p}' => $this->_email->originalAuthor,
            '{author}' => $this->_email->author,
            '{permalink}' => $this->_email->permalink,
            '{text}' => $this->_email->text,
            '{contactme}' => $this->_email->contactme,
            '{text_p}' => $this->_email->originalText,
            '{time}' => $time
        );

        // 先替换较长的变量名，再替换较短的变量名
        $template = $this->getTemplate('guest');
        $subject = $this->_email->titleForGuest;

        foreach ($variables as $var => $value) {
            $template = str_replace($var, $value, $template);
            $subject = str_replace($var, $value, $subject);
        }

        $this->_email->msgHtml = $template;
        $this->_email->subject = $subject;
        $this->_email->altBody = "作者：" . $this->_email->author . "\r\n链接：" . $this->_email->permalink . "\r\n评论：\r\n" . $this->_email->text;

        return $this;
    }

    /*
     * 发送邮件
     */
    public function sendMail()
    {
        /** 载入邮件组件 */
        $mailer = new PHPMailer(true); // 使用true启用异常
        $mailer->CharSet = 'UTF-8';
        $mailer->Encoding = 'base64';

        try {
            /** 选择发信模式 */
            switch ($this->_cfg->mode) {
                case 'mail':
                    $mailer->isMail();
                    break;
                case 'sendmail':
                    $mailer->isSendmail();
                    break;
                case 'smtp':
                    $mailer->isSMTP();

                    if (in_array('validate', $this->_cfg->validate)) {
                        $mailer->SMTPAuth = true;
                    }

                    if (in_array('ssl', $this->_cfg->validate)) {
                        $mailer->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
                    } else if (in_array('tls', $this->_cfg->validate)) {
                        $mailer->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
                    } else {
                        $mailer->SMTPSecure = false;
                    }

                    $mailer->Host     = $this->_cfg->host;
                    $mailer->Port     = (int)$this->_cfg->port;
                    $mailer->Username = $this->_cfg->user;
                    $mailer->Password = $this->_cfg->pass;

                    // 配置SMTP选项
                    $mailer->SMTPOptions = array(
                        'ssl' => array(
                            'verify_peer' => false,
                            'verify_peer_name' => false,
                            'allow_self_signed' => true
                        )
                    );
                    break;
            }

            $mailer->setFrom($this->_email->from, $this->_email->fromName);
            $mailer->addReplyTo($this->_email->to, $this->_email->toName);
            $mailer->Subject = $this->_email->subject;
            $mailer->AltBody = $this->_email->altBody;
            if (in_array('solve544', $this->_cfg->validate)) {          /* 躲避审查造成的 544 错误 */
                $mailer->addCC($this->_email->from);
            }
            $mailer->msgHTML($this->_email->msgHtml);
            $mailer->addAddress($this->_email->to, $this->_email->toName);

            $result = $mailer->send();
            return $result;
        } catch (Exception $e) {
            $error = $e->getMessage();
            return $error;
        } finally {
            // 清理资源
            $mailer->clearAddresses();
            $mailer->clearReplyTos();
            $mailer->clearAttachments();
        }
    }



    /*
     * 获取邮件正文模板
     * $author owner为博主 guest为访客
     */
    public function getTemplate($template = 'owner')
    {
        // 只允许owner或guest模板
        if (!in_array($template, ['owner', 'guest'])) {
            $template = 'owner';
        }

        $template .= '.html';
        $filename = $this->_dir . '/' . $template;

        if (!file_exists($filename)) {
            throw new Typecho_Widget_Exception('模板文件' . $template . '不存在', 404);
        }

        if (!is_readable($filename)) {
            throw new Typecho_Widget_Exception('模板文件' . $template . '不可读取', 403);
        }

        return file_get_contents($filename);
    }




    /**
     * 邮件发送测试
     */
    public function testMail()
    {
        if (Typecho_Widget::widget('CommentToMail_Console')->testMailForm()->validate()) {
            $this->response->goBack();
        }

        $this->init();
        $email = $this->request->from('toName', 'to', 'title', 'content');

        $this->_email->from = $this->_cfg->user;
        $this->_email->fromName = $this->_cfg->fromName ? $this->_cfg->fromName : $this->_options->title;
        $this->_email->to = $email['to'] ? $email['to'] : $this->_user->mail;
        $this->_email->toName = $email['toName'] ? $email['toName'] : $this->_user->screenName;
        $this->_email->subject = $email['title'];
        $this->_email->altBody = $email['content'];
        $this->_email->msgHtml = $email['content'];

        $result = $this->sendMail();

        /** 提示信息 */
        $this->widget('Widget_Notice')->set(
            true === $result ? _t('邮件发送成功') : _t('邮件发送失败：' . $result),
            true === $result ? 'success' : 'notice'
        );

        /** 转向原页 */
        $this->response->goBack();
    }

    /**
     * 编辑模板文件
     * @param $file
     * @throws Typecho_Widget_Exception
     */
    public function editTheme($file)
    {
        // [SEC-FIX-3] 历史版本此方法没有任何身份校验：
        // 任何人只要 POST /action/comment-to-mail?do=editTheme 即可覆写插件目录内已存在的任意文件。
        // 修复：强制管理员权限（未登录 302 到登录页；已登录但非管理员 403）。
        $this->init();
        if (!$this->_user->pass('administrator', true)) {
            throw new Typecho_Widget_Exception(_t('禁止访问'), 403);
        }

        // [SEC-FIX-4] 历史版本直接拼接：$this->_dir . '/' . $file，
        // 传入 ../../themes/xxx/404.php 即可穿出插件目录写任意可写文件（getshell 的落点）。
        // 修复：先 basename 掐断目录部分，再做严格白名单，最后用 realpath 二次围栏。
        $file = basename((string) $file);
        $allowed = array('owner.html', 'guest.html');
        if (!in_array($file, $allowed, true)) {
            throw new Typecho_Widget_Exception(_t('您编辑的模板文件不存在'));
        }

        $path = $this->_dir . '/' . $file;

        $baseDir = realpath($this->_dir);
        $realPath = realpath($path);
        if (
            false === $baseDir || false === $realPath
            || 0 !== strpos($realPath, $baseDir . DIRECTORY_SEPARATOR)
        ) {
            throw new Typecho_Widget_Exception(_t('您编辑的模板文件不存在'));
        }

        if (file_exists($realPath) && is_writeable($realPath)) {
            // [SEC-FIX-5] 模板只应该是 HTML。历史版本允许写入任意内容，
            // 即使路径被限制，写进 <?php 依然可以在被 include 时执行。
            // 修复：拒绝一切 PHP / ASP 标签。
            $content = (string) $this->request->content;
            if (
                false !== stripos($content, '<?')
                || false !== stripos($content, '<%')
                || preg_match('/<\?(php|=)?/i', $content)
            ) {
                $this->widget('Widget_Notice')->set(_t("文件 %s 含不允许的代码标记，已拒绝保存", $file), 'error');
                $this->response->goBack();
            }

            $handle = fopen($realPath, 'wb');
            if ($handle && fwrite($handle, $content)) {
                fclose($handle);
                $this->widget('Widget_Notice')->set(_t("文件 %s 的更改已经保存", $file), 'success');
            } else {
                $this->widget('Widget_Notice')->set(_t("文件 %s 无法被写入", $file), 'error');
            }
            $this->response->goBack();
        } else {
            throw new Typecho_Widget_Exception(_t('您编辑的模板文件不存在'));
        }
    }

    /**
     * 初始化
     * @return $this
     */
    public function init()
    {
        $this->_dir = dirname(__FILE__);
        $this->_db = Typecho_Db::get();
        $this->_prefix = $this->_db->getPrefix();

        $this->_user = $this->widget('Widget_User');
        $this->_options = $this->widget('Widget_Options');
        $this->_cfg = Helper::options()->plugin('CommentToMail');
    }

    /**
     * 后台管理动作的统一守卫
     *
     * [SEC-FIX-6] testMail / editTheme 属于后台功能，历史版本只要知道 URL 就能匿名调用：
     *  - testMail 可被当作开放发信器（用博主 SMTP 账号发垃圾邮件，直接导致邮箱被封）
     *  - editTheme 即上面的任意文件覆写
     * 修复：管理员身份 + CSRF token + 同源 Referer + POST 方法，四重校验。
     *
     * @return void
     * @throws Typecho_Widget_Exception
     */
    private function guardAdminAction()
    {
        if (!$this->_user->pass('administrator', true)) {
            throw new Typecho_Widget_Exception(_t('禁止访问'), 403);
        }

        // CSRF：与控制台表单里的 _ token 对应（token = md5(secret & authCode & uid & referer)）
        $security = Typecho_Widget::widget('Widget_Security');
        $expect   = $security->getToken((string) $this->request->getReferer());
        $given    = (string) $this->request->get('_');

        if ('' === $given || !hash_equals($expect, $given)) {
            throw new Typecho_Widget_Exception(_t('非法请求，请刷新页面后重试'), 403);
        }

        // 同源校验，防止跨站表单直接打过来（token 之外的第二道锁）
        $referer = (string) $this->request->getReferer();
        $siteHost = parse_url((string) $this->_options->siteUrl, PHP_URL_HOST);
        $refHost  = '' === $referer ? '' : parse_url($referer, PHP_URL_HOST);

        if ('' === $referer || null === $refHost || strtolower((string) $refHost) !== strtolower((string) $siteHost)) {
            throw new Typecho_Widget_Exception(_t('非法请求来源'), 403);
        }

        // 只接受 POST，避免被 <img src> / 预取之类的方式触发
        if ('POST' !== strtoupper((string) $this->request->getServer('REQUEST_METHOD'))) {
            throw new Typecho_Widget_Exception(_t('非法请求方法'), 403);
        }
    }

    /**
     * action 入口
     *
     * @access public
     * @return void
     */
    public function action()
    {
        $this->init();

        if ($this->request->is('do=testMail') || $this->request->is('do=editTheme')) {
            $this->guardAdminAction();
        }

        $this->on($this->request->is('do=testMail'))->testMail();
        $this->on($this->request->is('do=editTheme'))->editTheme($this->request->edit);
        $this->on($this->request->is('do=deliverMail'))->deliverMail($this->request->key);
    }
}
