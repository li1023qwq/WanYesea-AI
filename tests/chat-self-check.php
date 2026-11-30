<?php
/**
 * 离线自检：`43-ai-chat.php` 多轮对话出口。
 *
 * 为什么必须有这个文件（WanYesea-AI 原来只有 `scripts/smoke-test.php`）：
 * 那个 smoke test 对 `generate_text()` / `direct_chat_completions()` **零断言**，
 * 而本次改动的硬承诺是「新增对话出口，但草稿接口的行为一个字都不变」。
 * 没有断言的承诺等于没承诺 —— 所以这里同时测新出口，也**把老接口的请求体钉死**。
 *
 * 跑法：
 *   D:/phpstudy_pro/Extensions/php/php8.2.9nts/php.exe tests/chat-self-check.php
 *   D:/phpstudy_pro/Extensions/php/php7.3.4nts/php.exe tests/chat-self-check.php
 *
 * @package Wanyesea_AI
 */

define('ABSPATH', dirname(__DIR__) . '/');
define('WANYESEA_AI_DIR_FIX', dirname(__DIR__) . '/');
define('WANYESEA_AI_VERSION', 'test');
define('WANYESEA_AI_POST_DRAFT_CRON_HOOK', 'wya_post_draft_job');

$GLOBALS['__pass']  = 0;
$GLOBALS['__fail']  = 0;
$GLOBALS['__group'] = '';
$GLOBALS['__http']  = array();
$GLOBALS['__options'] = array();
$GLOBALS['__filters'] = array();

function wya_group($name)
{
    $GLOBALS['__group'] = $name;
    echo "\n== {$name} ==\n";
}

function wya_ok($cond, $label)
{
    if ($cond) {
        $GLOBALS['__pass']++;
        echo "  [ok]   {$label}\n";
        return;
    }
    $GLOBALS['__fail']++;
    echo "  [FAIL] {$label}\n";
}

function wya_eq($actual, $expected, $label)
{
    if ($actual !== $expected) {
        $label .= '  (期望 ' . var_export($expected, true) . '，实际 ' . var_export($actual, true) . ')';
    }
    wya_ok($actual === $expected, $label);
}

/* ------------------------------------------------------------- WP 替身 */

class WP_Error
{
    private $code;
    private $message;

    public function __construct($code = '', $message = '')
    {
        $this->code    = (string) $code;
        $this->message = (string) $message;
    }

    public function get_error_code()
    {
        return $this->code;
    }

    public function get_error_message()
    {
        return $this->message;
    }
}

class WP_Http_Response
{
    public $body;
    public $status;

    public function __construct($body, $status = 200)
    {
        $this->body   = (string) $body;
        $this->status = (int) $status;
    }
}

function is_wp_error($thing)
{
    return $thing instanceof WP_Error;
}

function add_action($hook, $cb, $priority = 10, $args = 1)
{
    unset($cb, $priority, $args);
    return true;
}

function add_filter($hook, $cb, $priority = 10, $args = 1)
{
    unset($cb, $priority, $args);
    return true;
}

function apply_filters($hook, $value)
{
    if (empty($GLOBALS['__filters'][$hook])) {
        return $value;
    }
    foreach ($GLOBALS['__filters'][$hook] as $cb) {
        $value = call_user_func($cb, $value);
    }
    return $value;
}

function wya_add_filter($hook, $cb)
{
    $GLOBALS['__filters'][$hook][] = $cb;
}

function get_option($key, $default = false)
{
    return array_key_exists($key, $GLOBALS['__options']) ? $GLOBALS['__options'][$key] : $default;
}

function update_option($key, $value, $autoload = null)
{
    unset($autoload);
    $GLOBALS['__options'][$key] = $value;
    return true;
}

function sanitize_key($key)
{
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
}

function absint($value)
{
    return abs((int) $value);
}

function wp_unslash($value)
{
    return is_string($value) ? stripslashes($value) : $value;
}

function wp_strip_all_tags($text)
{
    return trim(preg_replace('/<[^>]*>/', '', (string) $text));
}

function wp_json_encode($value)
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function wp_remote_retrieve_response_code($response)
{
    return $response instanceof WP_Http_Response ? $response->status : 0;
}

function wp_remote_retrieve_body($response)
{
    return $response instanceof WP_Http_Response ? $response->body : '';
}

/**
 * HTTP 替身：记录每一次请求的 URL 与**原始 body 字符串**。
 *
 * 记原始串而不是解码后的数组，是因为金标准断言要比对「字节一致」——
 * 键序、空白、转义方式都算行为的一部分。
 */
function wp_safe_remote_post($url, $args = array())
{
    $GLOBALS['__http'][] = array(
        'url'  => (string) $url,
        'body' => isset($args['body']) ? (string) $args['body'] : '',
        'args' => $args,
    );

    $reply = isset($GLOBALS['__http_reply']) ? $GLOBALS['__http_reply'] : null;
    if (null === $reply) {
        $reply = '{"choices":[{"message":{"content":"收到"}}],"usage":{"total_tokens":42},"model":"m-1"}';
    }

    return new WP_Http_Response($reply, 200);
}

/* -------------------------------------------------- AI 插件自己的替身 */

$GLOBALS['__endpoint'] = 'https://api.deepseek.com/v1';
$GLOBALS['__api_key']  = 'KEY-TEST';

function wanyesea_ai_get_provider_effective_endpoint($provider_id, $overrides = array())
{
    unset($provider_id, $overrides);
    return array('url' => $GLOBALS['__endpoint']);
}

function wanyesea_ai_get_connector_api_key_resolved($provider_id)
{
    unset($provider_id);
    return $GLOBALS['__api_key'];
}

function wanyesea_ai_ensure_ai_client_auth()
{
    return true;
}

require WANYESEA_AI_DIR_FIX . 'includes/functions/21-ai-post-draft.php';
require WANYESEA_AI_DIR_FIX . 'includes/functions/43-ai-chat.php';

function wya_last_http()
{
    $n = count($GLOBALS['__http']);
    return $n > 0 ? $GLOBALS['__http'][$n - 1] : array('url' => '', 'body' => '');
}

function wya_reset_http()
{
    $GLOBALS['__http'] = array();
}

/* ================================================ 1. 金标准：老接口不能变 */

wya_group('金标准：草稿接口逐字节不变');

/*
 * 本轮改动唯一的硬承诺：新增对话出口，但 `generate_text()` 发出去的请求体
 * 一个字节都不许变。草稿与 AI 评论回复都挂在它上面。
 *
 * 期望值就是**当前线上行为**的快照，不是「理想行为」：
 * 单条 user message、没有 system、max_tokens 8192、两个 token 字段同时发、
 * temperature 0.6。将来真要改草稿协议，必须是一次显式的、被记录的决定，
 * 而不是「顺手和 chat 对齐」。
 */
wya_reset_http();
$draft = wanyesea_ai_post_draft_generate_text('deepseek', 'deepseek-chat', '写一段草稿');

wya_ok(!is_wp_error($draft), '草稿接口仍然能出文本（没被新文件影响）');
$last = wya_last_http();

$expected_body = '{"model":"deepseek-chat","messages":[{"role":"user","content":"写一段草稿"}],'
    . '"max_tokens":8192,"max_completion_tokens":8192,"temperature":0.6}';

wya_eq($last['body'], $expected_body, 'generate_text 的请求体与改动前逐字节一致');
wya_eq(
    $last['url'],
    'https://api.deepseek.com/v1/chat/completions',
    'generate_text 的端点拼接不变'
);

/* ============================================== 2. 参数收敛与消息归一 */

wya_group('参数与消息归一');

$defaults = wanyesea_ai_chat_defaults();
wya_eq($defaults['max_tokens'], 900, '对话默认 max_tokens 是 900，不是草稿那套 8192');
wya_ok((float) $defaults['timeout'] < 180.0, '对话默认超时明显短于草稿的 180 秒（私信等不了三分钟）');

$args = wanyesea_ai_chat_args(array('max_tokens' => 999999, 'temperature' => 9, 'timeout' => 9999));
wya_eq($args['max_tokens'], 8192, 'max_tokens 夹到上限');
wya_eq($args['temperature'], 2, 'temperature 夹到上限');
wya_eq($args['timeout'], 120, 'timeout 夹到上限');

$args = wanyesea_ai_chat_args(array('max_tokens' => 1, 'timeout' => 0.1));
wya_eq($args['max_tokens'], 64, 'max_tokens 夹到下限（太小会返回半句话）');
wya_eq($args['timeout'], 3, 'timeout 有下限，防手滑填 0');

$parsed = wanyesea_ai_chat_normalize_messages(array(
    array('role' => 'system', 'content' => '人设不该混在历史里'),
    array('role' => 'user', 'content' => '你好'),
    array('role' => 'assistant', 'content' => '在的'),
    array('role' => 'user', 'content' => '   '),
    'not-an-array',
    array('role' => 'tool', 'content' => 'x'),
));
wya_eq(count($parsed['history']), 2, '只保留 user/assistant 两条');
wya_eq(count($parsed['history'][0]), 2, '保留 role/content 两个键');
wya_eq($parsed['dropped'], 4, 'system / 空文本 / 非数组 / tool 共四条被丢掉');

wya_eq(
    wanyesea_ai_chat_is_openai_compatible('https://api.deepseek.com/v1'),
    true,
    'DeepSeek 判为 OpenAI 兼容'
);
wya_eq(
    wanyesea_ai_chat_is_openai_compatible('https://api.anthropic.com/v1'),
    false,
    'Anthropic 判为不兼容（拼 /chat/completions 必 404，见 29:366-369）'
);
wya_eq(
    wanyesea_ai_chat_is_openai_compatible('https://generativelanguage.googleapis.com/v1beta'),
    false,
    'Google 判为不兼容'
);

/* ==================================================== 3. 对话出口本体 */

wya_group('对话出口');

wya_reset_http();
$text = wanyesea_ai_chat_completion(
    'deepseek',
    'deepseek-chat',
    array(array('role' => 'user', 'content' => '怎么投稿？')),
    array('system' => '你是本站客服，说话简短。', 'max_tokens' => 400, 'temperature' => 0.4)
);

wya_eq($text, '收到', '对话出口返回纯文本');
$last = wya_last_http();
$body = json_decode($last['body'], true);

wya_ok(is_array($body), '请求体是合法 JSON');
wya_eq(
    isset($body['messages'][0]['role']) ? $body['messages'][0]['role'] : '',
    'system',
    '人设是独立的 system turn（老接口把一切都塞进单条 user）'
);
wya_eq(
    isset($body['messages'][1]) ? $body['messages'][1] : null,
    array('role' => 'user', 'content' => '怎么投稿？'),
    '历史按顺序跟在 system 之后'
);
wya_eq(isset($body['max_tokens']) ? $body['max_tokens'] : null, 400, 'max_tokens 用调用级参数');
wya_eq(isset($body['temperature']) ? $body['temperature'] : null, 0.4, 'temperature 用调用级参数');
wya_ok(
    isset($body['max_completion_tokens']) && 400 === $body['max_completion_tokens'],
    '两个 token 字段同时发（只留一个会让另一批上游 400）'
);
wya_eq(
    $last['args']['timeout'],
    20.0,
    '超时按对话档（20 秒），不是草稿的 180 秒'
);
wya_eq(
    isset($last['args']['headers']['Authorization']) ? $last['args']['headers']['Authorization'] : '',
    'Bearer KEY-TEST',
    '默认走 Bearer 头'
);

/* 多轮：user/assistant 交替必须原样带出去。 */
wya_reset_http();
wanyesea_ai_chat_completion('deepseek', 'deepseek-chat', array(
    array('role' => 'user', 'content' => '第一问'),
    array('role' => 'assistant', 'content' => '第一答'),
    array('role' => 'user', 'content' => '第二问'),
), array('system' => ''));

$body = json_decode(wya_last_http()['body'], true);
wya_eq(count($body['messages']), 3, '没有 system 时三条历史原样发出（不会硬塞空 system）');
wya_eq($body['messages'][1]['role'], 'assistant', 'assistant 轮次保留');

/* usage 带回：后台成本观测要用。 */
wya_reset_http();
$with = wanyesea_ai_chat_completion_with_usage('deepseek', 'deepseek-chat', array(
    array('role' => 'user', 'content' => 'x'),
));
wya_ok(is_array($with) && isset($with['usage']['total_tokens']) && 42 === $with['usage']['total_tokens'], 'usage 原样带回（成本观测的数据源）');
wya_eq(isset($with['model']) ? $with['model'] : '', 'm-1', '带回实际使用的模型名');

/* 小米用 api-key 头，不是 Bearer。 */
wya_reset_http();
wanyesea_ai_chat_completion('xiaomi', 'mimo', array(array('role' => 'user', 'content' => 'x')));
$last = wya_last_http();
wya_eq(isset($last['args']['headers']['api-key']) ? $last['args']['headers']['api-key'] : '', 'KEY-TEST', '小米走 api-key 头');
wya_ok(!isset($last['args']['headers']['Authorization']), '小米不带 Authorization 头');

/* ==================================================== 4. 失败路径 */

wya_group('失败路径');

wya_reset_http();
$err = wanyesea_ai_chat_completion('deepseek', 'deepseek-chat', array());
wya_ok(is_wp_error($err) && 'wya_chat_empty_history' === $err->get_error_code(), '没有可用消息时直接报错，不发请求');
wya_eq(count($GLOBALS['__http']), 0, '参数不合法时一次 HTTP 都不发');

$err = wanyesea_ai_chat_completion('', '', array(array('role' => 'user', 'content' => 'x')));
wya_ok(is_wp_error($err), '厂商或模型为空时报错');

$GLOBALS['__api_key'] = '';
wya_reset_http();
$err = wanyesea_ai_chat_completion('deepseek', 'deepseek-chat', array(array('role' => 'user', 'content' => 'x')));
wya_ok(is_wp_error($err) && 'wya_chat_no_key' === $err->get_error_code(), '没配 Key 时报错而不是拿空 Key 去打上游');
$GLOBALS['__api_key'] = 'KEY-TEST';

// 非兼容协议：不白撞 404，直接判不可用并转兜底。
$GLOBALS['__endpoint'] = 'https://api.anthropic.com/v1';
wya_reset_http();
$err = wanyesea_ai_chat_completion('anthropic', 'claude-x', array(array('role' => 'user', 'content' => 'x')));
wya_ok(is_wp_error($err), 'Anthropic 下对话出口返回错误（WP AI Client 未装时报的就是这个）');
wya_eq(count($GLOBALS['__http']), 0, '非兼容协议没有发出 /chat/completions 请求（省掉一次注定 404 的等待）');
$GLOBALS['__endpoint'] = 'https://api.deepseek.com/v1';

// 上游非 200：错误里带上正文摘要，管理员才有的查。
$GLOBALS['__http_reply'] = '{"error":{"message":"model not found"}}';
wya_reset_http();
$err = wanyesea_ai_chat_completion('deepseek', 'gone-model', array(array('role' => 'user', 'content' => 'x')));
wya_ok(is_wp_error($err), '上游返回错误体时报错');
wya_eq($err->get_error_code(), 'wya_chat_api', '错误码区分「HTTP 层」与「业务层」');
$GLOBALS['__http_reply'] = null;

/* ================================================= 5. 系统人设收敛 */

wya_group('人设收敛');

wya_eq(wanyesea_ai_chat_system_prompt(''), '', '空人设不产出空 system turn');
$long = wanyesea_ai_chat_system_prompt(str_repeat('很', 6000));
wya_eq(function_exists('mb_strlen') ? mb_strlen($long, 'UTF-8') : count(preg_split('//u', $long, -1, PREG_SPLIT_NO_EMPTY)), 4000, '人设被截到 4000 字符');

/* 截断退路：无 mbstring 时按字符而不是按字节。 */
$cut = wanyesea_ai_chat_truncate('中文mix', 2);
wya_eq($cut, '中文', '截断按字符走（按字节会切出半个汉字）');

echo "\n----------------------------------------\n";
echo '通过 ' . $GLOBALS['__pass'] . '，失败 ' . $GLOBALS['__fail'] . "\n";

if ($GLOBALS['__fail'] > 0) {
    echo "结果：FAIL\n";
    exit(1);
}
echo "结果：PASS\n";
exit(0);
