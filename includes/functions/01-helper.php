<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

/**
 * 子比主题是否处于启用状态（用于依赖主题后台样式表）。
 */
function wanyesea_ai_is_zibll_active() {
    $theme = function_exists('wp_get_theme') ? wp_get_theme() : null;
    if (!$theme || !$theme->exists()) {
        return false;
    }
    $slug     = $theme->get_stylesheet();
    $template = $theme->get_template();
    return ($slug === 'zibll' || $template === 'zibll');
}

/* =========================================================================
 * 前台降级基线
 *
 * 本插件的前台产出只有两处：正文末尾的 AI 提示条（post-notice，拼在正文里，
 * 用到 .em09 / .muted-3-color / .ml3 / .c-blue 与子比的 .posts-copyright），
 * 以及编辑器里的两个弹窗（自带配色、固定定位，不依赖主题）。
 *
 * assets/css/base.css 补的就是提示条那一层，规则全挂在 body.wanyesea-fallback 下。
 * 装了 WanYesea-UI 时它的前台层排在 base 之前并以更高特异性覆盖。
 * ====================================================================== */

/**
 * 当前是否需要降级基线。
 *
 * 判据只有一个：**当前主题有没有提供设计系统**（子比的 CSS 变量与工具类）。
 * 不判「有没有装 WanYesea-UI」—— UI 插件是前台**增强**，不是降级的前提。
 *
 * @return bool
 */
function wanyesea_ai_fallback_enabled() {
    // 刻意不缓存：function_exists + get_template 都是 WP 内部已缓存调用，
    // 而缓存会让「过滤器在请求中途改变」失效，也让测试只能验一个分支。

    // 判据与 wanyesea_ai_is_zibll_active() 不同：那个只看模板目录名，
    // 这里还要认核心函数 —— 子比被改成子主题时目录名会变，函数仍在。
    $theme_has_design_system = wanyesea_ai_is_zibll_active() || function_exists('zib_get_option');

    $enabled = !$theme_has_design_system;

    /**
     * 强制开关降级基线。
     *
     * @param bool $enabled
     */
    return (bool) apply_filters('wanyesea_ai_fallback_enabled', $enabled);
}

/**
 * 静态资源版本号：取文件 mtime。
 *
 * 不用 WanYesea_AI_Config::get_asset_version() —— 它返回插件版本号，
 * 版本号锁死时 `?ver=x.y.z` 恒定，改了 CSS 页面还是老样子
 * （浏览器一直命中旧缓存）。
 *
 * @param string $rel 相对插件目录的路径，如 assets/css/base.css
 * @return string
 */
function wanyesea_ai_asset_ver($rel) {
    $file  = WANYESEA_AI_PATH . ltrim((string) $rel, '/');
    $mtime = file_exists($file) ? filemtime($file) : 0;

    return $mtime ? (string) $mtime : WanYesea_AI_Config::get_asset_version();
}

/**
 * 入队降级基线，返回自有样式应当依赖的句柄。
 *
 * 顺序：WanYesea-UI 前台层 → base.css → 自有样式。
 *
 * @return array 依赖句柄
 */
function wanyesea_ai_enqueue_base() {
    if (!wanyesea_ai_fallback_enabled()) {
        return array();
    }

    $deps = array();

    if (function_exists('wanyesea_ui_front_enqueue') && wanyesea_ui_front_enqueue()) {
        $deps[] = 'wanyesea-ui-front';
    }

    wp_enqueue_style(
        'wanyesea-ai-base',
        WANYESEA_AI_URL . '/assets/css/base.css',
        $deps,
        wanyesea_ai_asset_ver('assets/css/base.css')
    );

    return array('wanyesea-ai-base');
}

/**
 * body class：降级基线的作用域开关。
 *
 * @param array $classes
 * @return array
 */
function wanyesea_ai_fallback_body_class($classes) {
    if (wanyesea_ai_fallback_enabled() && !in_array('wanyesea-fallback', $classes, true)) {
        $classes[] = 'wanyesea-fallback';
    }

    return $classes;
}
add_filter('body_class', 'wanyesea_ai_fallback_body_class');

/**
 * 判断 CSF switcher 选项是否为开启状态（兼容 1 / true / on 等存值）。
 */
function wanyesea_ai_switcher_on($option_key, $default = false) {
    $value = WanYesea_AI($option_key, $default);
    if ($value === true || $value === 1) {
        return true;
    }
    $value = strtolower(trim((string) $value));
    return in_array($value, array('1', 'true', 'on', 'yes'), true);
}

/**
 * 从环境变量或 wp-config 常量读取 Connector API Key（优先级高于选项）。
 *
 * 命名：WANYESEA_AI_{PROVIDER}_API_KEY，如 WANYESEA_AI_OPENAI_API_KEY、WANYESEA_AI_WANYESEA_GATEWAY_API_KEY
 */
function wanyesea_ai_resolve_env_api_key($provider_id) {
    $provider_id = sanitize_key((string) $provider_id);
    if ($provider_id === '') {
        return '';
    }

    if (class_exists('WanYesea_AI_Gateway_Settings', false)
        && WanYesea_AI_Gateway_Settings::is_gateway_provider_id($provider_id)) {
        $constant = WanYesea_AI_Gateway_Settings::env_constant_name(
            WanYesea_AI_Gateway_Settings::slot_id_for_provider_id($provider_id)
        );
    } else {
        $constant = 'WANYESEA_AI_' . strtoupper(str_replace('-', '_', $provider_id)) . '_API_KEY';
    }

    $env = getenv($constant);
    if (is_string($env) && trim($env) !== '') {
        return trim($env);
    }

    if (defined($constant)) {
        $val = constant($constant);
        if (is_scalar($val) && trim((string) $val) !== '') {
            return trim((string) $val);
        }
    }

    return (string) apply_filters('wanyesea_ai_env_api_key', '', $provider_id, $constant);
}
