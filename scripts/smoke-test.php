<?php
/**
 * WanYesea-AI 加载冒烟测试（开发用，不随发布包分发）。
 *
 * 用途：桩掉 WordPress 函数后直接 include 主文件，捕捉「文件级作用域」的致命错误 ——
 * 常量未定义、路径写错导致模块未加载、函数重名、类名不一致等。
 * 这类问题 lint 查不出来，但在真实环境会直接白屏。
 *
 * 运行：
 *   php scripts/smoke-test.php
 *
 * 说明：官方 php-ai-client SDK 与 ai 插件由按需桩（spl_autoload_register）生成空壳，
 * 仅保证加载期不报错，不校验运行时行为。
 */

define('ABSPATH', dirname(__DIR__, 4) . '/');
define('WPINC', 'wp-includes');
define('WP_PLUGIN_DIR', dirname(__DIR__, 2) . '/');

$GLOBALS['wya_hooks'] = array();

function add_action($tag, $cb, $prio = 10, $args = 1)
{
    $GLOBALS['wya_hooks'][$tag][] = is_string($cb) ? $cb : '[closure]';
}

function add_filter($tag, $cb, $prio = 10, $args = 1)
{
    $GLOBALS['wya_hooks'][$tag][] = is_string($cb) ? $cb : '[closure]';
}

function plugins_url($p = '', $f = '')
{
    return 'https://example.com/wp-content/plugins/WanYesea-AI';
}

function plugin_dir_path($f)
{
    return rtrim(str_replace('\\', '/', dirname($f)), '/') . '/';
}

function plugin_basename($f)
{
    return 'WanYesea-AI/' . basename($f);
}

// 简易内存选项存储：让备份逻辑可以被真实驱动。
$GLOBALS['wya_options'] = array();

function get_option($o, $d = false)
{
    return array_key_exists($o, $GLOBALS['wya_options']) ? $GLOBALS['wya_options'][$o] : $d;
}
function add_option($o, $v = '', $dep = '', $auto = 'yes')
{
    if (isset($GLOBALS['wya_options'][$o])) {
        return false;
    }
    $GLOBALS['wya_options'][$o] = $v;
    return true;
}
function update_option($o, $v, $a = null)
{
    $GLOBALS['wya_options'][$o] = $v;
    return true;
}
function get_site_option($o, $d = false)
{
    return get_option($o, $d);
}
function maybe_serialize($v)
{
    return is_array($v) || is_object($v) ? serialize($v) : $v;
}
function wp_rand($min = 0, $max = 0)
{
    return $max > $min ? rand($min, $max) : rand();
}
function load_plugin_textdomain($d, $x = false, $p = '')
{
    return true;
}
function is_multisite()
{
    return false;
}
function wp_normalize_path($p)
{
    return str_replace('\\', '/', $p);
}
function trailingslashit($s)
{
    return rtrim($s, '/\\') . '/';
}
function untrailingslashit($s)
{
    return rtrim($s, '/\\');
}
function rest_url($path = '')
{
    return 'https://example.com/wp-json/' . ltrim((string) $path, '/');
}
function __($t, $d = null)
{
    return $t;
}
function esc_html__($t, $d = null)
{
    return $t;
}
function esc_html($t)
{
    return $t;
}
function esc_attr($t)
{
    return $t;
}
function sanitize_key($k)
{
    return strtolower(preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) $k));
}
function sanitize_text_field($value)
{
    return trim(preg_replace('/[\r\n\t ]+/', ' ', strip_tags((string) $value)));
}
function wp_unslash($value)
{
    return is_string($value) ? stripslashes($value) : $value;
}
function wp_json_encode($value, $flags = 0, $depth = 512)
{
    return json_encode($value, $flags, $depth);
}
function esc_url_raw($url)
{
    return (string) $url;
}
function wp_parse_url($url, $component = -1)
{
    return -1 === $component ? parse_url($url) : parse_url($url, $component);
}
function wp_generate_password($length = 12, $special = true, $extra = true)
{
    unset($special, $extra);
    return substr(bin2hex(random_bytes(32)), 0, max(1, (int) $length));
}
function apply_filters($t, $v)
{
    return $v;
}
function is_admin()
{
    return false;
}
function wp_doing_ajax()
{
    return false;
}
function wp_doing_cron()
{
    return false;
}
function current_user_can($c)
{
    return false;
}
function register_deactivation_hook($file, $cb)
{
    $GLOBALS['wya_hooks']['[deactivation]'][] = is_string($cb) ? $cb : '[closure]';
}
function register_activation_hook($file, $cb)
{
    $GLOBALS['wya_hooks']['[activation]'][] = is_string($cb) ? $cb : '[closure]';
}
function delete_option($option)
{
    unset($GLOBALS['wya_options'][$option]);
    return true;
}
function update_site_option($option, $value)
{
    return update_option($option, $value);
}
function do_action($tag)
{
    $GLOBALS['wya_actions'][] = $tag;
}
function absint($value)
{
    return abs((int) $value);
}
function is_wp_error($thing)
{
    return $thing instanceof WP_Error;
}
function get_transient($key)
{
    return isset($GLOBALS['wya_transients'][$key]) ? $GLOBALS['wya_transients'][$key] : false;
}
function set_transient($key, $value, $ttl = 0)
{
    unset($ttl);
    $GLOBALS['wya_transients'][$key] = $value;
    return true;
}

class WP_Error
{
    private $code;
    private $message;
    private $data;

    public function __construct($code = '', $message = '', $data = null)
    {
        $this->code    = (string) $code;
        $this->message = (string) $message;
        $this->data    = $data;
    }

    public function get_error_code()
    {
        return $this->code;
    }

    public function get_error_message()
    {
        return $this->message;
    }

    public function get_error_data()
    {
        return $this->data;
    }

    public function add_data($data)
    {
        $this->data = is_array($this->data) && is_array($data)
            ? array_merge($this->data, $data)
            : $data;
    }
}

if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

class Wya_Smoke_Wpdb
{
    public $prefix = 'wp_';

    public function get_results($query, $output = ARRAY_A)
    {
        unset($query, $output);
        return array();
    }

    public function get_row($query, $output = ARRAY_A)
    {
        unset($query, $output);
        return null;
    }

    public function get_var($query)
    {
        unset($query);
        return null;
    }

    public function prepare($query, ...$args)
    {
        unset($args);
        return $query;
    }

    public function query($query)
    {
        unset($query);
        return true;
    }

    public function insert($table, $data, $format = null)
    {
        unset($table, $data, $format);
        return 1;
    }

    public function update($table, $data, $where, $format = null, $where_format = null)
    {
        unset($table, $data, $where, $format, $where_format);
        return 1;
    }

    public function delete($table, $where, $where_format = null)
    {
        unset($table, $where, $where_format);
        return 1;
    }
}

$GLOBALS['wpdb'] = new Wya_Smoke_Wpdb();
function wp_next_scheduled($hook)
{
    return false;
}
function wp_get_schedules()
{
    return array(
        'hourly'     => array('interval' => 3600, 'display' => '每小时'),
        'twicedaily' => array('interval' => 43200, 'display' => '每 12 小时'),
        'daily'      => array('interval' => 86400, 'display' => '每日'),
        'weekly'     => array('interval' => 604800, 'display' => '每周'),
    );
}
function wp_schedule_event($ts, $rec, $hook)
{
    return true;
}
function wp_clear_scheduled_hook($hook)
{
    return true;
}
function wp_get_scheduled_event($hook)
{
    return false;
}
function get_plugin_data($f, $m = true, $t = true)
{
    return array(
        'Name'        => '晚夜深秋·AI插件',
        'Version'     => '1.4.0',
        'Description' => 'stub',
        'PluginURI'   => '',
        'AuthorURI'   => '',
        'RequiresWP'  => '7.0',
        'RequiresPHP' => '7.4',
    );
}

// 官方 SDK / ai 插件按需空壳桩：接口名以 Interface 结尾时声明为 interface。
spl_autoload_register(
    static function ($class) {
        $prefixes = array('WordPress\\AiClient\\', 'WordPress\\OpenAiAiProvider\\', 'WordPress\\AI\\');
        $hit      = false;
        foreach ($prefixes as $p) {
            if (strpos($class, $p) === 0) {
                $hit = true;
                break;
            }
        }
        if (!$hit) {
            return;
        }

        $ns    = substr($class, 0, strrpos($class, '\\'));
        $short = substr($class, strrpos($class, '\\') + 1);
        $kind  = (substr($short, -9) === 'Interface') ? 'interface' : 'class';

        eval('namespace ' . $ns . '; ' . $kind . ' ' . $short . ' {}');
    }
);

require_once dirname(__DIR__) . '/wanyesea-ai.php';

$fail = 0;
$check = function ($label, $cond, $extra = '') use (&$fail) {
    $ok = (bool) $cond;
    if (!$ok) {
        $fail++;
    }
    echo ($ok ? '  ✔ ' : '  ✘ ') . $label . ($extra !== '' ? " = {$extra}" : '') . "\n";
};

echo "=== WanYesea-AI 加载冒烟测试 ===\n\n";

echo "[常量]\n";
$check('WANYESEA_AI_FILE', defined('WANYESEA_AI_FILE'), WANYESEA_AI_FILE);
$check('WANYESEA_AI_SLUG', defined('WANYESEA_AI_SLUG'), WANYESEA_AI_SLUG);
$check('WANYESEA_AI_OPTION', defined('WANYESEA_AI_OPTION'), WANYESEA_AI_OPTION);
$check('主文件 basename', wanyesea_ai_plugin_basename() === 'WanYesea-AI/wanyesea-ai.php', wanyesea_ai_plugin_basename());

echo "\n[函数]\n";
$check('wanyesea_ai_get_option()', function_exists('wanyesea_ai_get_option'));
$check('WanYesea_AI() 旧入口保留', function_exists('WanYesea_AI'));
$check('wanyesea_ai_is_zibll_active() 模块已加载', function_exists('wanyesea_ai_is_zibll_active'));
$check('wanyesea_ai_sanitize_options() 后台已加载', function_exists('wanyesea_ai_sanitize_options'));

echo "\n[类]\n";
$classes = array_values(
    array_filter(
        get_declared_classes(),
        static function ($c) {
            return strpos($c, 'WanYesea_AI_') === 0;
        }
    )
);
$check('WanYesea_AI_* 类已声明', count($classes) >= 30, count($classes) . ' 个');
$check('WanYesea_AI_Config', class_exists('WanYesea_AI_Config'));
$check('WanYesea_AI_Connectors', class_exists('WanYesea_AI_Connectors'));
$check('无残留旧前缀 Wanyesea_AI_', !in_array('Wanyesea_AI_Config', $classes, true));

echo "\n[钩子]\n";
$hook_count = count($GLOBALS['wya_hooks']);
$check('已注册钩子种类', $hook_count >= 40, $hook_count . ' 个 tag');

echo "\n[P0 供应商行为]\n";

$base_cases = array(
    'https://host/openai/v1'                        => 'https://host/openai/v1',
    'https://host/openai'                           => 'https://host/openai/v1',
    'https://generativelanguage.googleapis.com/v1beta' => 'https://generativelanguage.googleapis.com/v1beta',
    'http://localhost:3000'                         => 'http://localhost:3000/v1',
    'http://127.0.0.1:8080/v1'                      => 'http://127.0.0.1:8080/v1',
    'http://192.168.1.8:3000'                       => 'http://192.168.1.8:3000/v1',
);
foreach ($base_cases as $input => $expected) {
    $GLOBALS['wya_options'][WanYesea_AI_Gateway_Settings::OPTION_KEY] = array(
        'relays' => array(array(
            'key'      => 'default',
            'enabled'  => true,
            'name'     => 'test',
            'site_url' => $input,
            'mode'     => 'openai',
            'api_key'  => 'test-key',
            'models'   => array(),
        )),
    );
    $actual = WanYesea_AI_Gateway_Settings::api_base_url('default');
    $check('Base URL ' . $input, $actual === $expected, $actual);
}

$local = WanYesea_AI_Gateway_Settings::normalize_site_url('http://127.0.0.1:8080/v1?x=1');
$check('本地网关地址可保存且去查询串', $local === 'http://127.0.0.1:8080/v1', $local);

$cap_cases = array(
    'text-embedding-3-small' => array('embedding'),
    'rerank-v1'              => array('rerank'),
    'whisper-1'              => array('audio'),
    'dall-e-3'               => array('image', 'text'),
    'totally-new-model'      => array('unknown'),
);
foreach ($cap_cases as $model => $expected) {
    $actual = WanYesea_AI_Provider_Models::infer_capabilities($model);
    $check('能力识别 ' . $model, $actual === $expected, implode(',', $actual));
}

$nvidia_cap_cases = array(
    'meta/llama-3.1-8b-instruct'                     => array('text'),
    'nvidia/nv-embedqa-mistral-7b-v2'                => array('embedding'),
    'nvidia/llama-3.2-nv-rerankqa-1b-v2'             => array('rerank'),
    'nvidia/parakeet-tdt-0.6b-v2'                    => array('audio'),
    'meta/llama-3.2-11b-vision-instruct'             => array('text', 'vision'),
    'nvidia/stable-diffusion-xl'                     => array('image', 'text'),
    'nvidia/llama-3.2-nemoretriever-1b-vlm-embed-v1' => array('embedding'),
    'nvidia/llama-nemotron-embed-vl-1b-v2'           => array('embedding'),
    'nvidia/nvclip'                                  => array('embedding'),
    'nvidia/nemotron-4-340b-reward'                  => array('rerank'),
    'nvidia/ai-synthetic-video-detector'             => array('vision'),
    'nvidia/nemotron-parse-2.0'                      => array('text', 'vision'),
    'nvidia/ising-calibration-1.5-31b'               => array('text'),
    'nvidia/riva-translate-4b-instruct-v2'           => array('text'),
    'google/diffusiongemma-26b-a4b-it'               => array('text'),
);
foreach ($nvidia_cap_cases as $model => $expected) {
    $actual = WanYesea_AI_Provider_Models::infer_capabilities_for_provider('nvidia', $model);
    $check('NVIDIA capability ' . $model, $actual === $expected, implode(',', $actual));
}

$nvidia_bucket_cases = array(
    array('meta/llama-3.1-8b-instruct', 'text', array('text')),
    array('meta/llama-3.2-11b-vision-instruct', 'text', array('text')),
    array('nvidia/stable-diffusion-xl', 'image', array('image')),
    array('nvidia/nv-embedqa-mistral-7b-v2', 'other', array('embedding')),
    array('nvidia/llama-3.2-nv-rerankqa-1b-v2', 'other', array('rerank')),
    array('nvidia/parakeet-tdt-0.6b-v2', 'other', array('audio')),
);
foreach ($nvidia_bucket_cases as $case) {
    $actual = WanYesea_AI_Provider_Models::capabilities_for_probe_bucket($case[0], $case[1], 'nvidia');
    $check(
        'NVIDIA probe bucket ' . $case[0] . ' / ' . $case[1],
        $actual === $case[2],
        implode(',', $actual)
    );
}

$probe_bucket_cases = array(
    array('some-chat-model', 'text', array('text')),
    array('dall-e-3', 'image', array('image')),
    array('text-embedding-3-small', 'other', array('embedding')),
    array('totally-new-model', 'other', array('unknown')),
);
foreach ($probe_bucket_cases as $case) {
    $actual = WanYesea_AI_Provider_Models::capabilities_for_probe_bucket($case[0], $case[1]);
    $check(
        '探测分桶能力 ' . $case[0] . ' / ' . $case[1],
        $actual === $case[2],
        implode(',', $actual)
    );
}

$non_text_cases = array(
    'text-embedding-3-small' => true,
    'rerank-v1'              => true,
    'whisper-1'              => true,
    'dall-e-3'               => false,
    'gpt-4o'                 => false,
    'totally-new-model'      => false,
);
foreach ($non_text_cases as $model => $expected) {
    $actual = WanYesea_AI_Provider_Models::is_definitely_non_text_model($model);
    $check('明确非文本判定 ' . $model, $actual === $expected, $actual ? 'true' : 'false');
}

WanYesea_AI_Provider_Models::set_fetched('unknown-test', array(
    array('id' => 'totally-new-model', 'capabilities' => array('unknown')),
), true);
$check(
    '未知模型不进入文本路由',
    WanYesea_AI_Provider_Models::active_ids('unknown-test', 'text') === array()
);

WanYesea_AI_Provider_Models::set_fetched('probe-bucket-test', array(
    array(
        'id'           => 'some-chat-model',
        'capabilities' => WanYesea_AI_Provider_Models::capabilities_for_probe_bucket('some-chat-model', 'text'),
    ),
    array(
        'id'           => 'text-embedding-3-small',
        'capabilities' => WanYesea_AI_Provider_Models::capabilities_for_probe_bucket('text-embedding-3-small', 'other'),
    ),
), true);
$check(
    '文本分桶模型进入文本路由',
    WanYesea_AI_Provider_Models::active_ids('probe-bucket-test', 'text') === array('some-chat-model')
);

// 旧 NVIDIA 缓存只有 legacy/unknown，flush 后应按模型 ID 重新推断。
$GLOBALS['wya_options'][WanYesea_AI_Provider_Models::OPTION_KEY]['nvidia'] = array(
    'fetched_at' => time(),
    'models'     => array(
        array(
            'id'                  => 'meta/llama-3.1-8b-instruct',
            'capabilities'        => array('unknown'),
            'capabilities_source' => 'legacy',
        ),
        array(
            'id'                  => 'nvidia/nv-embedqa-mistral-7b-v2',
            'capabilities'        => array('unknown'),
            'capabilities_source' => 'legacy',
        ),
        array(
            'id'                  => 'meta/llama-3.2-11b-vision-instruct',
            'capabilities'        => array('unknown'),
            'capabilities_source' => 'legacy',
        ),
        array(
            'id'                  => 'nvidia/stable-diffusion-xl',
            'capabilities'        => array('unknown'),
            'capabilities_source' => 'legacy',
        ),
        array(
            'id'                  => 'nvidia/custom-chat',
            'capabilities'        => array('text'),
            'capabilities_source' => 'manual',
        ),
    ),
    'enabled' => null,
);
WanYesea_AI_Provider_Models::flush();
$nvidia_legacy_models = array();
foreach (WanYesea_AI_Provider_Models::fetched('nvidia') as $model) {
    $nvidia_legacy_models[$model['id']] = $model;
}
$check(
    'NVIDIA legacy unknown 自动重新推断',
    isset($nvidia_legacy_models['meta/llama-3.1-8b-instruct'])
        && $nvidia_legacy_models['meta/llama-3.1-8b-instruct']['capabilities'] === array('text')
        && $nvidia_legacy_models['meta/llama-3.1-8b-instruct']['capabilities_source'] === 'inferred',
    isset($nvidia_legacy_models['meta/llama-3.1-8b-instruct'])
        ? implode(',', $nvidia_legacy_models['meta/llama-3.1-8b-instruct']['capabilities'])
            . ' / ' . $nvidia_legacy_models['meta/llama-3.1-8b-instruct']['capabilities_source']
        : ''
);
$check(
    'NVIDIA legacy embedding 重新推断',
    isset($nvidia_legacy_models['nvidia/nv-embedqa-mistral-7b-v2'])
        && $nvidia_legacy_models['nvidia/nv-embedqa-mistral-7b-v2']['capabilities'] === array('embedding')
        && $nvidia_legacy_models['nvidia/nv-embedqa-mistral-7b-v2']['capabilities_source'] === 'inferred',
    isset($nvidia_legacy_models['nvidia/nv-embedqa-mistral-7b-v2'])
        ? implode(',', $nvidia_legacy_models['nvidia/nv-embedqa-mistral-7b-v2']['capabilities'])
        : ''
);
$check(
    'NVIDIA 手工能力不被覆盖',
    isset($nvidia_legacy_models['nvidia/custom-chat'])
        && $nvidia_legacy_models['nvidia/custom-chat']['capabilities'] === array('text')
        && $nvidia_legacy_models['nvidia/custom-chat']['capabilities_source'] === 'manual',
    isset($nvidia_legacy_models['nvidia/custom-chat'])
        ? $nvidia_legacy_models['nvidia/custom-chat']['capabilities_source']
        : ''
);
$check(
    'NVIDIA active_ids 文本桶含文本与视觉、排除向量/重排/音频',
    WanYesea_AI_Provider_Models::active_ids('nvidia', 'text') === array(
        'meta/llama-3.1-8b-instruct',
        'meta/llama-3.2-11b-vision-instruct',
        'nvidia/stable-diffusion-xl',
        'nvidia/custom-chat',
    ),
    implode(',', WanYesea_AI_Provider_Models::active_ids('nvidia', 'text'))
);

$nvidia_payload = array(
    'data' => array(
        array('id' => 'meta/llama-3.1-8b-instruct', 'object' => 'model', 'owned_by' => 'nvidia'),
        array('id' => 'meta/llama-3.2-11b-vision-instruct', 'object' => 'model', 'owned_by' => 'nvidia'),
        array('id' => 'nvidia/stable-diffusion-xl', 'object' => 'model', 'owned_by' => 'nvidia'),
        array('id' => 'nvidia/nv-embedqa-mistral-7b-v2', 'object' => 'model', 'owned_by' => 'nvidia'),
        array('id' => 'nvidia/llama-3.2-nv-rerankqa-1b-v2', 'object' => 'model', 'owned_by' => 'nvidia'),
        array('id' => 'nvidia/parakeet-tdt-0.6b-v2', 'object' => 'model', 'owned_by' => 'nvidia'),
    ),
);
$nvidia_classified = wanyesea_ai_probe_classify_models_from_payload($nvidia_payload, 'nvidia');
$check(
    'NVIDIA 仅 ID 的 /models payload 文本分桶',
    $nvidia_classified['text'] === array(
        'meta/llama-3.1-8b-instruct',
        'meta/llama-3.2-11b-vision-instruct',
        'nvidia/stable-diffusion-xl',
    ),
    implode(',', $nvidia_classified['text'])
);
$check(
    'NVIDIA 仅 ID 的 /models payload 图像分桶',
    $nvidia_classified['image'] === array('nvidia/stable-diffusion-xl'),
    implode(',', $nvidia_classified['image'])
);
$check(
    'NVIDIA 仅 ID 的 /models payload 其它分桶',
    $nvidia_classified['other'] === array(
        'nvidia/nv-embedqa-mistral-7b-v2',
        'nvidia/llama-3.2-nv-rerankqa-1b-v2',
        'nvidia/parakeet-tdt-0.6b-v2',
    ),
    implode(',', $nvidia_classified['other'])
);
$nvidia_detail_sources = array();
foreach ($nvidia_classified['details'] as $detail) {
    $nvidia_detail_sources[$detail['id']] = $detail['capabilities_source'] ?? '';
}
$check(
    'NVIDIA 探测详情写入 inferred 来源',
    !in_array('', $nvidia_detail_sources, true)
        && !in_array('unknown', $nvidia_detail_sources, true)
        && $nvidia_detail_sources['meta/llama-3.1-8b-instruct'] === 'inferred',
    implode(',', array_unique(array_values($nvidia_detail_sources)))
);

WanYesea_AI_Provider_Models::add_manual('unknown-test', 'manual-chat', array('text', 'vision'));
$manual_models = WanYesea_AI_Provider_Models::fetched('unknown-test');
$manual_caps   = array();
foreach ($manual_models as $model) {
    if ($model['id'] === 'manual-chat') {
        $manual_caps = $model['capabilities'];
    }
}
$check('手工模型可显式指定能力', $manual_caps === array('text', 'vision'), implode(',', $manual_caps));

WanYesea_AI_Provider_Models::set_capabilities('unknown-test', 'manual-chat', array('embedding'));
$manual_models = WanYesea_AI_Provider_Models::fetched('unknown-test');
$manual_caps   = array();
foreach ($manual_models as $model) {
    if ($model['id'] === 'manual-chat') {
        $manual_caps = $model['capabilities'];
    }
}
$check('已有模型能力可编辑', $manual_caps === array('embedding'), implode(',', $manual_caps));

$unknown_relay_caps = WanYesea_AI_Gateway_Settings::capabilities_to_legacy(array('embedding'));
$check('embedding 不映射为文本网关能力', $unknown_relay_caps === array('unknown'), implode(',', $unknown_relay_caps));
$legacy_text_alias = WanYesea_AI_Gateway_Settings::capabilities_to_legacy(array('text_generation', 'chat'));
$check(
    'text_generation/chat 别名映射为文本网关能力',
    $legacy_text_alias === array('text_generation'),
    implode(',', $legacy_text_alias)
);

$GLOBALS['wya_options'][WanYesea_AI_Provider_Accounts::OPTION_KEY] = array(
    'legacy-provider' => array(
        array('key' => 'legacy-key', 'label' => '旧密钥'),
    ),
);
WanYesea_AI_Provider_Accounts::flush();
$first  = WanYesea_AI_Provider_Accounts::get('legacy-provider');
WanYesea_AI_Provider_Accounts::flush();
$second = WanYesea_AI_Provider_Accounts::get('legacy-provider');
$check(
    '旧账号缺 ID 时生成稳定 ID',
    isset($first[0]['id'], $second[0]['id']) && $first[0]['id'] === $second[0]['id'],
    isset($first[0]['id']) ? $first[0]['id'] : ''
);
$persisted_id = isset($GLOBALS['wya_options'][WanYesea_AI_Provider_Accounts::OPTION_KEY]['legacy-provider'][0]['id'])
    ? $GLOBALS['wya_options'][WanYesea_AI_Provider_Accounts::OPTION_KEY]['legacy-provider'][0]['id']
    : '';
$check(
    '旧账号生成的 ID 已写回选项',
    isset($first[0]['id']) && $persisted_id === $first[0]['id'],
    $persisted_id
);

$GLOBALS['wya_options'][WanYesea_AI_Provider_Models::OPTION_KEY] = array();
WanYesea_AI_Provider_Models::flush();
$GLOBALS['wya_options'][WanYesea_AI_Gateway_Settings::OPTION_KEY] = array(
    'relays' => array(
        array(
            'key' => 'default', 'enabled' => true, 'name' => 'Google 测试',
            'site_url' => 'https://generativelanguage.googleapis.com/v1beta',
            'mode' => 'openai', 'api_key' => 'google-key', 'models' => array(),
        ),
    ),
);
$GLOBALS['wya_options'][WanYesea_AI_Provider_Settings::NAMES_KEY] = array();
$GLOBALS['wya_options'][WanYesea_AI_Provider_Settings::FLAGS_KEY] = array();
wanyesea_ai_provider_registry_flush();
$slots_before = count(WanYesea_AI_Gateway_Settings::get_slots());
$dup = WanYesea_AI_Provider_Settings::duplicate('google');
$check('Google 原生 Provider 复制返回 WP_Error', is_wp_error($dup));
$check(
    'Google 原生复制失败时不创建新 Provider',
    count(WanYesea_AI_Gateway_Settings::get_slots()) === $slots_before
);

echo "\n[入站边界与路由]\n";

$gateway_uri_positive = array(
    '/wp-json/wanyesea-gateway/v1/chat/completions',
    '/sub/wp-json/wanyesea-gateway/v1/models',
    '/index.php?rest_route=/wanyesea-gateway/v1/messages',
    '/index.php?rest_route=%2Fwanyesea-gateway%2Fv1%2Fchat%2Fcompletions',
);
foreach ($gateway_uri_positive as $uri) {
    $check(
        '识别网关 REST URI ' . $uri,
        WanYesea_AI_Gateway_Inbound::is_gateway_request_uri($uri)
    );
}

$gateway_uri_negative = array(
    '/blog/wanyesea-gateway/v1/chat/completions',
    '/wp-json/other/v1/wanyesea-gateway/v1/chat',
    '/index.php?rest_route=/other/wanyesea-gateway/v1',
    '/wp-json/wanyesea-gateway/v10/models',
);
foreach ($gateway_uri_negative as $uri) {
    $check(
        '拒绝非网关 REST URI ' . $uri,
        !WanYesea_AI_Gateway_Inbound::is_gateway_request_uri($uri)
    );
}

$GLOBALS['wya_options'][WanYesea_AI_Gateway_Settings::OPTION_KEY] = array(
    'relays' => array(
        array(
            'key'      => 'default',
            'enabled'  => true,
            'name'     => '测试网关',
            'site_url' => 'https://gateway.example.com',
            'mode'     => 'openai',
            'api_key'  => 'test-key',
            'models'   => array(),
        ),
    ),
);
$GLOBALS['wya_options'][WanYesea_AI_Provider_Models::OPTION_KEY] = array();
$GLOBALS['wya_options'][WanYesea_AI_Provider_Settings::NAMES_KEY] = array();
$GLOBALS['wya_options'][WanYesea_AI_Provider_Settings::FLAGS_KEY] = array();
WanYesea_AI_Provider_Models::flush();
WanYesea_AI_Provider_Accounts::flush();
wanyesea_ai_provider_registry_flush();

$gateway_provider_id = WanYesea_AI_Gateway_Settings::provider_id_for_slot('default');

// 出站网关预置目录：选一个就填好名称 / 协议 / 根地址，只差 API Key。
$gateway_presets = WanYesea_AI_Gateway_Settings::presets();
$check('出站网关预置目录非空', is_array($gateway_presets) && $gateway_presets !== array(), count($gateway_presets) . ' 项');
$check(
    '预置项包含必填字段',
    is_array($gateway_presets) && count(array_filter($gateway_presets, static function ($p) {
        return is_array($p)
            && isset($p['name'], $p['base_url'], $p['mode'])
            && (string) $p['name'] !== ''
            && (string) $p['base_url'] !== '';
    })) === count($gateway_presets)
);
$check('未知预置 id 返回空数组', WanYesea_AI_Gateway_Settings::preset('__missing__') === array());

$preset_relay = array(
    'key'      => 'one-api',
    'enabled'  => true,
    'name'     => 'One API',
    'site_url' => 'https://your-one-api.com',
    'mode'     => 'openai',
    'api_key'  => 'preset-key',
    'models'   => array(),
);
$preset_saved = WanYesea_AI_Gateway_Settings::merge_relays_for_save(array($preset_relay, $preset_relay));
$preset_keys  = array();
foreach ($preset_saved as $relay) {
    $preset_keys[] = $relay['key'];
}
$check(
    '同一预置重复添加会拆成不同 slot',
    count($preset_keys) === 2 && $preset_keys[0] !== $preset_keys[1],
    implode(',', $preset_keys)
);
$check(
    '重复预置的第二条沿用预置根地址',
    (string) $preset_saved[1]['site_url'] === 'https://your-one-api.com'
);
$check(
    '预置 slot id 未被占用时原样返回',
    WanYesea_AI_Gateway_Settings::free_slot_id('one-api') === 'one_api'
);

// 出站网关：slot 的启用开关必须同步到 Provider flag，否则界面显示已启用、
// 注册表却按 flag=false 把它挡在外面，观感就是「启用后保存无效」。
WanYesea_AI_Provider_Settings::set_enabled($gateway_provider_id, false);
WanYesea_AI_Gateway_Settings::update_slot('default', array('enabled' => true));
$check(
    '出站网关启用 slot 后同步 Provider flag',
    WanYesea_AI_Provider_Settings::is_enabled($gateway_provider_id)
);
$check(
    '注册表认定出站网关已启用',
    WanYesea_AI_Provider_Registry::get($gateway_provider_id)['enabled'] === true
);

WanYesea_AI_Gateway_Settings::update_slot('default', array('enabled' => false));
$check(
    '停用 slot 后同步关闭 Provider flag',
    !WanYesea_AI_Provider_Settings::is_enabled($gateway_provider_id)
);
$check(
    '注册表认定出站网关已停用',
    WanYesea_AI_Provider_Registry::get($gateway_provider_id)['enabled'] === false
);

WanYesea_AI_Gateway_Settings::update_slot('default', array('enabled' => true));

$invalid_provider = WanYesea_AI_Router::resolve('text', array(
    'provider_hint' => 'missing-provider',
    'model_hint'    => 'custom-chat',
));
$check(
    'Router 拒绝不存在的显式 Provider',
    is_wp_error($invalid_provider)
        && $invalid_provider->get_error_code() === 'wanyesea_ai_provider_not_found'
);

$empty_pool_route = WanYesea_AI_Router::resolve('text', array(
    'provider_hint' => $gateway_provider_id,
    'model_hint'    => 'custom-chat',
));
$check(
    '模型池为空时允许显式模型',
    is_array($empty_pool_route)
        && $empty_pool_route['provider_id'] === $gateway_provider_id
        && $empty_pool_route['model_id'] === 'custom-chat'
);

WanYesea_AI_Provider_Models::set_fetched($gateway_provider_id, array(
    array('id' => 'pool-chat', 'capabilities' => array('text')),
    array('id' => 'comment-chat', 'capabilities' => array('text')),
    array('id' => 'unknown-model', 'capabilities' => array('unknown')),
), true);

$outside_pool_route = WanYesea_AI_Router::resolve('text', array(
    'provider_hint' => $gateway_provider_id,
    'model_hint'    => 'outside-chat',
));
$check(
    '模型池非空时拒绝池外模型',
    is_wp_error($outside_pool_route)
        && $outside_pool_route->get_error_code() === 'wanyesea_ai_model_not_routable'
);

$unknown_route = WanYesea_AI_Router::resolve('text', array(
    'provider_hint' => $gateway_provider_id,
    'model_hint'    => 'unknown-model',
));
$check(
    '显式 unknown 不进入文本路由',
    is_wp_error($unknown_route)
        && $unknown_route->get_error_code() === 'wanyesea_ai_model_not_routable'
);

WanYesea_AI_Router::save(array(
    'default'   => array(
        'text'  => array('provider' => '', 'model' => ''),
        'image' => array('provider' => '', 'model' => ''),
    ),
    'overrides' => array(
        array(
            'match'      => 'source',
            'value'      => 'draft',
            'capability' => 'text',
            'provider'   => $gateway_provider_id,
            'model'      => 'pool-chat',
            'enabled'    => 1,
        ),
        array(
            'match'      => 'source',
            'value'      => 'comment',
            'capability' => 'text',
            'provider'   => $gateway_provider_id,
            'model'      => 'comment-chat',
            'enabled'    => 1,
        ),
    ),
));

$draft_source_route = WanYesea_AI_Router::resolve('text', array('source' => 'draft'));
$check(
    'Router source=draft 命中草稿覆盖',
    is_array($draft_source_route)
        && $draft_source_route['provider_id'] === $gateway_provider_id
        && $draft_source_route['model_id'] === 'pool-chat'
);

$comment_source_route = WanYesea_AI_Router::resolve('text', array('source' => 'comment'));
$check(
    'Router source=comment 命中评论覆盖',
    is_array($comment_source_route)
        && $comment_source_route['provider_id'] === $gateway_provider_id
        && $comment_source_route['model_id'] === 'comment-chat'
);

$explicit_override_route = WanYesea_AI_Router::resolve('text', array(
    'source'        => 'draft',
    'provider_hint' => $gateway_provider_id,
    'model_hint'    => 'outside-chat',
));
$check(
    '显式池外模型不被 source 覆盖改投',
    is_wp_error($explicit_override_route)
        && $explicit_override_route->get_error_code() === 'wanyesea_ai_model_not_routable'
);

$explicit_missing_route = WanYesea_AI_Router::resolve('text', array(
    'source'        => 'draft',
    'provider_hint' => 'missing-provider',
    'model_hint'    => 'pool-chat',
));
$check(
    '显式错误 Provider 不被 source 覆盖改投',
    is_wp_error($explicit_missing_route)
        && $explicit_missing_route->get_error_code() === 'wanyesea_ai_provider_not_found'
);

delete_option(WanYesea_AI_Router::OPTION_KEY);

$finish_state = array();
$finish_first = WanYesea_AI_Gateway_Protocols::encode_finish_once(
    'openai',
    'pool-chat',
    $finish_state,
    array('reason' => 'stop')
);
$finish_second = WanYesea_AI_Gateway_Protocols::encode_finish_once(
    'openai',
    'pool-chat',
    $finish_state,
    array('reason' => 'stop')
);
$check(
    'OpenAI finish 事件只发送一次',
    strpos($finish_first, 'finish_reason') !== false && $finish_second === ''
);

$finish_state = array();
$finish_first = WanYesea_AI_Gateway_Protocols::encode_finish_once(
    'anthropic',
    'pool-chat',
    $finish_state,
    array('reason' => 'stop')
);
$finish_second = WanYesea_AI_Gateway_Protocols::encode_finish_once(
    'anthropic',
    'pool-chat',
    $finish_state,
    array('reason' => 'stop')
);
$check(
    'Anthropic finish 事件只发送一次',
    strpos($finish_first, 'message_delta') !== false && $finish_second === ''
);

echo "\n[Provider 配置备份]\n";

$provider_backup_options = array(
    'provider_accounts' => WanYesea_AI_Provider_Accounts::OPTION_KEY,
    'provider_models'   => WanYesea_AI_Provider_Models::OPTION_KEY,
    'provider_flags'    => WanYesea_AI_Provider_Settings::FLAGS_KEY,
    'provider_names'    => WanYesea_AI_Provider_Settings::NAMES_KEY,
);
$provider_backup_originals = array();
foreach ($provider_backup_options as $option_name) {
    $provider_backup_originals[$option_name] = array(
        'exists' => array_key_exists($option_name, $GLOBALS['wya_options']),
        'value'  => get_option($option_name, null),
    );
}

$provider_backup_values = array(
    'provider_accounts' => array(
        'backup-test-provider' => array(
            array(
                'id'     => 'acc_backup_test',
                'label'  => '备份测试密钥',
                'key'    => 'backup-test-key',
                'status' => 'active',
            ),
        ),
    ),
    'provider_models' => array(
        'backup-test-provider' => array(
            'fetched_at' => 1234567890,
            'models'     => array(
                array('id' => 'backup-chat', 'capabilities' => array('text')),
            ),
            'enabled'    => array('backup-chat'),
        ),
    ),
    'provider_flags' => array('backup-test-provider' => true),
    'provider_names' => array('backup-test-provider' => '备份测试供应商'),
);

foreach ($provider_backup_values as $snapshot_key => $value) {
    update_option($provider_backup_options[$snapshot_key], $value, false);
}

$provider_snapshot = wanyesea_ai_backup_gateway_snapshot();
$snapshot_has_all = true;
foreach ($provider_backup_values as $snapshot_key => $value) {
    if (!isset($provider_snapshot[$snapshot_key]) || $provider_snapshot[$snapshot_key] !== $value) {
        $snapshot_has_all = false;
    }
}
$check('Provider 四项配置均进入备份快照', $snapshot_has_all);

foreach ($provider_backup_options as $option_name) {
    update_option($option_name, array('tampered' => true), false);
}
wanyesea_ai_backup_restore_gateway($provider_snapshot);

$restore_ok = true;
foreach ($provider_backup_values as $snapshot_key => $value) {
    if (get_option($provider_backup_options[$snapshot_key], null) !== $value) {
        $restore_ok = false;
    }
}
$check('Provider 四项配置可从备份恢复', $restore_ok);

foreach ($provider_backup_originals as $option_name => $original) {
    if (!empty($original['exists'])) {
        update_option($option_name, $original['value'], false);
    } else {
        delete_option($option_name);
    }
}
WanYesea_AI_Provider_Accounts::flush();
WanYesea_AI_Provider_Models::flush();
wanyesea_ai_provider_registry_flush();

echo "\n[备份逻辑]\n";

$opt_key = wanyesea_ai_option_name();
$bak_key = wanyesea_ai_backup_option_key();

// 基线：启用保存时自动备份，手动保留 10 / 自动保留 5。
$GLOBALS['wya_options'][$opt_key] = array(
    'backup_auto_on_save' => 1,
    'backup_keep_manual'  => 10,
    'backup_keep_auto'    => 5,
    'relay_enabled'       => 1,
);
$GLOBALS['wya_options'][$bak_key] = array();
wanyesea_ai_reset_cache();

// 1) 手动备份写入
$r1 = wanyesea_ai_backup_add('手动备份', 'manual');
$check('手动备份创建成功', $r1['created'] === true);
$check('手动备份标记 kind=manual', wanyesea_ai_backup_kind_of($GLOBALS['wya_options'][$bak_key][$r1['key']]) === 'manual');

// 2) 内容未变 → 自动备份应去重跳过
$r2 = wanyesea_ai_backup_add('定时自动备份', 'auto');
$check('自动备份去重（内容未变时跳过）', $r2['skipped'] === true);

// 3) 内容变更 → 自动备份应写入
$GLOBALS['wya_options'][$opt_key]['relay_enabled'] = 0;
wanyesea_ai_reset_cache();
$r3 = wanyesea_ai_backup_add('定时自动备份', 'auto');
$check('内容变更后自动备份写入', $r3['created'] === true);
$check('自动备份标记 kind=auto', wanyesea_ai_backup_kind_of($GLOBALS['wya_options'][$bak_key][$r3['key']]) === 'auto');

// 4) 分类保留：造 15 手动 + 8 自动，应裁剪为 10 + 5
$mock = array();
for ($i = 1; $i <= 15; $i++) {
    $k            = sprintf('2026-01-01 00:%02d:00', $i);
    $mock[$k]     = array('time' => $k, 'type' => '手动备份', 'kind' => 'manual', 'options' => array('n' => $i));
}
for ($i = 1; $i <= 8; $i++) {
    $k        = sprintf('2026-01-02 00:%02d:00', $i);
    $mock[$k] = array('time' => $k, 'type' => '定时自动备份', 'kind' => 'auto', 'options' => array('n' => $i));
}
$pruned = wanyesea_ai_backup_prune($mock);
$m_count = 0;
$a_count = 0;
foreach ($pruned as $item) {
    if (wanyesea_ai_backup_kind_of($item) === 'auto') {
        $a_count++;
    } else {
        $m_count++;
    }
}
$check('手动备份裁剪至 10 份', $m_count === 10, $m_count . ' 份');
$check('自动备份裁剪至 5 份', $a_count === 5, $a_count . ' 份');

// 5) 历史数据兼容：无 kind 字段时按 type 文案推断
$check('无 kind 时按 type 推断（含「自动」）', wanyesea_ai_backup_kind_of(array('type' => '恢复前自动备份')) === 'auto');
$check('无 kind 时按 type 推断（手动）', wanyesea_ai_backup_kind_of(array('type' => '手动备份')) === 'manual');

// 6) 同一秒内重复写入不覆盖
$GLOBALS['wya_options'][$bak_key] = array();
wanyesea_ai_reset_cache();
$k_dup = date('Y-m-d H:i:s');
$GLOBALS['wya_options'][$bak_key][$k_dup] = array('time' => $k_dup, 'type' => '手动备份', 'kind' => 'manual', 'options' => array('x' => 1));
$r6 = wanyesea_ai_backup_add('手动备份', 'manual');
$check('同秒冲突不覆盖既有条目', isset($GLOBALS['wya_options'][$bak_key][$k_dup]));

/* ------------------------------------------------------------------
 * 7) 模型白名单不能把真实模型挡在门外
 *
 * 背景：`preferred_model_hint` 一度是唯一的「已知模型」来源，而那张表同时被当作
 * 白名单（`wanyesea_ai_text_developer_model_pair_is_allowed()`）。厂商下线 hint
 * 里那个模型后（SenseNova 6.7 → 6.8），真实模型全被拒绝，管理员在开发者模式里
 * 选任何模型都会被 sanitize 悄悄改写成那个死 ID，生成时 404。
 *
 * 这里钉死两条：
 *   - 模型库里有真实模型时，清单必须来自模型库，而不是配置里的单个 hint；
 *   - 清单为空（完全不知道有哪些模型）时必须**放行**，不能拿空表当白名单。
 * ------------------------------------------------------------------ */

echo "\n[模型清单与白名单]\n";

// API Key 存在插件主选项里，字段名由 option_field_id() 决定。
$GLOBALS['wya_options'][wanyesea_ai_option_name()] = array(
    WanYesea_AI_Custom_Connectors::option_field_id('sensenova') => 'test-key',
);
wanyesea_ai_reset_cache();

WanYesea_AI_Provider_Models::set_fetched('sensenova', array(
    array('id' => 'sensenova-6.8-flash-lite', 'capabilities' => array('text')),
    array('id' => 'kimi-k3', 'capabilities' => array('text')),
    array('id' => 'sensenova-u1.5-lite', 'capabilities' => array('image', 'text')),
), true);

$known = wanyesea_ai_custom_provider_known_text_model_ids('sensenova');
$check('已知模型来自模型库', in_array('sensenova-6.8-flash-lite', $known, true), implode(',', $known));
$check('已知模型不止配置里的那一个', count($known) > 1, count($known) . ' 个');

// 厂商下线的旧模型不该再被当成默认值吐出来。
$hint = wanyesea_ai_get_text_model_hint_for_provider('sensenova');
$check('默认模型不再是已下线的旧 ID', $hint !== 'sensenova-6.7-flash-lite', $hint);

// 真实模型必须通过白名单；出图模型仍要拒绝用于文本。
$check('真实模型通过白名单', wanyesea_ai_text_developer_model_pair_is_allowed('sensenova', 'kimi-k3'));
$check(
    '出图模型仍被拒绝用于文本',
    !wanyesea_ai_text_developer_model_pair_is_allowed('sensenova', 'sensenova-u1.5-lite')
);

// 开发者选项清洗不能把合法模型改写成别的模型。
$clean = wanyesea_ai_sanitize_text_feature_developer_option(
    array('provider' => 'sensenova', 'model' => 'kimi-k3')
);
$check('清洗后保留管理员选的合法模型', $clean['model'] === 'kimi-k3', $clean['model']);

/*
 * 模型库有数据时，勾选结果是权威清单：
 *   - 只勾选文本模型时，不能再用 SenseNova 静态出图兜底；
 *   - 全部取消勾选时，Provider 不应再被注册表列为文本可用。
 */
WanYesea_AI_Provider_Models::set_enabled('sensenova', array(
    'sensenova-6.8-flash-lite',
    'kimi-k3',
));
$text_only_image_hint = wanyesea_ai_get_image_model_hint_for_provider('sensenova');
$check('仅启用文本模型时出图 hint 为空', $text_only_image_hint === '', $text_only_image_hint);

WanYesea_AI_Provider_Models::set_enabled('sensenova', array());
wanyesea_ai_provider_registry_flush();

$disabled_known = wanyesea_ai_custom_provider_known_text_model_ids('sensenova');
$disabled_hint  = wanyesea_ai_get_text_model_hint_for_provider('sensenova');
$disabled_draft_hint = wanyesea_ai_post_draft_provider_model_hint('sensenova');
$disabled_clean = wanyesea_ai_sanitize_text_feature_developer_option(
    array('provider' => 'sensenova', 'model' => 'kimi-k3')
);
$sensenova_provider = WanYesea_AI_Provider_Registry::get('sensenova');

$check('全部取消勾选后已知文本模型为空', $disabled_known === array(), implode(',', $disabled_known));
$check('全部取消勾选后文本 hint 为空', $disabled_hint === '', $disabled_hint);
$check('全部取消勾选后草稿 hint 为空', $disabled_draft_hint === '', $disabled_draft_hint);
$check(
    '全部取消勾选后白名单拒绝原模型',
    !wanyesea_ai_text_developer_model_pair_is_allowed('sensenova', 'kimi-k3')
);
$check(
    '全部取消勾选后开发者选项清空',
    $disabled_clean === array('provider' => '', 'model' => ''),
    $disabled_clean['provider'] . '/' . $disabled_clean['model']
);
$check(
    '全部取消勾选后注册表不声明文本能力',
    is_array($sensenova_provider)
        && !WanYesea_AI_Provider_Registry::provider_supports($sensenova_provider, 'text')
);
$check(
    '全部取消勾选后不进入文本可用列表',
    !in_array('sensenova', WanYesea_AI_Provider_Registry::available_provider_ids('text'), true)
);
$check(
    '全部取消勾选后模型不出现在 /models',
    !in_array('kimi-k3', WanYesea_AI_Provider_Registry::all_model_ids('text'), true)
);

/*
 * 兜底行为：模型库清空后，清单退回配置里的默认值（仍非空），
 * 此时不认识的模型应当被拒绝 —— 白名单非空时它是有意义的。
 */
$GLOBALS['wya_options'][WanYesea_AI_Provider_Models::OPTION_KEY] = array();
WanYesea_AI_Provider_Models::flush();
wanyesea_ai_reset_cache();

$fallback_known = wanyesea_ai_custom_provider_known_text_model_ids('sensenova');
$check('模型库清空后退回配置默认值', $fallback_known === array('sensenova-6.8-flash-lite'), implode(',', $fallback_known));
$check(
    '清单非空时，不认识的模型仍被拒绝',
    !wanyesea_ai_text_developer_model_pair_is_allowed('sensenova', 'brand-new-model')
);

/*
 * 没有 Key 时已知清单为空；真正的生成白名单仍会先因无 Key 拒绝，
 * 不会把「未知清单」误当成「任意模型都可调用」。
 */
$GLOBALS['wya_options'][wanyesea_ai_option_name()] = array();
wanyesea_ai_reset_cache();

$check('无 Key 时清单为空', wanyesea_ai_custom_provider_known_text_model_ids('sensenova') === array());

/* ------------------------------------------------------------------
 * 8) 模型库的勾选结果必须贯穿到出图与网关
 *
 * 这些场景以前各自保留了「官方候选 / hint / 网络发现」的兜底，导致管理员
 * 在模型页取消勾选后，模型仍会从另一条路径重新出现。这里统一固定：
 * 模型库一旦有数据，它只认已启用且声明了对应能力的模型。
 * ------------------------------------------------------------------ */

echo "\n[模型库禁用与错误状态]\n";

$draft_status_404 = wanyesea_ai_post_draft_apply_model_error_status(
    new WP_Error('wya_no_model', '模型不存在', array('status' => 404))
);
$check(
    '草稿模型错误保留已有 404',
    is_wp_error($draft_status_404)
        && is_array($draft_status_404->get_error_data())
        && $draft_status_404->get_error_data()['status'] === 404
);

$draft_status_missing = wanyesea_ai_post_draft_apply_model_error_status(
    new WP_Error('wya_no_model', '未找到模型')
);
$check(
    '草稿模型错误缺失状态时补 503',
    is_wp_error($draft_status_missing)
        && is_array($draft_status_missing->get_error_data())
        && $draft_status_missing->get_error_data()['status'] === 503
);

$comment_status_404 = wanyesea_ai_comment_reply_rest_error(
    new WP_Error('wya_no_model', '模型不存在', array('status' => 404))
);
$check(
    '评论 REST 错误保留 404',
    is_wp_error($comment_status_404)
        && is_array($comment_status_404->get_error_data())
        && $comment_status_404->get_error_data()['status'] === 404
);

$comment_status_503 = wanyesea_ai_comment_reply_rest_error(
    new WP_Error('wya_no_model', '模型暂不可用', array('status' => 503))
);
$check(
    '评论 REST 错误保留 503',
    is_wp_error($comment_status_503)
        && is_array($comment_status_503->get_error_data())
        && $comment_status_503->get_error_data()['status'] === 503
);

$GLOBALS['wya_options'][wanyesea_ai_option_name()] = array(
    WanYesea_AI_Custom_Connectors::option_field_id('sensenova') => 'image-test-key',
);
$GLOBALS['wya_options'][WanYesea_AI_Provider_Settings::FLAGS_KEY] = array();
$GLOBALS['wya_options'][WanYesea_AI_Provider_Models::OPTION_KEY] = array();
WanYesea_AI_Provider_Models::flush();
wanyesea_ai_reset_cache();
wanyesea_ai_provider_registry_flush();

WanYesea_AI_Provider_Models::set_fetched('sensenova', array(
    array('id' => 'sensenova-text-only', 'capabilities' => array('text')),
    array('id' => 'sensenova-image-active', 'capabilities' => array('image')),
), true);
WanYesea_AI_Provider_Models::set_enabled('sensenova', array());
foreach (array('google', 'openai') as $other_image_provider) {
    WanYesea_AI_Provider_Models::set_fetched($other_image_provider, array(
        array('id' => $other_image_provider . '-text-only', 'capabilities' => array('text')),
    ), true);
    WanYesea_AI_Provider_Models::set_enabled($other_image_provider, array());
}

$disabled_image_configured = wanyesea_ai_get_configured_image_provider_ids_with_keys();
$disabled_image_ready      = wanyesea_ai_is_custom_image_provider_ready('sensenova');
$disabled_image_choices    = wanyesea_ai_collect_image_model_choices_for_provider('sensenova');
$disabled_image_available  = wanyesea_ai_is_image_generation_available_for_env();
$disabled_official_models  = wanyesea_ai_prepend_configured_image_models(array(
    array('sensenova', 'sensenova-image-active'),
    array('sensenova', 'sensenova-u1.5-lite'),
));

$check('出图模型全禁用时配置厂商为空', $disabled_image_configured === array(), implode(',', $disabled_image_configured));
$check('出图模型全禁用时就绪判断为 false', $disabled_image_ready === false);
$check('出图模型全禁用时候选为空', $disabled_image_choices === array(), count($disabled_image_choices) . ' 个');
$check('出图模型全禁用时环境不可用', $disabled_image_available === false);
$check('出图模型全禁用时官方候选被剔除', $disabled_official_models === array(), count($disabled_official_models) . ' 个');

$find_provider_row = static function (array $rows, $provider_id) {
    foreach ($rows as $row) {
        if (isset($row['id']) && $row['id'] === $provider_id) {
            return $row;
        }
    }

    return null;
};
$disabled_provider_row = $find_provider_row(
    WanYesea_AI_Provider_Rest::list_payload(),
    'sensenova'
);
$check(
    '模型全禁用时供应商状态标记无可用模型',
    is_array($disabled_provider_row)
        && $disabled_provider_row['models_ready'] === false
        && $disabled_provider_row['routable'] === false
);
$check(
    '模型全禁用时测试实验室文本候选为空',
    wanyesea_ai_test_lab_filter_model_ids(
        'sensenova',
        'text',
        array('sensenova-text-only', 'sensenova-image-active')
    ) === array()
);

WanYesea_AI_Provider_Models::set_enabled('sensenova', array('sensenova-text-only'));
$text_only_image_choices = wanyesea_ai_collect_image_model_choices_for_provider('sensenova');
$check('仅启用文本模型时无出图候选', $text_only_image_choices === array(), count($text_only_image_choices) . ' 个');
$text_only_provider_row = $find_provider_row(
    WanYesea_AI_Provider_Rest::list_payload(),
    'sensenova'
);
$check(
    '仅启用文本模型时供应商可路由文本',
    is_array($text_only_provider_row)
        && $text_only_provider_row['models_ready'] === true
        && $text_only_provider_row['routable_text'] === true
        && $text_only_provider_row['routable_image'] === false
        && $text_only_provider_row['routable'] === true
);
$check(
    '自定义 Connector 的官方端点可见',
    is_array($text_only_provider_row)
        && $text_only_provider_row['site'] === 'https://token.sensenova.cn/v1'
        && $text_only_provider_row['endpoint_official'] === 'https://token.sensenova.cn/v1',
    is_array($text_only_provider_row)
        ? $text_only_provider_row['site'] . ' / ' . $text_only_provider_row['endpoint_official']
        : ''
);
$check(
    '测试实验室文本候选按启用状态过滤',
    wanyesea_ai_test_lab_filter_model_ids(
        'sensenova',
        'text',
        array('sensenova-text-only', 'sensenova-image-active')
    ) === array('sensenova-text-only')
);
$check(
    '测试实验室图像候选按能力过滤',
    wanyesea_ai_test_lab_filter_model_ids(
        'sensenova',
        'image',
        array('sensenova-text-only', 'sensenova-image-active')
    ) === array()
);

WanYesea_AI_Provider_Models::set_enabled('sensenova', array('sensenova-image-active'));
$active_image_choices = wanyesea_ai_collect_image_model_choices_for_provider('sensenova');
$active_image_ids     = array();
foreach ($active_image_choices as $choice) {
    $active_image_ids[] = isset($choice['id']) ? (string) $choice['id'] : '';
}
$check(
    '启用出图模型时只返回已启用项',
    $active_image_ids === array('sensenova-image-active'),
    implode(',', $active_image_ids)
);
$active_provider_row = $find_provider_row(
    WanYesea_AI_Provider_Rest::list_payload(),
    'sensenova'
);
$check(
    '启用出图模型时供应商可路由图像',
    is_array($active_provider_row)
        && $active_provider_row['models_ready'] === true
        && $active_provider_row['routable_image'] === true
        && $active_provider_row['routable'] === true
);
$check(
    '测试实验室图像候选只保留启用出图模型',
    wanyesea_ai_test_lab_filter_model_ids(
        'sensenova',
        'image',
        array('sensenova-text-only', 'sensenova-image-active')
    ) === array('sensenova-image-active')
);

$GLOBALS['wya_options'][WanYesea_AI_Gateway_Settings::OPTION_KEY] = array(
    'relays' => array(
        array(
            'key'      => 'default',
            'enabled'  => true,
            'name'     => '模型库网关测试',
            'site_url' => 'https://gateway.example.com',
            'mode'     => 'openai',
            'api_key'  => 'gateway-test-key',
            'models'   => array(),
        ),
    ),
);
$gateway_test_provider = WanYesea_AI_Gateway_Settings::provider_id_for_slot('default');
WanYesea_AI_Provider_Models::set_fetched($gateway_test_provider, array(
    array('id' => 'gateway-text-model', 'capabilities' => array('text')),
), true);
WanYesea_AI_Provider_Models::set_enabled($gateway_test_provider, array());

$gateway_directory = new WanYesea_AI_Gateway_Model_Metadata_Directory(
    WanYesea_AI_Gateway_Provider::class,
    'default'
);
$send_models = new ReflectionMethod(
    WanYesea_AI_Gateway_Model_Metadata_Directory::class,
    'sendListModelsRequest'
);
$send_models->setAccessible(true);
$gateway_models = $send_models->invoke($gateway_directory);
$check('网关模型全禁用时不远程回退', $gateway_models === array(), count($gateway_models) . ' 个');

$gateway_relay_source = (string) file_get_contents(
    dirname(__DIR__) . '/includes/functions/17-ai-gateway-relay.php'
);
$gateway_integrations_source = (string) file_get_contents(
    dirname(__DIR__) . '/includes/functions/19-ai-gateway-integrations.php'
);
$gateway_test_lab_source = (string) file_get_contents(
    dirname(__DIR__) . '/includes/functions/35-openai-relay-models.php'
);
$check(
    '网关模型目录声明 max_tokens/temperature 选项',
    strpos($gateway_relay_source, "'max_tokens'") !== false
        && strpos($gateway_relay_source, "'temperature'") !== false
        && strpos($gateway_relay_source, 'options_v') !== false
);
$check(
    '网关显式文本模型工厂已加载',
    function_exists('wanyesea_ai_create_gateway_text_model_for_id')
        && strpos($gateway_integrations_source, 'function wanyesea_ai_create_gateway_text_model_for_id') !== false
);
$text_generation_source = (string) file_get_contents(
    dirname(__DIR__) . '/includes/functions/11-ai-text-generation.php'
);
$check(
    '测试页对网关走 usingModel 显式路径',
    strpos($gateway_test_lab_source, 'wanyesea_ai_create_explicit_text_model_for_id') !== false
);
$check(
    '统一显式文本模型工厂覆盖网关',
    strpos($text_generation_source, 'function wanyesea_ai_create_explicit_text_model_for_id') !== false
        && strpos($text_generation_source, 'wanyesea_ai_create_gateway_text_model_for_id') !== false
);

$admin_template_source = file_get_contents(dirname(__DIR__) . '/templates/admin.php');
$admin_js_source       = file_get_contents(dirname(__DIR__) . '/assets/wanyesea-ai-admin.js');
$inbound_source        = file_get_contents(dirname(__DIR__) . '/includes/functions/28-ai-gateway-inbound.php');
$check(
    '路由页提供文本与图像模型候选',
    strpos((string) $admin_template_source, 'id="wya-routing-text-models"') !== false
        && strpos((string) $admin_template_source, 'id="wya-routing-image-models"') !== false
);
$check(
    '路由覆盖按能力切换模型候选',
    strpos((string) $admin_js_source, "'wya-routing-' + capability + '-models'") !== false
);
$check(
    '无 cURL 流式降级显式关闭 stream',
    preg_match(
        '/\$fallback_params\[\'stream\'\]\s*=\s*false\s*;/',
        (string) $inbound_source
    ) === 1
);

echo "\n[入站网关 Agent 兼容]\n";

$check(
    'Responses 协议可保存',
    in_array('responses', WanYesea_AI_Gateway_Config::sanitize_protocols(array('openai', 'anthropic', 'responses')), true)
);
$check(
    'Responses 端点路径',
    strpos(WanYesea_AI_Gateway_Config::endpoint_url('responses'), '/responses') !== false
);
$check(
    'Responses 入站 URI 被识别',
    WanYesea_AI_Gateway_Inbound::is_gateway_request_uri('/wp-json/wanyesea-gateway/v1/responses')
);
$check(
    'count_tokens 入站 URI 被识别',
    WanYesea_AI_Gateway_Inbound::is_gateway_request_uri('/wp-json/wanyesea-gateway/v1/messages/count_tokens')
);

$agent_anthropic_provider = array(
    'id'       => 'anthropic',
    'type'     => 'native',
    'protocol' => 'anthropic',
    'base_url' => 'https://api.anthropic.com/v1',
    'api_key'  => 'test',
);
$agent_openai_provider = array(
    'id'       => 'openai',
    'type'     => 'native',
    'protocol' => 'openai',
    'base_url' => 'https://api.openai.com/v1',
    'api_key'  => 'test',
);
$agent_relay_provider = array(
    'id'       => 'wanyesea-gateway',
    'type'     => 'gateway',
    'protocol' => 'openai',
    'base_url' => 'https://relay.example.com/v1',
    'api_key'  => 'test',
);

$agent_openai_body = array(
    'model' => 'auto',
    'messages' => array(
        array('role' => 'system', 'content' => 'sys'),
        array('role' => 'user', 'content' => 'hi'),
        array(
            'role'       => 'assistant',
            'content'    => null,
            'tool_calls' => array(array(
                'id'       => 'call_1',
                'type'     => 'function',
                'function' => array('name' => 'read_file', 'arguments' => '{"path":"a.txt"}'),
            )),
        ),
        array('role' => 'tool', 'tool_call_id' => 'call_1', 'content' => 'hello'),
    ),
    'tools' => array(array(
        'type'     => 'function',
        'function' => array(
            'name'       => 'read_file',
            'parameters' => array('type' => 'object', 'properties' => array('path' => array('type' => 'string'))),
        ),
    )),
    'tool_choice'          => 'auto',
    'max_completion_tokens'=> 64,
);

$agent_norm   = WanYesea_AI_Gateway_Agent::normalize_request('openai', $agent_openai_body);
$agent_params = WanYesea_AI_Gateway_Agent::extract_params('openai', $agent_openai_body);
$agent_anthropic_spec = WanYesea_AI_Gateway_Agent::build_request(
    $agent_anthropic_provider,
    'claude-sonnet-4-5',
    $agent_norm,
    $agent_params
);
$agent_openai_spec = WanYesea_AI_Gateway_Agent::build_request(
    $agent_openai_provider,
    'o3-mini',
    $agent_norm,
    $agent_params
);

$check(
    'OpenAI tools 转为 Anthropic tools',
    ($agent_anthropic_spec['body']['tools'][0]['name'] ?? '') === 'read_file'
);
$check(
    'OpenAI tool_calls 转为 Anthropic tool_use',
    ($agent_anthropic_spec['body']['messages'][1]['content'][0]['type'] ?? '') === 'tool_use'
);
$check(
    'OpenAI tool 消息转为 Anthropic tool_result',
    ($agent_anthropic_spec['body']['messages'][2]['content'][0]['type'] ?? '') === 'tool_result'
);
$check(
    'o 系列使用 max_completion_tokens',
    isset($agent_openai_spec['body']['max_completion_tokens'])
        && !isset($agent_openai_spec['body']['max_tokens'])
);

$agent_anthropic_body = array(
    'model'      => 'auto',
    'max_tokens' => 10,
    'messages'   => array(array('role' => 'user', 'content' => 'hi')),
);
$agent_relay_spec = WanYesea_AI_Gateway_Agent::build_request(
    $agent_relay_provider,
    'deepseek-v4',
    WanYesea_AI_Gateway_Agent::normalize_request('anthropic', $agent_anthropic_body),
    WanYesea_AI_Gateway_Agent::extract_params('anthropic', $agent_anthropic_body)
);
$check('中转站保留 max_tokens 字段', isset($agent_relay_spec['body']['max_tokens']));

$agent_responses_body = array(
    'model'        => 'auto',
    'instructions' => 'be an agent',
    'input'        => array(
        array('type' => 'message', 'role' => 'user', 'content' => array(array('type' => 'input_text', 'text' => 'hi'))),
        array('type' => 'function_call', 'call_id' => 'call_9', 'name' => 'read_file', 'arguments' => '{"path":"a.txt"}'),
        array('type' => 'function_call_output', 'call_id' => 'call_9', 'output' => 'hello'),
    ),
    'tools' => array(array(
        'type'       => 'function',
        'name'       => 'read_file',
        'parameters' => array('type' => 'object'),
    )),
    'max_output_tokens' => 32,
);
$agent_responses_norm = WanYesea_AI_Gateway_Agent::normalize_request('responses', $agent_responses_body);
$agent_responses_spec = WanYesea_AI_Gateway_Agent::build_request(
    $agent_openai_provider,
    'gpt-5-codex',
    $agent_responses_norm,
    WanYesea_AI_Gateway_Agent::extract_params('responses', $agent_responses_body)
);
$agent_response_assistant = array_values(array_filter($agent_responses_spec['body']['messages'], static function ($row) {
    return ($row['role'] ?? '') === 'assistant';
}));
$agent_response_tools = array_values(array_filter($agent_responses_spec['body']['messages'], static function ($row) {
    return ($row['role'] ?? '') === 'tool';
}));
$check('Responses instructions 转为 system', $agent_responses_norm['system'] === 'be an agent');
$check(
    'Responses function_call 转为 tool_calls',
    ($agent_response_assistant[0]['tool_calls'][0]['function']['name'] ?? '') === 'read_file'
);
$check('Responses function output 转为 tool 消息', ($agent_response_tools[0]['tool_call_id'] ?? '') === 'call_9');
$check(
    'Responses max_output_tokens 映射',
    ($agent_responses_spec['body']['max_completion_tokens'] ?? 0) === 32
);

$agent_stream_state = array(
    'protocol'       => 'openai',
    'usage_emitted'  => false,
    'tool_map'       => array(),
    'tool_open'      => array(),
    'tool_count'     => 0,
    'text_out'       => '',
);
$agent_start_event = WanYesea_AI_Gateway_Agent::parse_stream_events(
    'openai',
    'data: {"choices":[{"delta":{"tool_calls":[{"index":0,"id":"call_1","function":{"name":"read_file","arguments":""}}]}}]}',
    $agent_stream_state
);
$agent_args_event = WanYesea_AI_Gateway_Agent::parse_stream_events(
    'openai',
    'data: {"choices":[{"delta":{"tool_calls":[{"index":0,"function":{"arguments":"{\"path\":"}}]}}]}',
    $agent_stream_state
);
$agent_finish_events = WanYesea_AI_Gateway_Agent::parse_stream_events(
    'openai',
    'data: {"choices":[{"delta":{},"finish_reason":"tool_calls"}]}',
    $agent_stream_state
);
$agent_finish_types = array_map(static function ($event) {
    return (string) ($event['type'] ?? '');
}, $agent_finish_events);
$check('OpenAI 流式 tool_start', ($agent_start_event[0]['type'] ?? '') === 'tool_start');
$check('OpenAI 流式 tool_args', ($agent_args_event[0]['type'] ?? '') === 'tool_args');
$check(
    'OpenAI 流式结束前关闭工具',
    in_array('tool_stop', $agent_finish_types, true) && in_array('finish', $agent_finish_types, true)
);

$agent_anthropic_state = array(
    'protocol'           => 'anthropic',
    'usage_emitted'      => false,
    'tool_map'           => array(),
    'tool_open'          => array(),
    'tool_count'         => 0,
    'text_out'           => '',
    'next_block'         => 0,
    'current_block'      => null,
    'message_stop_sent'  => false,
    'prompt_tokens'      => 12,
);
$agent_anthropic_start = WanYesea_AI_Gateway_Agent::stream_start('anthropic', 'claude', $agent_anthropic_state);
WanYesea_AI_Gateway_Agent::parse_stream_events('anthropic', 'event: content_block_start', $agent_anthropic_state);
$agent_tool_start = WanYesea_AI_Gateway_Agent::parse_stream_events(
    'anthropic',
    'data: {"type":"content_block_start","index":0,"content_block":{"type":"tool_use","id":"toolu_1","name":"read_file","input":{}}}',
    $agent_anthropic_state
);
$agent_tool_sse = WanYesea_AI_Gateway_Agent::encode_event('anthropic', 'claude', $agent_tool_start[0], $agent_anthropic_state);
WanYesea_AI_Gateway_Agent::parse_stream_events('anthropic', 'event: content_block_delta', $agent_anthropic_state);
$agent_delta = WanYesea_AI_Gateway_Agent::parse_stream_events(
    'anthropic',
    'data: {"type":"content_block_delta","index":0,"delta":{"type":"input_json_delta","partial_json":"{\"path\":"}}',
    $agent_anthropic_state
);
$agent_delta_sse = WanYesea_AI_Gateway_Agent::encode_event('anthropic', 'claude', $agent_delta[0], $agent_anthropic_state);
$agent_finish_sse = WanYesea_AI_Gateway_Agent::finish_event(
    'anthropic',
    'claude',
    $agent_anthropic_state,
    array('type' => 'finish', 'reason' => 'tool_calls')
);
$agent_stop_sse = WanYesea_AI_Gateway_Agent::encode_event(
    'anthropic',
    'claude',
    array('type' => 'done'),
    $agent_anthropic_state
);
$check('Anthropic message_start 使用实际 input tokens', strpos($agent_anthropic_start, '"input_tokens":12') !== false);
$check('Anthropic 流式 tool_use 块', strpos($agent_tool_sse, 'tool_use') !== false);
$check('Anthropic 流式 input_json_delta', strpos($agent_delta_sse, 'input_json_delta') !== false);
$check('Anthropic 流式 stop_reason tool_use', strpos($agent_finish_sse, 'tool_use') !== false);
$check('Anthropic 流式 message_stop', strpos($agent_stop_sse, 'message_stop') !== false);

$agent_responses_state = array(
    'prompt_tokens'      => 20,
    'completion_tokens'  => 0,
    'usage_seen'         => true,
    'usage_emitted'      => false,
    'finish_sent'        => false,
    'pending_finish'     => '',
    'text_out'           => '',
    'tool_open'          => array(),
    'tool_map'           => array(),
    'tool_count'         => 0,
    'had_tool'           => false,
);
$agent_responses_start = WanYesea_AI_Gateway_Agent::stream_start('responses', 'gpt-5-codex', $agent_responses_state);
$agent_responses_delta = WanYesea_AI_Gateway_Agent::encode_event(
    'responses',
    'gpt-5-codex',
    array('type' => 'delta', 'text' => 'hello'),
    $agent_responses_state
);
$agent_responses_tool = WanYesea_AI_Gateway_Agent::encode_event(
    'responses',
    'gpt-5-codex',
    array('type' => 'tool_start', 'index' => 0, 'id' => 'call_1', 'name' => 'read_file'),
    $agent_responses_state
);
$agent_responses_done = WanYesea_AI_Gateway_Agent::encode_event(
    'responses',
    'gpt-5-codex',
    array('type' => 'done'),
    $agent_responses_state
);
$check('Responses 流式 created', strpos($agent_responses_start, 'response.created') !== false);
$check('Responses 流式文本增量', strpos($agent_responses_delta, 'response.output_text.delta') !== false);
$check('Responses 流式 function_call', strpos($agent_responses_tool, 'function_call') !== false);
$check('Responses 流式 completed', strpos($agent_responses_done, 'response.completed') !== false);

$agent_parsed = array(
    'text'       => 'hello',
    'reasoning'  => '',
    'tool_calls' => array(array(
        'id'        => 'call_1',
        'name'      => 'read_file',
        'arguments' => '{"path":"a.txt"}',
        'input'     => array('path' => 'a.txt'),
    )),
    'usage'      => array('prompt' => 3, 'completion' => 2),
    'finish'     => 'tool_calls',
    'error'      => '',
);
$agent_encoded_openai = WanYesea_AI_Gateway_Agent::encode_non_stream('openai', 'm', $agent_parsed, 'p');
$agent_encoded_anthropic = WanYesea_AI_Gateway_Agent::encode_non_stream('anthropic', 'm', $agent_parsed, 'p');
$agent_encoded_responses = WanYesea_AI_Gateway_Agent::encode_non_stream('responses', 'm', $agent_parsed, 'p');
$check(
    '非流式 OpenAI tool_calls',
    ($agent_encoded_openai['choices'][0]['message']['tool_calls'][0]['function']['name'] ?? '') === 'read_file'
);
$check(
    '非流式 Anthropic tool_use',
    ($agent_encoded_anthropic['content'][1]['type'] ?? '') === 'tool_use'
);
$check(
    '非流式 Responses function_call',
    ($agent_encoded_responses['output'][1]['type'] ?? '') === 'function_call'
);
$check('Agent 输入 token 估算', WanYesea_AI_Gateway_Agent::estimate_request($agent_norm) > 0);

$agent_old_wpdb = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new class {
    public $prefix = 'wp_';
    public $last   = '';
    public function prepare($query, ...$args)
    {
        unset($args);
        return $query;
    }
    public function get_var($query)
    {
        $this->last = $query;
        return 0;
    }
};
WanYesea_AI_Gateway_Store::count_recent_requests(1);
$agent_rpm_query = (string) $GLOBALS['wpdb']->last;
$GLOBALS['wpdb'] = $agent_old_wpdb;
$check(
    'RPM 只统计已转发到上游的请求',
    strpos($agent_rpm_query, "provider_id <> ''") !== false
);

// 清理，避免影响后续用例。
$GLOBALS['wya_options'][WanYesea_AI_Provider_Models::OPTION_KEY] = array();
WanYesea_AI_Provider_Models::flush();
$GLOBALS['wya_options'][wanyesea_ai_option_name()] = array();
$GLOBALS['wya_options'][WanYesea_AI_Provider_Settings::FLAGS_KEY] = array();
wanyesea_ai_reset_cache();
wanyesea_ai_provider_registry_flush();

echo "\n" . ($fail === 0
    ? "✅ 全部通过\n"
    : "❌ {$fail} 项失败\n");

exit($fail === 0 ? 0 : 1);
