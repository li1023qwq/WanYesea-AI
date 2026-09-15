<?php
/**
 * 遗留入口转发桩。
 *
 * v1.4.0 起主文件改为 wanyesea-ai.php（符合 WordPress 插件命名约定）。
 * 本文件保留，用于兼容激活项里仍是 'WanYesea-AI/index.php' 的存量站点：
 * WordPress 加载 active_plugins 时不校验插件头，因此本桩能把请求转发到新主文件，
 * 功能不中断；随后由 wanyesea_ai_maybe_migrate_active_plugin_basename() 改写激活项。
 *
 * 注意：本文件不得包含 Plugin Name 等插件头，否则会被识别成第二个插件。
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('WANYESEA_AI_LOADED')) {
    require_once __DIR__ . '/wanyesea-ai.php';
}
