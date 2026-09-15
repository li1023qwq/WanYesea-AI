<?php
/**
 * 后台设置：WanYesea UI 卡片式布局（不再使用 CSF）。
 */

if (!defined('ABSPATH')) {
    exit;
}

define('WANYESEA_AI_SLUG', 'wanyesea-ai');
define('WANYESEA_AI_OPTION', 'wanyesea_ai_options');

/**
 * 清空 WanYesea_AI() 静态缓存。
 */
function wanyesea_ai_flush_option_cache()
{
    if (function_exists('WanYesea_AI_reset_cache')) {
        WanYesea_AI_reset_cache();
    }
}

/**
 * 安全跳转（避免 headers already sent）。
 *
 * @param string $url
 */
function wanyesea_ai_admin_redirect($url)
{
    $url = wp_validate_redirect($url, admin_url('admin.php?page=' . WANYESEA_AI_SLUG));

    if (!headers_sent()) {
        wp_safe_redirect($url);
        exit;
    }

    // 已有输出时退回 JS（常见于其它插件在 admin_init 打印了 inline script）
    $url_js = esc_url_raw($url);
    echo '<!DOCTYPE html><html><head><meta charset="utf-8">';
    echo '<meta http-equiv="refresh" content="0;url=' . esc_attr($url_js) . '">';
    echo '<script>window.location.replace(' . wp_json_encode($url_js) . ');</script>';
    echo '</head><body></body></html>';
    exit;
}

/**
 * 本页 POST 保存。
 *
 * 挂在 wp_loaded：早于 wp-admin/admin.php 的 admin_init / admin-header，
 * 避免其它插件在 admin_init 输出脚本后无法再 header 跳转。
 */
function wanyesea_ai_admin_handle_save()
{
    if (!is_admin() || wp_doing_ajax() || wp_doing_cron()) {
        return;
    }
    if (empty($_POST['wanyesea_ai_save'])) {
        return;
    }

    $page = '';
    if (isset($_GET['page'])) {
        $page = sanitize_text_field(wp_unslash($_GET['page']));
    } elseif (isset($_POST['_wanyesea_ai_page'])) {
        $page = sanitize_text_field(wp_unslash($_POST['_wanyesea_ai_page']));
    }
    if ($page !== WANYESEA_AI_SLUG) {
        return;
    }

    if (!current_user_can('manage_options')) {
        return;
    }

    check_admin_referer('wanyesea_ai_save');

    $input = isset($_POST[WANYESEA_AI_OPTION]) && is_array($_POST[WANYESEA_AI_OPTION])
        ? wp_unslash($_POST[WANYESEA_AI_OPTION])
        : array();

    $clean = wanyesea_ai_sanitize_options($input);
    update_option(WANYESEA_AI_OPTION, $clean);
    wanyesea_ai_flush_option_cache();

    /**
     * 保存后同步 Connectors（原 csf_WanYesea_AI_saved）。
     *
     * @param array $clean
     */
    do_action('wanyesea_ai_options_saved', $clean);

    wanyesea_ai_admin_redirect(
        add_query_arg('settings-updated', '1', admin_url('admin.php?page=' . WANYESEA_AI_SLUG))
    );
}
add_action('wp_loaded', 'wanyesea_ai_admin_handle_save', 1);


/**
 * 清洗提交数据；空白 API Key 保留旧值，REMOVE 清除。
 *
 * @param array $input
 * @return array
 */
function wanyesea_ai_sanitize_options($input)
{
    $old = get_option(WANYESEA_AI_OPTION, array());
    if (!is_array($old)) {
        $old = array();
    }
    $input = is_array($input) ? $input : array();
    $out   = $old;

    $switches = array(
        'relay_enabled',
        'wp_ai_zh_i18n_enabled',
        'post_draft_ai_notice_s',
        'comment_reply_enabled',
        'comment_reply_auto_on_approve',
        'comment_reply_auto_approve',
        'comment_reply_show_badge',
        'comment_reply_block_zibll_quick',
        'backup_auto_cron',
        'backup_auto_on_save',
    );

    $provider_ids = function_exists('wanyesea_ai_connect_provider_ids')
        ? wanyesea_ai_connect_provider_ids()
        : array();

    foreach ($provider_ids as $pid) {
        $pid = sanitize_key((string) $pid);
        $switches[] = 'relay_' . $pid . '_enabled';
    }

    foreach ($switches as $key) {
        $out[$key] = !empty($input[$key]) ? 1 : 0;
    }

    // 自动备份：定时频率与保留份数
    $freq = isset($input['backup_auto_frequency']) ? sanitize_key($input['backup_auto_frequency']) : 'daily';
    $out['backup_auto_frequency'] = array_key_exists($freq, wanyesea_ai_backup_frequencies()) && $freq !== ''
        ? $freq
        : 'daily';

    $out['backup_keep_manual'] = isset($input['backup_keep_manual'])
        ? max(1, min(50, absint($input['backup_keep_manual'])))
        : (isset($old['backup_keep_manual']) ? max(1, min(50, absint($old['backup_keep_manual']))) : 10);

    $out['backup_keep_auto'] = isset($input['backup_keep_auto'])
        ? max(1, min(50, absint($input['backup_keep_auto'])))
        : (isset($old['backup_keep_auto']) ? max(1, min(50, absint($old['backup_keep_auto']))) : 5);

    // 文案字段
    $out['post_draft_ai_notice_title'] = isset($input['post_draft_ai_notice_title'])
        ? sanitize_text_field($input['post_draft_ai_notice_title'])
        : (isset($old['post_draft_ai_notice_title']) ? $old['post_draft_ai_notice_title'] : 'AI 内容声明');

    $out['post_draft_ai_notice_text'] = isset($input['post_draft_ai_notice_text'])
        ? sanitize_textarea_field($input['post_draft_ai_notice_text'])
        : (isset($old['post_draft_ai_notice_text']) ? $old['post_draft_ai_notice_text'] : '本文由 AI 辅助生成，内容仅供参考，请核实后使用。');

    $mode = isset($input['comment_reply_author_mode']) ? sanitize_key($input['comment_reply_author_mode']) : 'post_author';
    $out['comment_reply_author_mode'] = in_array($mode, array('post_author', 'site_admin', 'custom'), true)
        ? $mode
        : 'post_author';

    $out['comment_reply_custom_user_id'] = isset($input['comment_reply_custom_user_id'])
        ? max(1, absint($input['comment_reply_custom_user_id']))
        : (isset($old['comment_reply_custom_user_id']) ? absint($old['comment_reply_custom_user_id']) : 1);

    $out['comment_reply_max_chars'] = isset($input['comment_reply_max_chars'])
        ? max(50, min(2000, absint($input['comment_reply_max_chars'])))
        : (isset($old['comment_reply_max_chars']) ? absint($old['comment_reply_max_chars']) : 500);

    $out['comment_reply_block_phrases'] = isset($input['comment_reply_block_phrases'])
        ? sanitize_textarea_field($input['comment_reply_block_phrases'])
        : (isset($old['comment_reply_block_phrases']) ? $old['comment_reply_block_phrases'] : '');

    $out['comment_reply_extra_instructions'] = isset($input['comment_reply_extra_instructions'])
        ? sanitize_textarea_field($input['comment_reply_extra_instructions'])
        : (isset($old['comment_reply_extra_instructions'])
            ? $old['comment_reply_extra_instructions']
            : '保持真诚、简洁，避免营销腔；不确定的内容请引导读者以文章为准。');

    // 厂商 Base URL
    foreach ($provider_ids as $pid) {
        $pid  = sanitize_key((string) $pid);
        $fkey = 'relay_' . $pid . '_base_url';
        if (array_key_exists($fkey, $input)) {
            $out[$fkey] = esc_url_raw(trim((string) $input[$fkey]));
        }
    }

    // API Key：空=保留，REMOVE=清除
    $key_fields = array();
    foreach ($provider_ids as $pid) {
        $pid = sanitize_key((string) $pid);
        $key_fields[] = 'connector_' . $pid . '_api_key';
    }

    /**
     * 过滤参与保存的 API Key 字段。
     *
     * @param list<string> $key_fields
     * @param array        $input
     */
    $key_fields = apply_filters('wanyesea_ai_sanitize_api_key_fields', $key_fields, $input);

    foreach ($key_fields as $field) {
        if (!array_key_exists($field, $input)) {
            continue;
        }
        $raw = trim((string) $input[$field]);
        if ($raw === '') {
            $out[$field] = isset($old[$field]) ? (string) $old[$field] : '';
            continue;
        }
        if (strtoupper($raw) === 'REMOVE') {
            $out[$field] = '';
            continue;
        }
        $out[$field] = sanitize_text_field($raw);
    }

    /**
     * 额外清洗（兼容原 CSF save 过滤器）。
     *
     * @param array $out
     * @param array $input
     * @param array $old
     */
    return apply_filters('wanyesea_ai_sanitize_options', $out, $input, $old);
}

/**
 * 注册菜单。
 */
function wanyesea_ai_admin_menu()
{
    $name = class_exists('WanYesea_AI_Config') ? WanYesea_AI_Config::get_name() : 'WanYesea AI';

    add_menu_page(
        $name,
        'AI插件',
        'manage_options',
        WANYESEA_AI_SLUG,
        'wanyesea_ai_admin_page',
        'dashicons-superhero',
        58
    );
}
add_action('admin_menu', 'wanyesea_ai_admin_menu');

/**
 * 旧「设置 → AI测试」入口改为跳转到本页测试 Tab。
 */
function wanyesea_ai_admin_redirect_legacy_test_lab()
{
    if (!is_admin() || wp_doing_ajax()) {
        return;
    }
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    if ($page !== 'wanyesea-ai-test-lab') {
        return;
    }
    wanyesea_ai_admin_redirect(admin_url('admin.php?page=' . WANYESEA_AI_SLUG . '&tab=test'));
}
add_action('wp_loaded', 'wanyesea_ai_admin_redirect_legacy_test_lab', 0);

/**
 * 登记到 UI 注册表。
 */
function wanyesea_ai_ui_register()
{
    if (!function_exists('wanyesea_ui_register_plugin')) {
        return;
    }

    $ver = class_exists('WanYesea_AI_Config') ? WanYesea_AI_Config::get_version() : '';

    wanyesea_ui_register_plugin(array(
        'slug'        => WANYESEA_AI_SLUG,
        'name'        => 'AI插件',
        'description' => 'AI 连接、统一网关、草稿与评论回复；含能力测试。',
        'version'     => $ver,
        'icon'        => 'dashicons-superhero',
        'group'       => 'plugins',
        'order'       => 15,
        'accent'      => '#0f766e',
        'cover'       => WANYESEA_AI_URL . '/assets/img/cover.svg',
    ));
}
add_action('admin_menu', 'wanyesea_ai_ui_register', 8);

/**
 * @return string
 */
function wanyesea_ai_admin_hook()
{
    return 'toplevel_page_' . WANYESEA_AI_SLUG;
}

/**
 * @return bool
 */
function wanyesea_ai_admin_is_page()
{
    if (!is_admin() || wp_doing_ajax()) {
        return false;
    }
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    return (bool) ($screen && $screen->id === wanyesea_ai_admin_hook());
}

/**
 * 加载后台资源。
 *
 * @param string $hook
 */
function wanyesea_ai_admin_assets($hook)
{
    if ($hook !== wanyesea_ai_admin_hook()) {
        return;
    }

    if (function_exists('wanyesea_ui_admin_enqueue')) {
        wanyesea_ui_admin_enqueue();
    }

    $ver = class_exists('WanYesea_AI_Config')
        ? WanYesea_AI_Config::get_asset_version()
        : '1.0.0';
    $css_file = WANYESEA_AI_PATH . 'assets/wanyesea-ai-admin.css';
    $css_ver  = is_readable($css_file) ? (string) filemtime($css_file) : $ver;

    // 子比主题常见 FA 句柄；有则复用（图标文案仍用 fa 类）
    foreach (array('font-awesome', 'fontawesome', 'fa', 'zib_fa', 'csf-fa') as $fa) {
        if (wp_style_is($fa, 'registered') || wp_style_is($fa, 'enqueued')) {
            wp_enqueue_style($fa);
            break;
        }
    }

    $style_deps = array();
    if (wp_style_is('wanyesea-ui-admin-card', 'registered') || wp_style_is('wanyesea-ui-admin-card', 'enqueued')) {
        $style_deps[] = 'wanyesea-ui-admin-card';
    }

    wp_enqueue_style(
        'wanyesea-ai-admin',
        WANYESEA_AI_URL . '/assets/wanyesea-ai-admin.css',
        $style_deps,
        $css_ver
    );

    wp_enqueue_style(
        'wanyesea-ai-test-lab',
        WANYESEA_AI_URL . '/assets/wanyesea-ai-test-lab.css',
        array('wanyesea-ai-admin'),
        $ver
    );

    $js_deps = array('jquery');
    if (wp_script_is('wanyesea-ui-admin-card', 'registered') || wp_script_is('wanyesea-ui-admin-card', 'enqueued')) {
        $js_deps[] = 'wanyesea-ui-admin-card';
    }

    wp_enqueue_script(
        'wanyesea-ai-admin',
        WANYESEA_AI_URL . '/assets/wanyesea-ai-admin.js',
        $js_deps,
        $ver,
        true
    );

    wp_enqueue_script(
        'wanyesea-ai-gateway',
        WANYESEA_AI_URL . '/assets/wanyesea-ai-gateway.js',
        array('jquery'),
        $ver,
        true
    );

    wp_enqueue_script(
        'wanyesea-ai-test-lab',
        WANYESEA_AI_URL . '/assets/wanyesea-ai-test-lab.js',
        array('jquery'),
        $ver,
        true
    );

    $official_providers = class_exists('WanYesea_AI_Connectors')
        ? WanYesea_AI_Connectors::provider_ids()
        : array('openai', 'google', 'anthropic');
    $custom_providers = function_exists('wanyesea_ai_custom_connect_provider_ids')
        ? wanyesea_ai_custom_connect_provider_ids()
        : array();
    $gateway_providers = function_exists('wanyesea_ai_gateway_text_provider_ids')
        ? wanyesea_ai_gateway_text_provider_ids()
        : array();

    $env_grid_html = function_exists('wanyesea_ai_connect_env_grid_html')
        ? wanyesea_ai_connect_env_grid_html()
        : '';

    wp_localize_script(
        'wanyesea-ai-gateway',
        'wanyeseaAiGateway',
        array(
            'restUrl'   => esc_url_raw(rest_url('wanyesea-ai/v1')),
            'restNonce' => wp_create_nonce('wp_rest'),
        )
    );

    wp_localize_script(
        'wanyesea-ai-admin',
        'wanyeseaAiAdmin',
        array(
            'providers'         => array_values(array_unique(array_merge($official_providers, $custom_providers, $gateway_providers))),
            'officialProviders' => $official_providers,
            'customProviders'   => $custom_providers,
            'envGridHtml'       => $env_grid_html,
            'ajaxUrl'           => admin_url('admin-ajax.php'),
            'probeNonce'        => wp_create_nonce('wanyesea_ai_probe'),
            'backupNonce'       => wp_create_nonce('wanyesea_ai_backup'),
            'exportNonce'       => wp_create_nonce('wanyesea_ai_options_export'),
            'importNonce'       => wp_create_nonce('wanyesea_ai_options_import'),
            'i18n'              => array(
                'probing'      => '检测中…',
                'probe'        => '检测',
                'probeAll'     => '全部检测',
                'noKey'        => '请先填写 API Key，或在上方环境区配置密钥后再检测',
                'networkError' => '请求失败，请稍后重试',
                'textModels'   => '文本模型',
                'imageModels'  => '图像模型',
                'otherModels'  => '其它模型',
                'latency'      => '耗时',
                'endpoint'     => '端点',
                'httpCode'     => 'HTTP',
            ),
        )
    );

    $meta = function_exists('wanyesea_ai_connect_provider_meta') ? wanyesea_ai_connect_provider_meta() : array();

    wp_localize_script(
        'wanyesea-ai-test-lab',
        'wanyeseaAiTestLab',
        array(
            'ajaxUrl'        => admin_url('admin-ajax.php'),
            'nonce'          => wp_create_nonce('wanyesea_ai_test_lab'),
            'probeNonce'     => wp_create_nonce('wanyesea_ai_probe'),
            'settingsUrl'    => admin_url('admin.php?page=' . WANYESEA_AI_SLUG),
            'connectorsUrl'  => admin_url('options-connectors.php'),
            'textProviders'  => function_exists('wanyesea_ai_test_lab_text_provider_ids')
                ? wanyesea_ai_test_lab_text_provider_ids()
                : array(),
            'imageProviders' => function_exists('wanyesea_ai_test_lab_image_provider_ids')
                ? wanyesea_ai_test_lab_image_provider_ids()
                : array(),
            'providerMeta'   => $meta,
            'defaults'       => array(
                'textPrompt'  => '请用一句话介绍你自己，不超过 30 字。',
                'imagePrompt' => 'A minimal flat icon of a moon over calm sea, teal and white, no text.',
            ),
            'i18n'           => array(
                'probe'        => '检测端点',
                'loadModels'   => '加载模型',
                'testText'     => '测试文本',
                'testImage'    => '测试出图',
                'working'      => '执行中…',
                'noKey'        => '未配置 API Key',
                'pickModel'    => '请先选择模型',
                'networkError' => '请求失败',
            ),
        )
    );
}
add_action('admin_enqueue_scripts', 'wanyesea_ai_admin_assets');

if (function_exists('wanyesea_ui_admin_register_body_class')) {
    wanyesea_ui_admin_register_body_class('wanyesea_ai_admin_is_page');
} else {
    // AI 可能早于 UI 加载：延后注册 body class
    add_action('plugins_loaded', static function () {
        if (function_exists('wanyesea_ui_admin_register_body_class')) {
            wanyesea_ui_admin_register_body_class('wanyesea_ai_admin_is_page');
        }
    }, 20);
}

/**
 * 渲染设置页。
 */
function wanyesea_ai_admin_page()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('权限不足。', 'wanyesea-ai'));
    }

    $opt = get_option(WANYESEA_AI_OPTION, array());
    if (!is_array($opt)) {
        $opt = array();
    }

    // 未写入过的开关默认值（与旧 CSF default 对齐）
    $defaults = array(
        'wp_ai_zh_i18n_enabled'           => 1,
        'post_draft_ai_notice_s'          => 1,
        'post_draft_ai_notice_title'      => 'AI 内容声明',
        'post_draft_ai_notice_text'       => '本文由 AI 辅助生成，内容仅供参考，请核实后使用。',
        'comment_reply_auto_on_approve'   => 1,
        'comment_reply_auto_approve'      => 1,
        'comment_reply_show_badge'        => 1,
        'comment_reply_block_zibll_quick' => 1,
        'comment_reply_author_mode'       => 'post_author',
        'comment_reply_custom_user_id'    => 1,
        'comment_reply_max_chars'         => 500,
        'comment_reply_extra_instructions'=> '保持真诚、简洁，避免营销腔；不确定的内容请引导读者以文章为准。',
    );
    foreach ($defaults as $dk => $dv) {
        if (!array_key_exists($dk, $opt)) {
            $opt[$dk] = $dv;
        }
    }

    $name = class_exists('WanYesea_AI_Config') ? WanYesea_AI_Config::get_name() : 'WanYesea AI';
    $ver  = class_exists('WanYesea_AI_Config') ? WanYesea_AI_Config::get_version() : '';

    $ctx = function_exists('wanyesea_ui_admin_page_ctx')
        ? wanyesea_ui_admin_page_ctx(array(
            'slug'    => WANYESEA_AI_SLUG,
            'title'   => $name,
            'version' => $ver,
        ))
        : array(
            'is_dark'     => false,
            'accent'      => '#2271b1',
            'accent_vars' => '',
            'saved'       => !empty($_GET['settings-updated']),
            'crumb_group' => 'WanYesea 插件',
            'title'       => $name,
            'version'     => $ver,
        );

    $active_tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'start';
    $allowed    = array('start', 'connect', 'gateway', 'i18n', 'draft', 'comment', 'test', 'log', 'backup');
    if (!in_array($active_tab, $allowed, true)) {
        $active_tab = 'start';
    }

    $template = WANYESEA_AI_PATH . 'templates/admin.php';
    include $template;
}

/**
 * UI 缺失提示。
 */
function wanyesea_ai_admin_notice_ui()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    if (function_exists('wanyesea_ui_is_available') && wanyesea_ui_is_available()) {
        return;
    }

    // 只在本插件页与插件列表页提示，避免在所有后台页面刷屏。
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    $on_own_page = $screen && $screen->id === wanyesea_ai_admin_hook();
    $on_plugins  = $screen && in_array($screen->id, array('plugins', 'plugins-network'), true);

    if (!$on_own_page && !$on_plugins) {
        return;
    }

    echo '<div class="notice notice-warning"><p>';
    echo esc_html__('「WanYesea AI」建议安装并启用「WanYesea UI」插件，以获得统一的卡片式后台体验。', 'wanyesea-ai');
    echo '</p></div>';
}
add_action('admin_notices', 'wanyesea_ai_admin_notice_ui');

/**
 * 导出当前配置为 JSON 下载。
 */
function wanyesea_ai_ajax_options_export()
{
    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('msg' => '权限不足'), 403);
    }
    check_ajax_referer('wanyesea_ai_options_export', 'nonce');

    $data = get_option(WANYESEA_AI_OPTION, array());
    if (!is_array($data)) {
        $data = array();
    }

    wp_send_json_success(array(
        'filename' => 'WanYesea_AI-export-' . gmdate('Ymd-His') . '.json',
        'json'     => wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
    ));
}
add_action('wp_ajax_wanyesea_ai_options_export', 'wanyesea_ai_ajax_options_export');
