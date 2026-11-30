<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

/**
 * 路由层：能力 → (provider, model) 的唯一决策点。
 *
 * 现状的选路分散在四层（总开关 / 按厂商开关 / 能力列表 / feature 开发者模式）。
 * 这些开关仍保留并继续生效；本类只负责把「一次能力调用」解析成明确的上游，
 * 供入站网关使用，后续可由功能层逐步接入。
 */
final class WanYesea_AI_Router {

    const OPTION_KEY = 'wanyesea_ai_routing';

    /**
     * @return array<string, mixed>
     */
    public static function defaults() {
        return array(
            'default'   => array(
                'text'  => array('provider' => '', 'model' => ''),
                'image' => array('provider' => '', 'model' => ''),
            ),
            'overrides' => array(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function get() {
        $stored = get_option(self::OPTION_KEY, array());
        $stored = is_array($stored) ? $stored : array();
        $out    = self::defaults();

        if (isset($stored['default']) && is_array($stored['default'])) {
            foreach (array('text', 'image') as $capability) {
                if (!isset($stored['default'][$capability]) || !is_array($stored['default'][$capability])) {
                    continue;
                }
                $row = $stored['default'][$capability];
                $out['default'][$capability] = array(
                    'provider' => isset($row['provider']) ? sanitize_key((string) $row['provider']) : '',
                    'model'    => isset($row['model']) ? sanitize_text_field((string) $row['model']) : '',
                );
            }
        }

        if (isset($stored['overrides']) && is_array($stored['overrides'])) {
            $out['overrides'] = self::sanitize_overrides($stored['overrides']);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function save(array $input) {
        $out = self::defaults();

        if (isset($input['default']) && is_array($input['default'])) {
            foreach (array('text', 'image') as $capability) {
                if (!isset($input['default'][$capability]) || !is_array($input['default'][$capability])) {
                    continue;
                }
                $row = $input['default'][$capability];
                $out['default'][$capability] = array(
                    'provider' => sanitize_key((string) ($row['provider'] ?? '')),
                    'model'    => sanitize_text_field((string) ($row['model'] ?? '')),
                );
            }
        }

        $out['overrides'] = self::sanitize_overrides($input['overrides'] ?? array());

        update_option(self::OPTION_KEY, $out, false);
    }

    /**
     * @param mixed $rows
     * @return list<array<string, mixed>>
     */
    private static function sanitize_overrides($rows) {
        if (!is_array($rows)) {
            return array();
        }

        $out = array();
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $match = isset($row['match']) ? sanitize_key((string) $row['match']) : '';
            if (!in_array($match, array('ability', 'feature', 'source'), true)) {
                continue;
            }

            $value = isset($row['value']) ? strtolower(trim((string) $row['value'])) : '';
            $value = preg_replace('#[^a-z0-9_/\-]#', '', $value);
            if ($value === '') {
                continue;
            }

            $capability = isset($row['capability']) && $row['capability'] === 'image' ? 'image' : 'text';
            $provider   = isset($row['provider']) ? sanitize_key((string) $row['provider']) : '';
            $model      = isset($row['model']) ? sanitize_text_field((string) $row['model']) : '';
            $enabled    = !isset($row['enabled']) || !empty($row['enabled']);

            if ($provider === '' && $model === '') {
                continue;
            }

            $out[] = array(
                'match'      => $match,
                'value'      => $value,
                'capability' => $capability,
                'provider'   => $provider,
                'model'      => $model,
                'enabled'    => $enabled ? 1 : 0,
            );
        }

        return $out;
    }

    /**
     * 解析一次能力调用。
     *
     * @param string               $capability text|image
     * @param array<string, mixed> $context    source/feature/ability/model_hint/provider_hint
     * @return array{provider_id:string,model_id:string,source:string,provider:array<string,mixed>}|WP_Error
     */
    public static function resolve($capability, array $context = array()) {
        $capability = $capability === 'image' ? 'image' : 'text';
        $routing    = self::get();
        $model_hint = isset($context['model_hint']) ? trim((string) $context['model_hint']) : '';
        $provider_hint = isset($context['provider_hint']) ? sanitize_key((string) $context['provider_hint']) : '';

        // 1. 请求显式指定模型（"auto" 或空表示交给路由）。
        if ($model_hint !== '' && strtolower($model_hint) !== 'auto') {
            return self::resolve_explicit_model($model_hint, $capability, $provider_hint, 'explicit');
        }

        // 2. 特例覆盖：ability > feature > source。
        $matchers = array(
            'ability' => isset($context['ability']) ? strtolower(trim((string) $context['ability'])) : '',
            'feature' => isset($context['feature']) ? strtolower(trim((string) $context['feature'])) : '',
            'source'  => isset($context['source']) ? strtolower(trim((string) $context['source'])) : '',
        );

        foreach (array('ability', 'feature', 'source') as $match_type) {
            if ($matchers[$match_type] === '') {
                continue;
            }
            foreach ((array) $routing['overrides'] as $override) {
                if (($override['match'] ?? '') !== $match_type
                    || ($override['capability'] ?? 'text') !== $capability
                    || empty($override['enabled'])
                    || (string) $override['value'] !== $matchers[$match_type]) {
                    continue;
                }

                if ($override['provider'] !== '' && $override['model'] !== '') {
                    return self::validate_provider_model_pair(
                        $override['provider'],
                        $override['model'],
                        $capability,
                        'override:' . $match_type
                    );
                }

                $provider = $override['provider'] !== ''
                    ? WanYesea_AI_Provider_Registry::get($override['provider'])
                    : null;
                if (!is_array($provider)
                    || !WanYesea_AI_Provider_Registry::is_available($provider)
                    || !WanYesea_AI_Provider_Registry::provider_supports($provider, $capability)) {
                    continue;
                }

                $model = $override['model'] !== ''
                    ? $override['model']
                    : WanYesea_AI_Provider_Registry::default_model($provider['id'], $capability);
                if ($model === '') {
                    continue;
                }

                return self::result($provider, $model, 'override:' . $match_type);
            }
        }

        // 3. 能力全局默认。
        $default = $routing['default'][$capability];
        if ($default['provider'] !== '' && $default['model'] !== '') {
            return self::validate_provider_model_pair(
                $default['provider'],
                $default['model'],
                $capability,
                'default'
            );
        }

        if ($default['provider'] === '' && $default['model'] !== '') {
            $found = WanYesea_AI_Provider_Registry::find_model($default['model'], $capability);
            if (is_array($found)) {
                $provider = WanYesea_AI_Provider_Registry::get($found['provider_id']);
                if (is_array($provider)) {
                    return self::result($provider, $found['model_id'], 'default');
                }
            }
            $provider = self::guess_provider($default['model'], $capability);
            if ($provider !== null) {
                return self::result($provider, $default['model'], 'default');
            }
        }

        if ($default['provider'] !== '') {
            $provider = WanYesea_AI_Provider_Registry::get($default['provider']);
            if (is_array($provider)
                && WanYesea_AI_Provider_Registry::is_available($provider)
                && WanYesea_AI_Provider_Registry::provider_supports($provider, $capability)) {
                $model = $default['model'] !== ''
                    ? $default['model']
                    : WanYesea_AI_Provider_Registry::default_model($provider['id'], $capability);
                if ($model !== '') {
                    return self::result($provider, $model, 'default');
                }
            }
        }

        // 4. 兜底：首个可用 Provider 的默认模型。
        foreach (WanYesea_AI_Provider_Registry::available_provider_ids($capability) as $provider_id) {
            $provider = WanYesea_AI_Provider_Registry::get($provider_id);
            if (!is_array($provider)) {
                continue;
            }
            $model = WanYesea_AI_Provider_Registry::default_model($provider_id, $capability);
            if ($model !== '') {
                return self::result($provider, $model, 'fallback');
            }
        }

        return new WP_Error(
            'wanyesea_ai_no_route',
            '没有可用的 AI Provider，请先在「供应商」中配置密钥与地址。',
            array('status' => 503)
        );
    }

    /**
     * 解析显式模型；指定 Provider 时绝不改投其它上游。
     *
     * @param string $model_hint
     * @param string $capability
     * @param string $provider_hint
     * @param string $source
     * @return array<string, mixed>|WP_Error
     */
    private static function resolve_explicit_model($model_hint, $capability, $provider_hint, $source) {
        if ($provider_hint !== '') {
            return self::validate_provider_model_pair($provider_hint, $model_hint, $capability, $source);
        }

        $found = WanYesea_AI_Provider_Registry::find_model($model_hint, $capability);
        if (is_array($found)) {
            $provider = WanYesea_AI_Provider_Registry::get($found['provider_id']);
            if (is_array($provider)) {
                return self::result($provider, $found['model_id'], $source);
            }
        }

        // 仅在 Provider 没有模型池时按常见模型前缀兜底；有池时必须以池为准。
        $guessed = self::guess_provider($model_hint, $capability);
        if ($guessed !== null) {
            return self::result($guessed, $model_hint, $source);
        }

        return new WP_Error(
            'wanyesea_ai_model_not_routable',
            sprintf('模型 "%s" 没有可用的上游 Provider。', $model_hint),
            array('status' => 404)
        );
    }

    /**
     * 校验显式 Provider + 模型组合。
     *
     * Provider 有模型池时，模型必须同时存在于池中且具备所需能力；只有模型池
     * 为空（例如尚未拉取模型的原生 Provider）才允许直接填写模型 ID。
     *
     * @param string $provider_id
     * @param string $model_id
     * @param string $capability
     * @param string $source
     * @return array<string, mixed>|WP_Error
     */
    private static function validate_provider_model_pair($provider_id, $model_id, $capability, $source) {
        $provider_id = sanitize_key((string) $provider_id);
        $model_id    = trim((string) $model_id);
        $provider    = WanYesea_AI_Provider_Registry::get($provider_id);

        if (!is_array($provider)) {
            return new WP_Error(
                'wanyesea_ai_provider_not_found',
                sprintf('供应商 "%s" 不存在。', $provider_id),
                array('status' => 404)
            );
        }

        if (!WanYesea_AI_Provider_Registry::is_available($provider)) {
            return new WP_Error(
                'wanyesea_ai_provider_unavailable',
                sprintf('供应商 "%s" 当前不可用，请检查启用状态、地址与密钥。', $provider_id),
                array('status' => 503)
            );
        }

        if (!WanYesea_AI_Provider_Registry::provider_supports($provider, $capability)) {
            return new WP_Error(
                'wanyesea_ai_model_not_routable',
                sprintf('供应商 "%s" 不支持该能力。', $provider_id),
                array('status' => 404)
            );
        }

        // 注册表里的 models 可能只是配置 hint / 内置候选；只有模型库真正有数据时
        // 才把它当作权威白名单。未拉取过模型的 Provider 允许管理员显式填写。
        $pool = WanYesea_AI_Provider_Registry::store_models($provider_id);

        if ($pool !== null) {
            foreach ($pool as $model) {
                if (!is_array($model) || (string) ($model['id'] ?? '') !== $model_id) {
                    continue;
                }
                if (!in_array($capability, (array) ($model['capabilities'] ?? array()), true)) {
                    break;
                }

                return self::result($provider, $model_id, $source);
            }

            return new WP_Error(
                'wanyesea_ai_model_not_routable',
                sprintf('模型 "%s" 不在供应商 "%s" 的可用模型列表中。', $model_id, $provider_id),
                array('status' => 404)
            );
        }

        return self::result($provider, $model_id, $source);
    }

    /**
     * 按常见模型前缀反查 Provider（仅在注册表没有模型池时兜底）。
     *
     * @param string $model_id
     * @param string $capability
     * @return array<string, mixed>|null
     */
    private static function guess_provider($model_id, $capability) {
        $model_id = strtolower(trim((string) $model_id));
        if ($model_id === '') {
            return null;
        }

        $prefixes = apply_filters('wanyesea_ai_model_provider_prefixes', array(
            'openai'    => array('gpt-', 'o1', 'o3', 'o4', 'chatgpt', 'text-embedding'),
            'anthropic' => array('claude-'),
            'google'    => array('gemini-', 'imagen-'),
            'deepseek'  => array('deepseek-'),
            'moonshot'  => array('moonshot-', 'kimi'),
            'zhipu'     => array('glm-'),
            'xiaomi'    => array('mimo'),
            'sensenova' => array('sensenova-'),
        ));

        foreach ($prefixes as $provider_id => $needles) {
            foreach ((array) $needles as $needle) {
                if (strpos($model_id, (string) $needle) !== 0) {
                    continue;
                }
                $provider = WanYesea_AI_Provider_Registry::get($provider_id);
                if (is_array($provider)
                    && WanYesea_AI_Provider_Registry::is_available($provider)
                    && WanYesea_AI_Provider_Registry::provider_supports($provider, $capability)
                    && WanYesea_AI_Provider_Registry::store_models($provider_id) === null) {
                    return $provider;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $provider
     * @param string               $model
     * @param string               $source
     * @return array{provider_id:string,model_id:string,source:string,provider:array<string,mixed>}
     */
    private static function result(array $provider, $model, $source) {
        return array(
            'provider_id' => (string) $provider['id'],
            'model_id'    => (string) $model,
            'source'      => (string) $source,
            'provider'    => $provider,
        );
    }

    /**
     * 后台保存路由表（主表单字段 wanyesea_ai_options[routing][...]）。
     *
     * @param array<string, mixed> $out
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function save_from_form($out, $input) {
        if (isset($input['routing']) && is_array($input['routing'])) {
            self::save($input['routing']);
        }

        return $out;
    }
}

add_filter('wanyesea_ai_sanitize_options', array('WanYesea_AI_Router', 'save_from_form'), 21, 2);
