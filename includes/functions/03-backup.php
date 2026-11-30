<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

/**
 * 晚夜深秋·AI插件 备份 / 恢复 / 导入导出
 *
 * 自动备份分两类：
 * - 定时自动备份：WP-Cron 周期任务，频率可在后台选择（关闭 / 每 12 小时 / 每日 / 每周）；
 * - 关键操作前自动备份：恢复、导入、以及可选的「保存设置时」自动留档。
 *
 * 自动备份会对「内容与最近一份完全相同」的情况去重，避免频繁保存刷出一堆无差异备份。
 * 保留策略按 manual / auto 分开计数，自动备份不会挤掉手动备份。
 */

if (!defined('WANYESEA_AI_BACKUP_CRON_HOOK')) {
    define('WANYESEA_AI_BACKUP_CRON_HOOK', 'wanyesea_ai_backup_cron');
}

/**
 * 备份列表存放的 option 名。
 */
function wanyesea_ai_backup_option_key()
{
    return wanyesea_ai_option_name() . '_backup';
}

/**
 * 写入备份条目时的插件版本号。
 */
function wanyesea_ai_backup_plugin_version()
{
    return class_exists('WanYesea_AI_Config') ? WanYesea_AI_Config::get_version() : '';
}

/**
 * 可选频率 => 文案。
 *
 * @return array<string, string>
 */
function wanyesea_ai_backup_frequencies()
{
    return array(
        ''           => '关闭',
        'twicedaily' => '每 12 小时',
        'daily'      => '每日',
        'weekly'     => '每周',
    );
}

/**
 * 当前设定的定时频率（空字符串表示关闭）。
 *
 * @return string
 */
function wanyesea_ai_backup_frequency()
{
    if (!wanyesea_ai_backup_cron_enabled()) {
        return '';
    }

    $freq = wanyesea_ai_get_option('backup_auto_frequency', 'daily');
    $freq = sanitize_key((string) $freq);

    return array_key_exists($freq, wanyesea_ai_backup_frequencies()) && $freq !== ''
        ? $freq
        : 'daily';
}

/**
 * 定时自动备份总开关。
 */
function wanyesea_ai_backup_cron_enabled()
{
    return (bool) wanyesea_ai_get_option('backup_auto_cron', false);
}

/**
 * 保存设置时是否自动留档。
 */
function wanyesea_ai_backup_on_save_enabled()
{
    return (bool) wanyesea_ai_get_option('backup_auto_on_save', true);
}

/**
 * 手动备份保留份数。
 */
function wanyesea_ai_backup_keep_manual()
{
    $n = (int) wanyesea_ai_get_option('backup_keep_manual', 10);
    return max(1, min(50, $n));
}

/**
 * 自动备份保留份数。
 */
function wanyesea_ai_backup_keep_auto()
{
    $n = (int) wanyesea_ai_get_option('backup_keep_auto', 5);
    return max(1, min(50, $n));
}

/**
 * 判断单条备份属于 manual 还是 auto。
 *
 * 兼容历史数据：没有 kind 字段时，按 type 文案里是否含「自动」推断。
 *
 * @param array<string, mixed> $item
 * @return string 'auto' | 'manual'
 */
function wanyesea_ai_backup_kind_of($item)
{
    if (is_array($item) && isset($item['kind'])) {
        return $item['kind'] === 'auto' ? 'auto' : 'manual';
    }

    $type = is_array($item) && isset($item['type']) ? (string) $item['type'] : '';
    return strpos($type, '自动') !== false ? 'auto' : 'manual';
}

/**
 * 配置内容指纹，用于自动备份去重。
 *
 * @param mixed $options
 * @return string
 */
function wanyesea_ai_backup_signature($options)
{
    return md5(maybe_serialize($options));
}

/**
 * 网关相关配置快照（端点 / 路由 / 出站中转 / 访问密钥元数据）。
 *
 * 访问密钥只保存前缀与限额，绝不包含 hash 或明文；恢复时不会重建密钥。
 *
 * @return array<string, mixed>
 */
function wanyesea_ai_backup_gateway_snapshot()
{
    $snapshot = array();

    if (class_exists('WanYesea_AI_Gateway_Config')) {
        $snapshot['endpoint'] = WanYesea_AI_Gateway_Config::get();
    }
    if (class_exists('WanYesea_AI_Router')) {
        $snapshot['routing'] = WanYesea_AI_Router::get();
    }
    if (class_exists('WanYesea_AI_Gateway_Store')) {
        $snapshot['keys'] = WanYesea_AI_Gateway_Store::keys_for_export();
    }

    // 上游密钥库为明文 option；备份文件因此包含敏感凭据，导出前必须提示用户。
    $provider_options = array(
        'provider_accounts' => 'wanyesea_ai_provider_accounts',
        'provider_models'   => 'wanyesea_ai_provider_models',
        'provider_flags'    => 'wanyesea_ai_provider_flags',
        'provider_names'    => 'wanyesea_ai_provider_names',
    );
    foreach ($provider_options as $snapshot_key => $option_name) {
        $value = get_option($option_name, array());
        if (is_array($value)) {
            $snapshot[$snapshot_key] = $value;
        }
    }

    $relays = get_option('wanyesea_ai_gateway_relays', array());
    if (is_array($relays)) {
        $snapshot['outbound_relays'] = $relays;
    }

    return $snapshot;
}

/**
 * 恢复网关配置（密钥不重建，只恢复端点 / 路由 / 出站中转）。
 *
 * @param mixed $gateway
 */
function wanyesea_ai_backup_restore_gateway($gateway)
{
    if (!is_array($gateway)) {
        return;
    }

    if (isset($gateway['endpoint']) && is_array($gateway['endpoint']) && class_exists('WanYesea_AI_Gateway_Config')) {
        WanYesea_AI_Gateway_Config::save($gateway['endpoint']);
    }

    if (isset($gateway['routing']) && is_array($gateway['routing']) && class_exists('WanYesea_AI_Router')) {
        WanYesea_AI_Router::save($gateway['routing']);
    }

    if (isset($gateway['outbound_relays']) && is_array($gateway['outbound_relays'])) {
        update_option('wanyesea_ai_gateway_relays', $gateway['outbound_relays'], false);
    }

    $provider_options = array(
        'provider_accounts' => 'wanyesea_ai_provider_accounts',
        'provider_models'   => 'wanyesea_ai_provider_models',
        'provider_flags'    => 'wanyesea_ai_provider_flags',
        'provider_names'    => 'wanyesea_ai_provider_names',
    );
    foreach ($provider_options as $snapshot_key => $option_name) {
        if (array_key_exists($snapshot_key, $gateway) && is_array($gateway[$snapshot_key])) {
            update_option($option_name, $gateway[$snapshot_key], false);
        }
    }

    if (class_exists('WanYesea_AI_Provider_Accounts')) {
        WanYesea_AI_Provider_Accounts::flush();
    }
    if (class_exists('WanYesea_AI_Provider_Models')) {
        WanYesea_AI_Provider_Models::flush();
    }
    if (function_exists('wanyesea_ai_provider_registry_flush')) {
        wanyesea_ai_provider_registry_flush();
    }
}

/**
 * 按 manual / auto 各自保留 N 份，超出部分丢弃最旧的。
 *
 * @param array<string, array> $backups
 * @return array<string, array>
 */
function wanyesea_ai_backup_prune($backups)
{
    if (!is_array($backups) || $backups === array()) {
        return array();
    }

    // 键为 'Y-m-d H:i:s'，字典序即时间序。
    ksort($backups, SORT_STRING);

    $manual = array();
    $auto   = array();

    foreach ($backups as $key => $item) {
        if (!is_array($item)) {
            continue;
        }
        if (wanyesea_ai_backup_kind_of($item) === 'auto') {
            $auto[$key] = $item;
        } else {
            $manual[$key] = $item;
        }
    }

    $keep_manual = wanyesea_ai_backup_keep_manual();
    $keep_auto   = wanyesea_ai_backup_keep_auto();

    if (count($manual) > $keep_manual) {
        $manual = array_slice($manual, -$keep_manual, $keep_manual, true);
    }
    if (count($auto) > $keep_auto) {
        $auto = array_slice($auto, -$keep_auto, $keep_auto, true);
    }

    $merged = $manual + $auto;
    ksort($merged, SORT_STRING);

    return $merged;
}

/**
 * 写入一条备份。
 *
 * @param string $type    展示用类型文案，如「手动备份」「恢复前自动备份」。
 * @param string $kind    'manual' | 'auto'。auto 且内容与最近一份一致时跳过。
 * @param mixed  $options 要保存的配置；默认读取当前配置。
 * @return array{created: bool, key: string, skipped: bool}
 */
function wanyesea_ai_backup_add($type, $kind = 'manual', $options = null)
{
    $key_opt  = wanyesea_ai_backup_option_key();
    $backups  = get_option($key_opt, array());
    $backups  = is_array($backups) ? $backups : array();

    if ($options === null) {
        $options = get_option(wanyesea_ai_option_name());
    }

    $gateway   = wanyesea_ai_backup_gateway_snapshot();
    $signature = wanyesea_ai_backup_signature(array(
        'options' => $options,
        'gateway' => $gateway,
    ));

    // 自动备份去重：与最近一份完全一致则不留新档，避免频繁保存刷出一堆无差异备份。
    if ($kind === 'auto' && $backups !== array()) {
        end($backups);
        $last_key = (string) key($backups);
        $last     = current($backups);

        if (is_array($last)) {
            $last_sig = isset($last['signature'])
                ? (string) $last['signature']
                : wanyesea_ai_backup_signature(isset($last['options']) ? $last['options'] : null);

            if ($last_sig === $signature) {
                return array('created' => false, 'key' => $last_key, 'skipped' => true);
            }
        }
    }

    // 同一秒内重复写入会覆盖，这里确保 key 唯一。
    $key = date('Y-m-d H:i:s');
    while (isset($backups[$key])) {
        $key = date('Y-m-d H:i:s') . '-' . wp_rand(1000, 9999);
    }

    $backups[$key] = array(
        'time'      => $key,
        'type'      => $type,
        'kind'      => $kind === 'auto' ? 'auto' : 'manual',
        'version'   => wanyesea_ai_backup_plugin_version(),
        'signature' => $signature,
        'options'   => $options,
        'gateway'   => $gateway,
    );

    $backups = wanyesea_ai_backup_prune($backups);

    // 备份体积会随历史增长，且含 API Key，不参与 autoload。
    update_option($key_opt, $backups, false);

    return array('created' => true, 'key' => $key, 'skipped' => false);
}

/**
 * 自动备份（供其他功能调用）。
 *
 * @param string $type 展示用类型文案。
 * @return array{created: bool, key: string, skipped: bool}
 */
function wanyesea_ai_auto_backup($type = '自动备份')
{
    return wanyesea_ai_backup_add($type, 'auto');
}

/* -------------------------------------------------------------------------
 * 定时任务
 * ---------------------------------------------------------------------- */

/**
 * 执行一次定时自动备份（供 WP-Cron 与「立即执行」按钮复用）。
 *
 * @return array{created: bool, key: string, skipped: bool}
 */
function wanyesea_ai_backup_cron_run()
{
    return wanyesea_ai_backup_add('定时自动备份', 'auto');
}

add_action(WANYESEA_AI_BACKUP_CRON_HOOK, 'wanyesea_ai_backup_cron_run');

/**
 * 按当前设置同步定时任务（频率变化、开关变化时重建）。
 */
function wanyesea_ai_backup_reschedule()
{
    $hook = WANYESEA_AI_BACKUP_CRON_HOOK;
    $want = wanyesea_ai_backup_frequency();
    $next = wp_next_scheduled($hook);

    if ($want === '') {
        if ($next) {
            wp_clear_scheduled_hook($hook);
        }
        return;
    }

    $schedules = wp_get_schedules();
    if (!isset($schedules[$want])) {
        return;
    }

    // 已存在但频率不同 → 先清再建；已存在且频率一致 → 不动。
    if ($next) {
        $event = wp_get_scheduled_event($hook);
        if ($event && $event->schedule === $want) {
            return;
        }
        wp_clear_scheduled_hook($hook);
    }

    wp_schedule_event(time(), $want, $hook);
}

/**
 * 清除定时任务（停用插件时调用）。
 */
function wanyesea_ai_backup_unschedule()
{
    wp_clear_scheduled_hook(WANYESEA_AI_BACKUP_CRON_HOOK);
}

/**
 * 设置保存后立即同步定时任务。
 */
add_action('wanyesea_ai_options_saved', 'wanyesea_ai_backup_reschedule');

/**
 * 兜底：若开关已开启但任务缺失（如手工改库、迁移后），在 init 补建。
 */
function wanyesea_ai_backup_ensure_scheduled()
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    if (!wanyesea_ai_backup_cron_enabled()) {
        return;
    }
    if (wp_next_scheduled(WANYESEA_AI_BACKUP_CRON_HOOK)) {
        return;
    }

    wanyesea_ai_backup_reschedule();
}
add_action('init', 'wanyesea_ai_backup_ensure_scheduled', 20);

/**
 * 下次自动备份时间（文案）。
 *
 * @return string
 */
function wanyesea_ai_backup_next_run_label()
{
    if (!wanyesea_ai_backup_cron_enabled()) {
        return '未启用';
    }

    $next = wp_next_scheduled(WANYESEA_AI_BACKUP_CRON_HOOK);
    if (!$next) {
        return '待调度';
    }

    return get_date_from_gmt(gmdate('Y-m-d H:i:s', $next), 'Y-m-d H:i:s');
}

/* -------------------------------------------------------------------------
 * AJAX
 * ---------------------------------------------------------------------- */

/**
 * 权限与 nonce 统一前置校验。
 */
function wanyesea_ai_backup_guard()
{
    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('msg' => '权限不足'), 403);
    }
    if (!empty($_REQUEST['nonce'])) {
        check_ajax_referer('wanyesea_ai_backup', 'nonce');
    }
}

/**
 * 备份当前配置（手动）。
 */
function wanyesea_ai_backup_create()
{
    wanyesea_ai_backup_guard();

    $result = wanyesea_ai_backup_add('手动备份', 'manual');

    wp_send_json_success(array(
        'msg' => '备份成功：' . $result['key'],
    ));
}
add_action('wp_ajax_wanyesea_ai_backup_create', 'wanyesea_ai_backup_create');

/**
 * 立即执行一次定时自动备份。
 */
function wanyesea_ai_backup_run_now()
{
    wanyesea_ai_backup_guard();

    $result = wanyesea_ai_backup_cron_run();

    if ($result['skipped']) {
        wp_send_json_success(array(
            'msg' => '配置与最近一份备份一致，未重复备份。',
        ));
    }

    wp_send_json_success(array(
        'msg' => '已执行自动备份：' . $result['key'],
    ));
}
add_action('wp_ajax_wanyesea_ai_backup_run_now', 'wanyesea_ai_backup_run_now');

/**
 * 恢复备份。
 */
function wanyesea_ai_backup_restore()
{
    wanyesea_ai_backup_guard();

    $key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';

    if ($key === '') {
        wp_send_json_error(array('msg' => '缺少备份标识'));
    }

    $backups = get_option(wanyesea_ai_backup_option_key(), array());
    if (!is_array($backups) || !isset($backups[$key]) || !is_array($backups[$key])) {
        wp_send_json_error(array('msg' => '备份不存在'));
    }

    // 先取出待恢复内容：下面的自动备份 + 裁剪可能把这条最旧的备份挤掉，
    // 若在此之后才取，会读到已被删除的条目，导致配置被清空。
    $restore_options = isset($backups[$key]['options']) ? $backups[$key]['options'] : array();
    $restore_gateway = isset($backups[$key]['gateway']) ? $backups[$key]['gateway'] : array();

    wanyesea_ai_backup_add('恢复前自动备份', 'auto');

    update_option(wanyesea_ai_option_name(), $restore_options);
    wanyesea_ai_reset_cache();
    wanyesea_ai_backup_restore_gateway($restore_gateway);

    wp_send_json_success(array(
        'msg' => '已恢复到备份：' . $key . '（恢复前已自动备份当前配置）',
    ));
}
add_action('wp_ajax_wanyesea_ai_backup_restore', 'wanyesea_ai_backup_restore');

/**
 * 删除指定备份。
 */
function wanyesea_ai_backup_delete()
{
    wanyesea_ai_backup_guard();

    $key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';

    if ($key === '') {
        wp_send_json_error(array('msg' => '缺少备份标识'));
    }

    $opt_key = wanyesea_ai_backup_option_key();
    $backups = get_option($opt_key, array());
    if (!is_array($backups) || !isset($backups[$key])) {
        wp_send_json_error(array('msg' => '备份不存在'));
    }

    unset($backups[$key]);
    update_option($opt_key, $backups, false);

    wp_send_json_success(array(
        'msg' => '备份已删除：' . $key,
    ));
}
add_action('wp_ajax_wanyesea_ai_backup_delete', 'wanyesea_ai_backup_delete');

/**
 * 按保留策略清理多余备份。
 */
function wanyesea_ai_backup_delete_surplus()
{
    wanyesea_ai_backup_guard();

    $opt_key = wanyesea_ai_backup_option_key();
    $backups = get_option($opt_key, array());
    if (!is_array($backups)) {
        $backups = array();
    }

    $before = count($backups);
    $kept   = wanyesea_ai_backup_prune($backups);
    $after  = count($kept);

    update_option($opt_key, $kept, false);

    if ($after >= $before) {
        wp_send_json_success(array(
            'msg' => '备份数量已在保留范围内（手动 ' . wanyesea_ai_backup_keep_manual()
                . ' 份 / 自动 ' . wanyesea_ai_backup_keep_auto() . ' 份），无需清理',
        ));
    }

    wp_send_json_success(array(
        'msg' => '已清理 ' . ($before - $after) . ' 份多余备份（保留手动 '
            . wanyesea_ai_backup_keep_manual() . ' 份 / 自动 ' . wanyesea_ai_backup_keep_auto() . ' 份）',
    ));
}
add_action('wp_ajax_wanyesea_ai_backup_delete_surplus', 'wanyesea_ai_backup_delete_surplus');

/**
 * 导入配置。
 */
function wanyesea_ai_options_import()
{
    $nonce = isset($_POST['_wanyesea_import_nonce']) ? sanitize_text_field(wp_unslash($_POST['_wanyesea_import_nonce'])) : '';
    if (!wp_verify_nonce($nonce, 'wanyesea_ai_options_import')) {
        wp_send_json_error(array('msg' => '安全验证失败，请刷新页面重试'));
    }

    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('msg' => '权限不足'));
    }

    $import_data = isset($_POST['import_data']) ? wp_unslash(trim($_POST['import_data'])) : '';

    if ($import_data === '') {
        wp_send_json_error(array('msg' => '请粘贴要导入的JSON数据'));
    }

    $data = json_decode($import_data, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        wp_send_json_error(array('msg' => 'JSON格式错误：' . json_last_error_msg()));
    }

    if (!is_array($data) || $data === array()) {
        wp_send_json_error(array('msg' => '无效的配置数据'));
    }

    $gateway = array();
    if (!empty($data['_wanyesea_ai_export'])) {
        $gateway = isset($data['gateway']) && is_array($data['gateway']) ? $data['gateway'] : array();
        $options = isset($data['options']) && is_array($data['options']) ? $data['options'] : array();
    } else {
        // 兼容旧版导出：整个 JSON 就是 wanyesea_ai_options。
        $options = $data;
    }

    if ($options === array() && $gateway === array()) {
        wp_send_json_error(array('msg' => '导出文件不包含可导入的配置'));
    }

    wanyesea_ai_backup_add('导入前自动备份', 'auto');

    update_option(wanyesea_ai_option_name(), $options);
    wanyesea_ai_reset_cache();
    wanyesea_ai_backup_restore_gateway($gateway);

    wp_send_json_success(array(
        'msg' => '配置导入成功（导入前已自动备份当前配置）',
    ));
}
add_action('wp_ajax_wanyesea_ai_options_import', 'wanyesea_ai_options_import');

/**
 * 保存设置前自动留档（可选开关，内容无变化时不产生冗余备份）。
 *
 * 挂在 wanyesea_ai_options_saved 之前：此时旧值仍在库里。
 *
 * @param array $input 待保存（已清洗）的数据。
 * @return array 原样返回，不干预保存。
 */
function wanyesea_ai_backup_before_options_save($input)
{
    if (!wanyesea_ai_backup_on_save_enabled()) {
        return $input;
    }

    wanyesea_ai_backup_add('保存前自动备份', 'auto', get_option(wanyesea_ai_option_name()));

    return $input;
}
add_filter('wanyesea_ai_sanitize_options', 'wanyesea_ai_backup_before_options_save', 5, 1);
