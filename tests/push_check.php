<?php
/**
 * CommentToMail 跨插件发信入口（pushMail）的 CLI 验证脚本。
 *
 * 覆盖：入参校验、收件人回退链、SMTP 就绪判定、smtpOf 组装与 context 复用。
 * 不发起真实网络连接：SMTP 指向 127.0.0.1:1，连接立即被拒，sendOne() 内部
 * 记日志后返回，因此断言集中在「是否进入发送流程」而非投递结果。
 *
 * 用法：php tests/push_check.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('__TYPECHO_ROOT_DIR__', dirname(__DIR__));

if (!function_exists('_t')) {
    function _t($string)
    {
        return $string;
    }
}

/* ---------- Typecho 最小桩 ---------- */

class Typecho_Widget_Helper_Form
{
}

interface Typecho_Plugin_Interface
{
    public static function activate();

    public static function deactivate();

    public static function config(Typecho_Widget_Helper_Form $form);

    public static function personalConfig(Typecho_Widget_Helper_Form $form);
}

/** 模拟 Typecho_Config：缺失键返回 null，与 1.1/1.2/1.3 行为一致 */
class StubConfig
{
    private $data = array();

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public function __get($name)
    {
        return array_key_exists($name, $this->data) ? $this->data[$name] : null;
    }

    public function __isset($name)
    {
        return isset($this->data[$name]);
    }
}

class StubOptions
{
    public $title = '示例站点';
    public $plugins = array();

    public function plugin($name)
    {
        return isset($this->plugins[$name]) ? $this->plugins[$name] : new StubConfig(array());
    }
}

class StubOptionsHolder
{
    public static $options;
}

class Helper
{
    public static function options()
    {
        return StubOptionsHolder::$options;
    }
}

class StubQuery
{
    public $type = 'select';
    public $fields = array();
    public $table = '';
    public $condition = array();

    public function from($table)
    {
        $this->table = $table;
        return $this;
    }

    public function where($condition)
    {
        $this->condition = func_get_args();
        return $this;
    }

    public function limit($limit)
    {
        return $this;
    }
}

class Typecho_Db
{
    /** @var array 每次 fetchRow 依次返回的行 */
    public static $rows = array();

    public static function get()
    {
        return new self();
    }

    public function select($fields)
    {
        $query = new StubQuery();
        $query->fields = func_get_args();
        return $query;
    }

    public function fetchRow($query)
    {
        return empty(self::$rows) ? array() : array_shift(self::$rows);
    }
}

/* ---------- 加载被测插件 ---------- */

require_once dirname(__DIR__) . '/Plugin.php';

/* ---------- 断言框架 ---------- */

$GLOBALS['passed'] = 0;
$GLOBALS['failed'] = array();

function check($name, $actual, $expected)
{
    if ($actual === $expected) {
        $GLOBALS['passed']++;
        return;
    }
    $GLOBALS['failed'][] = sprintf(
        '%s => %s，期望 %s',
        $name,
        var_export($actual, true),
        var_export($expected, true)
    );
}

/**
 * 应用一套插件配置。
 *
 * 默认把 SMTP 指向 127.0.0.1:1 —— 连接会被立即拒绝，sendOne() 记日志后返回，
 * 测试不会因为真实投递而变慢或产生外部请求。
 */
function apply_config(array $overrides = array())
{
    $base = array(
        'smtpHost'     => '',
        'smtpPort'     => '465',
        'smtpSecure'   => 'ssl',
        'smtpUser'     => '',
        'smtpPass'     => '',
        'fromMail'     => '',
        'fromName'     => '',
        'ownerMail'    => '',
        'asyncEnabled' => '0',
        'checkUpdate'  => '0',
    );

    $data = array_merge($base, $overrides);

    $options = new StubOptions();
    $options->plugins['CommentToMail'] = new StubConfig($data);
    StubOptionsHolder::$options = $options;

    return $data;
}

function ready_config(array $overrides = array())
{
    return apply_config(array_merge(array(
        'smtpHost'   => '127.0.0.1',
        'smtpPort'   => '1',
        'smtpSecure' => 'none',
        'fromMail'   => 'noreply@example.com',
    ), $overrides));
}

function call_private($method, array $args = array())
{
    $ref = new ReflectionMethod('CommentToMail_Plugin', $method);
    $ref->setAccessible(true);

    return $ref->invokeArgs(null, $args);
}

/* ---------- 1. 入参校验 ---------- */

apply_config();

check('非数组入参直接返回 false', CommentToMail_Plugin::pushMail('not-an-array'), false);
check('缺少主题返回 false', CommentToMail_Plugin::pushMail(array('htmlBody' => '<p>x</p>')), false);
check('缺少正文返回 false', CommentToMail_Plugin::pushMail(array('subject' => '标题')), false);
check('SMTP 未配置返回 false', CommentToMail_Plugin::pushMail(array(
    'subject'  => '标题',
    'htmlBody' => '<p>x</p>',
    'toMail'   => 'user@example.com',
)), false);

/* ---------- 2. 收件人回退链 ---------- */

ready_config(array('ownerMail' => ''));

check('收件人非法返回 false', CommentToMail_Plugin::pushMail(array(
    'subject'  => '标题',
    'htmlBody' => '<p>x</p>',
    'toMail'   => 'not-a-mail',
)), false);

check('显式收件人可用时进入发送', CommentToMail_Plugin::pushMail(array(
    'subject'  => '标题',
    'htmlBody' => '<p>x</p>',
    'toMail'   => 'user@example.com',
)), true);

ready_config(array('ownerMail' => 'owner@example.com'));

check('收件人为空时回退博主邮箱', CommentToMail_Plugin::pushMail(array(
    'subject'  => '标题',
    'htmlBody' => '<p>x</p>',
)), true);

ready_config(array('ownerMail' => ''));

Typecho_Db::$rows = array(array('mail' => 'db-owner@example.com'));

check('博主邮箱为空时回退 users 表', CommentToMail_Plugin::pushMail(array(
    'subject'  => '标题',
    'htmlBody' => '<p>x</p>',
)), true);

Typecho_Db::$rows = array();

check('users 表也无邮箱时返回 false', CommentToMail_Plugin::pushMail(array(
    'subject'  => '标题',
    'htmlBody' => '<p>x</p>',
)), false);

/* ---------- 3. smtpOf 组装 ---------- */

$config = ready_config(array(
    'smtpHost'   => ' smtp.example.com ',
    'smtpPort'   => ' 587 ',
    'smtpSecure' => 'tls',
    'smtpUser'   => 'account',
    'smtpPass'   => 'secret',
    'fromMail'   => ' f@example.com ',
    'fromName'   => '',
));
$cfg = call_private('cfg');
$smtp = call_private('smtpOf', array($cfg));

check('smtpOf host 去空格', $smtp['host'], 'smtp.example.com');
check('smtpOf port 去空格', $smtp['port'], '587');
check('smtpOf fromMail 去空格', $smtp['fromMail'], 'f@example.com');
check('smtpOf 保留加密方式', $smtp['secure'], 'tls');
check('smtpOf 保留账号', $smtp['user'], 'account');
check('smtpOf 发件人为空时回退站点标题', $smtp['fromName'], '示例站点');
check('smtpOf 键集合固定', array_keys($smtp), array(
    'host', 'port', 'secure', 'user', 'pass', 'fromMail', 'fromName',
));

$config = ready_config(array('fromName' => '自定义发件人'));

check('smtpOf 保留自定义发件人', call_private('smtpOf', array($config))['fromName'], '自定义发件人');

/* ---------- 4. context 复用同一份 SMTP 组装 ---------- */

$ctx = call_private('context', array($config, array(
    'coid'      => 12,
    'mail'      => 'guest@example.com',
    'author'    => '访客',
    'text'      => '评论内容',
    'parent'    => 0,
    'title'     => '文章标题',
    'permalink' => 'https://example.com/post/1',
    'status'    => 'approved',
)));

check('context 含 smtp', isset($ctx['smtp']), true);
check('context 的 smtp 与 smtpOf 一致', $ctx['smtp'], call_private('smtpOf', array($config)));

/* ---------- 5. cfg 的空值语义 ---------- */

apply_config();

$cfg = call_private('cfg');

check('必填项显式清空后保持为空', $cfg['smtpHost'], '');
check('非必填项空值回退默认', $cfg['smtpSecure'], 'ssl');
check('缺失键回退默认', $cfg['subjectTpl'], '您在 {site} 的评论有了新回复');

/* ---------- 结果 ---------- */

foreach ($GLOBALS['failed'] as $failure) {
    echo 'FAIL ' . $failure . "\n";
}

printf("通过 %d 项，失败 %d 项\n", $GLOBALS['passed'], count($GLOBALS['failed']));

exit(empty($GLOBALS['failed']) ? 0 : 1);
