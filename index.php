<?php
/**
<<<<<<< HEAD
 * 遗留入口转发桩。
 *
 * v1.4.0 起主文件改为 wanyesea-ai.php（符合 WordPress 插件命名约定）。
 * 本文件保留，用于兼容激活项里仍是 'WanYesea-AI/index.php' 的存量站点：
 * WordPress 加载 active_plugins 时不校验插件头，因此本桩能把请求转发到新主文件，
 * 功能不中断；随后由 wanyesea_ai_maybe_migrate_active_plugin_basename() 改写激活项。
 *
 * 注意：本文件不得包含 Plugin Name 等插件头，否则会被识别成第二个插件。
=======
 * Plugin Name: 晚夜深秋·AI插件
 * Plugin URI: https://github.com/li1023qwq/WanYesea-AI
 * Description: WordPress 7.0 AI 连接与 API 中转：在本插件配置 API Key 并同步至 Connectors，支持 One API / New API 等网关出站。
 * Version: 1.2.5
 * Requires at least: 7.0
 * Requires PHP: 7.4
 * Author: 晚夜深秋
 * Author URI: https://li1023.com/
 * Text Domain: wanyesea-ai
>>>>>>> 722b81da7dc597250a1239cbe6c43324705723e9
 */

if (!defined('ABSPATH')) {
    exit;
}

<<<<<<< HEAD
if (!defined('WANYESEA_AI_LOADED')) {
    require_once __DIR__ . '/wanyesea-ai.php';
}
=======
define('WanYesea_AI_url', plugins_url('', __FILE__));
define('WanYesea_AI_path', plugin_dir_path(__FILE__));

if (!function_exists('WanYesea_AI')) {
    function WanYesea_AI($option = '', $default = null) {
        static $options = null;
        if ($options === null) {
            $options = get_option('WanYesea_AI');
        }
        return (isset($options[$option])) ? $options[$option] : $default;
    }
}

// 功能模块尽早加载（中转 / Connectors 需挂 plugins_loaded）
require_once WanYesea_AI_path . 'includes/functions.php';

/**
 * 设置页依赖子比主题的 CSF，须在主题加载后注册。
 */
function WanYesea_AI_init_options() {
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $loaded = true;
    require_once WanYesea_AI_path . 'includes/options.php';
}

add_action('after_setup_theme', 'WanYesea_AI_init_options');
>>>>>>> 722b81da7dc597250a1239cbe6c43324705723e9
