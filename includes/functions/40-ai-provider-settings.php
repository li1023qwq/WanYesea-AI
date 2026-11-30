<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

/**
 * Provider 级设置：启用开关、显示名、端点（Base URL / 中转）与自建供应商的增删复制。
 *
 * 这里不复制既有存储：官方 / 自定义厂商的端点仍写 `relay_{pid}_*` 选项，
 * 自建供应商仍是 `wanyesea-gateway*` slot，保证既有读取路径与 AI Client 注册不变。
 */
final class WanYesea_AI_Provider_Settings {

    const FLAGS_KEY = 'wanyesea_ai_provider_flags';
    const NAMES_KEY = 'wanyesea_ai_provider_names';

    /**
     * @return array<string, bool>
     */
    public static function flags() {
        $stored = get_option(self::FLAGS_KEY, array());
        $stored = is_array($stored) ? $stored : array();
        $out    = array();

        foreach ($stored as $provider_id => $value) {
            $provider_id = sanitize_key((string) $provider_id);
            if ($provider_id !== '') {
                $out[$provider_id] = (bool) $value;
            }
        }

        return $out;
    }

    /**
     * 默认启用；只有显式关闭过的厂商才返回 false。
     *
     * @param string $provider_id
     * @return bool
     */
    public static function is_enabled($provider_id) {
        $provider_id = sanitize_key((string) $provider_id);
        $flags       = self::flags();

        return !isset($flags[$provider_id]) || $flags[$provider_id];
    }

    /**
     * @param string $provider_id
     * @param bool   $enabled
     */
    public static function set_enabled($provider_id, $enabled) {
        $provider_id = sanitize_key((string) $provider_id);
        if ($provider_id === '') {
            return;
        }

        $flags = self::flags();
        $flags[$provider_id] = (bool) $enabled;
        update_option(self::FLAGS_KEY, $flags, false);
        self::flush_registry();
    }

    /**
     * @param string $provider_id
     * @param string $fallback
     * @return string
     */
    public static function display_name($provider_id, $fallback = '') {
        $provider_id = sanitize_key((string) $provider_id);
        $stored      = get_option(self::NAMES_KEY, array());
        $stored      = is_array($stored) ? $stored : array();

        if (isset($stored[$provider_id]) && trim((string) $stored[$provider_id]) !== '') {
            return trim((string) $stored[$provider_id]);
        }

        return $fallback !== '' ? $fallback : $provider_id;
    }

    /**
     * @param string $provider_id
     * @param string $name
     */
    public static function set_name($provider_id, $name) {
        $provider_id = sanitize_key((string) $provider_id);
        if ($provider_id === '') {
            return;
        }

        $stored = get_option(self::NAMES_KEY, array());
        $stored = is_array($stored) ? $stored : array();

        $name = sanitize_text_field((string) $name);
        if ($name === '') {
            unset($stored[$provider_id]);
        } else {
            $stored[$provider_id] = $name;
        }

        update_option(self::NAMES_KEY, $stored, false);
        self::flush_registry();
    }

    /**
     * 端点信息（官方地址 / 生效地址 / 覆盖值 / 是否可编辑）。
     *
     * @param string $provider_id
     * @return array<string, mixed>
     */
    public static function endpoint($provider_id) {
        $provider_id = sanitize_key((string) $provider_id);
        $provider    = class_exists('WanYesea_AI_Provider_Registry')
            ? WanYesea_AI_Provider_Registry::get($provider_id)
            : null;

        $out = array(
            'official' => '',
            'effective'=> '',
            'override' => '',
            'mode'     => '',
            'protocol' => 'openai',
            'editable' => false,
            'slot_id'  => '',
        );

        if (!is_array($provider)) {
            return $out;
        }

        $type              = (string) ($provider['type'] ?? '');
        $out['protocol']   = (string) ($provider['protocol'] ?? 'openai');
        $out['effective']  = (string) ($provider['base_url'] ?? '');
        $out['mode']       = (string) ($provider['endpoint_mode'] ?? '');

        if ($type === WanYesea_AI_Provider_Registry::TYPE_GATEWAY) {
            $out['editable'] = true;
            $out['slot_id']  = (string) ($provider['meta']['slot_id'] ?? '');
            $out['override'] = $out['effective'];
            return $out;
        }

        $official = '';
        if (class_exists('WanYesea_AI_Relay')) {
            $urls     = method_exists('WanYesea_AI_Relay', 'all_official_base_urls')
                ? WanYesea_AI_Relay::all_official_base_urls()
                : WanYesea_AI_Relay::official_base_urls();
            $official = isset($urls[$provider_id]) ? rtrim((string) $urls[$provider_id], '/') : '';
        }

        $out['official'] = $official;
        $out['editable'] = true;

        if (function_exists('wanyesea_ai_switcher_on') && wanyesea_ai_switcher_on('relay_' . $provider_id . '_enabled', false)) {
            $out['override'] = (string) wanyesea_ai_get_option('relay_' . $provider_id . '_base_url', '');
        }

        return $out;
    }

    /**
     * 保存端点：官方 / 自定义厂商走「中转 Base URL」，自建供应商直接改 slot 根地址。
     *
     * @param string $provider_id
     * @param string $url 空字符串表示恢复官方
     * @return true|WP_Error
     */
    public static function save_endpoint($provider_id, $url) {
        $provider_id = sanitize_key((string) $provider_id);
        $provider    = class_exists('WanYesea_AI_Provider_Registry')
            ? WanYesea_AI_Provider_Registry::get($provider_id)
            : null;

        if (!is_array($provider)) {
            return new WP_Error('wanyesea_ai_provider_not_found', '供应商不存在', array('status' => 404));
        }

        $url = trim((string) $url);

        if ((string) $provider['type'] === WanYesea_AI_Provider_Registry::TYPE_GATEWAY) {
            if ($url === '') {
                return new WP_Error('wanyesea_ai_endpoint_empty', '自建供应商必须填写根地址', array('status' => 400));
            }
            $normalized = WanYesea_AI_Gateway_Settings::normalize_site_url($url);
            if ($normalized === '') {
                return new WP_Error('wanyesea_ai_endpoint_invalid', '地址无效，请填写 http(s)://主机[:端口]', array('status' => 400));
            }
            WanYesea_AI_Gateway_Settings::update_slot(
                WanYesea_AI_Gateway_Settings::slot_id_for_provider_id($provider_id),
                array('site_url' => $normalized)
            );
            return true;
        }

        $option = wanyesea_ai_get_option('', array());
        if (!is_array($option)) {
            $option = array();
        }

        if ($url === '') {
            $option['relay_' . $provider_id . '_enabled'] = 0;
            $option['relay_' . $provider_id . '_base_url'] = '';
        } else {
            $normalized = WanYesea_AI_Relay::normalize_relay_base_url($url);
            if ($normalized === '') {
                return new WP_Error('wanyesea_ai_endpoint_invalid', '地址无效，请填写完整的 http(s) URL', array('status' => 400));
            }
            $option['relay_enabled'] = 1;
            $option['relay_' . $provider_id . '_enabled'] = 1;
            $option['relay_' . $provider_id . '_base_url'] = $normalized;
        }

        update_option(WANYESEA_AI_OPTION, $option);
        wanyesea_ai_reset_cache();

        /**
         * 端点变更后与「保存设置」同路径通知各模块（Provider 缓存 / Connectors 同步等）。
         *
         * @param array<string, mixed> $option
         */
        do_action('wanyesea_ai_options_saved', $option);

        if (function_exists('wanyesea_ai_provider_registry_flush')) {
            wanyesea_ai_provider_registry_flush();
        }

        return true;
    }

    /**
     * 新建自建供应商（即创建一个新的网关 slot）。
     *
     * @param array<string, mixed> $args name / base_url / mode / key
     * @return array{provider_id:string,slot_id:string}|WP_Error
     */
    public static function create(array $args) {
        $name = isset($args['name']) ? sanitize_text_field((string) $args['name']) : '';
        if ($name === '') {
            $name = '自建供应商';
        }

        $base = WanYesea_AI_Gateway_Settings::normalize_site_url($args['base_url'] ?? '');
        if ($base === '') {
            return new WP_Error('wanyesea_ai_provider_base_invalid', '请填写有效的根地址（http(s)://主机[:端口]）', array('status' => 400));
        }

        $mode = isset($args['mode']) && $args['mode'] === WanYesea_AI_Gateway_Settings::MODE_ANTHROPIC
            ? WanYesea_AI_Gateway_Settings::MODE_ANTHROPIC
            : WanYesea_AI_Gateway_Settings::MODE_OPENAI;

        $slot_id = self::unique_slot_id();
        $key     = isset($args['key']) ? trim((string) $args['key']) : '';

        WanYesea_AI_Gateway_Settings::update_slot($slot_id, array(
            'enabled'  => true,
            'name'     => $name,
            'site_url' => $base,
            'mode'     => $mode,
            'models'   => array(),
        ));

        $provider_id = WanYesea_AI_Gateway_Settings::provider_id_for_slot($slot_id);
        self::set_name($provider_id, $name);
        self::set_enabled($provider_id, true);

        if ($key !== '') {
            $result = WanYesea_AI_Provider_Accounts::add($provider_id, $key, '默认密钥');
            if (is_wp_error($result)) {
                return $result;
            }
        }

        return array('provider_id' => $provider_id, 'slot_id' => $slot_id);
    }

    /**
     * @return string
     */
    private static function unique_slot_id() {
        $existing = array();
        foreach (WanYesea_AI_Gateway_Settings::get_slots() as $slot_id => $slot) {
            unset($slot);
            $existing[(string) $slot_id] = true;
        }

        for ($i = 1; $i <= 99; $i++) {
            $candidate = 'custom_' . $i;
            if (!isset($existing[$candidate])) {
                return $candidate;
            }
        }

        return 'custom_' . wp_generate_password(4, false, false);
    }

    /**
     * 删除自建供应商（官方 / 自定义厂商不可删除）。
     *
     * @param string $provider_id
     * @return true|WP_Error
     */
    public static function remove($provider_id) {
        $provider_id = sanitize_key((string) $provider_id);

        if (!class_exists('WanYesea_AI_Gateway_Settings') || !WanYesea_AI_Gateway_Settings::is_gateway_provider_id($provider_id)) {
            return new WP_Error('wanyesea_ai_provider_not_removable', '只有自建供应商可以移除', array('status' => 400));
        }

        $slot_id = WanYesea_AI_Gateway_Settings::slot_id_for_provider_id($provider_id);

        $relays = array();
        foreach (WanYesea_AI_Gateway_Settings::get_relays() as $relay) {
            if ((string) ($relay['key'] ?? '') !== $slot_id) {
                $relays[] = $relay;
            }
        }
        WanYesea_AI_Gateway_Settings::save_relays($relays);
        WanYesea_AI_Gateway_Settings::sync_api_key_to_connectors($slot_id, '');

        WanYesea_AI_Provider_Accounts::clear($provider_id);
        WanYesea_AI_Provider_Models::clear($provider_id);

        $flags = self::flags();
        unset($flags[$provider_id]);
        update_option(self::FLAGS_KEY, $flags, false);

        $names = get_option(self::NAMES_KEY, array());
        if (is_array($names) && isset($names[$provider_id])) {
            unset($names[$provider_id]);
            update_option(self::NAMES_KEY, $names, false);
        }

        if (function_exists('wanyesea_ai_provider_registry_flush')) {
            wanyesea_ai_provider_registry_flush();
        }

        return true;
    }

    /**
     * 复制为新的自建供应商（端点 / 密钥 / 模型一并复制）。
     *
     * @param string $provider_id
     * @return array{provider_id:string,slot_id:string}|WP_Error
     */
    public static function duplicate($provider_id) {
        $provider_id = sanitize_key((string) $provider_id);
        $provider    = WanYesea_AI_Provider_Registry::get($provider_id);

        if (!is_array($provider)) {
            return new WP_Error('wanyesea_ai_provider_not_found', '供应商不存在', array('status' => 404));
        }

        $endpoint = self::endpoint($provider_id);
        if ((string) $endpoint['effective'] === '') {
            return new WP_Error('wanyesea_ai_provider_no_base', '该供应商还没有可复制的根地址', array('status' => 400));
        }

        $mode = self::gateway_mode_for_protocol((string) $provider['protocol']);
        if (is_wp_error($mode)) {
            return $mode;
        }

        $created = self::create(array(
            'name'     => self::display_name($provider_id, (string) $provider['label']) . ' 副本',
            'base_url' => (string) $endpoint['effective'],
            'mode'     => $mode,
        ));

        if (is_wp_error($created)) {
            return $created;
        }

        $new_id = $created['provider_id'];

        foreach (WanYesea_AI_Provider_Accounts::get($provider_id) as $account) {
            WanYesea_AI_Provider_Accounts::add($new_id, (string) $account['key'], (string) $account['label']);
        }

        if (WanYesea_AI_Provider_Models::has_data($provider_id)) {
            WanYesea_AI_Provider_Models::set_fetched(
                $new_id,
                WanYesea_AI_Provider_Models::fetched($provider_id),
                false
            );
            $entry = WanYesea_AI_Provider_Models::get($provider_id);
            if ($entry['enabled'] !== null) {
                WanYesea_AI_Provider_Models::set_enabled($new_id, $entry['enabled']);
            }
        }

        WanYesea_AI_Provider_Settings::set_enabled($new_id, self::is_enabled($provider_id));

        return $created;
    }

    /**
     * 自建供应商目前只承载 OpenAI / Anthropic 两种出站协议；
     * Google 原生协议复制时明确拒绝，避免静默降级成 OpenAI。
     *
     * @param string $protocol
     * @return string|WP_Error
     */
    private static function gateway_mode_for_protocol($protocol) {
        if ($protocol === WanYesea_AI_Provider_Registry::PROTOCOL_ANTHROPIC) {
            return WanYesea_AI_Gateway_Settings::MODE_ANTHROPIC;
        }
        if ($protocol === WanYesea_AI_Provider_Registry::PROTOCOL_GOOGLE) {
            return new WP_Error(
                'wanyesea_ai_provider_duplicate_protocol_unsupported',
                '暂不支持复制 Google 原生供应商；请改为新建 OpenAI 兼容或 Anthropic 供应商',
                array('status' => 400)
            );
        }

        return WanYesea_AI_Gateway_Settings::MODE_OPENAI;
    }

    private static function flush_registry() {
        if (function_exists('wanyesea_ai_provider_registry_flush')) {
            wanyesea_ai_provider_registry_flush();
        }
    }
}
