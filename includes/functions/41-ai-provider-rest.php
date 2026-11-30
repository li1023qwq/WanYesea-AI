<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

/**
 * 供应商工作台 REST：列表 / 详情 / 端点 / 密钥 / 模型 / 测试数据 / 增删复制。
 */
final class WanYesea_AI_Provider_Rest {

    const NS = 'wanyesea-ai/v1';

    public static function boot() {
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
    }

    public static function register_routes() {
        $manage = array(__CLASS__, 'can_manage');
        $id_arg = array(
            'id' => array(
                'required'          => true,
                'sanitize_callback' => 'sanitize_key',
            ),
        );

        register_rest_route(self::NS, '/providers', array(
            array('methods' => 'GET', 'permission_callback' => $manage, 'callback' => array(__CLASS__, 'route_list')),
            array('methods' => 'POST', 'permission_callback' => $manage, 'callback' => array(__CLASS__, 'route_create')),
        ));

        register_rest_route(self::NS, '/providers/(?P<id>[a-zA-Z0-9_\-]+)', array(
            array('methods' => 'GET', 'permission_callback' => $manage, 'callback' => array(__CLASS__, 'route_detail'), 'args' => $id_arg),
            array('methods' => 'DELETE', 'permission_callback' => $manage, 'callback' => array(__CLASS__, 'route_delete'), 'args' => $id_arg),
        ));

        register_rest_route(self::NS, '/providers/(?P<id>[a-zA-Z0-9_\-]+)/settings', array(
            'methods' => 'POST', 'permission_callback' => $manage, 'callback' => array(__CLASS__, 'route_settings'), 'args' => $id_arg,
        ));
        register_rest_route(self::NS, '/providers/(?P<id>[a-zA-Z0-9_\-]+)/endpoint', array(
            'methods' => 'POST', 'permission_callback' => $manage, 'callback' => array(__CLASS__, 'route_endpoint'), 'args' => $id_arg,
        ));
        register_rest_route(self::NS, '/providers/(?P<id>[a-zA-Z0-9_\-]+)/accounts', array(
            'methods' => 'POST', 'permission_callback' => $manage, 'callback' => array(__CLASS__, 'route_accounts'), 'args' => $id_arg,
        ));
        register_rest_route(self::NS, '/providers/(?P<id>[a-zA-Z0-9_\-]+)/models', array(
            'methods' => 'POST', 'permission_callback' => $manage, 'callback' => array(__CLASS__, 'route_models'), 'args' => $id_arg,
        ));
        register_rest_route(self::NS, '/providers/(?P<id>[a-zA-Z0-9_\-]+)/fetch-models', array(
            'methods' => 'POST', 'permission_callback' => $manage, 'callback' => array(__CLASS__, 'route_fetch_models'), 'args' => $id_arg,
        ));
        register_rest_route(self::NS, '/providers/(?P<id>[a-zA-Z0-9_\-]+)/probe', array(
            'methods' => 'POST', 'permission_callback' => $manage, 'callback' => array(__CLASS__, 'route_probe'), 'args' => $id_arg,
        ));
        register_rest_route(self::NS, '/providers/(?P<id>[a-zA-Z0-9_\-]+)/duplicate', array(
            'methods' => 'POST', 'permission_callback' => $manage, 'callback' => array(__CLASS__, 'route_duplicate'), 'args' => $id_arg,
        ));
    }

    /**
     * @return bool
     */
    public static function can_manage() {
        return current_user_can('manage_options');
    }

    /**
     * @return WP_REST_Response
     */
    public static function route_list() {
        return new WP_REST_Response(array('providers' => self::list_payload()), 200);
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function route_detail($request) {
        $payload = self::detail_payload((string) $request['id']);
        if (is_wp_error($payload)) {
            return self::error_to_response($payload);
        }

        return new WP_REST_Response($payload, 200);
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function route_create($request) {
        $body   = $request->get_json_params();
        $result = WanYesea_AI_Provider_Settings::create(is_array($body) ? $body : array());

        if (is_wp_error($result)) {
            return self::error_to_response($result);
        }

        $payload = self::detail_payload($result['provider_id']);

        return new WP_REST_Response(is_wp_error($payload) ? array('provider_id' => $result['provider_id']) : $payload, 201);
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function route_delete($request) {
        $result = WanYesea_AI_Provider_Settings::remove((string) $request['id']);
        if (is_wp_error($result)) {
            return self::error_to_response($result);
        }

        return new WP_REST_Response(array('removed' => true, 'providers' => self::list_payload()), 200);
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function route_settings($request) {
        $id   = (string) $request['id'];
        $body = $request->get_json_params();
        $body = is_array($body) ? $body : array();

        if (!class_exists('WanYesea_AI_Provider_Registry') || WanYesea_AI_Provider_Registry::get($id) === null) {
            return self::not_found();
        }

        if (array_key_exists('name', $body)) {
            WanYesea_AI_Provider_Settings::set_name($id, (string) $body['name']);
        }
        if (array_key_exists('enabled', $body)) {
            // 自建网关的权威开关在 slot 上：注册表要求 slot 与 Provider flag
            // 同时为真才会启用。这里以 slot 为准，避免「供应商里显示已启用、
            // 实际不参与路由」这种各说各话的状态。
            if (self::is_gateway_provider($id)) {
                WanYesea_AI_Gateway_Settings::update_slot(
                    WanYesea_AI_Gateway_Settings::slot_id_for_provider_id($id),
                    array('enabled' => (bool) $body['enabled'])
                );
            }
            WanYesea_AI_Provider_Settings::set_enabled($id, (bool) $body['enabled']);
        }

        self::flush_caches();

        return self::detail_response($id);
    }

    /**
     * 是否自建网关（type=gateway）Provider。
     *
     * @param string $provider_id
     * @return bool
     */
    private static function is_gateway_provider($provider_id) {
        if (!class_exists('WanYesea_AI_Provider_Registry')) {
            return false;
        }
        $provider = WanYesea_AI_Provider_Registry::get($provider_id);

        return is_array($provider)
            && (string) ($provider['type'] ?? '') === WanYesea_AI_Provider_Registry::TYPE_GATEWAY;
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function route_endpoint($request) {
        $body   = $request->get_json_params();
        $url    = is_array($body) && isset($body['url']) ? (string) $body['url'] : '';
        $result = WanYesea_AI_Provider_Settings::save_endpoint((string) $request['id'], $url);

        if (is_wp_error($result)) {
            return self::error_to_response($result);
        }

        self::flush_caches();

        return self::detail_response((string) $request['id']);
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function route_accounts($request) {
        $id   = (string) $request['id'];
        $body = $request->get_json_params();
        $body = is_array($body) ? $body : array();
        $action = isset($body['action']) ? sanitize_key((string) $body['action']) : '';

        switch ($action) {
            case 'add':
                $result = WanYesea_AI_Provider_Accounts::add($id, (string) ($body['key'] ?? ''), (string) ($body['label'] ?? ''));
                if (is_wp_error($result)) {
                    return self::error_to_response($result);
                }
                break;

            case 'update':
                WanYesea_AI_Provider_Accounts::update($id, (string) ($body['account_id'] ?? ''), array(
                    'label'  => $body['label'] ?? null,
                    'status' => $body['status'] ?? null,
                    'key'    => $body['key'] ?? null,
                ));
                break;

            case 'remove':
                WanYesea_AI_Provider_Accounts::remove($id, (string) ($body['account_id'] ?? ''));
                break;

            case 'reset':
                WanYesea_AI_Provider_Accounts::reset_status($id);
                break;

            case 'clear':
                WanYesea_AI_Provider_Accounts::clear($id);
                break;

            default:
                return new WP_REST_Response(array('message' => '未知操作'), 400);
        }

        self::flush_caches();

        return self::detail_response($id);
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function route_models($request) {
        $id   = (string) $request['id'];
        $body = $request->get_json_params();
        $body = is_array($body) ? $body : array();
        $action = isset($body['action']) ? sanitize_key((string) $body['action']) : '';

        switch ($action) {
            case 'enabled':
                $ids = isset($body['ids']) && is_array($body['ids']) ? array_map('strval', $body['ids']) : array();
                WanYesea_AI_Provider_Models::set_enabled($id, $ids);
                break;

            case 'add':
                WanYesea_AI_Provider_Models::add_manual(
                    $id,
                    (string) ($body['model_id'] ?? ''),
                    isset($body['capabilities']) && is_array($body['capabilities']) ? $body['capabilities'] : array()
                );
                break;

            case 'capabilities':
                $updated = WanYesea_AI_Provider_Models::set_capabilities(
                    $id,
                    (string) ($body['model_id'] ?? ''),
                    isset($body['capabilities']) && is_array($body['capabilities']) ? $body['capabilities'] : array()
                );
                if (!$updated) {
                    return new WP_REST_Response(array('message' => '模型不存在或能力更新失败'), 404);
                }
                break;

            case 'remove':
                WanYesea_AI_Provider_Models::remove_model($id, (string) ($body['model_id'] ?? ''));
                break;

            case 'clear':
                WanYesea_AI_Provider_Models::clear($id);
                break;

            default:
                return new WP_REST_Response(array('message' => '未知操作'), 400);
        }

        self::flush_caches();

        return self::detail_response($id);
    }

    /**
     * 探测 /models 并写入模型缓存。
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function route_fetch_models($request) {
        $id = (string) $request['id'];

        if (!class_exists('WanYesea_AI_Provider_Registry') || WanYesea_AI_Provider_Registry::get($id) === null) {
            return self::not_found();
        }

        if (!function_exists('wanyesea_ai_probe_provider_http')) {
            return new WP_REST_Response(array('message' => '探测模块未加载'), 500);
        }

        if (WanYesea_AI_Provider_Accounts::has_entry($id) && WanYesea_AI_Provider_Accounts::preferred_key($id) === '') {
            return new WP_REST_Response(array('message' => '该供应商没有可用密钥，请先在「账号」中添加'), 400);
        }

        $probe  = wanyesea_ai_probe_provider_http($id);
        $models = isset($probe['models']) && is_array($probe['models']) ? $probe['models'] : array();
        $rows   = isset($models['details']) && is_array($models['details']) ? $models['details'] : array();

        if ($rows === array()) {
            return new WP_REST_Response(array(
                'message' => isset($probe['message']) ? (string) $probe['message'] : '未获取到模型',
                'probe'   => $probe,
            ), 200);
        }

        WanYesea_AI_Provider_Models::set_fetched($id, array_values($rows), true);
        self::flush_caches();

        return new WP_REST_Response(array(
            'message' => sprintf('已获取 %d 个模型', count($rows)),
            'probe'   => $probe,
            'detail'  => self::detail_payload($id),
        ), 200);
    }

    /**
     * 连通性探测（不写模型缓存）。
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function route_probe($request) {
        $id = (string) $request['id'];

        if (!function_exists('wanyesea_ai_probe_provider_endpoint')) {
            return new WP_REST_Response(array('message' => '探测模块未加载'), 500);
        }

        $result = wanyesea_ai_probe_provider_endpoint($id);

        return new WP_REST_Response(array(
            'ok'         => !empty($result['reachable']),
            'reachable'  => !empty($result['reachable']),
            'configured' => !empty($result['configured']),
            'message'    => isset($result['message']) ? (string) $result['message'] : '',
            'http_code'  => isset($result['http_code']) ? (int) $result['http_code'] : 0,
            'latency_ms' => isset($result['latency_ms']) ? (int) $result['latency_ms'] : 0,
        ), 200);
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function route_duplicate($request) {
        $result = WanYesea_AI_Provider_Settings::duplicate((string) $request['id']);
        if (is_wp_error($result)) {
            return self::error_to_response($result);
        }

        self::flush_caches();

        return new WP_REST_Response(array(
            'provider_id' => $result['provider_id'],
            'providers'   => self::list_payload(),
        ), 201);
    }

    /**
     * @param string $id
     * @return WP_REST_Response
     */
    private static function detail_response($id) {
        $payload = self::detail_payload($id);
        if (is_wp_error($payload)) {
            return self::error_to_response($payload);
        }

        return new WP_REST_Response($payload, 200);
    }

    /**
     * @return WP_REST_Response
     */
    private static function not_found() {
        return new WP_REST_Response(array('message' => '供应商不存在'), 404);
    }

    /**
     * @param WP_Error $error
     * @return WP_REST_Response
     */
    private static function error_to_response($error) {
        $status = 400;
        $data   = $error->get_error_data();
        if (is_array($data) && isset($data['status'])) {
            $status = (int) $data['status'];
        }

        return new WP_REST_Response(array('message' => $error->get_error_message()), $status);
    }

    public static function flush_caches() {
        if (class_exists('WanYesea_AI_Provider_Registry')) {
            WanYesea_AI_Provider_Registry::flush();
        }
        WanYesea_AI_Provider_Accounts::flush();
        WanYesea_AI_Provider_Models::flush();
    }

    /**
     * 供应商列表行（供列表与其它模块复用）。
     *
     * @return list<array<string, mixed>>
     */
    public static function list_payload() {
        $rows = array();

        foreach (WanYesea_AI_Provider_Registry::all() as $id => $provider) {
            $rows[] = self::row_payload($id, $provider);
        }

        return $rows;
    }

    /**
     * @param string               $id
     * @param array<string, mixed> $provider
     * @return array<string, mixed>
     */
    private static function row_payload($id, array $provider) {
        $endpoint = WanYesea_AI_Provider_Settings::endpoint($id);
        $entry    = WanYesea_AI_Provider_Models::get($id);
        $accounts = WanYesea_AI_Provider_Accounts::get($id);
        $active   = WanYesea_AI_Provider_Accounts::active_account($id);

        $enabled_count = 0;
        foreach ($entry['models'] as $model) {
            if (WanYesea_AI_Provider_Models::is_enabled($id, $model['id'])) {
                $enabled_count++;
            }
        }

        $total = count($entry['models']);
        $url   = (string) ($endpoint['effective'] !== '' ? $endpoint['effective'] : $endpoint['official']);
        $host  = '';
        $parts = $url !== '' ? wp_parse_url($url) : null;
        if (is_array($parts) && !empty($parts['host'])) {
            $host = (string) $parts['host'] . (!empty($parts['port']) ? ':' . (int) $parts['port'] : '');
        }

        $last_error = '';
        foreach ($accounts as $account) {
            if ($account['last_error'] !== '') {
                $last_error = $account['last_error'];
                break;
            }
        }

        // 「已配置」= 至少有一个密钥（账号库或环境变量 / 旧字段）。
        $configured = count($accounts) > 0;
        if (!$configured && function_exists('wanyesea_ai_get_connector_api_key_resolved')) {
            $configured = wanyesea_ai_get_connector_api_key_resolved($id) !== '';
        }
        $type = (string) $provider['type'];
        $available = WanYesea_AI_Provider_Registry::is_available($provider);
        $models_ready = $total === 0 || $enabled_count > 0;
        $routable_text = $available
            && WanYesea_AI_Provider_Registry::provider_supports($provider, 'text')
            && WanYesea_AI_Provider_Registry::default_model($id, 'text') !== '';
        $routable_image = $available
            && WanYesea_AI_Provider_Registry::provider_supports($provider, 'image')
            && WanYesea_AI_Provider_Registry::default_model($id, 'image') !== '';

        return array(
            'id'              => $id,
            'type'            => $type,
            'label'           => (string) $provider['label'],
            'protocol'        => (string) $provider['protocol'],
            'configured'      => $configured,
            'host'            => $host,
            'site'            => (string) $endpoint['official'],
            'icon'            => self::icon_url($id, $provider),
            'fa_icon'         => self::fa_icon($id),
            'enabled'         => WanYesea_AI_Provider_Settings::is_enabled($id),
            'available'       => $available,
            'models_ready'    => $models_ready,
            'routable_text'   => $routable_text,
            'routable_image'  => $routable_image,
            'routable'        => $routable_text || $routable_image,
            'key_count'       => count($accounts),
            'usable_keys'     => WanYesea_AI_Provider_Accounts::usable_count($id),
            'key_mask'        => $active !== null ? WanYesea_AI_Provider_Accounts::mask((string) $active['key']) : '',
            'key_status'      => $active !== null ? (string) $active['status'] : '',
            'last_error'      => $last_error,
            'models_total'    => $total,
            'models_enabled'  => $enabled_count,
            'models_cached_at'=> (int) $entry['fetched_at'],
            'endpoint_mode'   => (string) $endpoint['mode'],
            'endpoint_url'    => (string) $endpoint['effective'],
            'endpoint_official'=> (string) $endpoint['official'],
            'endpoint_override'=> (string) $endpoint['override'],
            'can_remove'      => $type === WanYesea_AI_Provider_Registry::TYPE_GATEWAY,
            'can_reset_endpoint' => $type !== WanYesea_AI_Provider_Registry::TYPE_GATEWAY,
            'can_duplicate'   => self::can_duplicate($provider),
        );
    }

    /**
     * 自建网关目前只支持 OpenAI / Anthropic；Google 原生协议不能静默降级复制。
     *
     * @param array<string, mixed> $provider
     * @return bool
     */
    private static function can_duplicate(array $provider) {
        return (string) ($provider['protocol'] ?? '') !== WanYesea_AI_Provider_Registry::PROTOCOL_GOOGLE;
    }

    /**
     * @param string $provider_id
     * @return array<string, mixed>|WP_Error
     */
    public static function detail_payload($provider_id) {
        $provider_id = sanitize_key((string) $provider_id);
        $provider    = WanYesea_AI_Provider_Registry::get($provider_id);

        if (!is_array($provider)) {
            return new WP_Error('wanyesea_ai_provider_not_found', '供应商不存在', array('status' => 404));
        }

        $row      = self::row_payload($provider_id, $provider);
        $entry    = WanYesea_AI_Provider_Models::get($provider_id);
        $usage    = WanYesea_AI_Provider_Models::usage($provider_id);
        $accounts = WanYesea_AI_Provider_Accounts::get($provider_id);
        $active   = WanYesea_AI_Provider_Accounts::active_account($provider_id);

        $rows = array();
        foreach ($accounts as $account) {
            $rows[] = array(
                'id'             => (string) $account['id'],
                'label'          => (string) $account['label'],
                'mask'           => WanYesea_AI_Provider_Accounts::mask((string) $account['key']),
                'status'         => (string) $account['status'],
                'last_used_at'   => (int) $account['last_used_at'],
                'fail_count'     => (int) $account['fail_count'],
                'last_error'     => (string) $account['last_error'],
                'cooldown_until' => (int) $account['cooldown_until'],
                'active'         => $active !== null && (string) $active['id'] === (string) $account['id'],
            );
        }

        $models = array();
        foreach ($entry['models'] as $model) {
            $models[] = array(
                'id'                            => (string) $model['id'],
                'name'                          => (string) $model['name'],
                'capabilities'                  => array_values((array) $model['capabilities']),
                'capabilities_source'           => (string) ($model['capabilities_source'] ?? 'unknown'),
                'input_modalities'              => array_values((array) ($model['input_modalities'] ?? array())),
                'output_modalities'             => array_values((array) ($model['output_modalities'] ?? array())),
                'supported_features'            => array_values((array) ($model['supported_features'] ?? array())),
                'supported_sampling_parameters' => array_values((array) ($model['supported_sampling_parameters'] ?? array())),
                'permission'                    => (array) ($model['permission'] ?? array()),
                'context_length'                => $model['context_length'] ?? null,
                'max_output_length'             => $model['max_output_length'] ?? null,
                'enabled'                       => WanYesea_AI_Provider_Models::is_enabled($provider_id, $model['id']),
                'tokens'                        => isset($usage[$model['id']]) ? (int) $usage[$model['id']] : 0,
            );
        }

        $row['accounts'] = $rows;
        $row['models']   = $models;
        $row['models_has_selection'] = $entry['enabled'] !== null;
        $row['endpoint'] = WanYesea_AI_Provider_Settings::endpoint($provider_id);

        return $row;
    }

    /**
     * 自定义厂商的本地图标（assets/images/{id}.svg）。
     *
     * @param string               $id
     * @param array<string, mixed> $provider
     * @return string
     */
    private static function icon_url($id, array $provider) {
        $id   = sanitize_key((string) $id);
        $file = 'assets/images/' . $id . '.svg';

        if (defined('WANYESEA_AI_PATH') && file_exists(WANYESEA_AI_PATH . $file)) {
            return WANYESEA_AI_URL . '/' . $file;
        }

        unset($provider);

        return '';
    }

    /**
     * Font Awesome 兜底图标。
     *
     * @param string $id
     * @return string
     */
    private static function fa_icon($id) {
        if (function_exists('wanyesea_ai_connect_provider_meta')) {
            $meta = wanyesea_ai_connect_provider_meta();
            if (isset($meta[$id]['icon']) && $meta[$id]['icon'] !== '') {
                $icon = (string) $meta[$id]['icon'];
                if (strpos($icon, 'fa ') === 0) {
                    return $icon;
                }
                return 'fa ' . $icon;
            }
        }

        $map = array(
            'openai'    => 'fa fa-comments',
            'google'    => 'fa fa-google',
            'anthropic' => 'fa fa-bolt',
        );

        return isset($map[$id]) ? $map[$id] : 'fa fa-cloud';
    }
}

add_action('plugins_loaded', array('WanYesea_AI_Provider_Rest', 'boot'), 20);
