<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

/**
 * 出站 HTTP 内核：非流式用 wp_remote_post，流式优先 cURL 逐行回调。
 */
final class WanYesea_AI_Gateway_Http {

    /**
     * @param string               $url
     * @param array<string,string> $headers
     * @param array<string, mixed> $body
     * @param int                  $timeout
     * @return array{ok:bool,code:int,body:string,error:string,headers:array<string,mixed>}
     */
    public static function post_json($url, array $headers, array $body, $timeout = 120) {
        $response = wp_remote_post($url, array(
            'timeout'     => max(5, min(300, (int) $timeout)),
            'headers'     => $headers,
            'body'        => wp_json_encode($body),
            'data_format' => 'body',
        ));

        if (is_wp_error($response)) {
            return array(
                'ok'      => false,
                'code'    => 0,
                'body'    => '',
                'error'   => $response->get_error_message(),
                'headers' => array(),
            );
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $raw  = (string) wp_remote_retrieve_body($response);

        return array(
            'ok'      => $code >= 200 && $code < 300,
            'code'    => $code,
            'body'    => $raw,
            'error'   => $code >= 200 && $code < 300 ? '' : self::extract_error_message($raw, $code),
            'headers' => (array) wp_remote_retrieve_headers($response),
        );
    }

    /**
     * 流式 POST：每读到一行调用 $on_line($line)。
     *
     * @param string               $url
     * @param array<string,string> $headers
     * @param array<string, mixed> $body
     * @param callable             $on_line
     * @param int                  $timeout
     * @return array{ok:bool,code:int,http_code:int,error:string,streamed:bool,truncated:bool,errno:int}
     */
    public static function stream($url, array $headers, array $body, $on_line, $timeout = 300) {
        if (!function_exists('curl_init')) {
            return array(
                'ok'        => false,
                'code'      => 0,
                'http_code' => 0,
                'error'     => 'cURL 不可用',
                'streamed'  => false,
                'truncated' => false,
                'errno'     => 0,
            );
        }

        $header_lines = array();
        foreach ($headers as $name => $value) {
            $header_lines[] = $name . ': ' . $value;
        }

        $status   = 0;
        $buffer   = '';
        $raw_body = '';
        $ch       = curl_init($url);

        curl_setopt_array($ch, array(
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => wp_json_encode($body),
            CURLOPT_HTTPHEADER     => $header_lines,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_TIMEOUT        => max(10, min(600, (int) $timeout)),
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($handle, $line) use (&$status) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#i', (string) $line, $m)) {
                    $status = (int) $m[1];
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION  => static function ($handle, $chunk) use (&$buffer, &$raw_body, &$status, $on_line) {
                $length = strlen($chunk);

                if ($status >= 400) {
                    if (strlen($raw_body) < 65536) {
                        $raw_body .= $chunk;
                    }
                    return $length;
                }

                $buffer .= $chunk;
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line   = substr($buffer, 0, $pos);
                    $buffer = substr($buffer, $pos + 1);
                    $on_line(rtrim($line, "\r"));
                }

                return $length;
            },
        ));

        $result  = curl_exec($ch);
        $error   = curl_error($ch);
        $errno   = (int) curl_errno($ch);
        $http_code = $status;
        curl_close($ch);

        // 有些上游最后一行没有换行符；请求结束后必须补发，否则会丢最后一个事件。
        if ($buffer !== '') {
            $on_line(rtrim($buffer, "\r"));
            $buffer = '';
        }

        if ($result === false) {
            return array(
                'ok'        => false,
                'code'      => 0,
                'http_code' => $http_code,
                'error'     => $error !== '' ? $error : '上游流式传输中断',
                'streamed'  => $http_code >= 200 && $http_code < 300,
                'truncated' => true,
                'errno'     => $errno,
            );
        }

        if ($status >= 400) {
            return array(
                'ok'        => false,
                'code'      => $status,
                'http_code' => $status,
                'error'     => self::extract_error_message($raw_body, $status),
                'streamed'  => false,
                'truncated' => false,
                'errno'     => 0,
            );
        }

        if ($status < 200 || $status >= 300) {
            return array(
                'ok'        => false,
                'code'      => $status,
                'http_code' => $status,
                'error'     => '上游返回 HTTP ' . $status,
                'streamed'  => false,
                'truncated' => false,
                'errno'     => 0,
            );
        }

        return array(
            'ok'        => true,
            'code'      => $status,
            'http_code' => $status,
            'error'     => '',
            'streamed'  => true,
            'truncated' => false,
            'errno'     => 0,
        );
    }

    /**
     * @param string $raw
     * @param int    $code
     * @return string
     */
    private static function extract_error_message($raw, $code) {
        $data = json_decode((string) $raw, true);
        if (is_array($data)) {
            if (isset($data['error']['message']) && is_string($data['error']['message'])) {
                return $data['error']['message'];
            }
            if (isset($data['message']) && is_string($data['message'])) {
                return $data['message'];
            }
        }

        $raw = trim(wp_strip_all_tags((string) $raw));
        if ($raw !== '') {
            return substr($raw, 0, 300);
        }

        return '上游返回 HTTP ' . (int) $code;
    }
}

/**
 * 三种上游协议的请求构造、响应解析与入站协议编码。
 */
final class WanYesea_AI_Gateway_Protocols {

    /**
     * 按 Provider 鉴权方式生成请求头（轮换重试时也要重新生成）。
     *
     * @param array<string, mixed> $provider
     * @return array<string, string>
     */
    public static function auth_headers(array $provider) {
        $headers = array('Content-Type' => 'application/json');
        $key     = (string) ($provider['api_key'] ?? '');
        $auth    = (string) ($provider['auth'] ?? 'bearer');

        if ($auth === 'x-api-key') {
            $headers['x-api-key']         = $key;
            $headers['anthropic-version'] = '2023-06-01';
        } elseif ($auth === 'x-goog-api-key') {
            $headers['x-goog-api-key'] = $key;
        } else {
            $headers['Authorization'] = 'Bearer ' . $key;
        }

        return $headers;
    }

    /**
     * 归一化入站消息：system 单列，messages 交替 user/assistant。
     *
     * @param mixed $messages
     * @return array{system:string,messages:list<array{role:string,content:string}>}
     */
    public static function normalize_messages($messages) {
        $system   = array();
        $out      = array();
        $messages = is_array($messages) ? $messages : array();

        foreach ($messages as $message) {
            if (!is_array($message)) {
                continue;
            }
            $role    = isset($message['role']) ? strtolower((string) $message['role']) : 'user';
            $content = self::extract_text(isset($message['content']) ? $message['content'] : '');

            if ($role === 'system' || $role === 'developer') {
                if ($content !== '') {
                    $system[] = $content;
                }
                continue;
            }

            if ($role !== 'assistant') {
                $role = 'user';
            }

            if ($content === '') {
                continue;
            }

            $last = count($out) - 1;
            if ($last >= 0 && $out[$last]['role'] === $role) {
                $out[$last]['content'] .= "\n\n" . $content;
                continue;
            }

            $out[] = array('role' => $role, 'content' => $content);
        }

        return array(
            'system'   => implode("\n\n", $system),
            'messages' => $out,
        );
    }

    /**
     * 从 OpenAI / Anthropic 的 content 结构中抽纯文本。
     *
     * @param mixed $content
     * @return string
     */
    public static function extract_text($content) {
        if (is_string($content)) {
            return $content;
        }
        if (!is_array($content)) {
            return '';
        }

        $parts = array();
        foreach ($content as $part) {
            if (is_string($part)) {
                $parts[] = $part;
                continue;
            }
            if (!is_array($part)) {
                continue;
            }
            if (isset($part['text']) && is_string($part['text'])) {
                $parts[] = $part['text'];
            }
        }

        return implode("\n", $parts);
    }

    /**
     * OpenAI 协议下 max_tokens 的字段名。
     *
     * 新模型（o 系列 / gpt-5 / gpt-4.1）只接受 max_completion_tokens；
     * 客户端显式使用 max_completion_tokens 时也必须原样保留，不能被改写成
     * max_tokens，否则上游直接 400。
     *
     * @param array<string, mixed> $provider
     * @param string               $model
     * @param array<string, mixed> $params
     * @return string max_tokens|max_completion_tokens
     */
    private static function openai_max_tokens_field(array $provider, $model, array $params) {
        if (($params['max_tokens_field'] ?? '') === 'max_completion_tokens') {
            return 'max_completion_tokens';
        }

        $native_openai = ($provider['type'] ?? '') === 'native'
            && ($provider['id'] ?? '') === 'openai';

        if ($native_openai && preg_match('/^(o[0-9]|gpt-5|gpt-4\.1|chatgpt)/i', (string) $model)) {
            return 'max_completion_tokens';
        }

        return 'max_tokens';
    }

    /**
     * 构造上游请求。
     *
     * @param array<string, mixed> $provider
     * @param string               $model
     * @param array<string, mixed> $normalized normalize_messages() 的结果
     * @param array<string, mixed> $params     temperature/top_p/max_tokens/stop/stream
     * @return array{url:string,headers:array<string,string>,body:array<string,mixed>,protocol:string}
     */
    public static function build_request(array $provider, $model, array $normalized, array $params) {
        $protocol = (string) ($provider['protocol'] ?? 'openai');
        $base     = rtrim((string) ($provider['base_url'] ?? ''), '/');

        $headers = self::auth_headers($provider);

        if (!empty($params['stream'])) {
            $headers['Accept'] = 'text/event-stream';
        }

        $messages = isset($normalized['messages']) && is_array($normalized['messages'])
            ? $normalized['messages']
            : array();
        $system = isset($normalized['system']) ? (string) $normalized['system'] : '';

        if ($protocol === 'anthropic') {
            $body = array(
                'model'      => $model,
                'max_tokens' => max(1, (int) ($params['max_tokens'] ?? 4096)),
                'messages'   => $messages,
            );
            if ($system !== '') {
                $body['system'] = $system;
            }
            if (isset($params['temperature'])) {
                $body['temperature'] = max(0, min(1, (float) $params['temperature']));
            }
            if (isset($params['top_p'])) {
                $body['top_p'] = max(0, min(1, (float) $params['top_p']));
            }
            if (!empty($params['stop'])) {
                $body['stop_sequences'] = array_values((array) $params['stop']);
            }
            if (!empty($params['stream'])) {
                $body['stream'] = true;
            }

            return array(
                'url'      => $base . '/messages',
                'headers'  => $headers,
                'body'     => $body,
                'protocol' => $protocol,
            );
        }

        if ($protocol === 'google') {
            $contents = array();
            foreach ($messages as $message) {
                $contents[] = array(
                    'role'  => $message['role'] === 'assistant' ? 'model' : 'user',
                    'parts' => array(array('text' => $message['content'])),
                );
            }

            $body = array('contents' => $contents);
            if ($system !== '') {
                $body['systemInstruction'] = array('parts' => array(array('text' => $system)));
            }

            $generation = array();
            if (isset($params['temperature'])) {
                $generation['temperature'] = max(0, min(2, (float) $params['temperature']));
            }
            if (isset($params['top_p'])) {
                $generation['topP'] = max(0, min(1, (float) $params['top_p']));
            }
            if (isset($params['max_tokens'])) {
                $generation['maxOutputTokens'] = max(1, (int) $params['max_tokens']);
            }
            if (!empty($params['stop'])) {
                $generation['stopSequences'] = array_values((array) $params['stop']);
            }
            if ($generation !== array()) {
                $body['generationConfig'] = $generation;
            }

            $method = !empty($params['stream'])
                ? ':streamGenerateContent?alt=sse'
                : ':generateContent';

            return array(
                'url'      => $base . '/models/' . rawurlencode($model) . $method,
                'headers'  => $headers,
                'body'     => $body,
                'protocol' => $protocol,
            );
        }

        $openai_messages = array();
        if ($system !== '') {
            $openai_messages[] = array('role' => 'system', 'content' => $system);
        }
        foreach ($messages as $message) {
            $openai_messages[] = array('role' => $message['role'], 'content' => $message['content']);
        }

        $body = array(
            'model'    => $model,
            'messages' => $openai_messages,
        );
        if (isset($params['temperature'])) {
            $body['temperature'] = max(0, min(2, (float) $params['temperature']));
        }
        if (isset($params['top_p'])) {
            $body['top_p'] = max(0, min(1, (float) $params['top_p']));
        }
        if (isset($params['max_tokens'])) {
            $field          = self::openai_max_tokens_field($provider, $model, $params);
            $body[$field]   = max(1, (int) $params['max_tokens']);
        }
        if (!empty($params['stop'])) {
            $body['stop'] = $params['stop'];
        }
        if (!empty($params['stream'])) {
            $body['stream'] = true;

            // 中转站（One API / New API）大多支持 stream_options；不请求它，
            // 流式响应就没有 usage，配额与用量统计会一直是 0。
            $include_usage = (($provider['type'] ?? '') === 'native' && ($provider['id'] ?? '') === 'openai')
                || (($provider['type'] ?? '') === 'gateway');
            $include_usage = (bool) apply_filters(
                'wanyesea_ai_gateway_stream_usage',
                $include_usage,
                $provider,
                $model
            );

            if ($include_usage) {
                $body['stream_options'] = array('include_usage' => true);
            }
        }

        return array(
            'url'      => $base . '/chat/completions',
            'headers'  => $headers,
            'body'     => $body,
            'protocol' => $protocol,
        );
    }

    /**
     * 解析非流式响应。
     *
     * @param string $protocol
     * @param string $raw
     * @return array{text:string,usage:array{prompt:int,completion:int},finish:string,error:string}
     */
    public static function parse_non_stream($protocol, $raw) {
        $data = json_decode((string) $raw, true);
        $out  = array(
            'text'   => '',
            'usage'  => array('prompt' => 0, 'completion' => 0),
            'finish' => 'stop',
            'error'  => '',
        );

        if (!is_array($data)) {
            $out['error'] = '上游响应不是有效 JSON';
            return $out;
        }

        if (isset($data['error'])) {
            $out['error'] = is_array($data['error']) && isset($data['error']['message'])
                ? (string) $data['error']['message']
                : (is_string($data['error']) ? $data['error'] : '上游返回错误');
            return $out;
        }

        if ($protocol === 'anthropic') {
            foreach ((array) ($data['content'] ?? array()) as $block) {
                if (is_array($block) && ($block['type'] ?? '') === 'text' && isset($block['text'])) {
                    $out['text'] .= (string) $block['text'];
                }
            }
            $out['usage']['prompt']     = (int) ($data['usage']['input_tokens'] ?? 0);
            $out['usage']['completion'] = (int) ($data['usage']['output_tokens'] ?? 0);
            $out['finish']              = self::map_stop_reason('anthropic', (string) ($data['stop_reason'] ?? 'end_turn'));
            return $out;
        }

        if ($protocol === 'google') {
            $candidate = isset($data['candidates'][0]) && is_array($data['candidates'][0])
                ? $data['candidates'][0]
                : array();
            foreach ((array) ($candidate['content']['parts'] ?? array()) as $part) {
                if (is_array($part) && isset($part['text'])) {
                    $out['text'] .= (string) $part['text'];
                }
            }
            $out['usage']['prompt']     = (int) ($data['usageMetadata']['promptTokenCount'] ?? 0);
            $out['usage']['completion'] = (int) ($data['usageMetadata']['candidatesTokenCount'] ?? 0);
            $out['finish']              = self::map_stop_reason('google', (string) ($candidate['finishReason'] ?? 'STOP'));
            return $out;
        }

        $choice = isset($data['choices'][0]) && is_array($data['choices'][0]) ? $data['choices'][0] : array();
        $out['text'] = self::extract_text(isset($choice['message']['content']) ? $choice['message']['content'] : '');
        $out['usage']['prompt']     = (int) ($data['usage']['prompt_tokens'] ?? 0);
        $out['usage']['completion'] = (int) ($data['usage']['completion_tokens'] ?? 0);
        $out['finish']              = self::map_stop_reason('openai', (string) ($choice['finish_reason'] ?? 'stop'));

        return $out;
    }

    /**
     * 解析一行 SSE，返回归一化事件；无事件时返回 null。
     *
     * 事件：
     * - ['type'=>'delta','text'=>string]
     * - ['type'=>'finish','reason'=>stop|length|content_filter]
     * - ['type'=>'usage','prompt'=>int,'completion'=>int]
     * - ['type'=>'done']
     * - ['type'=>'error','message'=>string]
     *
     * @param string              $protocol
     * @param string              $line
     * @param array<string,mixed> $state
     * @return array<string, mixed>|null
     */
    public static function parse_stream_line($protocol, $line, array &$state) {
        $line = trim((string) $line);
        if ($line === '') {
            return null;
        }

        if ($protocol === 'anthropic') {
            if (strpos($line, 'event:') === 0) {
                $state['event'] = trim(substr($line, 6));
                return null;
            }
        }

        if (strpos($line, 'data:') !== 0) {
            return null;
        }

        $payload = trim(substr($line, 5));
        if ($payload === '' || $payload === '[DONE]') {
            return $payload === '[DONE]' ? array('type' => 'done') : null;
        }

        $data = json_decode($payload, true);
        if (!is_array($data)) {
            return null;
        }

        if (isset($data['error'])) {
            return array(
                'type'    => 'error',
                'message' => is_array($data['error']) && isset($data['error']['message'])
                    ? (string) $data['error']['message']
                    : '上游流式响应出错',
            );
        }

        if ($protocol === 'anthropic') {
            $event = (string) ($state['event'] ?? '');
            if ($event === 'message_start' && isset($data['message']['usage']['input_tokens'])) {
                return array(
                    'type'   => 'usage',
                    'prompt' => (int) $data['message']['usage']['input_tokens'],
                    'completion' => 0,
                );
            }
            if ($event === 'content_block_delta' && isset($data['delta']['text'])) {
                return array('type' => 'delta', 'text' => (string) $data['delta']['text']);
            }
            if ($event === 'message_delta') {
                $usage = isset($data['usage']['output_tokens']) ? (int) $data['usage']['output_tokens'] : -1;
                if ($usage >= 0) {
                    $state['completion_tokens'] = $usage;
                }
                if (isset($data['delta']['stop_reason'])) {
                    return array(
                        'type'   => 'finish',
                        'reason' => self::map_stop_reason('anthropic', (string) $data['delta']['stop_reason']),
                    );
                }
                return null;
            }
            if ($event === 'message_stop') {
                return array('type' => 'done');
            }
            return null;
        }

        if ($protocol === 'google') {
            $candidate = isset($data['candidates'][0]) && is_array($data['candidates'][0])
                ? $data['candidates'][0]
                : array();

            if (isset($data['usageMetadata']['promptTokenCount'])) {
                $state['prompt_tokens']     = (int) $data['usageMetadata']['promptTokenCount'];
                $state['completion_tokens'] = (int) ($data['usageMetadata']['candidatesTokenCount'] ?? 0);
                $state['usage_seen']        = true;
            }

            $text = '';
            foreach ((array) ($candidate['content']['parts'] ?? array()) as $part) {
                if (is_array($part) && isset($part['text'])) {
                    $text .= (string) $part['text'];
                }
            }
            if ($text !== '') {
                if (!empty($candidate['finishReason'])) {
                    $state['pending_finish'] = self::map_stop_reason('google', (string) $candidate['finishReason']);
                }
                return array('type' => 'delta', 'text' => $text);
            }
            if (!empty($candidate['finishReason'])) {
                return array(
                    'type'   => 'finish',
                    'reason' => self::map_stop_reason('google', (string) $candidate['finishReason']),
                );
            }
            if (!empty($state['usage_seen']) && empty($state['usage_emitted'])) {
                $state['usage_emitted'] = true;
                return array(
                    'type'       => 'usage',
                    'prompt'     => (int) ($state['prompt_tokens'] ?? 0),
                    'completion' => (int) ($state['completion_tokens'] ?? 0),
                );
            }
            return null;
        }

        $choice = isset($data['choices'][0]) && is_array($data['choices'][0]) ? $data['choices'][0] : array();

        if (isset($data['usage'])) {
            $state['prompt_tokens']     = (int) ($data['usage']['prompt_tokens'] ?? 0);
            $state['completion_tokens'] = (int) ($data['usage']['completion_tokens'] ?? 0);
            $state['usage_seen']        = true;
            if (!empty($choice['finish_reason'])) {
                $state['pending_finish'] = self::map_stop_reason('openai', (string) $choice['finish_reason']);
            }
        }

        if (isset($choice['delta']['content']) && is_string($choice['delta']['content'])) {
            // 同一 chunk 里可能同时带 finish_reason，记下来等 [DONE] 前补一个结束块。
            if (!empty($choice['finish_reason'])) {
                $state['pending_finish'] = self::map_stop_reason('openai', (string) $choice['finish_reason']);
            }
            return array('type' => 'delta', 'text' => $choice['delta']['content']);
        }
        if (!empty($choice['finish_reason'])) {
            return array(
                'type'   => 'finish',
                'reason' => self::map_stop_reason('openai', (string) $choice['finish_reason']),
            );
        }
        if (!empty($state['usage_seen']) && empty($state['usage_emitted'])) {
            $state['usage_emitted'] = true;
            return array(
                'type'       => 'usage',
                'prompt'     => (int) ($state['prompt_tokens'] ?? 0),
                'completion' => (int) ($state['completion_tokens'] ?? 0),
            );
        }

        return null;
    }

    /**
     * @param string $protocol
     * @param string $reason
     * @return string stop|length|content_filter|tool_use
     */
    public static function map_stop_reason($protocol, $reason) {
        $reason = strtolower((string) $reason);

        if ($protocol === 'anthropic') {
            if ($reason === 'max_tokens') {
                return 'length';
            }
            if ($reason === 'tool_use') {
                return 'tool_calls';
            }
            return $reason === 'stop_sequence' || $reason === 'end_turn' || $reason === '' ? 'stop' : $reason;
        }

        if ($protocol === 'google') {
            if ($reason === 'max_tokens') {
                return 'length';
            }
            if ($reason === 'safety' || $reason === 'recitation') {
                return 'content_filter';
            }
            return 'stop';
        }

        return $reason !== '' ? $reason : 'stop';
    }

    /**
     * @param string               $inbound openai|anthropic
     * @param string               $model
     * @param array<string, mixed> $result parse_non_stream() 的结果
     * @param string               $provider_id
     * @return array<string, mixed>
     */
    public static function encode_non_stream($inbound, $model, array $result, $provider_id) {
        $text   = (string) ($result['text'] ?? '');
        $prompt = (int) ($result['usage']['prompt'] ?? 0);
        $completion = (int) ($result['usage']['completion'] ?? 0);
        $finish = (string) ($result['finish'] ?? 'stop');

        if ($inbound === 'anthropic') {
            return array(
                'id'            => 'msg_' . wp_generate_password(18, false, false),
                'type'          => 'message',
                'role'          => 'assistant',
                'model'         => $model,
                'content'       => array(array('type' => 'text', 'text' => $text)),
                'stop_reason'   => $finish === 'length' ? 'max_tokens' : ($finish === 'tool_calls' ? 'tool_use' : 'end_turn'),
                'stop_sequence' => null,
                'usage'         => array('input_tokens' => $prompt, 'output_tokens' => $completion),
            );
        }

        return array(
            'id'      => 'chatcmpl-' . wp_generate_password(20, false, false),
            'object'  => 'chat.completion',
            'created' => time(),
            'model'   => $model,
            'choices' => array(array(
                'index'         => 0,
                'message'       => array('role' => 'assistant', 'content' => $text),
                'finish_reason' => $finish,
            )),
            'usage'   => array(
                'prompt_tokens'     => $prompt,
                'completion_tokens' => $completion,
                'total_tokens'      => $prompt + $completion,
            ),
        );
    }

    /**
     * 生成 OpenAI 兼容的 SSE 片段。
     *
     * @param string               $model
     * @param array<string, mixed> $event
     * @param array<string, mixed> $state
     * @return string
     */
    public static function encode_openai_chunk($model, array $event, array &$state) {
        $type = (string) ($event['type'] ?? '');
        if (!isset($state['id'])) {
            $state['id']      = 'chatcmpl-' . wp_generate_password(20, false, false);
            $state['created'] = time();
        }

        $base = array(
            'id'      => $state['id'],
            'object'  => 'chat.completion.chunk',
            'created' => $state['created'],
            'model'   => $model,
        );

        if ($type === 'done') {
            return "data: [DONE]\n\n";
        }

        if ($type === 'usage') {
            $base['choices'] = array();
            $base['usage']   = array(
                'prompt_tokens'     => (int) ($event['prompt'] ?? 0),
                'completion_tokens' => (int) ($event['completion'] ?? 0),
                'total_tokens'      => (int) ($event['prompt'] ?? 0) + (int) ($event['completion'] ?? 0),
            );
            return 'data: ' . wp_json_encode($base) . "\n\n";
        }

        if ($type === 'finish') {
            $base['choices'] = array(array(
                'index'         => 0,
                'delta'         => (object) array(),
                'finish_reason' => (string) ($event['reason'] ?? 'stop'),
            ));
            return 'data: ' . wp_json_encode($base) . "\n\n";
        }

        if ($type === 'delta') {
            $base['choices'] = array(array(
                'index'         => 0,
                'delta'         => array('content' => (string) ($event['text'] ?? '')),
                'finish_reason' => null,
            ));
            return 'data: ' . wp_json_encode($base) . "\n\n";
        }

        return '';
    }

    /**
     * 生成 Anthropic Messages 的 SSE 片段。
     *
     * @param string               $model
     * @param array<string, mixed> $event
     * @param array<string, mixed> $state
     * @return string
     */
    public static function encode_anthropic_chunk($model, array $event, array &$state) {
        $type = (string) ($event['type'] ?? '');

        if ($type === 'done' && !empty($state['finish_sent'])) {
            return "event: message_stop\ndata: {\"type\":\"message_stop\"}\n\n";
        }

        if ($type === 'usage') {
            if (isset($event['completion'])) {
                $state['completion_tokens'] = (int) $event['completion'];
            }
            return '';
        }

        if ($type === 'delta') {
            return 'event: content_block_delta' . "\n"
                . 'data: ' . wp_json_encode(array(
                    'type'  => 'content_block_delta',
                    'index' => 0,
                    'delta' => array('type' => 'text_delta', 'text' => (string) ($event['text'] ?? '')),
                )) . "\n\n";
        }

        if ($type === 'finish' || $type === 'done') {
            if (!empty($state['finish_sent'])) {
                return '';
            }
            $state['finish_sent'] = true;
            $stop = (string) ($event['reason'] ?? 'stop');
            $stop = $stop === 'length' ? 'max_tokens' : ($stop === 'tool_calls' ? 'tool_use' : 'end_turn');
            $out  = "event: content_block_stop\n"
                . 'data: ' . wp_json_encode(array('type' => 'content_block_stop', 'index' => 0)) . "\n\n"
                . 'event: message_delta' . "\n"
                . 'data: ' . wp_json_encode(array(
                    'type'  => 'message_delta',
                    'delta' => array('stop_reason' => $stop, 'stop_sequence' => null),
                    'usage' => array('output_tokens' => (int) ($state['completion_tokens'] ?? 0)),
                )) . "\n\n";

            if ($type === 'done') {
                $out .= "event: message_stop\ndata: {\"type\":\"message_stop\"}\n\n";
            }

            return $out;
        }

        return '';
    }

    /**
     * 只发送一次 finish 事件，后续重复调用返回空字符串。
     *
     * 上游可能先发一个独立的 finish chunk，再发 `[DONE]` / `message_stop`；
     * 两个入口都必须经过这里，避免客户端收到两个结束块。
     *
     * @param string               $inbound openai|anthropic
     * @param string               $model
     * @param array<string, mixed> $state
     * @param array<string, mixed> $event
     * @return string
     */
    public static function encode_finish_once($inbound, $model, array &$state, array $event) {
        if (!empty($state['finish_sent'])) {
            return '';
        }

        $event['type'] = 'finish';
        $out = $inbound === 'anthropic'
            ? self::encode_anthropic_chunk($model, $event, $state)
            : self::encode_openai_chunk($model, $event, $state);

        $state['finish_sent'] = true;

        return $out;
    }

    /**
     * Anthropic 流式起始事件。
     *
     * @param string $model
     * @return string
     */
    public static function anthropic_stream_start($model) {
        return 'event: message_start' . "\n"
            . 'data: ' . wp_json_encode(array(
                'type'    => 'message_start',
                'message' => array(
                    'id'      => 'msg_' . wp_generate_password(18, false, false),
                    'type'    => 'message',
                    'role'    => 'assistant',
                    'model'   => $model,
                    'content' => array(),
                    'usage'   => array('input_tokens' => 0, 'output_tokens' => 0),
                ),
            )) . "\n\n"
            . "event: content_block_start\n"
            . 'data: ' . wp_json_encode(array(
                'type'  => 'content_block_start',
                'index' => 0,
                'content_block' => array('type' => 'text', 'text' => ''),
            )) . "\n\n";
    }

    /**
     * @param string $inbound openai|anthropic
     * @param string $message
     * @param int    $status
     * @return array<string, mixed>
     */
    public static function error_payload($inbound, $message, $status) {
        if ($inbound === 'anthropic') {
            return array(
                'type'  => 'error',
                'error' => array(
                    'type'    => $status >= 500 ? 'api_error' : 'invalid_request_error',
                    'message' => (string) $message,
                ),
            );
        }

        return array(
            'error' => array(
                'message' => (string) $message,
                'type'    => $status >= 500 ? 'server_error' : 'invalid_request_error',
                'code'    => (string) $status,
            ),
        );
    }
}
