<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

/**
 * 统一 Provider 注册表。
 *
 * 本插件历史上存在三条互不相干的注册路线（官方 Connectors、自定义 Connectors、
 * 统一网关 slot）。入站网关需要可靠枚举「可路由的上游」，因此这里把它们收敛成
 * 一份只读描述；既有类与选项键保持不变，注册表只做聚合。
 *
 * 字段约定：
 * - id           Provider ID（与 AI Client Registry / 选项键保持一致）
 * - type         native | custom | gateway
 * - protocol     openai | anthropic | google（出站请求协议）
 * - auth         bearer | x-api-key | x-goog-api-key
 * - base_url     已含版本路径的 API 根（如 https://api.openai.com/v1）
 * - models       list<array{id:string, capabilities:list<string>}>
 */
final class WanYesea_AI_Provider_Registry {

    const TYPE_NATIVE  = 'native';
    const TYPE_CUSTOM  = 'custom';
    const TYPE_GATEWAY = 'gateway';

    const PROTOCOL_OPENAI    = 'openai';
    const PROTOCOL_ANTHROPIC = 'anthropic';
    const PROTOCOL_GOOGLE    = 'google';

    /** @var array<string, array<string, mixed>>|null */
    private static $cache = null;

    /** @var int */
    private static $cache_generation = -1;

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function all() {
        $generation = isset($GLOBALS['wanyesea_ai_opt_generation'])
            ? (int) $GLOBALS['wanyesea_ai_opt_generation']
            : 0;

        if (self::$cache !== null && self::$cache_generation === $generation) {
            return self::$cache;
        }

        $providers = array();

        foreach (self::native_providers() as $id => $provider) {
            $providers[$id] = $provider;
        }
        foreach (self::custom_providers() as $id => $provider) {
            $providers[$id] = $provider;
        }
        foreach (self::gateway_providers() as $id => $provider) {
            $providers[$id] = $provider;
        }

        /**
         * 过滤完整 Provider 描述表（新增来源或覆盖字段用）。
         *
         * @param array<string, array<string, mixed>> $providers
         */
        $providers = apply_filters('wanyesea_ai_provider_registry_all', $providers);

        self::$cache            = is_array($providers) ? $providers : array();
        self::$cache_generation = $generation;

        return self::$cache;
    }

    /**
     * 清空请求内缓存（保存网关 / 路由后调用）。
     */
    public static function flush() {
        self::$cache            = null;
        self::$cache_generation = -1;
    }

    /**
     * @param string $provider_id
     * @return array<string, mixed>|null
     */
    public static function get($provider_id) {
        $provider_id = sanitize_key((string) $provider_id);
        $all         = self::all();

        return isset($all[$provider_id]) ? $all[$provider_id] : null;
    }

    /**
     * @param array<string, mixed> $provider
     * @return bool
     */
    public static function is_available(array $provider) {
        return !empty($provider['enabled'])
            && (string) ($provider['base_url'] ?? '') !== ''
            && ((string) ($provider['api_key'] ?? '') !== '' || !empty($provider['keyless']));
    }

    /**
     * @param string $capability text|image
     * @return list<string>
     */
    public static function available_provider_ids($capability = 'text') {
        $ids = array();
        foreach (self::all() as $id => $provider) {
            if (!self::is_available($provider)) {
                continue;
            }
            if (!self::provider_supports($provider, $capability)) {
                continue;
            }
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $provider
     * @param string               $capability
     * @return bool
     */
    public static function provider_supports(array $provider, $capability) {
        $capability = sanitize_key((string) $capability);
        $caps       = isset($provider['capabilities']) && is_array($provider['capabilities'])
            ? $provider['capabilities']
            : array();

        return in_array($capability, $caps, true);
    }

    /**
     * 已知模型反查 Provider。
     *
     * @param string $model_id
     * @param string $capability
     * @return array{provider_id:string,model_id:string}|null
     */
    public static function find_model($model_id, $capability = 'text') {
        $model_id = trim((string) $model_id);
        if ($model_id === '') {
            return null;
        }

        foreach (self::all() as $id => $provider) {
            if (!self::is_available($provider) || !self::provider_supports($provider, $capability)) {
                continue;
            }
            foreach ((array) ($provider['models'] ?? array()) as $model) {
                if (!is_array($model) || (string) ($model['id'] ?? '') !== $model_id) {
                    continue;
                }
                if (!in_array($capability, (array) ($model['capabilities'] ?? array()), true)) {
                    continue;
                }
                return array('provider_id' => $id, 'model_id' => $model_id);
            }
        }

        return null;
    }

    /**
     * 模型库里的勾选结果（注册表能力名：text|image）。
     *
     * @param string $provider_id
     * @return list<array{id:string,capabilities:list<string>}>|null null 表示模型库没有该厂商数据
     */
    public static function store_models($provider_id) {
        if (!class_exists('WanYesea_AI_Provider_Models') || !WanYesea_AI_Provider_Models::has_data($provider_id)) {
            return null;
        }

        $out = array();
        foreach (WanYesea_AI_Provider_Models::active_models($provider_id) as $model) {
            $caps = array();
            foreach ((array) ($model['capabilities'] ?? array()) as $cap) {
                if ($cap === 'image') {
                    $caps[] = 'image';
                } elseif (in_array($cap, array('text', 'vision'), true)) {
                    $caps[] = 'text';
                }
            }
            $out[] = array(
                'id'           => (string) $model['id'],
                'capabilities' => array_values(array_unique($caps)),
            );
        }

        return $out;
    }

    /**
     * @param string $provider_id
     * @param string $capability
     * @return string
     */
    public static function default_model($provider_id, $capability = 'text') {
        $provider_id = sanitize_key((string) $provider_id);
        $provider    = self::get($provider_id);
        $capability  = sanitize_key((string) $capability);

        if (is_array($provider)) {
            foreach ((array) ($provider['models'] ?? array()) as $model) {
                if (!is_array($model)) {
                    continue;
                }
                $caps = isset($model['capabilities']) && is_array($model['capabilities'])
                    ? $model['capabilities']
                    : array();
                if (in_array($capability, $caps, true) && (string) ($model['id'] ?? '') !== '') {
                    return (string) $model['id'];
                }
            }
        }

        if ($capability === 'image') {
            $defaults = apply_filters('wanyesea_ai_provider_default_image_models', array(), $provider_id);
        } else {
            $defaults = apply_filters('wanyesea_ai_provider_default_text_models', array(
                'openai'    => array('gpt-4o-mini', 'gpt-4o'),
                'anthropic' => array('claude-sonnet-4-5', 'claude-3-5-sonnet-latest'),
                'google'    => array('gemini-2.5-flash', 'gemini-2.5-pro'),
            ), $provider_id);
        }

        // 模型库里有数据时以勾选为准：全不选就明确路由失败，不回退到内置默认。
        if (class_exists('WanYesea_AI_Provider_Models') && WanYesea_AI_Provider_Models::has_data($provider_id)) {
            return '';
        }

        if (isset($defaults[$provider_id]) && is_array($defaults[$provider_id]) && isset($defaults[$provider_id][0])) {
            return (string) $defaults[$provider_id][0];
        }

        return '';
    }

    /**
     * 后台下拉选项：id => 展示名。
     *
     * @return array<string, string>
     */
    public static function choices() {
        $out = array();
        foreach (self::all() as $id => $provider) {
            $label = (string) ($provider['label'] ?? $id);
            $type  = (string) ($provider['type'] ?? '');
            $suffix = $type !== '' ? '（' . $type . '）' : '';
            $state  = self::is_available($provider) ? '' : ' · 未就绪';
            $out[$id] = $label . $suffix . $state;
        }

        return $out;
    }

    /**
     * 所有可路由模型 ID（/models 端点用）。
     *
     * @param string $capability
     * @return list<string>
     */
    public static function all_model_ids($capability = 'text') {
        $capability = sanitize_key((string) $capability);
        $ids = array();
        foreach (self::all() as $id => $provider) {
            if (!self::is_available($provider) || !self::provider_supports($provider, $capability)) {
                continue;
            }
            foreach ((array) ($provider['models'] ?? array()) as $model) {
                if (!is_array($model)) {
                    continue;
                }
                $caps = isset($model['capabilities']) && is_array($model['capabilities'])
                    ? $model['capabilities']
                    : array();
                if (!in_array($capability, $caps, true)) {
                    continue;
                }
                $id_model = (string) ($model['id'] ?? '');
                if ($id_model !== '') {
                    $ids[] = $id_model;
                }
            }

            // 原生 Provider 的模型池为空时 /models 也要能列出兜底模型。
            $default = self::default_model($id, $capability);
            if ($default !== '') {
                $ids[] = $default;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * 官方 Provider（openai / google / anthropic）。
     *
     * @return array<string, array<string, mixed>>
     */
    private static function native_providers() {
        $ids = class_exists('WanYesea_AI_Connectors')
            ? WanYesea_AI_Connectors::provider_ids()
            : array('openai', 'google', 'anthropic');

        $out = array();
        foreach ($ids as $id) {
            $id     = sanitize_key((string) $id);
            $key    = function_exists('wanyesea_ai_get_connector_api_key_resolved')
                ? (string) wanyesea_ai_get_connector_api_key_resolved($id)
                : '';
            $base   = '';
            $mode   = '';
            if (function_exists('wanyesea_ai_get_provider_effective_endpoint')) {
                $endpoint = wanyesea_ai_get_provider_effective_endpoint($id);
                $base     = isset($endpoint['url']) ? (string) $endpoint['url'] : '';
                $mode     = isset($endpoint['mode']) ? (string) $endpoint['mode'] : '';
            }

            $protocol = self::PROTOCOL_OPENAI;
            if ($id === 'anthropic') {
                $protocol = self::PROTOCOL_ANTHROPIC;
            } elseif ($id === 'google') {
                // 官方域名走 Gemini 原生协议；中转（多为 One API）按 OpenAI 兼容处理。
                $protocol = $mode === 'relay' ? self::PROTOCOL_OPENAI : self::PROTOCOL_GOOGLE;
            }

            $models = array();
            $hint   = function_exists('wanyesea_ai_get_text_model_hint_for_provider')
                ? (string) wanyesea_ai_get_text_model_hint_for_provider($id)
                : '';
            $store  = self::store_models($id);
            if ($store !== null) {
                $models = $store;
            } elseif ($hint !== '') {
                $models[] = array('id' => $hint, 'capabilities' => array('text'));
            }

            $meta = function_exists('wanyesea_ai_connect_provider_meta')
                ? wanyesea_ai_connect_provider_meta()
                : array();
            $label = isset($meta[$id]['label']) ? (string) $meta[$id]['label'] : ucfirst($id);
            if (class_exists('WanYesea_AI_Provider_Settings')) {
                $label = WanYesea_AI_Provider_Settings::display_name($id, $label);
            }

            $out[$id] = array(
                'id'           => $id,
                'type'         => self::TYPE_NATIVE,
                'label'        => $label,
                'protocol'     => $protocol,
                'auth'         => self::auth_for_protocol($protocol),
                'base_url'     => $base,
                'api_key'      => $key,
                'endpoint_mode'=> $mode,
                'models'       => $models,
                'capabilities' => $store !== null
                    ? self::capabilities_from_models(
                        $models,
                        $id === 'google' ? array('text') : array('text', 'image'),
                        true
                    )
                    : ($id === 'google' ? array('text') : array('text', 'image')),
                'enabled'      => self::provider_enabled($id) && $key !== '' && $base !== '',
                'meta'         => array('official' => true),
            );
        }

        return apply_filters('wanyesea_ai_provider_registry_native', $out);
    }

    /**
     * 自定义 Connector（DeepSeek 等，均按 OpenAI 兼容协议）。
     *
     * @return array<string, array<string, mixed>>
     */
    private static function custom_providers() {
        if (!class_exists('WanYesea_AI_Custom_Connectors')) {
            return array();
        }

        $defs = WanYesea_AI_Custom_Connectors::definitions();
        $out  = array();

        foreach ($defs as $id => $def) {
            $id  = sanitize_key((string) $id);
            $key = function_exists('wanyesea_ai_get_custom_connector_api_key_resolved')
                ? (string) wanyesea_ai_get_custom_connector_api_key_resolved($id)
                : '';

            $base = '';
            $mode = '';
            if (function_exists('wanyesea_ai_get_provider_effective_endpoint')) {
                $endpoint = wanyesea_ai_get_provider_effective_endpoint($id);
                $base     = isset($endpoint['url']) ? (string) $endpoint['url'] : '';
                $mode     = isset($endpoint['mode']) ? (string) $endpoint['mode'] : '';
            }

            $models = array();
            $hint   = '';
            if (is_array($def)) {
                $hint = (string) ($def['preferred_model_hint'] ?? '');
                if ($hint === '') {
                    $hint = (string) ($def['default_model'] ?? '');
                }
            }

            $store = self::store_models($id);
            if ($store !== null) {
                $models = $store;
            } else {
                if ($hint !== '') {
                    $models[] = array('id' => $hint, 'capabilities' => array('text'));
                }

                if ($key !== '' && function_exists('wanyesea_ai_custom_provider_text_models_fallback_map')) {
                    foreach (array_keys((array) wanyesea_ai_custom_provider_text_models_fallback_map($id)) as $model_id) {
                        $model_id = (string) $model_id;
                        if ($model_id === '' || $model_id === $hint) {
                            continue;
                        }
                        $models[] = array('id' => $model_id, 'capabilities' => array('text'));
                    }
                }
            }

            $meta = function_exists('wanyesea_ai_connect_provider_meta')
                ? wanyesea_ai_connect_provider_meta()
                : array();
            $label = isset($meta[$id]['label']) ? (string) $meta[$id]['label'] : ucfirst($id);
            if (class_exists('WanYesea_AI_Provider_Settings')) {
                $label = WanYesea_AI_Provider_Settings::display_name($id, $label);
            }

            $out[$id] = array(
                'id'           => $id,
                'type'         => self::TYPE_CUSTOM,
                'label'        => $label,
                'protocol'     => self::PROTOCOL_OPENAI,
                'auth'         => self::auth_for_protocol(self::PROTOCOL_OPENAI),
                'base_url'     => $base,
                'api_key'      => $key,
                'endpoint_mode'=> $mode,
                'models'       => self::unique_models($models),
                'capabilities' => self::capabilities_from_models(
                    self::unique_models($models),
                    array('text'),
                    $store !== null
                ),
                'enabled'      => self::provider_enabled($id) && $key !== '' && $base !== '',
                'meta'         => array('official' => false),
            );
        }

        return apply_filters('wanyesea_ai_provider_registry_custom', $out);
    }

    /**
     * 统一网关 slot（type=gateway 的 Provider）。
     *
     * @return array<string, array<string, mixed>>
     */
    private static function gateway_providers() {
        if (!class_exists('WanYesea_AI_Gateway_Settings')) {
            return array();
        }

        $out = array();
        foreach (WanYesea_AI_Gateway_Settings::get_slots() as $slot_id => $slot) {
            // 内置默认 slot 只是历史占位，未填写根地址时不在任何供应商列表中出现。
            if ($slot_id === WanYesea_AI_Gateway_Settings::DEFAULT_SLOT && empty($slot['site_url'])) {
                continue;
            }

            $mode = (string) ($slot['mode'] ?? WanYesea_AI_Gateway_Settings::MODE_OPENAI);
            $pid  = WanYesea_AI_Gateway_Settings::provider_id_for_slot($slot_id);

            $protocol = $mode === WanYesea_AI_Gateway_Settings::MODE_ANTHROPIC
                ? self::PROTOCOL_ANTHROPIC
                : self::PROTOCOL_OPENAI;

            $models = array();
            foreach (WanYesea_AI_Gateway_Settings::get_models($slot_id) as $model) {
                if (!is_array($model) || empty($model['id'])) {
                    continue;
                }
                $caps   = isset($model['capabilities']) && is_array($model['capabilities'])
                    ? $model['capabilities']
                    : array();
                $mapped = array();
                if (in_array('image_generation', $caps, true)) {
                    $mapped[] = 'image';
                }
                if (in_array('text_generation', $caps, true)
                    || in_array('vision', $caps, true)) {
                    $mapped[] = 'text';
                }
                if ($mapped === array()) {
                    $mapped[] = 'unknown';
                }
                $models[] = array('id' => (string) $model['id'], 'capabilities' => array_values(array_unique($mapped)));
            }

            $base = WanYesea_AI_Gateway_Settings::api_base_url($slot_id);
            $key  = WanYesea_AI_Gateway_Settings::get_api_key($slot_id);
            $has_store = class_exists('WanYesea_AI_Provider_Models')
                && WanYesea_AI_Provider_Models::has_data($pid);
            $caps = $protocol === self::PROTOCOL_ANTHROPIC
                ? ($has_store ? self::capabilities_from_models(self::unique_models($models), array(), true) : array('text'))
                : self::capabilities_from_models(
                    self::unique_models($models),
                    array('text', 'image'),
                    $has_store
                );

            $out[$pid] = array(
                'id'           => $pid,
                'type'         => self::TYPE_GATEWAY,
                'label'        => class_exists('WanYesea_AI_Provider_Settings')
                    ? WanYesea_AI_Provider_Settings::display_name($pid, WanYesea_AI_Gateway_Settings::get_slot_name($slot_id))
                    : WanYesea_AI_Gateway_Settings::get_slot_name($slot_id),
                'protocol'     => $protocol,
                'auth'         => self::auth_for_protocol($protocol),
                'base_url'     => $base,
                'api_key'      => $key,
                'endpoint_mode'=> 'gateway',
                'models'       => self::unique_models($models),
                'capabilities' => $caps,
                'enabled'      => self::provider_enabled($pid) && !empty($slot['enabled']) && $base !== '' && $key !== '',
                'meta'         => array('slot_id' => $slot_id),
            );
        }

        return apply_filters('wanyesea_ai_provider_registry_gateway', $out);
    }

    /**
     * 厂商级启用开关（未设置过默认启用）。
     *
     * @param string $provider_id
     * @return bool
     */
    private static function provider_enabled($provider_id) {
        if (!class_exists('WanYesea_AI_Provider_Settings')) {
            return true;
        }

        return WanYesea_AI_Provider_Settings::is_enabled($provider_id);
    }

    /**
     * 由模型列表推导 Provider 能力。
     *
     * @param list<array{id:string,capabilities:list<string>}> $models
     * @param list<string>                                     $default
     * @param bool                                             $has_store 模型库已有该厂商数据
     * @return list<string>
     */
    private static function capabilities_from_models(array $models, array $default, $has_store = false) {
        if ($models === array()) {
            // 模型库明确存在但启用模型为空：这是管理员取消了全部模型，
            // 不能再回退默认能力，否则空模型池仍会被路由当成可用 Provider。
            return $has_store ? array() : $default;
        }

        $caps = array();
        foreach ($models as $model) {
            foreach ((array) ($model['capabilities'] ?? array()) as $cap) {
                $caps[] = $cap;
            }
        }
        $caps = array_values(array_unique($caps));

        // 有模型但没有任何可识别能力时，不能回退成文本；
        // 否则 embedding / rerank / audio 等模型会被误路由。
        return $caps === array() ? array('unknown') : $caps;
    }

    /**
     * @param string $protocol
     * @return string
     */
    private static function auth_for_protocol($protocol) {
        if ($protocol === self::PROTOCOL_ANTHROPIC) {
            return 'x-api-key';
        }
        if ($protocol === self::PROTOCOL_GOOGLE) {
            return 'x-goog-api-key';
        }

        return 'bearer';
    }

    /**
     * @param list<array{id:string,capabilities:list<string>}> $models
     * @return list<array{id:string,capabilities:list<string>}>
     */
    private static function unique_models(array $models) {
        $out  = array();
        $seen = array();

        foreach ($models as $model) {
            $id = (string) ($model['id'] ?? '');
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[]     = array(
                'id'           => $id,
                'capabilities' => array_values(array_unique((array) ($model['capabilities'] ?? array()))),
            );
        }

        return $out;
    }
}

/**
 * 注册表变化后清空缓存（例如保存网关 slot）。
 */
function wanyesea_ai_provider_registry_flush() {
    WanYesea_AI_Provider_Registry::flush();
}
add_action('wanyesea_ai_options_saved', 'wanyesea_ai_provider_registry_flush', 30);
