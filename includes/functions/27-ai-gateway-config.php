<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

/**
 * 入站端点配置（wanyesea_ai_gateway_endpoint）。
 *
 * 与「出站中转」无关；这里只描述对外暴露的 /chat/completions 与 /messages。
 */
final class WanYesea_AI_Gateway_Config {

    const OPTION_KEY = 'wanyesea_ai_gateway_endpoint';

    const PROTOCOL_OPENAI    = 'openai';
    const PROTOCOL_ANTHROPIC = 'anthropic';
    const PROTOCOL_RESPONSES = 'responses';

    /**
     * @return array<string, mixed>
     */
    public static function defaults() {
        return array(
            'enabled'            => false,
            'protocols'          => array(self::PROTOCOL_OPENAI, self::PROTOCOL_ANTHROPIC, self::PROTOCOL_RESPONSES),
            'require_key'        => true,
            'allow_anonymous'    => false,
            'max_body_kb'        => 1024,
            'log_retention_days' => 30,
        );
    }

    /**
     * @param mixed $value
     */
    public static function normalize_enabled($value) {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }
        return in_array(strtolower(trim((string) $value)), array('1', 'true', 'on', 'yes'), true);
    }

    /**
     * @return array<string, mixed>
     */
    public static function get() {
        $stored = get_option(self::OPTION_KEY, array());
        $stored = is_array($stored) ? $stored : array();
        $out    = self::defaults();

        $out['enabled']         = self::normalize_enabled($stored['enabled'] ?? false);
        $out['require_key']     = array_key_exists('require_key', $stored) ? self::normalize_enabled($stored['require_key']) : true;
        $out['allow_anonymous'] = self::normalize_enabled($stored['allow_anonymous'] ?? false);

        if (isset($stored['protocols']) && is_array($stored['protocols'])) {
            $out['protocols'] = self::sanitize_protocols($stored['protocols']);
        }

        if (isset($stored['max_body_kb'])) {
            $out['max_body_kb'] = max(16, min(16384, absint($stored['max_body_kb'])));
        }

        if (isset($stored['log_retention_days'])) {
            $out['log_retention_days'] = max(1, min(365, absint($stored['log_retention_days'])));
        }

        return $out;
    }

    /**
     * @param mixed $protocols
     * @return list<string>
     */
    public static function sanitize_protocols($protocols) {
        if (!is_array($protocols)) {
            $protocols = array($protocols);
        }

        $allowed = array(self::PROTOCOL_OPENAI, self::PROTOCOL_ANTHROPIC, self::PROTOCOL_RESPONSES);
        $out     = array_values(array_intersect($allowed, array_map('sanitize_key', array_map('strval', $protocols))));

        return $out === array() ? $allowed : $out;
    }

    /**
     * @return bool
     */
    public static function is_enabled() {
        $config = self::get();
        return !empty($config['enabled']);
    }

    /**
     * @param string $protocol openai|anthropic
     * @return bool
     */
    public static function protocol_enabled($protocol) {
        $config = self::get();
        return in_array($protocol, $config['protocols'], true);
    }

    /**
     * 保存后台表单提交的端点配置。
     *
     * @param array<string, mixed> $input
     */
    public static function save(array $input) {
        $current = self::get();

        $protocols = isset($input['protocols']) && is_array($input['protocols'])
            ? self::sanitize_protocols($input['protocols'])
            : $current['protocols'];

        $config = array(
            'enabled'            => !empty($input['enabled']),
            'protocols'          => $protocols,
            'require_key'        => !empty($input['require_key']),
            'allow_anonymous'    => !empty($input['allow_anonymous']),
            'max_body_kb'        => isset($input['max_body_kb'])
                ? max(16, min(16384, absint($input['max_body_kb'])))
                : $current['max_body_kb'],
            'log_retention_days' => isset($input['log_retention_days'])
                ? max(1, min(365, absint($input['log_retention_days'])))
                : $current['log_retention_days'],
        );

        update_option(self::OPTION_KEY, $config, false);
    }

    /**
     * @return int 字节
     */
    public static function max_body_bytes() {
        $config = self::get();
        return (int) $config['max_body_kb'] * 1024;
    }

    /**
     * @param string $protocol
     * @return string
     */
    public static function endpoint_url($protocol = self::PROTOCOL_OPENAI) {
        if ($protocol === self::PROTOCOL_ANTHROPIC) {
            $path = '/messages';
        } elseif ($protocol === self::PROTOCOL_RESPONSES) {
            $path = '/responses';
        } else {
            $path = '/chat/completions';
        }

        return rest_url('wanyesea-gateway/v1' . $path);
    }

    /**
     * OpenAI 兼容客户端的 base_url（末尾不带 /）。
     *
     * @return string
     */
    public static function base_url() {
        return untrailingslashit(rest_url(self::namespace_name()));
    }

    /**
     * Anthropic 客户端的 base_url。
     *
     * Anthropic SDK 会自己拼 /v1/messages，所以这里只给到命名空间的前一段。
     *
     * @return string
     */
    public static function anthropic_base_url() {
        return untrailingslashit(rest_url('wanyesea-gateway'));
    }

    /**
     * 模型列表端点。
     *
     * @return string
     */
    public static function models_url() {
        return rest_url(self::namespace_name() . '/models');
    }

    /**
     * @return string
     */
    public static function namespace_name() {
        return 'wanyesea-gateway/v1';
    }
}

/**
 * 后台保存时把端点配置从主表单里分流出来。
 *
 * 主表单仍提交 wanyesea_ai_options[...]，但端点配置按文档落在独立 option 键，
 * 避免和既有 wanyesea_ai_options 结构混在一起。
 *
 * @param array<string, mixed> $out
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function wanyesea_ai_gateway_save_form_config($out, $input) {
    if (isset($input['gateway_endpoint']) && is_array($input['gateway_endpoint'])) {
        WanYesea_AI_Gateway_Config::save($input['gateway_endpoint']);
    }

    return $out;
}
add_filter('wanyesea_ai_sanitize_options', 'wanyesea_ai_gateway_save_form_config', 20, 2);
