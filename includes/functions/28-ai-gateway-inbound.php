<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

/**
 * 入站网关：对外暴露 OpenAI Chat / OpenAI Responses / Anthropic Messages。
 *
 * 请求路径：
 * - POST /wp-json/wanyesea-gateway/v1/chat/completions
 * - POST /wp-json/wanyesea-gateway/v1/responses
 * - POST /wp-json/wanyesea-gateway/v1/responses/input_tokens
 * - POST /wp-json/wanyesea-gateway/v1/messages
 * - POST /wp-json/wanyesea-gateway/v1/messages/count_tokens
 * - GET  /wp-json/wanyesea-gateway/v1/models
 *
 * 鉴权使用本插件自建 key（wyk- 前缀）；管理接口仍然走 wanyesea-ai/v1 + manage_options。
 */
final class WanYesea_AI_Gateway_Inbound {

    const SOURCE = 'inbound';

    public static function boot() {
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
        add_filter('application_password_is_api_request', array(__CLASS__, 'filter_application_password_request'), 10, 2);
        add_filter('rest_authentication_errors', array(__CLASS__, 'filter_rest_auth_errors'), 99);
        add_filter('rest_pre_serve_request', array(__CLASS__, 'send_cors_headers'), 10, 1);
    }

    public static function register_routes() {
        $ns = WanYesea_AI_Gateway_Config::namespace_name();

        register_rest_route($ns, '/chat/completions', array(
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => array(__CLASS__, 'handle_openai_chat'),
        ));

        register_rest_route($ns, '/responses', array(
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => array(__CLASS__, 'handle_responses'),
        ));

        register_rest_route($ns, '/responses/input_tokens', array(
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => array(__CLASS__, 'handle_responses_input_tokens'),
        ));

        register_rest_route($ns, '/messages', array(
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => array(__CLASS__, 'handle_anthropic_messages'),
        ));

        register_rest_route($ns, '/messages/count_tokens', array(
            'methods'             => 'POST',
            'permission_callback' => '__return_true',
            'callback'            => array(__CLASS__, 'handle_count_tokens'),
        ));

        register_rest_route($ns, '/models', array(
            'methods'             => 'GET',
            'permission_callback' => '__return_true',
            'callback'            => array(__CLASS__, 'handle_models'),
        ));

        foreach (array('/chat/completions', '/responses', '/responses/input_tokens', '/messages', '/messages/count_tokens', '/models') as $path) {
            register_rest_route($ns, $path, array(
                'methods'             => 'OPTIONS',
                'permission_callback' => '__return_true',
                'callback'            => array(__CLASS__, 'handle_options'),
            ));
        }
    }

    /**
     * 浏览器客户端的 CORS 预检。
     *
     * @return WP_REST_Response
     */
    public static function handle_options() {
        return new WP_REST_Response(null, 204);
    }

    /**
     * 我们的端点自带 key 鉴权，不能让 WP 把 Bearer 当成应用密码处理。
     *
     * @param bool            $is_api_request
     * @param WP_REST_Request $request
     * @return bool
     */
    public static function filter_application_password_request($is_api_request, $request) {
        if ($request instanceof WP_REST_Request
            && strpos((string) $request->get_route(), '/' . WanYesea_AI_Gateway_Config::namespace_name()) === 0) {
            return false;
        }

        return $is_api_request;
    }

    /**
     * @param WP_Error|null $result
     * @return WP_Error|null
     */
    public static function filter_rest_auth_errors($result) {
        if ($result === null) {
            return null;
        }

        if (isset($_SERVER['REQUEST_URI'])
            && self::is_gateway_request_uri((string) $_SERVER['REQUEST_URI'])) {
            return null;
        }

        return $result;
    }

    /**
     * 精确判断请求是否指向本插件的入站 REST 命名空间。
     *
     * 支持固定链接与 `?rest_route=` 两种形式，也支持 WordPress 安装在子目录。
     * 不能只做子串匹配，否则任意包含 `/wanyesea-gateway/` 的普通请求都会绕过
     * REST 鉴权并被加上 CORS 头。
     *
     * @param string $uri
     * @return bool
     */
    public static function is_gateway_request_uri($uri) {
        $uri = trim((string) $uri);
        if ($uri === '') {
            return false;
        }

        $parts = wp_parse_url($uri);
        if (!is_array($parts)) {
            return false;
        }

        $path = isset($parts['path']) ? rawurldecode((string) $parts['path']) : '';
        if (preg_match('#(?:^|/)wp-json/wanyesea-gateway/v1(?:/|$)#', $path)) {
            return true;
        }

        if (!isset($parts['query'])) {
            return false;
        }

        parse_str((string) $parts['query'], $query);
        if (!isset($query['rest_route']) || !is_string($query['rest_route'])) {
            return false;
        }

        $route = '/' . trim($query['rest_route'], '/');
        return $route === '/wanyesea-gateway/v1'
            || strpos($route, '/wanyesea-gateway/v1/') === 0;
    }

    /**
     * @param bool $served
     * @return bool
     */
    public static function send_cors_headers($served) {
        if (isset($_SERVER['REQUEST_URI'])
            && self::is_gateway_request_uri((string) $_SERVER['REQUEST_URI'])
            && !headers_sent()) {
            header('Access-Control-Allow-Origin: *');
            header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
            header('Access-Control-Allow-Headers: Authorization, Content-Type, x-api-key, anthropic-version, anthropic-beta, openai-beta, x-goog-api-key');
            header('Access-Control-Max-Age: 86400');
        }

        return $served;
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function handle_openai_chat($request) {
        return self::handle($request, WanYesea_AI_Gateway_Config::PROTOCOL_OPENAI);
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function handle_responses($request) {
        return self::handle($request, WanYesea_AI_Gateway_Config::PROTOCOL_RESPONSES);
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function handle_anthropic_messages($request) {
        return self::handle($request, WanYesea_AI_Gateway_Config::PROTOCOL_ANTHROPIC);
    }

    /**
     * Anthropic `POST /v1/messages/count_tokens`。
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function handle_count_tokens($request) {
        return self::count_tokens($request, WanYesea_AI_Gateway_Config::PROTOCOL_ANTHROPIC);
    }

    /**
     * OpenAI Responses `POST /v1/responses/input_tokens`。
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function handle_responses_input_tokens($request) {
        return self::count_tokens($request, WanYesea_AI_Gateway_Config::PROTOCOL_RESPONSES);
    }

    /**
     * @param WP_REST_Request $request
     * @param string          $inbound
     * @return WP_REST_Response
     */
    private static function count_tokens($request, $inbound) {
        if (!WanYesea_AI_Gateway_Config::is_enabled()) {
            return self::error_response($inbound, '入站网关未启用。', 503);
        }
        if (!WanYesea_AI_Gateway_Config::protocol_enabled($inbound)) {
            return self::error_response($inbound, '当前协议未在网关设置中启用。', 503);
        }

        $raw = (string) $request->get_body();
        if (strlen($raw) > WanYesea_AI_Gateway_Config::max_body_bytes()) {
            return self::error_response($inbound, '请求体超过大小限制。', 413);
        }

        $body = json_decode($raw, true);
        if (!is_array($body)) {
            return self::error_response($inbound, '请求体必须是 JSON 对象。', 400);
        }

        $auth = self::authenticate($request);
        if (is_wp_error($auth)) {
            return self::error_response($inbound, $auth->get_error_message(), self::wp_error_status($auth, 401));
        }

        if (!empty($auth['key'])
            && !WanYesea_AI_Gateway_Store::scope_allows($auth['key'], 'text')) {
            return self::error_response($inbound, '该密钥不允许调用文本能力。', 403);
        }

        $normalized = WanYesea_AI_Gateway_Agent::normalize_request($inbound, $body);
        $tokens     = WanYesea_AI_Gateway_Agent::estimate_request($normalized);

        if ($inbound === WanYesea_AI_Gateway_Config::PROTOCOL_RESPONSES) {
            return new WP_REST_Response(array(
                'object'       => 'response.input_tokens',
                'input_tokens' => $tokens,
            ), 200);
        }

        return new WP_REST_Response(array('input_tokens' => $tokens), 200);
    }

    /**
     * @param WP_REST_Request $request
     * @param string          $inbound openai|anthropic|responses
     * @return WP_REST_Response
     */
    private static function handle($request, $inbound) {
        $started = microtime(true);

        if (!WanYesea_AI_Gateway_Config::is_enabled()) {
            return self::error_response($inbound, '入站网关未启用。', 503);
        }
        if (!WanYesea_AI_Gateway_Config::protocol_enabled($inbound)) {
            return self::error_response($inbound, '当前协议未在网关设置中启用。', 503);
        }

        $raw = (string) $request->get_body();
        if (strlen($raw) > WanYesea_AI_Gateway_Config::max_body_bytes()) {
            return self::error_response($inbound, '请求体超过大小限制。', 413);
        }

        $body = json_decode($raw, true);
        if (!is_array($body)) {
            return self::error_response($inbound, '请求体必须是 JSON 对象。', 400);
        }

        $auth = self::authenticate($request);
        if (is_wp_error($auth)) {
            $status = self::wp_error_status($auth, 401);
            self::log_attempt(0, $inbound, '', '', $status, 0, $started, !empty($body['stream']));
            return self::error_response($inbound, $auth->get_error_message(), $status);
        }

        $key_row = $auth['key'];
        $key_id  = $auth['key_id'];

        $capability = 'text';
        if ($key_row && !WanYesea_AI_Gateway_Store::scope_allows($key_row, $capability)) {
            self::log_attempt($key_id, $inbound, '', '', 403, 0, $started, !empty($body['stream']));
            return self::error_response($inbound, '该密钥不允许调用文本能力。', 403);
        }

        if ($key_row) {
            $rpm = (int) ($key_row['rpm_limit'] ?? 0);
            if ($rpm > 0 && WanYesea_AI_Gateway_Store::count_recent_requests($key_id, 60) >= $rpm) {
                self::log_attempt($key_id, $inbound, '', '', 429, 0, $started, !empty($body['stream']));
                $response = self::error_response($inbound, '请求过于频繁，请稍后重试。', 429);
                $response->header('Retry-After', '60');
                return $response;
            }

            $quota = (int) ($key_row['quota_tokens'] ?? 0);
            $used  = (int) ($key_row['used_tokens'] ?? 0);
            if ($quota > 0 && $used >= $quota) {
                self::log_attempt($key_id, $inbound, '', '', 429, 0, $started, !empty($body['stream']));
                return self::error_response($inbound, '密钥 token 配额已用完。', 429);
            }
        }

        $normalized = WanYesea_AI_Gateway_Agent::normalize_request($inbound, $body);
        if (empty($normalized['messages'])) {
            return self::error_response(
                $inbound,
                $inbound === WanYesea_AI_Gateway_Config::PROTOCOL_RESPONSES ? 'input 不能为空。' : 'messages 不能为空。',
                400
            );
        }

        $params = WanYesea_AI_Gateway_Agent::extract_params($inbound, $body);

        $beta = (string) $request->get_header('anthropic-beta');
        if ($beta !== '') {
            $params['anthropic_beta'] = $beta;
        }

        $model_hint = isset($body['model']) && (string) $body['model'] !== ''
            ? (string) $body['model']
            : 'auto';

        $route = WanYesea_AI_Router::resolve($capability, array(
            'source'     => self::SOURCE,
            'model_hint' => $model_hint,
        ));

        if (is_wp_error($route)) {
            $status = self::wp_error_status($route, 503);
            self::log_attempt($key_id, $inbound, '', $model_hint, $status, 0, $started, !empty($params['stream']));
            return self::error_response($inbound, $route->get_error_message(), $status);
        }

        $provider = $route['provider'];
        $model    = $route['model_id'];

        if (!empty($params['stream'])) {
            self::stream_response($provider, $model, $normalized, $params, $inbound, $key_id, $started);
            exit;
        }

        $call     = self::call_upstream($provider, $model, $normalized, $params);
        $result   = $call['result'];
        $protocol = $call['protocol'];

        $latency = (int) round((microtime(true) - $started) * 1000);

        if (!$result['ok']) {
            self::log_attempt($key_id, $inbound, $route['provider_id'], $model, $result['code'] ?: 502, 0, $started, false);
            return self::error_response($inbound, $result['error'], $result['code'] ?: 502);
        }

        $parsed = WanYesea_AI_Gateway_Agent::parse_non_stream($protocol, $result['body']);
        if ($parsed['error'] !== '') {
            self::log_attempt($key_id, $inbound, $route['provider_id'], $model, 502, 0, $started, false);
            return self::error_response($inbound, $parsed['error'], 502);
        }

        if ((int) $parsed['usage']['prompt'] <= 0) {
            $parsed['usage']['prompt'] = WanYesea_AI_Gateway_Agent::estimate_request($normalized);
        }
        if ((int) $parsed['usage']['completion'] <= 0) {
            $parsed['usage']['completion'] = WanYesea_AI_Gateway_Agent::estimate_tokens((string) $parsed['text']);
        }

        $total = (int) $parsed['usage']['prompt'] + (int) $parsed['usage']['completion'];
        if ($key_id > 0) {
            WanYesea_AI_Gateway_Store::add_usage($key_id, $total);
        }
        WanYesea_AI_Gateway_Store::add_log(array(
            'key_id'            => $key_id,
            'protocol'          => $inbound,
            'provider_id'       => $route['provider_id'],
            'model_id'          => $model,
            'source'            => self::SOURCE,
            'status'            => 200,
            'prompt_tokens'     => (int) $parsed['usage']['prompt'],
            'completion_tokens' => (int) $parsed['usage']['completion'],
            'latency_ms'        => $latency,
            'stream'            => 0,
            'ip'                => self::client_ip(),
        ));

        $payload  = WanYesea_AI_Gateway_Agent::encode_non_stream($inbound, $model, $parsed, $route['provider_id']);
        $response = new WP_REST_Response($payload, 200);
        $response->header('X-WanYesea-Provider', $route['provider_id']);
        $response->header('X-WanYesea-Model', $model);
        $response->header('X-WanYesea-Route', $route['source']);

        return $response;
    }

    /**
     * @param WP_REST_Request $request
     * @return array{key:array<string,mixed>|null,key_id:int}|WP_Error
     */
    private static function authenticate($request) {
        $config = WanYesea_AI_Gateway_Config::get();
        $token  = '';

        $authorization = (string) $request->get_header('authorization');
        if ($authorization !== '' && preg_match('/^Bearer\s+(.+)$/i', $authorization, $m)) {
            $token = trim($m[1]);
        }
        if ($token === '') {
            $token = trim((string) $request->get_header('x-api-key'));
        }

        if ($token !== '') {
            $row = WanYesea_AI_Gateway_Store::find_by_token($token);
            if (!is_array($row)) {
                return new WP_Error('wanyesea_ai_invalid_key', '无效或已吊销的 API Key。', array('status' => 401));
            }

            return array('key' => $row, 'key_id' => (int) $row['id']);
        }

        if (!empty($config['allow_anonymous']) && empty($config['require_key'])) {
            return array('key' => null, 'key_id' => 0);
        }

        return new WP_Error('wanyesea_ai_missing_key', '缺少 API Key（Authorization: Bearer wyk-... 或 x-api-key）。', array('status' => 401));
    }

    /**
     * 带密钥轮换的非流式出站调用。
     *
     * @param array<string, mixed> $provider
     * @param string               $model
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $params
     * @return array{result:array<string,mixed>,protocol:string,rotations:int}
     */
    private static function call_upstream(array $provider, $model, array $normalized, array $params) {
        $pid       = (string) $provider['id'];
        $attempt   = 0;
        $rotations = 0;
        $result    = array('ok' => false, 'code' => 0, 'body' => '', 'error' => '', 'headers' => array());
        $spec      = WanYesea_AI_Gateway_Agent::build_request($provider, $model, $normalized, $params);

        while (true) {
            $spec   = WanYesea_AI_Gateway_Agent::build_request($provider, $model, $normalized, $params);
            $result = WanYesea_AI_Gateway_Http::post_json($spec['url'], $spec['headers'], $spec['body'], 180);

            if ($result['ok']) {
                if (class_exists('WanYesea_AI_Provider_Accounts')) {
                    WanYesea_AI_Provider_Accounts::report_success($pid, (string) $provider['api_key']);
                }
                break;
            }

            $next = self::rotate_or_stop($pid, (string) $provider['api_key'], (int) $result['code'], (string) $result['error'], $attempt);
            if ($next === null) {
                break;
            }

            $provider['api_key'] = $next;
            $attempt++;
            $rotations++;
        }

        return array('result' => $result, 'protocol' => (string) $spec['protocol'], 'rotations' => $rotations);
    }

    /**
     * 需要换密钥时返回下一个密钥，否则返回 null（不重试）。
     *
     * @param string $provider_id
     * @param string $used_key
     * @param int    $code
     * @param string $message
     * @param int    $attempt
     * @return string|null
     */
    private static function rotate_or_stop($provider_id, $used_key, $code, $message, $attempt) {
        if (!class_exists('WanYesea_AI_Provider_Accounts')
            || !WanYesea_AI_Provider_Accounts::is_rotation_code($code)
            || $attempt >= 3) {
            return null;
        }

        $next = WanYesea_AI_Provider_Accounts::report_failure($provider_id, $used_key, $code, $message);
        if ($next === '' || $next === $used_key) {
            return null;
        }

        return $next;
    }

    /**
     * 流式响应：直接输出 SSE 并结束请求（含密钥轮换与无 cURL 时的降级）。
     *
     * @param array<string, mixed> $provider
     * @param string               $model
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $params
     * @param string               $inbound
     * @param int                  $key_id
     * @param float                $started
     */
    private static function stream_response(array $provider, $model, array $normalized, array $params, $inbound, $key_id, $started) {
        self::begin_sse();

        $pid    = (string) $provider['id'];
        $params = array_merge($params, array('stream' => true));

        $state = array(
            'protocol'          => '',
            'prompt_tokens'     => WanYesea_AI_Gateway_Agent::estimate_request($normalized),
            'completion_tokens' => 0,
            'usage_seen'        => false,
            'usage_emitted'     => false,
            'finish_sent'       => false,
            'pending_finish'    => '',
            'stream_error'      => false,
            'error_message'     => '',
            'text_out'          => '',
            'tool_open'         => array(),
            'tool_map'          => array(),
            'tool_count'        => 0,
            'had_tool'          => false,
        );

        $done           = false;
        $emitted        = false;
        $stream_started = false;

        $emit_stream_start = static function () use ($inbound, $model, &$state, &$stream_started) {
            if ($stream_started) {
                return;
            }
            $stream_started = true;

            $chunk = WanYesea_AI_Gateway_Agent::stream_start($inbound, $model, $state);
            if ($chunk !== '') {
                echo $chunk;
                @flush();
            }
        };

        $send_done = static function () use ($inbound, $model, &$state, &$done, &$emitted, $emit_stream_start) {
            if ($done) {
                return;
            }

            $emit_stream_start();
            $done = true;

            if ($inbound === WanYesea_AI_Gateway_Config::PROTOCOL_RESPONSES) {
                if ((int) $state['completion_tokens'] <= 0) {
                    $state['completion_tokens'] = WanYesea_AI_Gateway_Agent::estimate_tokens((string) ($state['text_out'] ?? ''));
                }
                $chunk = WanYesea_AI_Gateway_Agent::encode_event('responses', $model, array('type' => 'done'), $state);
                if ($chunk !== '') {
                    echo $chunk;
                    $emitted = true;
                    @flush();
                }
                return;
            }

            $out = '';
            if (empty($state['finish_sent'])) {
                $out .= WanYesea_AI_Gateway_Agent::finish_event($inbound, $model, $state, array(
                    'type'   => 'finish',
                    'reason' => !empty($state['pending_finish']) ? (string) $state['pending_finish'] : 'stop',
                ));
            }

            if ($inbound === WanYesea_AI_Gateway_Config::PROTOCOL_OPENAI
                && empty($state['usage_emitted'])) {
                if ((int) $state['completion_tokens'] <= 0) {
                    $state['completion_tokens'] = WanYesea_AI_Gateway_Agent::estimate_tokens((string) ($state['text_out'] ?? ''));
                }
                $out .= WanYesea_AI_Gateway_Agent::encode_event('openai', $model, array(
                    'type'       => 'usage',
                    'prompt'     => (int) $state['prompt_tokens'],
                    'completion' => (int) $state['completion_tokens'],
                ), $state);
                $state['usage_emitted'] = true;
            }

            if ($inbound === WanYesea_AI_Gateway_Config::PROTOCOL_ANTHROPIC) {
                $out .= WanYesea_AI_Gateway_Agent::encode_event('anthropic', $model, array('type' => 'done'), $state);
            } else {
                $out .= WanYesea_AI_Gateway_Agent::encode_event('openai', $model, array('type' => 'done'), $state);
            }

            if ($out !== '') {
                echo $out;
                $emitted = true;
                @flush();
            }
        };

        $line_handler = static function ($line) use ($inbound, $model, &$state, &$done, &$emitted, $send_done, $emit_stream_start) {
            if ($done) {
                return;
            }

            $protocol = (string) ($state['protocol'] ?? '');
            $events   = WanYesea_AI_Gateway_Agent::parse_stream_events($protocol, $line, $state);
            if ($events === array()) {
                return;
            }

            $emit_stream_start();

            foreach ($events as $event) {
                if ($done) {
                    return;
                }

                $type = (string) ($event['type'] ?? '');

                if ($type === 'error') {
                    $state['stream_error']  = true;
                    $state['error_message'] = (string) ($event['message'] ?? '上游错误');

                    $payload = WanYesea_AI_Gateway_Agent::error_payload($inbound, $state['error_message'], 502);
                    if ($inbound === WanYesea_AI_Gateway_Config::PROTOCOL_ANTHROPIC
                        || $inbound === WanYesea_AI_Gateway_Config::PROTOCOL_RESPONSES) {
                        echo "event: error\n";
                    }
                    echo 'data: ' . wp_json_encode($payload) . "\n\n";
                    @flush();
                    $done = true;
                    return;
                }

                if ($type === 'usage') {
                    $state['usage_seen'] = true;
                    if (isset($event['prompt'])) {
                        $state['prompt_tokens'] = (int) $event['prompt'];
                    }
                    if (isset($event['completion'])) {
                        $state['completion_tokens'] = (int) $event['completion'];
                    }

                    // 统一留到 send_done()：Anthropic 的 message_start 只有
                    // input_tokens（completion=0），而 OpenAI 的 usage 又常和
                    // finish_reason 同块到达；立即下发会出现两个 usage 块，
                    // 或 usage 抢在 finish 前面。
                    $state['usage_emitted'] = false;
                    continue;
                }

                if ($type === 'done') {
                    $send_done();
                    return;
                }

                if ($type === 'finish') {
                    $chunk = WanYesea_AI_Gateway_Agent::finish_event($inbound, $model, $state, $event);
                    if ($chunk !== '') {
                        echo $chunk;
                        $emitted = true;
                        @flush();
                    }
                    continue;
                }

                $chunk = WanYesea_AI_Gateway_Agent::encode_event($inbound, $model, $event, $state);
                if ($chunk !== '') {
                    echo $chunk;
                    $emitted = true;
                    @flush();
                }
            }
        };

        $attempt = 0;
        $result  = array('ok' => false, 'code' => 0, 'error' => '');

        if (function_exists('curl_init')) {
            while (true) {
                $spec = WanYesea_AI_Gateway_Agent::build_request($provider, $model, $normalized, $params);
                $state['protocol'] = (string) $spec['protocol'];

                $result = WanYesea_AI_Gateway_Http::stream(
                    $spec['url'],
                    $spec['headers'],
                    $spec['body'],
                    $line_handler,
                    300
                );

                if ($result['ok'] && empty($state['stream_error'])) {
                    if (class_exists('WanYesea_AI_Provider_Accounts')) {
                        WanYesea_AI_Provider_Accounts::report_success($pid, (string) $provider['api_key']);
                    }
                    break;
                }

                if (!empty($state['stream_error'])) {
                    break;
                }

                // 已经开始向客户端输出内容，不能再换密钥重试。
                if ($emitted) {
                    break;
                }

                $next = self::rotate_or_stop($pid, (string) $provider['api_key'], (int) $result['code'], (string) $result['error'], $attempt);
                if ($next === null) {
                    break;
                }

                $provider['api_key'] = $next;
                $attempt++;
            }
        } else {
            // 宿主无 cURL：降级为一次性出站，再按 SSE 一次性发完。
            // call_upstream() 固定走 post_json()，必须显式关闭流式请求，
            // 否则上游返回 SSE 后会被 parse_non_stream() 当成普通 JSON 解析失败。
            $fallback_params            = $params;
            $fallback_params['stream']  = false;
            $call   = self::call_upstream($provider, $model, $normalized, $fallback_params);
            $result = $call['result'];

            if ($result['ok']) {
                $parsed = WanYesea_AI_Gateway_Agent::parse_non_stream($call['protocol'], $result['body']);
                if ($parsed['error'] === '') {
                    $emit_stream_start();

                    if ($parsed['text'] !== '') {
                        $chunk = WanYesea_AI_Gateway_Agent::encode_event($inbound, $model, array(
                            'type' => 'delta',
                            'text' => (string) $parsed['text'],
                        ), $state);
                        if ($chunk !== '') {
                            echo $chunk;
                            $emitted = true;
                        }
                    }

                    foreach ((array) $parsed['tool_calls'] as $index => $tool_call) {
                        $state['had_tool'] = true;
                        echo WanYesea_AI_Gateway_Agent::encode_event($inbound, $model, array(
                            'type'  => 'tool_start',
                            'index' => (int) $index,
                            'id'    => (string) ($tool_call['id'] ?? ''),
                            'name'  => (string) ($tool_call['name'] ?? ''),
                        ), $state);
                        echo WanYesea_AI_Gateway_Agent::encode_event($inbound, $model, array(
                            'type'  => 'tool_args',
                            'index' => (int) $index,
                            'delta' => WanYesea_AI_Gateway_Agent::arguments_json_for($tool_call),
                        ), $state);
                        echo WanYesea_AI_Gateway_Agent::encode_event($inbound, $model, array(
                            'type'  => 'tool_stop',
                            'index' => (int) $index,
                        ), $state);
                        $emitted = true;
                    }

                    $state['prompt_tokens']     = (int) $parsed['usage']['prompt'];
                    $state['completion_tokens'] = (int) $parsed['usage']['completion'];
                    $state['usage_seen']        = true;
                    $state['usage_emitted']     = false;
                    $state['pending_finish']    = (string) $parsed['finish'];
                } else {
                    $result = array('ok' => false, 'code' => 502, 'error' => (string) $parsed['error']);
                }
            }
        }

        $failed = !$result['ok'] || !empty($state['stream_error']);
        $error_message = !empty($state['stream_error'])
            ? (string) $state['error_message']
            : (string) ($result['error'] ?? '');
        $error_code = !empty($state['stream_error']) ? 502 : (int) ($result['code'] ?: 502);

        if ($failed && !$done) {
            $payload = WanYesea_AI_Gateway_Agent::error_payload($inbound, $error_message, $error_code);
            if ($inbound === WanYesea_AI_Gateway_Config::PROTOCOL_ANTHROPIC
                || $inbound === WanYesea_AI_Gateway_Config::PROTOCOL_RESPONSES) {
                echo "event: error\n";
            }
            echo 'data: ' . wp_json_encode($payload) . "\n\n";
            @flush();
        }

        if (!$failed) {
            $send_done();
        }

        $latency = (int) round((microtime(true) - $started) * 1000);
        $tokens  = (int) ($state['completion_tokens'] ?? 0);
        $prompt  = (int) ($state['prompt_tokens'] ?? 0);

        if ($tokens <= 0) {
            $tokens = WanYesea_AI_Gateway_Agent::estimate_tokens((string) ($state['text_out'] ?? ''));
        }
        if ($prompt <= 0) {
            $prompt = WanYesea_AI_Gateway_Agent::estimate_request($normalized);
        }

        if ($key_id > 0) {
            WanYesea_AI_Gateway_Store::add_usage($key_id, $prompt + $tokens);
        }
        WanYesea_AI_Gateway_Store::add_log(array(
            'key_id'            => $key_id,
            'protocol'          => $inbound,
            'provider_id'       => $pid,
            'model_id'          => $model,
            'source'            => self::SOURCE,
            'status'            => $failed ? $error_code : 200,
            'prompt_tokens'     => $prompt,
            'completion_tokens' => $tokens,
            'latency_ms'        => $latency,
            'stream'            => 1,
            'ip'                => self::client_ip(),
        ));
    }

    private static function begin_sse() {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        @ini_set('zlib.output_compression', 'Off');
        @ini_set('output_buffering', 'Off');
        @ini_set('implicit_flush', 'On');

        while (ob_get_level() > 0) {
            @ob_end_flush();
        }

        if (!headers_sent()) {
            status_header(200);
            header('Content-Type: text/event-stream; charset=utf-8');
            header('Cache-Control: no-cache, no-transform');
            header('Connection: keep-alive');
            header('X-Accel-Buffering: no');
            header('Access-Control-Allow-Origin: *');
        }
    }

    /**
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function handle_models($request) {
        if (!WanYesea_AI_Gateway_Config::is_enabled()) {
            return self::error_response(
                self::request_is_anthropic($request) ? 'anthropic' : 'openai',
                '入站网关未启用。',
                503
            );
        }

        $auth = self::authenticate($request);
        if (is_wp_error($auth)) {
            return self::error_response(
                self::request_is_anthropic($request) ? 'anthropic' : 'openai',
                $auth->get_error_message(),
                self::wp_error_status($auth, 401)
            );
        }

        $models = WanYesea_AI_Provider_Registry::all_model_ids('text');
        $now    = time();

        if (self::request_is_anthropic($request)) {
            $data = array();
            foreach ($models as $id) {
                $data[] = array(
                    'type'         => 'model',
                    'id'           => $id,
                    'display_name' => $id,
                    'created_at'   => gmdate('Y-m-d\TH:i:s\Z', $now),
                );
            }

            return new WP_REST_Response(array(
                'data'     => $data,
                'has_more' => false,
                'first_id' => $data !== array() ? $data[0]['id'] : null,
                'last_id'  => $data !== array() ? $data[count($data) - 1]['id'] : null,
            ), 200);
        }

        $data = array();
        foreach ($models as $id) {
            $data[] = array(
                'id'       => $id,
                'object'   => 'model',
                'created'  => $now,
                'owned_by' => 'wanyesea',
            );
        }

        return new WP_REST_Response(array('object' => 'list', 'data' => $data), 200);
    }

    /**
     * @param WP_REST_Request $request
     * @return bool
     */
    private static function request_is_anthropic($request) {
        return $request->get_header('anthropic-version') !== ''
            || strpos((string) $request->get_route(), '/messages') !== false;
    }

    /**
     * @param WP_Error $error
     * @param int      $default
     * @return int
     */
    private static function wp_error_status($error, $default) {
        $data = $error->get_error_data();

        return is_array($data) && isset($data['status']) ? (int) $data['status'] : (int) $default;
    }

    /**
     * @param string $inbound
     * @param string $message
     * @param int    $status
     * @return WP_REST_Response
     */
    private static function error_response($inbound, $message, $status) {
        $status = max(400, min(599, (int) $status));
        $payload = WanYesea_AI_Gateway_Agent::error_payload($inbound, $message, $status);
        $response = new WP_REST_Response($payload, $status);

        if ($status === 401) {
            $response->header('WWW-Authenticate', 'Bearer');
        }

        return $response;
    }

    /**
     * 鉴权/限流失败也写一条日志，便于在后台观察异常调用。
     */
    private static function log_attempt($key_id, $inbound, $provider_id, $model, $status, $tokens, $started, $stream) {
        WanYesea_AI_Gateway_Store::add_log(array(
            'key_id'            => $key_id,
            'protocol'          => $inbound,
            'provider_id'       => $provider_id,
            'model_id'          => $model,
            'source'            => self::SOURCE,
            'status'            => $status,
            'prompt_tokens'     => 0,
            'completion_tokens' => $tokens,
            'latency_ms'        => (int) round((microtime(true) - $started) * 1000),
            'stream'            => $stream ? 1 : 0,
            'ip'                => self::client_ip(),
        ));
    }

    /**
     * @return string
     */
    private static function client_ip() {
        return isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    }
}

add_action('plugins_loaded', array('WanYesea_AI_Gateway_Inbound', 'boot'), 19);
