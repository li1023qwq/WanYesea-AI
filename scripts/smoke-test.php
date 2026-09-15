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

echo "\n" . ($fail === 0
    ? "✅ 全部通过\n"
    : "❌ {$fail} 项失败\n");

exit($fail === 0 ? 0 : 1);
