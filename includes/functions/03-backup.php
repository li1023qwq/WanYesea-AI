<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

<<<<<<< HEAD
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
=======
// 晚夜深秋·AI插件 备份&导入功能
>>>>>>> 722b81da7dc597250a1239cbe6c43324705723e9

/**
 * 写入备份条目时的插件版本号。
 */
<<<<<<< HEAD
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

    $signature = wanyesea_ai_backup_signature($options);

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
=======
function wanyesea_ai_backup_plugin_version() {
    return class_exists('Wanyesea_AI_Config') ? Wanyesea_AI_Config::get_version() : '';
}

/**
 * 备份当前配置
 */
function wanyesea_ai_backup_create() {
    $prefix  = 'WanYesea_AI';
    $options = get_option($prefix);
    $backups = get_option($prefix . '_backup', array());

    $key = date('Y-m-d H:i:s');
    $backups[$key] = array(
        'time'    => $key,
        'type'    => '手动备份',
        'version' => wanyesea_ai_backup_plugin_version(),
        'options' => $options,
    );

    if (count($backups) > 20) {
        $backups = array_slice($backups, -20, 20, true);
    }

    update_option($prefix . '_backup', $backups);

    wp_send_json_success(array(
        'msg' => '备份成功：' . $key,
>>>>>>> 722b81da7dc597250a1239cbe6c43324705723e9
    ));
}
add_action('wp_ajax_wanyesea_ai_backup_create', 'wanyesea_ai_backup_create');

/**
<<<<<<< HEAD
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

    wanyesea_ai_backup_add('恢复前自动备份', 'auto');

    update_option(wanyesea_ai_option_name(), $restore_options);
    wanyesea_ai_reset_cache();
=======
 * 恢复备份
 */
function wanyesea_ai_backup_restore() {
    $prefix = 'WanYesea_AI';
    $key    = isset($_GET['key']) ? sanitize_text_field($_GET['key']) : '';

    if (empty($key)) {
        wp_send_json_error(array('msg' => '缺少备份标识'));
    }

    $backups = get_option($prefix . '_backup', array());

    if (!isset($backups[$key])) {
        wp_send_json_error(array('msg' => '备份不存在'));
    }

    $current_options = get_option($prefix);
    $auto_key = date('Y-m-d H:i:s');
    $backups[$auto_key] = array(
        'time'    => $auto_key,
        'type'    => '恢复前自动备份',
        'version' => wanyesea_ai_backup_plugin_version(),
        'options' => $current_options,
    );

    if (count($backups) > 20) {
        $backups = array_slice($backups, -20, 20, true);
    }

    $restore_options = $backups[$key]['options'];
    update_option($prefix, $restore_options);
    update_option($prefix . '_backup', $backups);
>>>>>>> 722b81da7dc597250a1239cbe6c43324705723e9

    wp_send_json_success(array(
        'msg' => '已恢复到备份：' . $key . '（恢复前已自动备份当前配置）',
    ));
}
add_action('wp_ajax_wanyesea_ai_backup_restore', 'wanyesea_ai_backup_restore');

/**
<<<<<<< HEAD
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
=======
 * 删除指定备份
 */
function wanyesea_ai_backup_delete() {
    $prefix = 'WanYesea_AI';
    $key    = isset($_GET['key']) ? sanitize_text_field($_GET['key']) : '';

    if (empty($key)) {
        wp_send_json_error(array('msg' => '缺少备份标识'));
    }

    $backups = get_option($prefix . '_backup', array());

    if (!isset($backups[$key])) {
>>>>>>> 722b81da7dc597250a1239cbe6c43324705723e9
        wp_send_json_error(array('msg' => '备份不存在'));
    }

    unset($backups[$key]);
<<<<<<< HEAD
    update_option($opt_key, $backups, false);
=======
    update_option($prefix . '_backup', $backups);
>>>>>>> 722b81da7dc597250a1239cbe6c43324705723e9

    wp_send_json_success(array(
        'msg' => '备份已删除：' . $key,
    ));
}
add_action('wp_ajax_wanyesea_ai_backup_delete', 'wanyesea_ai_backup_delete');

/**
<<<<<<< HEAD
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
=======
 * 删除多余备份（保留最新三份）
 */
function wanyesea_ai_backup_delete_surplus() {
    $prefix  = 'WanYesea_AI';
    $backups = get_option($prefix . '_backup', array());

    if (count($backups) <= 3) {
        wp_send_json_error(array('msg' => '备份数量不超过3份，无需清理'));
    }

    $backups = array_slice($backups, -3, 3, true);
    update_option($prefix . '_backup', $backups);

    wp_send_json_success(array(
        'msg' => '已清理多余备份，保留最新3份',
>>>>>>> 722b81da7dc597250a1239cbe6c43324705723e9
    ));
}
add_action('wp_ajax_wanyesea_ai_backup_delete_surplus', 'wanyesea_ai_backup_delete_surplus');

/**
<<<<<<< HEAD
 * 导入配置。
 */
function wanyesea_ai_options_import()
{
    $nonce = isset($_POST['_wanyesea_import_nonce']) ? sanitize_text_field(wp_unslash($_POST['_wanyesea_import_nonce'])) : '';
=======
 * 导入配置
 */
function wanyesea_ai_options_import() {
    $prefix = 'WanYesea_AI';

    $nonce = isset($_POST['_wanyesea_import_nonce']) ? sanitize_text_field($_POST['_wanyesea_import_nonce']) : '';
>>>>>>> 722b81da7dc597250a1239cbe6c43324705723e9
    if (!wp_verify_nonce($nonce, 'wanyesea_ai_options_import')) {
        wp_send_json_error(array('msg' => '安全验证失败，请刷新页面重试'));
    }

    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('msg' => '权限不足'));
    }

    $import_data = isset($_POST['import_data']) ? wp_unslash(trim($_POST['import_data'])) : '';

<<<<<<< HEAD
    if ($import_data === '') {
=======
    if (empty($import_data)) {
>>>>>>> 722b81da7dc597250a1239cbe6c43324705723e9
        wp_send_json_error(array('msg' => '请粘贴要导入的JSON数据'));
    }

    $data = json_decode($import_data, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        wp_send_json_error(array('msg' => 'JSON格式错误：' . json_last_error_msg()));
    }

<<<<<<< HEAD
    if (!is_array($data) || $data === array()) {
        wp_send_json_error(array('msg' => '无效的配置数据'));
    }

    wanyesea_ai_backup_add('导入前自动备份', 'auto');

    update_option(wanyesea_ai_option_name(), $data);
    wanyesea_ai_reset_cache();
=======
    if (!is_array($data) || empty($data)) {
        wp_send_json_error(array('msg' => '无效的配置数据'));
    }

    $current_options = get_option($prefix);
    $backups = get_option($prefix . '_backup', array());
    $auto_key = date('Y-m-d H:i:s');
    $backups[$auto_key] = array(
        'time'    => $auto_key,
        'type'    => '导入前自动备份',
        'version' => wanyesea_ai_backup_plugin_version(),
        'options' => $current_options,
    );
    if (count($backups) > 20) {
        $backups = array_slice($backups, -20, 20, true);
    }
    update_option($prefix . '_backup', $backups);

    update_option($prefix, $data);
>>>>>>> 722b81da7dc597250a1239cbe6c43324705723e9

    wp_send_json_success(array(
        'msg' => '配置导入成功（导入前已自动备份当前配置）',
    ));
}
add_action('wp_ajax_wanyesea_ai_options_import', 'wanyesea_ai_options_import');

/**
<<<<<<< HEAD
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
=======
 * 自动备份（供其他功能调用）
 */
function wanyesea_ai_auto_backup($type = '自动备份') {
    $prefix  = 'WanYesea_AI';
    $options = get_option($prefix);
    $backups = get_option($prefix . '_backup', array());

    $key = date('Y-m-d H:i:s');
    $backups[$key] = array(
        'time'    => $key,
        'type'    => $type,
        'version' => wanyesea_ai_backup_plugin_version(),
        'options' => $options,
    );

    if (count($backups) > 20) {
        $backups = array_slice($backups, -20, 20, true);
    }

    update_option($prefix . '_backup', $backups);
}
>>>>>>> 722b81da7dc597250a1239cbe6c43324705723e9
