<?php
/**
 * Plugin Name: 晚夜深秋·AI插件
 * Plugin URI: https://github.com/li1023qwq/WanYesea-AI
 * Description: WordPress AI 出站网关：统一上游供应商（官方 / 自定义 / One API / New API 中转）、统一路由，以及草稿与评论回复。
 * Version: 1.6
 * Requires at least: 7.0
 * Requires PHP: 7.4
 * Author: 晚夜深秋
 * Author URI: https://li1023.com/
 * Text Domain: wanyesea-ai
 * Domain Path: /languages
 *
 * @package WanYesea_AI
 */

if (!defined('ABSPATH')) {
    exit;
}

/*
 * 防止与遗留入口 index.php 重复引导。
 */
if (defined('WANYESEA_AI_LOADED')) {
    return;
}
define('WANYESEA_AI_LOADED', true);

/*
 * 常量遵循 WANYESEA_AI_* 规范。
 * 早期版本使用 WanYesea_AI_url / WanYesea_AI_path，这里继续定义，避免破坏既有引用。
 */
if (!defined('WANYESEA_AI_FILE')) {
    define('WANYESEA_AI_FILE', __FILE__);
}
if (!defined('WANYESEA_AI_URL')) {
    define('WANYESEA_AI_URL', plugins_url('', __FILE__));
}
if (!defined('WANYESEA_AI_PATH')) {
    define('WANYESEA_AI_PATH', plugin_dir_path(__FILE__));
}
if (!defined('WANYESEA_AI_VERSION')) {
    define('WANYESEA_AI_VERSION', '1.6');
}

if (!defined('WanYesea_AI_url')) {
    define('WanYesea_AI_url', WANYESEA_AI_URL);
}
if (!defined('WanYesea_AI_path')) {
    define('WanYesea_AI_path', WANYESEA_AI_PATH);
}

/**
 * 主文件 basename（如 WanYesea-AI/wanyesea-ai.php）。
 *
 * 旧版本主文件是 index.php；此处统一走本函数，便于后续再改主文件名时只改一处。
 *
 * @return string
 */
function wanyesea_ai_plugin_basename()
{
    return plugin_basename(WANYESEA_AI_FILE);
}

/**
 * 插件选项名（与 includes/admin.php 的 WANYESEA_AI_OPTION 保持一致）。
 *
 * @return string
 */
function wanyesea_ai_option_name()
{
    return defined('WANYESEA_AI_OPTION') ? WANYESEA_AI_OPTION : 'wanyesea_ai_options';
}

/**
 * 读取插件配置（规范入口）。
 *
 * @param string $option  键名；空字符串返回全部。
 * @param mixed  $default 默认值。
 * @return mixed
 */
function wanyesea_ai_get_option($option = '', $default = null)
{
    static $options = null;
    static $gen     = -1;

    if (!isset($GLOBALS['wanyesea_ai_opt_generation'])) {
        $GLOBALS['wanyesea_ai_opt_generation'] = 0;
    }

    if ($options === null || $gen !== (int) $GLOBALS['wanyesea_ai_opt_generation']) {
        $stored = get_option(wanyesea_ai_option_name());
        $options = is_array($stored) ? $stored : array();
        $gen     = (int) $GLOBALS['wanyesea_ai_opt_generation'];
    }

    if ($option === '') {
        return $options;
    }

    return array_key_exists($option, $options) ? $options[$option] : $default;
}

/**
 * 保存后清空选项静态缓存（规范入口）。
 */
function wanyesea_ai_reset_cache()
{
    if (!isset($GLOBALS['wanyesea_ai_opt_generation'])) {
        $GLOBALS['wanyesea_ai_opt_generation'] = 0;
    }
    $GLOBALS['wanyesea_ai_opt_generation']++;
}

if (!function_exists('WanYesea_AI')) {
    /**
     * 旧版入口，保留兼容。
     *
     * @deprecated 使用 wanyesea_ai_get_option()。
     *
     * @param string $option
     * @param mixed  $default
     * @return mixed
     */
    function WanYesea_AI($option = '', $default = null)
    {
        return wanyesea_ai_get_option($option, $default);
    }
}

if (!function_exists('WanYesea_AI_reset_cache')) {
    /**
     * 旧版入口，保留兼容。
     *
     * @deprecated 使用 wanyesea_ai_reset_cache()。
     */
    function WanYesea_AI_reset_cache()
    {
        wanyesea_ai_reset_cache();
    }
}

/**
 * 旧主文件 index.php → 新主文件 wanyesea-ai.php 的激活项迁移。
 *
 * 站点 active_plugins 里存的仍是 'WanYesea-AI/index.php'。index.php 已改为转发桩，
 * 功能不会中断；本函数在后台把激活项改写成新 basename，避免插件列表显示为未启用。
 */
function wanyesea_ai_maybe_migrate_active_plugin_basename()
{
    $old = 'WanYesea-AI/index.php';
    $new = wanyesea_ai_plugin_basename();

    if ($old === $new) {
        return;
    }

    $active = (array) get_option('active_plugins', array());
    $key    = array_search($old, $active, true);

    if ($key === false) {
        return;
    }

    $active[$key] = $new;
    update_option('active_plugins', array_values(array_unique($active)));

    if (is_multisite()) {
        $network = (array) get_site_option('active_sitewide_plugins', array());
        if (isset($network[$old])) {
            unset($network[$old]);
            $network[$new] = time();
            update_site_option('active_sitewide_plugins', $network);
        }
    }
}
add_action('admin_init', 'wanyesea_ai_maybe_migrate_active_plugin_basename', 1);

/**
 * 旧选项名 'WanYesea_AI' → 新选项名 'wanyesea_ai_options' 的一次性数据迁移。
 *
 * 仅在旧值存在且新值尚未建立时执行，不会覆盖已迁移的数据。
 */
function wanyesea_ai_maybe_migrate_option_name()
{
    $old_name = 'WanYesea_AI';
    $new_name = wanyesea_ai_option_name();

    if ($old_name === $new_name) {
        return;
    }

    if (get_option($new_name, null) !== null) {
        return;
    }

    $legacy = get_option($old_name, null);
    if ($legacy === null) {
        return;
    }

    // 保留旧值一份，确认新值可读后再手动清理；读取一律走新名，不受影响。
    add_option($new_name, $legacy, '', true);

    // 备份列表同样跟随选项名（03-backup.php 用 option_name + '_backup'）。
    $legacy_backups = get_option($old_name . '_backup', null);
    if ($legacy_backups !== null && get_option($new_name . '_backup', null) === null) {
        add_option($new_name . '_backup', $legacy_backups, '', false);
    }

    wanyesea_ai_reset_cache();
}
add_action('plugins_loaded', 'wanyesea_ai_maybe_migrate_option_name', 1);

/**
 * 加载插件自身语言包（languages/wanyesea-ai-{locale}.mo）。
 *
 * 此前只声明了 Text Domain 却没有加载点，导致 __(..., 'wanyesea-ai') 永不生效。
 */
function wanyesea_ai_load_textdomain()
{
    load_plugin_textdomain(
        'wanyesea-ai',
        false,
        dirname(wanyesea_ai_plugin_basename()) . '/languages'
    );
}
add_action('plugins_loaded', 'wanyesea_ai_load_textdomain', 0);

require_once WANYESEA_AI_PATH . 'includes/functions.php';
require_once WANYESEA_AI_PATH . 'includes/admin.php';

/*
 * 激活时建入站网关的密钥 / 日志表（dbDelta 幂等）。
 * 覆盖升级场景由 WanYesea_AI_Gateway_Store::maybe_upgrade() 兜底。
 */
register_activation_hook(WANYESEA_AI_FILE, array('WanYesea_AI_Gateway_Store', 'install'));

/*
 * 停用插件时清掉自动备份的定时任务，避免留下无主的 cron 事件。
 * 函数由 03-backup.php 定义，此处延迟到调用时才解析，无需前置加载顺序。
 */
register_deactivation_hook(WANYESEA_AI_FILE, 'wanyesea_ai_backup_unschedule');
