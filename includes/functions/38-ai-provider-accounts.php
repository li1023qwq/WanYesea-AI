<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

/**
 * 厂商密钥库（账号）：一个厂商可存多个密钥，按「使用中」顺序调用。
 *
 * - 上游返回鉴权 / 额度 / 限流错误时，把当前密钥标记为失效或冷却，自动换下一个；
 * - 「使用中」的密钥会同步回旧的单密钥字段（插件选项 + Connectors 选项），
 *   这样官方 AI Client、自定义 Connector、网关 slot 的既有读取路径无需改动。
 *
 * 状态机：
 * - active   正常参与调用
 * - cooling  限流/额度耗尽，cooldown_until 到期后自动恢复 active
 * - disabled 鉴权失败或人工停用，需人工启用或「重置状态」
 */
final class WanYesea_AI_Provider_Accounts {

    const OPTION_KEY = 'wanyesea_ai_provider_accounts';

    const STATUS_ACTIVE   = 'active';
    const STATUS_COOLING  = 'cooling';
    const STATUS_DISABLED = 'disabled';

    /** @var array<string, list<array<string, mixed>>>|null */
    private static $cache = null;

    /** @var array<string, bool> */
    private static $syncing = array();

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public static function all() {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $stored = get_option(self::OPTION_KEY, array());
        $stored = is_array($stored) ? $stored : array();
        $out    = array();
        $ids_need_persist = false;

        foreach ($stored as $provider_id => $rows) {
            $provider_id = sanitize_key((string) $provider_id);
            if ($provider_id === '' || !is_array($rows)) {
                continue;
            }
            $out[$provider_id] = array();
            foreach ($rows as $index => $row) {
                $normalized = self::normalize_account($row);
                if ($normalized !== null) {
                    $out[$provider_id][] = $normalized;
                    if (!isset($row['id']) || $row['id'] === '') {
                        $stored[$provider_id][$index]['id'] = $normalized['id'];
                        $ids_need_persist = true;
                    }
                }
            }
        }

        if ($ids_need_persist) {
            update_option(self::OPTION_KEY, $stored, false);
        }

        self::$cache = $out;

        return self::$cache;
    }

    public static function flush() {
        self::$cache = null;
    }

    /**
     * @param mixed $row
     * @return array<string, mixed>|null
     */
    private static function normalize_account($row) {
        if (!is_array($row) || !isset($row['key']) || !is_string($row['key']) || trim($row['key']) === '') {
            return null;
        }

        $status = isset($row['status']) ? sanitize_key((string) $row['status']) : self::STATUS_ACTIVE;
        if (!in_array($status, array(self::STATUS_ACTIVE, self::STATUS_COOLING, self::STATUS_DISABLED), true)) {
            $status = self::STATUS_ACTIVE;
        }

        return array(
            'id'             => isset($row['id']) && $row['id'] !== '' ? (string) $row['id'] : 'acc_' . wp_generate_password(8, false, false),
            'label'          => isset($row['label']) ? sanitize_text_field((string) $row['label']) : '',
            'key'            => trim((string) $row['key']),
            'status'         => $status,
            'note'           => isset($row['note']) ? sanitize_text_field((string) $row['note']) : '',
            'added_at'       => isset($row['added_at']) ? (int) $row['added_at'] : time(),
            'last_used_at'   => isset($row['last_used_at']) ? (int) $row['last_used_at'] : 0,
            'fail_count'     => isset($row['fail_count']) ? (int) $row['fail_count'] : 0,
            'last_error'     => isset($row['last_error']) ? sanitize_text_field((string) $row['last_error']) : '',
            'cooldown_until' => isset($row['cooldown_until']) ? (int) $row['cooldown_until'] : 0,
        );
    }

    /**
     * @param array<string, list<array<string, mixed>>> $accounts
     */
    private static function save_all(array $accounts) {
        update_option(self::OPTION_KEY, $accounts, false);
        self::$cache = $accounts;
        if (function_exists('wanyesea_ai_provider_registry_flush')) {
            wanyesea_ai_provider_registry_flush();
        }
    }

    /**
     * 是否已有该厂商的密钥条目（空数组也算，代表「用户清空了密钥」）。
     *
     * @param string $provider_id
     * @return bool
     */
    public static function has_entry($provider_id) {
        $all = self::all();
        return array_key_exists(sanitize_key((string) $provider_id), $all);
    }

    /**
     * @param string $provider_id
     * @return list<array<string, mixed>>
     */
    public static function get($provider_id) {
        $provider_id = sanitize_key((string) $provider_id);
        $all         = self::all();

        return isset($all[$provider_id]) ? $all[$provider_id] : array();
    }

    /**
     * 冷却到期的密钥按时间自动恢复。
     *
     * @param string $provider_id
     * @return list<array<string, mixed>>
     */
    private static function revived($provider_id) {
        $all      = self::all();
        $provider_id = sanitize_key((string) $provider_id);
        if (!isset($all[$provider_id])) {
            return array();
        }

        $now     = time();
        $changed = false;

        foreach ($all[$provider_id] as $index => $account) {
            if ($account['status'] === self::STATUS_COOLING
                && $account['cooldown_until'] > 0
                && $account['cooldown_until'] <= $now) {
                $all[$provider_id][$index]['status']         = self::STATUS_ACTIVE;
                $all[$provider_id][$index]['cooldown_until'] = 0;
                $all[$provider_id][$index]['last_error']     = '';
                $changed = true;
            }
        }

        if ($changed) {
            self::save_all($all);
        }

        return $all[$provider_id];
    }

    /**
     * 取当前应当使用的密钥（第一个可用项）。
     *
     * @param string $provider_id
     * @return string
     */
    public static function active_key($provider_id) {
        foreach (self::revived($provider_id) as $account) {
            if ($account['status'] === self::STATUS_ACTIVE) {
                return (string) $account['key'];
            }
        }

        return '';
    }

    /**
     * 请求优先使用的密钥：正常项优先，全部冷却时退而使用冷却中的第一个（好过完全不可用）。
     *
     * @param string $provider_id
     * @return string
     */
    public static function preferred_key($provider_id) {
        $accounts = self::revived($provider_id);
        $fallback = '';

        foreach ($accounts as $account) {
            if ($account['status'] === self::STATUS_ACTIVE) {
                return (string) $account['key'];
            }
            if ($account['status'] === self::STATUS_COOLING && $fallback === '') {
                $fallback = (string) $account['key'];
            }
        }

        return $fallback;
    }

    /**
     * @param string $provider_id
     * @return array<string, mixed>|null
     */
    public static function active_account($provider_id) {
        foreach (self::revived($provider_id) as $account) {
            if ($account['status'] === self::STATUS_ACTIVE) {
                return $account;
            }
        }

        return null;
    }

    /**
     * @param string $provider_id
     * @return int
     */
    public static function usable_count($provider_id) {
        $count = 0;
        foreach (self::revived($provider_id) as $account) {
            if ($account['status'] === self::STATUS_ACTIVE) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * 新增密钥。
     *
     * @param string $provider_id
     * @param string $key
     * @param string $label
     * @return array<string, mixed>|WP_Error
     */
    public static function add($provider_id, $key, $label = '') {
        $provider_id = sanitize_key((string) $provider_id);
        $key         = trim((string) $key);

        if ($provider_id === '') {
            return new WP_Error('wanyesea_ai_account_invalid', '缺少厂商 ID');
        }
        if ($key === '') {
            return new WP_Error('wanyesea_ai_account_empty', '密钥不能为空');
        }

        $all = self::all();
        if (!isset($all[$provider_id])) {
            $all[$provider_id] = array();
        }

        foreach ($all[$provider_id] as $account) {
            if (hash_equals($account['key'], $key)) {
                return new WP_Error('wanyesea_ai_account_duplicate', '该密钥已存在');
            }
        }

        $all[$provider_id][] = array(
            'id'             => 'acc_' . wp_generate_password(8, false, false),
            'label'          => sanitize_text_field((string) $label),
            'key'            => $key,
            'status'         => self::STATUS_ACTIVE,
            'note'           => '',
            'added_at'       => time(),
            'last_used_at'   => 0,
            'fail_count'     => 0,
            'last_error'     => '',
            'cooldown_until' => 0,
        );

        self::save_all($all);
        self::sync_legacy($provider_id);

        return end($all[$provider_id]);
    }

    /**
     * 更新密钥的状态 / 标签。
     *
     * @param string $provider_id
     * @param string $account_id
     * @param array<string, mixed> $fields
     * @return bool
     */
    public static function update($provider_id, $account_id, array $fields = array()) {
        $provider_id = sanitize_key((string) $provider_id);
        $account_id  = (string) $account_id;
        $all         = self::all();

        if (!isset($all[$provider_id])) {
            return false;
        }

        $found = false;
        foreach ($all[$provider_id] as $index => $account) {
            if ($account['id'] !== $account_id) {
                continue;
            }

            if (isset($fields['label'])) {
                $all[$provider_id][$index]['label'] = sanitize_text_field((string) $fields['label']);
            }
            if (isset($fields['status'])) {
                $status = sanitize_key((string) $fields['status']);
                if (in_array($status, array(self::STATUS_ACTIVE, self::STATUS_COOLING, self::STATUS_DISABLED), true)) {
                    $all[$provider_id][$index]['status'] = $status;
                }
                if ($status === self::STATUS_ACTIVE) {
                    $all[$provider_id][$index]['cooldown_until'] = 0;
                    $all[$provider_id][$index]['last_error']     = '';
                    $all[$provider_id][$index]['fail_count']     = 0;
                }
            }
            if (isset($fields['key']) && trim((string) $fields['key']) !== '') {
                $all[$provider_id][$index]['key'] = trim((string) $fields['key']);
            }

            $found = true;
            break;
        }

        if (!$found) {
            return false;
        }

        self::save_all($all);
        self::sync_legacy($provider_id);

        return true;
    }

    /**
     * @param string $provider_id
     * @param string $account_id
     * @return bool
     */
    public static function remove($provider_id, $account_id) {
        $provider_id = sanitize_key((string) $provider_id);
        $account_id  = (string) $account_id;
        $all         = self::all();

        if (!isset($all[$provider_id])) {
            return false;
        }

        $kept = array();
        foreach ($all[$provider_id] as $account) {
            if ($account['id'] !== $account_id) {
                $kept[] = $account;
            }
        }

        $all[$provider_id] = $kept;
        self::save_all($all);
        self::sync_legacy($provider_id);

        return true;
    }

    /**
     * 把所有密钥恢复为可用（人工重置）。
     *
     * @param string $provider_id
     */
    public static function reset_status($provider_id) {
        $provider_id = sanitize_key((string) $provider_id);
        $all         = self::all();

        if (!isset($all[$provider_id])) {
            return;
        }

        foreach ($all[$provider_id] as $index => $account) {
            $all[$provider_id][$index]['status']         = self::STATUS_ACTIVE;
            $all[$provider_id][$index]['cooldown_until'] = 0;
            $all[$provider_id][$index]['fail_count']     = 0;
            $all[$provider_id][$index]['last_error']     = '';
        }

        self::save_all($all);
        self::sync_legacy($provider_id);
    }

    /**
     * 清空某厂商的全部密钥。
     *
     * @param string $provider_id
     */
    public static function clear($provider_id) {
        $provider_id = sanitize_key((string) $provider_id);
        $all         = self::all();
        $all[$provider_id] = array();

        self::save_all($all);
        self::sync_legacy($provider_id);
    }

    /**
     * 上报一次成功：刷新最近使用时间。
     *
     * @param string $provider_id
     * @param string $used_key
     */
    public static function report_success($provider_id, $used_key) {
        self::touch($provider_id, $used_key, array(
            'last_used_at' => time(),
            'fail_count'   => 0,
        ));
    }

    /**
     * 上报一次失败：按状态码标记当前密钥，返回下一个可用密钥（没有则空字符串）。
     *
     * @param string $provider_id
     * @param string $used_key
     * @param int    $code
     * @param string $message
     * @return string
     */
    public static function report_failure($provider_id, $used_key, $code, $message = '') {
        $provider_id = sanitize_key((string) $provider_id);
        $code        = (int) $code;
        $all         = self::all();

        if (!isset($all[$provider_id])) {
            return '';
        }

        $now     = time();
        $changed = false;

        foreach ($all[$provider_id] as $index => $account) {
            if ($account['key'] !== (string) $used_key) {
                continue;
            }

            $all[$provider_id][$index]['last_used_at'] = $now;
            $all[$provider_id][$index]['last_error']   = sanitize_text_field((string) $message);

            if ($code === 401 || $code === 403) {
                $all[$provider_id][$index]['status']         = self::STATUS_DISABLED;
                $all[$provider_id][$index]['cooldown_until'] = 0;
            } elseif ($code === 402) {
                $all[$provider_id][$index]['status']         = self::STATUS_COOLING;
                $all[$provider_id][$index]['cooldown_until'] = $now + HOUR_IN_SECONDS;
            } elseif ($code === 429) {
                $all[$provider_id][$index]['status']         = self::STATUS_COOLING;
                $all[$provider_id][$index]['cooldown_until'] = $now + 5 * MINUTE_IN_SECONDS;
            } else {
                $all[$provider_id][$index]['fail_count'] = (int) $account['fail_count'] + 1;
            }

            $changed = true;
            break;
        }

        if ($changed) {
            self::save_all($all);
            self::sync_legacy($provider_id);
        } else {
            // 密钥不在库里（例如来自环境变量），无法轮换。
            return '';
        }

        return self::active_key($provider_id);
    }

    /**
     * @param string               $provider_id
     * @param string               $used_key
     * @param array<string, mixed> $fields
     */
    private static function touch($provider_id, $used_key, array $fields) {
        $provider_id = sanitize_key((string) $provider_id);
        $all         = self::all();

        if (!isset($all[$provider_id])) {
            return;
        }

        foreach ($all[$provider_id] as $index => $account) {
            if ($account['key'] !== (string) $used_key) {
                continue;
            }
            foreach ($fields as $key => $value) {
                $all[$provider_id][$index][$key] = $value;
            }
            break;
        }

        self::save_all($all);
    }

    /**
     * 状态码是否属于「应换密钥重试」。
     *
     * @param int $code
     * @return bool
     */
    public static function is_rotation_code($code) {
        return in_array((int) $code, array(401, 402, 403, 429), true);
    }

    /**
     * 「使用中」的密钥写回旧字段，保证既有读取路径立即生效。
     *
     * @param string $provider_id
     */
    public static function sync_legacy($provider_id) {
        $provider_id = sanitize_key((string) $provider_id);
        if ($provider_id === '' || !self::has_entry($provider_id) || !empty(self::$syncing[$provider_id])) {
            return;
        }

        self::$syncing[$provider_id] = true;
        $key = self::active_key($provider_id);
        $field = 'connector_' . $provider_id . '_api_key';

        // 1) 插件选项字段
        $opt = get_option(wanyesea_ai_option_name(), array());
        if (!is_array($opt)) {
            $opt = array();
        }
        if ((string) ($opt[$field] ?? '') !== $key) {
            $opt[$field] = $key;
            update_option(wanyesea_ai_option_name(), $opt);
            if (function_exists('wanyesea_ai_reset_cache')) {
                wanyesea_ai_reset_cache();
            }
        }

        // 2) Connectors 选项（官方 / 自定义 / 网关）
        if (class_exists('WanYesea_AI_Gateway_Settings') && WanYesea_AI_Gateway_Settings::is_gateway_provider_id($provider_id)) {
            WanYesea_AI_Gateway_Settings::sync_api_key_to_connectors(
                WanYesea_AI_Gateway_Settings::slot_id_for_provider_id($provider_id),
                $key
            );
        } elseif (class_exists('WanYesea_AI_Custom_Connectors') && WanYesea_AI_Custom_Connectors::is_custom_provider($provider_id)) {
            $option_name = WanYesea_AI_Custom_Connectors::wp_option_name($provider_id);
            if ($option_name !== '') {
                self::write_option($option_name, $key);
            }
        } elseif (class_exists('WanYesea_AI_Connectors')) {
            $names = WanYesea_AI_Connectors::connector_option_names();
            if (isset($names[$provider_id])) {
                self::write_option($names[$provider_id], $key);
            }
        }

        self::$syncing[$provider_id] = false;
    }

    /**
     * @param string $option_name
     * @param string $key
     */
    private static function write_option($option_name, $key) {
        if ($key === '') {
            delete_option($option_name);
            return;
        }
        update_option($option_name, sanitize_text_field($key), false);
    }

    /**
     * 首次运行：把旧的单密钥平移为一条「默认密钥」。
     */
    public static function migrate_legacy() {
        if (get_option(self::OPTION_KEY, null) !== null) {
            return;
        }

        $accounts = array();
        foreach (self::provider_ids_all() as $provider_id) {
            $legacy = self::legacy_key($provider_id);
            if ($legacy === '') {
                continue;
            }
            $accounts[$provider_id] = array(array(
                'id'             => 'acc_' . wp_generate_password(8, false, false),
                'label'          => '默认密钥',
                'key'            => $legacy,
                'status'         => self::STATUS_ACTIVE,
                'note'           => '',
                'added_at'       => time(),
                'last_used_at'   => 0,
                'fail_count'     => 0,
                'last_error'     => '',
                'cooldown_until' => 0,
            ));
        }

        self::save_all($accounts);
    }

    /**
     * 未经账号库解析的旧单密钥。
     *
     * @param string $provider_id
     * @return string
     */
    private static function legacy_key($provider_id) {
        $provider_id = sanitize_key((string) $provider_id);
        $opt         = get_option(wanyesea_ai_option_name(), array());
        $field       = 'connector_' . $provider_id . '_api_key';

        if (is_array($opt) && !empty($opt[$field]) && is_string($opt[$field])) {
            return trim($opt[$field]);
        }

        if (class_exists('WanYesea_AI_Gateway_Settings') && WanYesea_AI_Gateway_Settings::is_gateway_provider_id($provider_id)) {
            $slot = WanYesea_AI_Gateway_Settings::get_slot(WanYesea_AI_Gateway_Settings::slot_id_for_provider_id($provider_id));
            if (!empty($slot['api_key']) && is_string($slot['api_key'])) {
                return trim($slot['api_key']);
            }
            $core = get_option(WanYesea_AI_Gateway_Settings::connector_option_name(
                WanYesea_AI_Gateway_Settings::slot_id_for_provider_id($provider_id)
            ), '');
            return is_string($core) ? trim($core) : '';
        }

        if (class_exists('WanYesea_AI_Custom_Connectors') && WanYesea_AI_Custom_Connectors::is_custom_provider($provider_id)) {
            $option_name = WanYesea_AI_Custom_Connectors::wp_option_name($provider_id);
            $stored      = $option_name !== '' ? get_option($option_name, '') : '';
            return is_string($stored) ? trim($stored) : '';
        }

        if (class_exists('WanYesea_AI_Connectors')) {
            $names = WanYesea_AI_Connectors::connector_option_names();
            if (isset($names[$provider_id])) {
                $stored = get_option($names[$provider_id], '');
                return is_string($stored) ? trim($stored) : '';
            }
        }

        return '';
    }

    /**
     * 全部厂商 ID（官方 + 自定义 + 网关 slot）。
     *
     * @return list<string>
     */
    public static function provider_ids_all() {
        $ids = array();

        if (class_exists('WanYesea_AI_Connectors')) {
            $ids = array_merge($ids, WanYesea_AI_Connectors::provider_ids());
        } else {
            $ids = array_merge($ids, array('openai', 'google', 'anthropic'));
        }

        if (class_exists('WanYesea_AI_Custom_Connectors')) {
            $ids = array_merge($ids, WanYesea_AI_Custom_Connectors::provider_ids());
        }

        if (class_exists('WanYesea_AI_Gateway_Settings')) {
            foreach (WanYesea_AI_Gateway_Settings::get_slots() as $slot_id => $slot) {
                unset($slot);
                $ids[] = WanYesea_AI_Gateway_Settings::provider_id_for_slot($slot_id);
            }
        }

        return array_values(array_unique(array_map('sanitize_key', $ids)));
    }

    /**
     * @param string $key
     * @return string
     */
    public static function mask($key) {
        $key = (string) $key;
        if ($key === '') {
            return '';
        }
        if (strlen($key) <= 10) {
            return substr($key, 0, 2) . '…' . substr($key, -2);
        }

        return substr($key, 0, 4) . '…' . substr($key, -4);
    }
}

add_action('plugins_loaded', array('WanYesea_AI_Provider_Accounts', 'migrate_legacy'), 6);
