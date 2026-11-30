<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

/**
 * Agent 兼容层。
 *
 * 旧版网关只搬运纯文本；这一层在入站 OpenAI Chat / OpenAI Responses /
 * Anthropic Messages 与上游 OpenAI / Anthropic / Google 之间搬运完整的
 * 会话结构：工具调用、工具结果、图片，以及流式工具参数。
 *
 * 设计约束：
 * - 不改变插件内部功能的调用路径，只服务入站网关。
 * - 所有协议差异收敛在这里，入站类只负责鉴权、路由、限流和日志。
 */
final class WanYesea_AI_Gateway_Agent {

    /**
     * 统一入口：把入站请求体归一化为富会话。
     *
     * @param string               $inbound openai|anthropic|responses
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function normalize_request($inbound, array $body) {
        if ($inbound === 'anthropic') {
            return self::normalize_anthropic($body);
        }
        if ($inbound === 'responses') {
            return self::normalize_responses($body);
        }

        return self::normalize_openai($body);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function normalize_openai(array $body) {
        $system   = array();
        $messages = array();

        foreach ((array) ($body['messages'] ?? array()) as $message) {
            if (!is_array($message)) {
                continue;
            }

            $role = strtolower((string) ($message['role'] ?? 'user'));

            if ($role === 'system' || $role === 'developer') {
                $text = self::text_of($message['content'] ?? '');
                if ($text !== '') {
                    $system[] = $text;
                }
                continue;
            }

            if ($role === 'tool' || $role === 'function') {
                $messages[] = array(
                    'role'         => 'tool',
                    'content'      => self::text_blocks(self::text_of($message['content'] ?? '')),
                    'tool_calls'   => array(),
                    'tool_call_id' => (string) ($message['tool_call_id'] ?? ''),
                    'name'         => (string) ($message['name'] ?? ''),
                    'reasoning'    => '',
                );
                continue;
            }

            $blocks     = self::normalize_openai_content($message['content'] ?? '');
            $tool_calls = array();

            foreach ((array) ($message['tool_calls'] ?? array()) as $call) {
                if (!is_array($call)) {
                    continue;
                }
                $function = isset($call['function']) && is_array($call['function']) ? $call['function'] : array();
                $name     = (string) ($function['name'] ?? ($call['name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $tool_calls[] = array(
                    'id'        => (string) ($call['id'] ?? ''),
                    'name'      => $name,
                    'arguments' => isset($function['arguments'])
                        ? $function['arguments']
                        : (isset($call['arguments']) ? $call['arguments'] : ''),
                    'input'     => self::arguments_array(isset($function['arguments']) ? $function['arguments'] : ''),
                );
            }

            if ($role !== 'assistant') {
                $role = 'user';
            }

            if ($role === 'user' && $blocks === array()) {
                continue;
            }
            if ($role === 'assistant' && $blocks === array() && $tool_calls === array()) {
                continue;
            }

            $messages[] = array(
                'role'       => $role,
                'content'    => $blocks,
                'tool_calls' => $tool_calls,
                'reasoning'  => (string) ($message['reasoning_content'] ?? ''),
            );
        }

        return array(
            'system'               => implode("\n\n", $system),
            'messages'             => $messages,
            'tools'                => self::normalize_tools('openai', $body['tools'] ?? array()),
            'tool_choice'          => self::normalize_tool_choice('openai', $body['tool_choice'] ?? null),
            'parallel_tool_calls'  => isset($body['parallel_tool_calls']) ? (bool) $body['parallel_tool_calls'] : null,
        );
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function normalize_anthropic(array $body) {
        $system   = self::text_of($body['system'] ?? '');
        $messages = array();

        foreach ((array) ($body['messages'] ?? array()) as $message) {
            if (!is_array($message)) {
                continue;
            }

            $role    = (string) ($message['role'] ?? 'user') === 'assistant' ? 'assistant' : 'user';
            $content = $message['content'] ?? '';
            $blocks  = array();
            $calls   = array();
            $think   = array();

            if (is_string($content)) {
                $blocks = self::text_blocks($content);
            } elseif (is_array($content)) {
                foreach ($content as $part) {
                    if (is_string($part)) {
                        if ($part !== '') {
                            $blocks[] = array('type' => 'text', 'text' => $part);
                        }
                        continue;
                    }
                    if (!is_array($part)) {
                        continue;
                    }

                    $type = strtolower((string) ($part['type'] ?? ''));

                    if ($type === 'text') {
                        $text = isset($part['text']) ? (string) $part['text'] : '';
                        if ($text !== '') {
                            $blocks[] = array('type' => 'text', 'text' => $text);
                        }
                        continue;
                    }

                    if ($type === 'image') {
                        $image = self::image_from_anthropic($part);
                        if ($image !== null) {
                            $blocks[] = $image;
                        }
                        continue;
                    }

                    if ($type === 'tool_use') {
                        $name = (string) ($part['name'] ?? '');
                        if ($name === '') {
                            continue;
                        }
                        $input = isset($part['input']) && is_array($part['input']) ? $part['input'] : array();
                        $calls[] = array(
                            'id'        => (string) ($part['id'] ?? ''),
                            'name'      => $name,
                            'arguments' => $input === array() ? '{}' : self::json($input),
                            'input'     => $input,
                        );
                        continue;
                    }

                    if ($type === 'tool_result') {
                        $blocks[] = array(
                            'type'         => 'tool_result',
                            'tool_call_id' => (string) ($part['tool_use_id'] ?? ''),
                            'content'      => self::text_of($part['content'] ?? ''),
                            'is_error'     => !empty($part['is_error']),
                        );
                        continue;
                    }

                    if ($type === 'thinking' || $type === 'redacted_thinking') {
                        $blocks[] = $part;
                        if ($type === 'thinking' && isset($part['thinking'])) {
                            $think[] = (string) $part['thinking'];
                        }
                    }
                }
            }

            if ($role === 'user' && $blocks === array()) {
                continue;
            }
            if ($role === 'assistant' && $blocks === array() && $calls === array()) {
                continue;
            }

            $messages[] = array(
                'role'       => $role,
                'content'    => $blocks,
                'tool_calls' => $calls,
                'reasoning'  => implode("\n", $think),
            );
        }

        return array(
            'system'              => $system,
            'messages'            => $messages,
            'tools'               => self::normalize_tools('anthropic', $body['tools'] ?? array()),
            'tool_choice'         => self::normalize_tool_choice('anthropic', $body['tool_choice'] ?? null),
            'parallel_tool_calls' => null,
        );
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function normalize_responses(array $body) {
        $system   = self::text_of($body['instructions'] ?? '');
        $messages = array();
        $input    = $body['input'] ?? array();

        if (is_string($input)) {
            $input = array(array('type' => 'message', 'role' => 'user', 'content' => $input));
        }

        foreach ((array) $input as $item) {
            if (is_string($item)) {
                $messages[] = array(
                    'role'       => 'user',
                    'content'    => self::text_blocks($item),
                    'tool_calls' => array(),
                    'reasoning'  => '',
                );
                continue;
            }
            if (!is_array($item)) {
                continue;
            }

            $type = strtolower((string) ($item['type'] ?? 'message'));

            if ($type === 'function_call') {
                $name = (string) ($item['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $args = isset($item['arguments']) ? $item['arguments'] : '';
                $messages[] = array(
                    'role'       => 'assistant',
                    'content'    => array(),
                    'tool_calls' => array(array(
                        'id'        => (string) ($item['call_id'] ?? ($item['id'] ?? '')),
                        'name'      => $name,
                        'arguments' => $args,
                        'input'     => self::arguments_array($args),
                    )),
                    'reasoning'  => '',
                );
                continue;
            }

            if ($type === 'function_call_output') {
                $messages[] = array(
                    'role'         => 'tool',
                    'content'      => self::text_blocks(self::text_of($item['output'] ?? '')),
                    'tool_calls'   => array(),
                    'tool_call_id' => (string) ($item['call_id'] ?? ''),
                    'name'         => '',
                    'reasoning'    => '',
                );
                continue;
            }

            if ($type === 'reasoning' || $type === 'item_reference') {
                continue;
            }

            $role = strtolower((string) ($item['role'] ?? 'user'));
            if ($role === 'system' || $role === 'developer') {
                $text = self::text_of($item['content'] ?? '');
                if ($text !== '') {
                    $system .= ($system !== '' ? "\n\n" : '') . $text;
                }
                continue;
            }

            $blocks = self::normalize_openai_content($item['content'] ?? '');
            if ($role !== 'assistant') {
                $role = 'user';
            }
            if ($blocks === array()) {
                continue;
            }

            $messages[] = array(
                'role'       => $role,
                'content'    => $blocks,
                'tool_calls' => array(),
                'reasoning'  => '',
            );
        }

        return array(
            'system'              => $system,
            'messages'            => $messages,
            'tools'               => self::normalize_tools('responses', $body['tools'] ?? array()),
            'tool_choice'         => self::normalize_tool_choice('responses', $body['tool_choice'] ?? null),
            'parallel_tool_calls' => isset($body['parallel_tool_calls']) ? (bool) $body['parallel_tool_calls'] : null,
        );
    }

    /**
     * @param mixed $content
     * @return list<array<string, mixed>>
     */
    private static function normalize_openai_content($content) {
        if (is_string($content)) {
            return self::text_blocks($content);
        }
        if (!is_array($content)) {
            return array();
        }

        $blocks = array();
        foreach ($content as $part) {
            if (is_string($part)) {
                if ($part !== '') {
                    $blocks[] = array('type' => 'text', 'text' => $part);
                }
                continue;
            }
            if (!is_array($part)) {
                continue;
            }

            $type = strtolower((string) ($part['type'] ?? ''));

            if (in_array($type, array('text', 'input_text', 'output_text'), true)) {
                $text = isset($part['text']) ? (string) $part['text'] : '';
                if ($text !== '') {
                    $blocks[] = array('type' => 'text', 'text' => $text);
                }
                continue;
            }

            if ($type === 'image_url' || $type === 'input_image' || $type === 'image') {
                $url = '';
                if ($type === 'image_url') {
                    $url = is_array($part['image_url'] ?? null)
                        ? (string) ($part['image_url']['url'] ?? '')
                        : (string) ($part['image_url'] ?? '');
                } elseif ($type === 'input_image') {
                    $url = is_array($part['image_url'] ?? null)
                        ? (string) ($part['image_url']['url'] ?? '')
                        : (string) ($part['image_url'] ?? '');
                    if ($url === '') {
                        $url = (string) ($part['url'] ?? '');
                    }
                } else {
                    $image = self::image_from_anthropic($part);
                    if ($image !== null) {
                        $blocks[] = $image;
                    }
                    continue;
                }

                $image = self::image_from_url($url);
                if ($image !== null) {
                    $blocks[] = $image;
                }
            }
        }

        return $blocks;
    }

    /**
     * @param array<string, mixed> $part
     * @return array<string, mixed>|null
     */
    private static function image_from_anthropic(array $part) {
        $source = isset($part['source']) && is_array($part['source']) ? $part['source'] : array();
        $type   = (string) ($source['type'] ?? '');

        if ($type === 'base64' && !empty($source['data'])) {
            return array(
                'type'       => 'image',
                'media_type' => (string) ($source['media_type'] ?? 'image/png'),
                'data'       => (string) $source['data'],
                'url'        => '',
            );
        }

        if ($type === 'url' && !empty($source['url'])) {
            return self::image_from_url((string) $source['url']);
        }

        return null;
    }

    /**
     * @param string $url
     * @return array<string, mixed>|null
     */
    private static function image_from_url($url) {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }

        if (preg_match('#^data:([^;,]+);base64,(.+)$#s', $url, $m)) {
            return array(
                'type'       => 'image',
                'media_type' => (string) $m[1],
                'data'       => (string) $m[2],
                'url'        => '',
            );
        }

        return array(
            'type'       => 'image',
            'media_type' => '',
            'data'       => '',
            'url'        => $url,
        );
    }

    /**
     * @param string $inbound
     * @param mixed  $tools
     * @return list<array<string, mixed>>
     */
    private static function normalize_tools($inbound, $tools) {
        $out = array();
        foreach ((array) $tools as $tool) {
            if (!is_array($tool)) {
                continue;
            }

            if (($tool['type'] ?? '') === 'function' && isset($tool['function']) && is_array($tool['function'])) {
                $definition = $tool['function'];
            } else {
                $definition = $tool;
            }

            $name = (string) ($definition['name'] ?? '');
            if ($name === '') {
                continue;
            }

            $parameters = isset($definition['parameters'])
                ? $definition['parameters']
                : (isset($definition['input_schema']) ? $definition['input_schema'] : array());

            if (!is_array($parameters) || $parameters === array()) {
                $parameters = array('type' => 'object', 'properties' => (object) array());
            }

            $out[] = array(
                'name'        => $name,
                'description' => (string) ($definition['description'] ?? ''),
                'parameters'  => $parameters,
                'strict'      => !empty($definition['strict']),
            );
        }

        return $out;
    }

    /**
     * @param string $inbound
     * @param mixed  $choice
     * @return array<string, string>|null
     */
    private static function normalize_tool_choice($inbound, $choice) {
        if ($choice === null || $choice === '') {
            return null;
        }

        if (is_string($choice)) {
            $mode = strtolower($choice);
            if ($mode === 'auto' || $mode === 'none') {
                return array('mode' => $mode, 'name' => '');
            }
            if ($mode === 'required' || $mode === 'any') {
                return array('mode' => 'required', 'name' => '');
            }
            return null;
        }

        if (!is_array($choice)) {
            return null;
        }

        $type = strtolower((string) ($choice['type'] ?? ''));
        $name = (string) ($choice['name'] ?? '');

        if (isset($choice['function']) && is_array($choice['function'])) {
            $name = (string) ($choice['function']['name'] ?? $name);
        }

        if ($type === 'tool' || $type === 'function') {
            return array('mode' => 'required', 'name' => $name);
        }
        if ($type === 'any') {
            return array('mode' => 'required', 'name' => '');
        }
        if ($type === 'none') {
            return array('mode' => 'none', 'name' => '');
        }
        if ($type === 'auto') {
            return array('mode' => 'auto', 'name' => '');
        }

        return null;
    }

    /**
     * 入站请求参数白名单。只搬运网关确实理解、且上游协议支持的字段。
     *
     * @param string               $inbound
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function extract_params($inbound, array $body) {
        $params = array(
            'stream' => !empty($body['stream']),
        );

        if (isset($body['temperature'])) {
            $params['temperature'] = (float) $body['temperature'];
        }
        if (isset($body['top_p'])) {
            $params['top_p'] = (float) $body['top_p'];
        }

        if ($inbound === 'anthropic') {
            $params['max_tokens']       = isset($body['max_tokens']) ? (int) $body['max_tokens'] : null;
            $params['max_tokens_field'] = 'max_tokens';
            $params['stop']             = isset($body['stop_sequences']) ? $body['stop_sequences'] : null;
            if (isset($body['top_k'])) {
                $params['top_k'] = (int) $body['top_k'];
            }
            if (isset($body['thinking']) && is_array($body['thinking'])) {
                $params['thinking'] = $body['thinking'];
            }
            if (isset($body['metadata']) && is_array($body['metadata'])) {
                $params['metadata'] = $body['metadata'];
            }
        } elseif ($inbound === 'responses') {
            $params['max_tokens'] = isset($body['max_output_tokens'])
                ? (int) $body['max_output_tokens']
                : (isset($body['max_tokens']) ? (int) $body['max_tokens'] : null);
            $params['max_tokens_field'] = 'max_completion_tokens';

            if (isset($body['text']) && is_array($body['text']) && isset($body['text']['format'])) {
                $format = $body['text']['format'];
                if (is_array($format)) {
                    $type = (string) ($format['type'] ?? '');
                    if ($type === 'json_object') {
                        $params['response_format'] = array('type' => 'json_object');
                    } elseif ($type === 'json_schema') {
                        $params['response_format'] = array(
                            'type'        => 'json_schema',
                            'json_schema' => array(
                                'name'   => (string) ($format['name'] ?? 'response'),
                                'schema' => isset($format['schema']) && is_array($format['schema']) ? $format['schema'] : array(),
                                'strict' => !empty($format['strict']),
                            ),
                        );
                    }
                }
            }

            if (isset($body['reasoning']) && is_array($body['reasoning']) && isset($body['reasoning']['effort'])) {
                $params['reasoning_effort'] = (string) $body['reasoning']['effort'];
            }
        } else {
            $max_field = !isset($body['max_tokens']) && isset($body['max_completion_tokens'])
                ? 'max_completion_tokens'
                : 'max_tokens';
            $params['max_tokens']       = isset($body['max_tokens'])
                ? (int) $body['max_tokens']
                : (isset($body['max_completion_tokens']) ? (int) $body['max_completion_tokens'] : null);
            $params['max_tokens_field'] = $max_field;
            $params['stop']             = isset($body['stop']) ? $body['stop'] : null;

            foreach (array('presence_penalty', 'frequency_penalty', 'seed', 'user', 'logit_bias', 'reasoning_effort', 'service_tier') as $field) {
                if (isset($body[$field])) {
                    $params[$field] = $body[$field];
                }
            }
            if (isset($body['response_format']) && is_array($body['response_format'])) {
                $params['response_format'] = $body['response_format'];
            }
        }

        if (isset($body['parallel_tool_calls'])) {
            $params['parallel_tool_calls'] = (bool) $body['parallel_tool_calls'];
        }

        return array_filter($params, static function ($value) {
            return $value !== null;
        });
    }

    /**
     * 构造上游请求。
     *
     * @param array<string, mixed> $provider
     * @param string               $model
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $params
     * @return array{url:string,headers:array<string,string>,body:array<string,mixed>,protocol:string}
     */
    public static function build_request(array $provider, $model, array $normalized, array $params) {
        $protocol = (string) ($provider['protocol'] ?? 'openai');
        $base     = rtrim((string) ($provider['base_url'] ?? ''), '/');
        $headers  = WanYesea_AI_Gateway_Protocols::auth_headers($provider);

        if (!empty($params['stream'])) {
            $headers['Accept'] = 'text/event-stream';
        }

        if ($protocol === 'anthropic') {
            return self::build_anthropic($base, $headers, $model, $normalized, $params);
        }
        if ($protocol === 'google') {
            return self::build_google($base, $headers, $model, $normalized, $params);
        }

        return self::build_openai($base, $headers, $provider, $model, $normalized, $params);
    }

    /**
     * @param string               $base
     * @param array<string,string> $headers
     * @param array<string, mixed> $provider
     * @param string               $model
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $params
     * @return array{url:string,headers:array<string,string>,body:array<string,mixed>,protocol:string}
     */
    private static function build_openai($base, array $headers, array $provider, $model, array $normalized, array $params) {
        $messages = array();
        $system   = (string) ($normalized['system'] ?? '');

        if ($system !== '') {
            $messages[] = array('role' => 'system', 'content' => $system);
        }

        foreach ((array) ($normalized['messages'] ?? array()) as $message) {
            if (!is_array($message)) {
                continue;
            }

            $role  = (string) ($message['role'] ?? 'user');
            $calls = isset($message['tool_calls']) && is_array($message['tool_calls'])
                ? $message['tool_calls']
                : array();

            if ($role === 'tool') {
                $messages[] = array(
                    'role'         => 'tool',
                    'tool_call_id' => (string) ($message['tool_call_id'] ?? ''),
                    'content'      => self::text_of_blocks($message['content'] ?? array()),
                );
                continue;
            }

            if ($role === 'assistant') {
                $content = self::openai_content($message['content'] ?? array());
                $entry   = array('role' => 'assistant');

                if ($calls !== array()) {
                    $entry['content']       = $content !== '' ? $content : null;
                    $entry['tool_calls']    = array();
                    foreach ($calls as $call) {
                        $entry['tool_calls'][] = array(
                            'id'       => (string) ($call['id'] ?? '') !== ''
                                ? (string) $call['id']
                                : self::new_id('call_'),
                            'type'     => 'function',
                            'function' => array(
                                'name'      => (string) ($call['name'] ?? ''),
                                'arguments' => self::arguments_json($call),
                            ),
                        );
                    }
                } else {
                    $entry['content'] = $content;
                }

                $messages[] = $entry;
                continue;
            }

            $blocks       = isset($message['content']) && is_array($message['content']) ? $message['content'] : array();
            $tool_results = array();
            $plain        = array();

            foreach ($blocks as $block) {
                if (!is_array($block)) {
                    continue;
                }
                if (($block['type'] ?? '') === 'tool_result') {
                    $tool_results[] = $block;
                } else {
                    $plain[] = $block;
                }
            }

            foreach ($tool_results as $block) {
                $messages[] = array(
                    'role'         => 'tool',
                    'tool_call_id' => (string) ($block['tool_call_id'] ?? ''),
                    'content'      => (string) ($block['content'] ?? ''),
                );
            }

            $content = self::openai_content($plain);
            if ($content !== '') {
                $messages[] = array('role' => 'user', 'content' => $content);
            }
        }

        $body = array(
            'model'    => $model,
            'messages' => $messages,
        );

        if (isset($params['temperature'])) {
            $body['temperature'] = max(0, min(2, (float) $params['temperature']));
        }
        if (isset($params['top_p'])) {
            $body['top_p'] = max(0, min(1, (float) $params['top_p']));
        }
        if (isset($params['max_tokens'])) {
            $field        = self::openai_max_tokens_field($provider, $model, $params);
            $body[$field] = max(1, (int) $params['max_tokens']);
        }
        if (!empty($params['stop'])) {
            $body['stop'] = $params['stop'];
        }
        if (isset($params['presence_penalty'])) {
            $body['presence_penalty'] = (float) $params['presence_penalty'];
        }
        if (isset($params['frequency_penalty'])) {
            $body['frequency_penalty'] = (float) $params['frequency_penalty'];
        }
        if (isset($params['seed'])) {
            $body['seed'] = (int) $params['seed'];
        }
        if (isset($params['user'])) {
            $body['user'] = (string) $params['user'];
        }
        if (isset($params['logit_bias']) && is_array($params['logit_bias'])) {
            $body['logit_bias'] = $params['logit_bias'];
        }
        if (isset($params['response_format'])) {
            $body['response_format'] = $params['response_format'];
        }
        if (isset($params['reasoning_effort'])) {
            $body['reasoning_effort'] = (string) $params['reasoning_effort'];
        }
        if (isset($params['service_tier'])) {
            $body['service_tier'] = (string) $params['service_tier'];
        }

        $tools = isset($normalized['tools']) && is_array($normalized['tools']) ? $normalized['tools'] : array();
        if ($tools !== array()) {
            $body['tools'] = array();
            foreach ($tools as $tool) {
                $definition = array(
                    'name'       => (string) ($tool['name'] ?? ''),
                    'parameters' => isset($tool['parameters']) && is_array($tool['parameters'])
                        ? $tool['parameters']
                        : array('type' => 'object', 'properties' => (object) array()),
                );
                if (($tool['description'] ?? '') !== '') {
                    $definition['description'] = (string) $tool['description'];
                }
                if (!empty($tool['strict'])) {
                    $definition['strict'] = true;
                }
                $body['tools'][] = array('type' => 'function', 'function' => $definition);
            }
        }

        if (isset($normalized['tool_choice']) && is_array($normalized['tool_choice'])) {
            $body['tool_choice'] = self::encode_tool_choice('openai', $normalized['tool_choice']);
        }
        if (isset($params['parallel_tool_calls'])) {
            $body['parallel_tool_calls'] = (bool) $params['parallel_tool_calls'];
        }

        if (!empty($params['stream'])) {
            $body['stream'] = true;

            // 原生 OpenAI 与中转站（One API / New API）都支持 stream_options；
            // 不请求它，流式响应就没有 usage，配额与用量统计会一直是 0。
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
            'protocol' => 'openai',
        );
    }

    /**
     * @param string               $base
     * @param array<string,string> $headers
     * @param string               $model
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $params
     * @return array{url:string,headers:array<string,string>,body:array<string,mixed>,protocol:string}
     */
    private static function build_anthropic($base, array $headers, $model, array $normalized, array $params) {
        if (!empty($params['anthropic_beta'])) {
            $headers['anthropic-beta'] = (string) $params['anthropic_beta'];
        }

        $messages = array();

        $append = static function ($role, array $blocks) use (&$messages) {
            if ($blocks === array()) {
                return;
            }
            $last = count($messages) - 1;
            if ($last >= 0 && $messages[$last]['role'] === $role) {
                $messages[$last]['content'] = array_merge($messages[$last]['content'], $blocks);
                return;
            }
            $messages[] = array('role' => $role, 'content' => $blocks);
        };

        foreach ((array) ($normalized['messages'] ?? array()) as $message) {
            if (!is_array($message)) {
                continue;
            }

            $role  = (string) ($message['role'] ?? 'user');
            $calls = isset($message['tool_calls']) && is_array($message['tool_calls'])
                ? $message['tool_calls']
                : array();

            if ($role === 'assistant') {
                $blocks = array();
                foreach ((array) ($message['content'] ?? array()) as $block) {
                    if (!is_array($block)) {
                        continue;
                    }
                    $type = (string) ($block['type'] ?? '');
                    if ($type === 'text' && isset($block['text']) && (string) $block['text'] !== '') {
                        $blocks[] = array('type' => 'text', 'text' => (string) $block['text']);
                    } elseif ($type === 'thinking' || $type === 'redacted_thinking') {
                        $blocks[] = $block;
                    }
                }
                foreach ($calls as $call) {
                    $input = self::call_input($call);
                    if ($input === array()) {
                        $input = (object) array();
                    }
                    $blocks[] = array(
                        'type'  => 'tool_use',
                        'id'    => (string) ($call['id'] ?? '') !== ''
                            ? (string) $call['id']
                            : self::new_id('toolu_'),
                        'name'  => (string) ($call['name'] ?? ''),
                        'input' => $input,
                    );
                }
                $append('assistant', $blocks);
                continue;
            }

            if ($role === 'tool') {
                $append('user', array(array(
                    'type'        => 'tool_result',
                    'tool_use_id' => (string) ($message['tool_call_id'] ?? ''),
                    'content'     => self::text_of_blocks($message['content'] ?? array()),
                )));
                continue;
            }

            $blocks = array();
            foreach ((array) ($message['content'] ?? array()) as $block) {
                if (!is_array($block)) {
                    continue;
                }
                $type = (string) ($block['type'] ?? '');
                if ($type === 'text' && isset($block['text']) && (string) $block['text'] !== '') {
                    $blocks[] = array('type' => 'text', 'text' => (string) $block['text']);
                } elseif ($type === 'image') {
                    $image = self::anthropic_image($block);
                    if ($image !== null) {
                        $blocks[] = $image;
                    }
                } elseif ($type === 'tool_result') {
                    $entry = array(
                        'type'        => 'tool_result',
                        'tool_use_id' => (string) ($block['tool_call_id'] ?? ''),
                        'content'     => (string) ($block['content'] ?? ''),
                    );
                    if (!empty($block['is_error'])) {
                        $entry['is_error'] = true;
                    }
                    $blocks[] = $entry;
                }
            }
            $append('user', $blocks);
        }

        $body = array(
            'model'      => $model,
            'max_tokens' => max(1, (int) ($params['max_tokens'] ?? 4096)),
            'messages'   => $messages,
        );

        $system = (string) ($normalized['system'] ?? '');
        if ($system !== '') {
            $body['system'] = $system;
        }
        if (isset($params['temperature'])) {
            $body['temperature'] = max(0, min(1, (float) $params['temperature']));
        }
        if (isset($params['top_p'])) {
            $body['top_p'] = max(0, min(1, (float) $params['top_p']));
        }
        if (isset($params['top_k'])) {
            $body['top_k'] = max(1, (int) $params['top_k']);
        }
        if (!empty($params['stop'])) {
            $body['stop_sequences'] = array_values((array) $params['stop']);
        }
        if (isset($params['metadata']) && is_array($params['metadata'])) {
            $body['metadata'] = $params['metadata'];
        }
        if (isset($params['thinking']) && is_array($params['thinking'])) {
            $body['thinking'] = $params['thinking'];
        }

        $tools = isset($normalized['tools']) && is_array($normalized['tools']) ? $normalized['tools'] : array();
        if ($tools !== array()) {
            $body['tools'] = array();
            foreach ($tools as $tool) {
                $body['tools'][] = array(
                    'name'         => (string) ($tool['name'] ?? ''),
                    'description'  => (string) ($tool['description'] ?? ''),
                    'input_schema' => isset($tool['parameters']) && is_array($tool['parameters'])
                        ? $tool['parameters']
                        : array('type' => 'object', 'properties' => (object) array()),
                );
            }
        }

        if (isset($normalized['tool_choice']) && is_array($normalized['tool_choice'])) {
            $body['tool_choice'] = self::encode_tool_choice('anthropic', $normalized['tool_choice']);
        }

        if (!empty($params['stream'])) {
            $body['stream'] = true;
        }

        return array(
            'url'      => $base . '/messages',
            'headers'  => $headers,
            'body'     => $body,
            'protocol' => 'anthropic',
        );
    }

    /**
     * @param string               $base
     * @param array<string,string> $headers
     * @param string               $model
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $params
     * @return array{url:string,headers:array<string,string>,body:array<string,mixed>,protocol:string}
     */
    private static function build_google($base, array $headers, $model, array $normalized, array $params) {
        $contents    = array();
        $name_by_id  = array();

        $append = static function ($role, array $parts) use (&$contents) {
            if ($parts === array()) {
                return;
            }
            $last = count($contents) - 1;
            if ($last >= 0 && $contents[$last]['role'] === $role) {
                $contents[$last]['parts'] = array_merge($contents[$last]['parts'], $parts);
                return;
            }
            $contents[] = array('role' => $role, 'parts' => $parts);
        };

        foreach ((array) ($normalized['messages'] ?? array()) as $message) {
            if (!is_array($message)) {
                continue;
            }

            $role  = (string) ($message['role'] ?? 'user');
            $calls = isset($message['tool_calls']) && is_array($message['tool_calls'])
                ? $message['tool_calls']
                : array();

            if ($role === 'assistant') {
                $parts = array();
                foreach ((array) ($message['content'] ?? array()) as $block) {
                    if (!is_array($block) || (string) ($block['type'] ?? '') !== 'text') {
                        continue;
                    }
                    if ((string) ($block['text'] ?? '') !== '') {
                        $parts[] = array('text' => (string) $block['text']);
                    }
                }
                foreach ($calls as $call) {
                    $call_id = (string) ($call['id'] ?? '');
                    $name    = (string) ($call['name'] ?? '');
                    if ($call_id !== '') {
                        $name_by_id[$call_id] = $name;
                    }
                    $parts[] = array('functionCall' => array(
                        'name' => $name,
                        'args' => self::call_input($call),
                    ));
                }
                $append('model', $parts);
                continue;
            }

            if ($role === 'tool') {
                $call_id = (string) ($message['tool_call_id'] ?? '');
                $name    = (string) ($message['name'] ?? '');
                if ($name === '' && isset($name_by_id[$call_id])) {
                    $name = $name_by_id[$call_id];
                }
                $append('user', array(array('functionResponse' => array(
                    'name'     => $name !== '' ? $name : $call_id,
                    'response' => array('result' => self::text_of_blocks($message['content'] ?? array())),
                ))));
                continue;
            }

            $parts = array();
            foreach ((array) ($message['content'] ?? array()) as $block) {
                if (!is_array($block)) {
                    continue;
                }
                $type = (string) ($block['type'] ?? '');

                if ($type === 'text' && (string) ($block['text'] ?? '') !== '') {
                    $parts[] = array('text' => (string) $block['text']);
                    continue;
                }

                if ($type === 'image') {
                    if (!empty($block['data'])) {
                        $parts[] = array('inlineData' => array(
                            'mimeType' => (string) ($block['media_type'] ?? 'image/png'),
                            'data'     => (string) $block['data'],
                        ));
                    } elseif (!empty($block['url'])) {
                        $parts[] = array('fileData' => array(
                            'mimeType' => (string) ($block['media_type'] ?? 'image/jpeg'),
                            'fileUri'  => (string) $block['url'],
                        ));
                    }
                    continue;
                }

                if ($type === 'tool_result') {
                    $call_id = (string) ($block['tool_call_id'] ?? '');
                    $name    = isset($name_by_id[$call_id]) ? $name_by_id[$call_id] : $call_id;
                    $parts[] = array('functionResponse' => array(
                        'name'     => $name !== '' ? $name : $call_id,
                        'response' => array('result' => (string) ($block['content'] ?? '')),
                    ));
                }
            }
            $append('user', $parts);
        }

        $body = array('contents' => $contents);

        $system = (string) ($normalized['system'] ?? '');
        if ($system !== '') {
            $body['systemInstruction'] = array('parts' => array(array('text' => $system)));
        }

        $tools = isset($normalized['tools']) && is_array($normalized['tools']) ? $normalized['tools'] : array();
        if ($tools !== array()) {
            $declarations = array();
            foreach ($tools as $tool) {
                $declarations[] = array(
                    'name'        => (string) ($tool['name'] ?? ''),
                    'description' => (string) ($tool['description'] ?? ''),
                    'parameters'  => isset($tool['parameters']) && is_array($tool['parameters'])
                        ? $tool['parameters']
                        : array('type' => 'object', 'properties' => (object) array()),
                );
            }
            $body['tools'] = array(array('functionDeclarations' => $declarations));
        }

        if (isset($normalized['tool_choice']) && is_array($normalized['tool_choice'])) {
            $choice = $normalized['tool_choice'];
            $config = array('mode' => 'AUTO');
            if (($choice['mode'] ?? '') === 'none') {
                $config['mode'] = 'NONE';
            } elseif (($choice['mode'] ?? '') === 'required') {
                $config['mode'] = 'ANY';
                if (($choice['name'] ?? '') !== '') {
                    $config['allowedFunctionNames'] = array((string) $choice['name']);
                }
            }
            $body['toolConfig'] = array('functionCallingConfig' => $config);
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
            'protocol' => 'google',
        );
    }

    /**
     * @param array<string, mixed> $provider
     * @param string               $model
     * @param array<string, mixed> $params
     * @return string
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
     * 解析非流式上游响应。
     *
     * @param string $protocol
     * @param string $raw
     * @return array<string, mixed>
     */
    public static function parse_non_stream($protocol, $raw) {
        $out = array(
            'text'       => '',
            'reasoning'  => '',
            'tool_calls' => array(),
            'usage'      => array('prompt' => 0, 'completion' => 0),
            'finish'     => 'stop',
            'error'      => '',
        );

        $data = json_decode((string) $raw, true);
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
                if (!is_array($block)) {
                    continue;
                }
                $type = (string) ($block['type'] ?? '');
                if ($type === 'text') {
                    $out['text'] .= (string) ($block['text'] ?? '');
                } elseif ($type === 'thinking') {
                    $out['reasoning'] .= (string) ($block['thinking'] ?? '');
                } elseif ($type === 'tool_use') {
                    $input = isset($block['input']) && is_array($block['input']) ? $block['input'] : array();
                    $out['tool_calls'][] = array(
                        'id'        => (string) ($block['id'] ?? '') !== ''
                            ? (string) $block['id']
                            : self::new_id('toolu_'),
                        'name'      => (string) ($block['name'] ?? ''),
                        'arguments' => $input === array() ? '{}' : self::json($input),
                        'input'     => $input,
                    );
                }
            }
            $out['usage']['prompt']     = (int) ($data['usage']['input_tokens'] ?? 0);
            $out['usage']['completion'] = (int) ($data['usage']['output_tokens'] ?? 0);
            $out['finish']              = self::map_finish('anthropic', (string) ($data['stop_reason'] ?? 'end_turn'));
            if ($out['tool_calls'] !== array() && $out['finish'] === 'stop') {
                $out['finish'] = 'tool_calls';
            }
            return $out;
        }

        if ($protocol === 'google') {
            $candidate = isset($data['candidates'][0]) && is_array($data['candidates'][0])
                ? $data['candidates'][0]
                : array();

            foreach ((array) ($candidate['content']['parts'] ?? array()) as $part) {
                if (!is_array($part)) {
                    continue;
                }
                if (isset($part['text'])) {
                    $out['text'] .= (string) $part['text'];
                }
                if (isset($part['functionCall']) && is_array($part['functionCall'])) {
                    $args = isset($part['functionCall']['args']) && is_array($part['functionCall']['args'])
                        ? $part['functionCall']['args']
                        : array();
                    $out['tool_calls'][] = array(
                        'id'        => self::new_id('call_'),
                        'name'      => (string) ($part['functionCall']['name'] ?? ''),
                        'arguments' => self::json($args),
                        'input'     => $args,
                    );
                }
            }

            $out['usage']['prompt']     = (int) ($data['usageMetadata']['promptTokenCount'] ?? 0);
            $out['usage']['completion'] = (int) ($data['usageMetadata']['candidatesTokenCount'] ?? 0);
            $out['finish']              = self::map_finish('google', (string) ($candidate['finishReason'] ?? 'STOP'));
            if ($out['tool_calls'] !== array() && $out['finish'] === 'stop') {
                $out['finish'] = 'tool_calls';
            }
            return $out;
        }

        $choice = isset($data['choices'][0]) && is_array($data['choices'][0]) ? $data['choices'][0] : array();
        $message = isset($choice['message']) && is_array($choice['message']) ? $choice['message'] : array();

        $out['text']      = self::text_of($message['content'] ?? '');
        $out['reasoning'] = (string) ($message['reasoning_content'] ?? '');

        foreach ((array) ($message['tool_calls'] ?? array()) as $call) {
            if (!is_array($call)) {
                continue;
            }
            $function = isset($call['function']) && is_array($call['function']) ? $call['function'] : array();
            $args     = isset($function['arguments']) ? $function['arguments'] : '';
            $out['tool_calls'][] = array(
                'id'        => (string) ($call['id'] ?? '') !== ''
                    ? (string) $call['id']
                    : self::new_id('call_'),
                'name'      => (string) ($function['name'] ?? ''),
                'arguments' => is_string($args) ? $args : self::json($args),
                'input'     => self::arguments_array($args),
            );
        }

        $out['usage']['prompt']     = (int) ($data['usage']['prompt_tokens'] ?? 0);
        $out['usage']['completion'] = (int) ($data['usage']['completion_tokens'] ?? 0);
        $out['finish']              = self::map_finish('openai', (string) ($choice['finish_reason'] ?? 'stop'));
        if ($out['tool_calls'] !== array() && $out['finish'] === 'stop') {
            $out['finish'] = 'tool_calls';
        }

        return $out;
    }

    /**
     * 解析一行 SSE，返回 0..N 个归一化事件。
     *
     * 事件类型：
     * - delta       文本增量
     * - reasoning   推理增量
     * - tool_start  工具调用开始
     * - tool_args   工具参数 JSON 增量
     * - tool_stop   工具调用结束
     * - usage       token 用量
     * - finish      结束原因
     * - done        流结束
     * - error       上游错误
     *
     * @param string               $protocol
     * @param string               $line
     * @param array<string, mixed> $state
     * @return list<array<string, mixed>>
     */
    public static function parse_stream_events($protocol, $line, array &$state) {
        $line = trim((string) $line);
        if ($line === '') {
            return array();
        }

        if (!isset($state['tool_map']) || !is_array($state['tool_map'])) {
            $state['tool_map'] = array();
        }
        if (!isset($state['tool_open']) || !is_array($state['tool_open'])) {
            $state['tool_open'] = array();
        }
        if (!isset($state['tool_count'])) {
            $state['tool_count'] = 0;
        }
        if (!isset($state['text_out'])) {
            $state['text_out'] = '';
        }

        if ($protocol === 'anthropic') {
            if (strpos($line, 'event:') === 0) {
                $state['event'] = trim(substr($line, 6));
                return array();
            }
        }

        if (strpos($line, 'data:') !== 0) {
            return array();
        }

        $payload = trim(substr($line, 5));
        if ($payload === '') {
            return array();
        }
        if ($payload === '[DONE]') {
            return array_merge(self::close_all_tools($state), array(array('type' => 'done')));
        }

        $data = json_decode($payload, true);
        if (!is_array($data)) {
            return array();
        }

        if (isset($data['error'])) {
            return array(array(
                'type'    => 'error',
                'message' => is_array($data['error']) && isset($data['error']['message'])
                    ? (string) $data['error']['message']
                    : '上游流式响应出错',
            ));
        }

        if ($protocol === 'anthropic') {
            return self::parse_anthropic_event($data, $state);
        }

        if ($protocol === 'google') {
            return self::parse_google_event($data, $state);
        }

        return self::parse_openai_event($data, $state);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $state
     * @return list<array<string, mixed>>
     */
    private static function parse_openai_event(array $data, array &$state) {
        $events = array();

        if (isset($data['usage']) && is_array($data['usage'])) {
            $state['prompt_tokens']     = (int) ($data['usage']['prompt_tokens'] ?? 0);
            $state['completion_tokens'] = (int) ($data['usage']['completion_tokens'] ?? 0);
            $state['usage_seen']        = true;
            $state['usage_emitted']     = true;
            $events[] = array(
                'type'       => 'usage',
                'prompt'     => (int) $state['prompt_tokens'],
                'completion' => (int) $state['completion_tokens'],
            );
        }

        $choice = isset($data['choices'][0]) && is_array($data['choices'][0]) ? $data['choices'][0] : null;
        if (!is_array($choice)) {
            return $events;
        }

        $delta = isset($choice['delta']) && is_array($choice['delta']) ? $choice['delta'] : array();

        if (isset($delta['content']) && is_string($delta['content']) && $delta['content'] !== '') {
            $state['text_out'] .= $delta['content'];
            $events[] = array('type' => 'delta', 'text' => $delta['content']);
        }

        if (isset($delta['reasoning_content']) && is_string($delta['reasoning_content']) && $delta['reasoning_content'] !== '') {
            $events[] = array('type' => 'reasoning', 'text' => $delta['reasoning_content']);
        }

        foreach ((array) ($delta['tool_calls'] ?? array()) as $call) {
            if (!is_array($call)) {
                continue;
            }

            $upstream_index = isset($call['index']) ? (int) $call['index'] : 0;
            if (!isset($state['tool_map'][$upstream_index])) {
                $canonical = (int) $state['tool_count'];
                $state['tool_count']++;
                $state['tool_map'][$upstream_index] = $canonical;
                $state['tool_open'][$canonical]     = true;
                $state['had_tool']                  = true;

                $function = isset($call['function']) && is_array($call['function']) ? $call['function'] : array();
                $events[] = array(
                    'type'  => 'tool_start',
                    'index' => $canonical,
                    'id'    => (string) ($call['id'] ?? '') !== '' ? (string) $call['id'] : self::new_id('call_'),
                    'name'  => (string) ($function['name'] ?? ''),
                );
            }

            $canonical = (int) $state['tool_map'][$upstream_index];
            $function  = isset($call['function']) && is_array($call['function']) ? $call['function'] : array();
            if (isset($function['arguments']) && is_string($function['arguments']) && $function['arguments'] !== '') {
                $events[] = array(
                    'type'  => 'tool_args',
                    'index' => $canonical,
                    'delta' => $function['arguments'],
                );
            }
        }

        if (!empty($choice['finish_reason'])) {
            $reason = self::map_finish('openai', (string) $choice['finish_reason']);
            if (!empty($state['had_tool']) && ($reason === 'stop' || $reason === 'tool_calls')) {
                $reason = 'tool_calls';
            }
            $events = array_merge($events, self::close_all_tools($state));
            $state['pending_finish'] = $reason;
            $events[] = array('type' => 'finish', 'reason' => $reason);
        }

        return $events;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $state
     * @return list<array<string, mixed>>
     */
    private static function parse_anthropic_event(array $data, array &$state) {
        $events = array();
        $event  = (string) ($state['event'] ?? '');

        if ($event === 'message_start') {
            if (isset($data['message']['usage']['input_tokens'])) {
                $state['prompt_tokens'] = (int) $data['message']['usage']['input_tokens'];
                $state['usage_seen']    = true;
                $events[] = array(
                    'type'       => 'usage',
                    'prompt'     => (int) $state['prompt_tokens'],
                    'completion' => 0,
                );
            }
            return $events;
        }

        if ($event === 'content_block_start') {
            $index = isset($data['index']) ? (int) $data['index'] : 0;
            $block = isset($data['content_block']) && is_array($data['content_block'])
                ? $data['content_block']
                : array();

            if (($block['type'] ?? '') === 'tool_use') {
                $canonical = (int) $state['tool_count'];
                $state['tool_count']++;
                $state['tool_map'][$index] = $canonical;
                $state['tool_open'][$canonical] = true;
                $state['had_tool'] = true;

                $events[] = array(
                    'type'  => 'tool_start',
                    'index' => $canonical,
                    'id'    => (string) ($block['id'] ?? '') !== '' ? (string) $block['id'] : self::new_id('toolu_'),
                    'name'  => (string) ($block['name'] ?? ''),
                );

                if (isset($block['input']) && is_array($block['input']) && $block['input'] !== array()) {
                    $events[] = array(
                        'type'  => 'tool_args',
                        'index' => $canonical,
                        'delta' => self::json($block['input']),
                    );
                }
            }
            return $events;
        }

        if ($event === 'content_block_delta') {
            $index = isset($data['index']) ? (int) $data['index'] : 0;
            $delta = isset($data['delta']) && is_array($data['delta']) ? $data['delta'] : array();
            $type  = (string) ($delta['type'] ?? '');

            if ($type === 'text_delta' && isset($delta['text'])) {
                $state['text_out'] .= (string) $delta['text'];
                $events[] = array('type' => 'delta', 'text' => (string) $delta['text']);
            } elseif ($type === 'input_json_delta' && isset($delta['partial_json'])) {
                $canonical = isset($state['tool_map'][$index])
                    ? (int) $state['tool_map'][$index]
                    : 0;
                $events[] = array(
                    'type'  => 'tool_args',
                    'index' => $canonical,
                    'delta' => (string) $delta['partial_json'],
                );
            } elseif ($type === 'thinking_delta' && isset($delta['thinking'])) {
                $events[] = array('type' => 'reasoning', 'text' => (string) $delta['thinking']);
            }
            return $events;
        }

        if ($event === 'content_block_stop') {
            $index = isset($data['index']) ? (int) $data['index'] : 0;
            if (isset($state['tool_map'][$index])) {
                $canonical = (int) $state['tool_map'][$index];
                unset($state['tool_open'][$canonical]);
                $events[] = array('type' => 'tool_stop', 'index' => $canonical);
            }
            return $events;
        }

        if ($event === 'message_delta') {
            if (isset($data['usage']['output_tokens'])) {
                $state['completion_tokens'] = (int) $data['usage']['output_tokens'];
                $state['usage_seen']        = true;
            }
            if (isset($data['delta']['stop_reason'])) {
                $reason = self::map_finish('anthropic', (string) $data['delta']['stop_reason']);
                if (!empty($state['had_tool']) && ($reason === 'stop' || $reason === 'tool_calls')) {
                    $reason = 'tool_calls';
                }
                $events = array_merge($events, self::close_all_tools($state));
                $state['pending_finish'] = $reason;
                $events[] = array('type' => 'finish', 'reason' => $reason);
            }
            return $events;
        }

        if ($event === 'message_stop') {
            return array(array('type' => 'done'));
        }

        return $events;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $state
     * @return list<array<string, mixed>>
     */
    private static function parse_google_event(array $data, array &$state) {
        $events = array();

        if (isset($data['usageMetadata']) && is_array($data['usageMetadata'])) {
            $state['prompt_tokens']     = (int) ($data['usageMetadata']['promptTokenCount'] ?? $state['prompt_tokens']);
            $state['completion_tokens'] = (int) ($data['usageMetadata']['candidatesTokenCount'] ?? $state['completion_tokens']);
            $state['usage_seen']        = true;
        }

        $candidate = isset($data['candidates'][0]) && is_array($data['candidates'][0])
            ? $data['candidates'][0]
            : array();

        foreach ((array) ($candidate['content']['parts'] ?? array()) as $part) {
            if (!is_array($part)) {
                continue;
            }

            if (isset($part['text']) && (string) $part['text'] !== '') {
                $state['text_out'] .= (string) $part['text'];
                $events[] = array('type' => 'delta', 'text' => (string) $part['text']);
            }

            if (isset($part['functionCall']) && is_array($part['functionCall'])) {
                $canonical = (int) $state['tool_count'];
                $state['tool_count']++;
                $state['had_tool'] = true;
                $args = isset($part['functionCall']['args']) && is_array($part['functionCall']['args'])
                    ? $part['functionCall']['args']
                    : array();

                $events[] = array(
                    'type'  => 'tool_start',
                    'index' => $canonical,
                    'id'    => self::new_id('call_'),
                    'name'  => (string) ($part['functionCall']['name'] ?? ''),
                );
                $events[] = array(
                    'type'  => 'tool_args',
                    'index' => $canonical,
                    'delta' => self::json($args),
                );
                $events[] = array('type' => 'tool_stop', 'index' => $canonical);
            }
        }

        if (!empty($candidate['finishReason'])) {
            $reason = self::map_finish('google', (string) $candidate['finishReason']);
            if (!empty($state['had_tool']) && $reason === 'stop') {
                $reason = 'tool_calls';
            }
            $state['pending_finish'] = $reason;
            $events[] = array('type' => 'finish', 'reason' => $reason);
        }

        return $events;
    }

    /**
     * @param array<string, mixed> $state
     * @return list<array<string, mixed>>
     */
    private static function close_all_tools(array &$state) {
        $events = array();
        foreach (array_keys((array) ($state['tool_open'] ?? array())) as $index) {
            unset($state['tool_open'][$index]);
            $events[] = array('type' => 'tool_stop', 'index' => (int) $index);
        }

        return $events;
    }

    /**
     * @param string $protocol
     * @param string $reason
     * @return string
     */
    public static function map_finish($protocol, $reason) {
        $reason = strtolower((string) $reason);

        if ($protocol === 'anthropic') {
            if ($reason === 'max_tokens') {
                return 'length';
            }
            if ($reason === 'tool_use') {
                return 'tool_calls';
            }
            if ($reason === 'refusal') {
                return 'content_filter';
            }
            return in_array($reason, array('stop_sequence', 'end_turn', ''), true) ? 'stop' : $reason;
        }

        if ($protocol === 'google') {
            if ($reason === 'max_tokens') {
                return 'length';
            }
            if ($reason === 'safety' || $reason === 'recitation' || $reason === 'blocklist' || $reason === 'prohibited_content') {
                return 'content_filter';
            }
            return 'stop';
        }

        if ($reason === 'function_call') {
            return 'tool_calls';
        }

        return $reason !== '' ? $reason : 'stop';
    }

    /**
     * 编码非流式响应。
     *
     * @param string               $inbound
     * @param string               $model
     * @param array<string, mixed> $parsed
     * @param string               $provider_id
     * @return array<string, mixed>
     */
    public static function encode_non_stream($inbound, $model, array $parsed, $provider_id) {
        if ($inbound === 'responses') {
            return self::encode_responses_non_stream($model, $parsed);
        }

        $text    = (string) ($parsed['text'] ?? '');
        $tools   = isset($parsed['tool_calls']) && is_array($parsed['tool_calls']) ? $parsed['tool_calls'] : array();
        $prompt  = (int) ($parsed['usage']['prompt'] ?? 0);
        $completion = (int) ($parsed['usage']['completion'] ?? 0);
        $finish  = (string) ($parsed['finish'] ?? 'stop');

        if ($inbound === 'anthropic') {
            $content = array();
            if ($text !== '') {
                $content[] = array('type' => 'text', 'text' => $text);
            }
            foreach ($tools as $call) {
                $input = self::call_input($call);
                if ($input === array()) {
                    $input = (object) array();
                }
                $content[] = array(
                    'type'  => 'tool_use',
                    'id'    => (string) ($call['id'] ?? '') !== '' ? (string) $call['id'] : self::new_id('toolu_'),
                    'name'  => (string) ($call['name'] ?? ''),
                    'input' => $input,
                );
            }
            if ($content === array()) {
                $content[] = array('type' => 'text', 'text' => '');
            }

            return array(
                'id'            => self::new_id('msg_'),
                'type'          => 'message',
                'role'          => 'assistant',
                'model'         => $model,
                'content'       => $content,
                'stop_reason'   => $tools !== array() ? 'tool_use' : ($finish === 'length' ? 'max_tokens' : ($finish === 'content_filter' ? 'refusal' : 'end_turn')),
                'stop_sequence' => null,
                'usage'         => array('input_tokens' => $prompt, 'output_tokens' => $completion),
            );
        }

        $message = array('role' => 'assistant');
        if ($tools !== array()) {
            $message['content']    = $text !== '' ? $text : null;
            $message['tool_calls'] = array();
            foreach ($tools as $call) {
                $message['tool_calls'][] = array(
                    'id'       => (string) ($call['id'] ?? '') !== '' ? (string) $call['id'] : self::new_id('call_'),
                    'type'     => 'function',
                    'function' => array(
                        'name'      => (string) ($call['name'] ?? ''),
                        'arguments' => self::arguments_json($call),
                    ),
                );
            }
        } else {
            $message['content'] = $text;
        }

        return array(
            'id'      => self::new_id('chatcmpl-'),
            'object'  => 'chat.completion',
            'created' => time(),
            'model'   => $model,
            'choices' => array(array(
                'index'         => 0,
                'message'       => $message,
                'finish_reason' => $tools !== array() ? 'tool_calls' : $finish,
            )),
            'usage'   => array(
                'prompt_tokens'     => $prompt,
                'completion_tokens' => $completion,
                'total_tokens'      => $prompt + $completion,
            ),
        );
    }

    /**
     * 编码 OpenAI Responses 非流式响应。
     *
     * @param string               $model
     * @param array<string, mixed> $parsed
     * @return array<string, mixed>
     */
    public static function encode_responses_non_stream($model, array $parsed) {
        $text  = (string) ($parsed['text'] ?? '');
        $tools = isset($parsed['tool_calls']) && is_array($parsed['tool_calls']) ? $parsed['tool_calls'] : array();
        $output = array();

        if ($text !== '' || $tools === array()) {
            $output[] = array(
                'type'    => 'message',
                'id'      => self::new_id('msg_'),
                'status'  => 'completed',
                'role'    => 'assistant',
                'content' => array(array(
                    'type'        => 'output_text',
                    'text'        => $text,
                    'annotations' => array(),
                )),
            );
        }

        foreach ($tools as $call) {
            $output[] = array(
                'type'      => 'function_call',
                'id'        => self::new_id('fc_'),
                'call_id'   => (string) ($call['id'] ?? '') !== '' ? (string) $call['id'] : self::new_id('call_'),
                'name'      => (string) ($call['name'] ?? ''),
                'arguments' => self::arguments_json($call),
                'status'    => 'completed',
            );
        }

        $state = array(
            'resp_id'           => self::new_id('resp_'),
            'resp_created'      => time(),
            'resp_items'        => $output,
            'resp_text'         => $text,
            'prompt_tokens'     => (int) ($parsed['usage']['prompt'] ?? 0),
            'completion_tokens' => (int) ($parsed['usage']['completion'] ?? 0),
        );

        return self::responses_payload($state, $model, 'completed', true);
    }

    /**
     * 编码一个流式事件。
     *
     * @param string               $inbound
     * @param string               $model
     * @param array<string, mixed> $event
     * @param array<string, mixed> $state
     * @return string
     */
    public static function encode_event($inbound, $model, array $event, array &$state) {
        if ($inbound === 'responses') {
            return self::encode_responses_event($model, $event, $state);
        }
        if ($inbound === 'anthropic') {
            return self::encode_anthropic_event($model, $event, $state);
        }

        return self::encode_openai_event($model, $event, $state);
    }

    /**
     * @param string               $inbound
     * @param string               $model
     * @param array<string, mixed> $state
     * @return string
     */
    public static function stream_start($inbound, $model, array &$state) {
        if ($inbound === 'responses') {
            $state['resp_id']           = self::new_id('resp_');
            $state['resp_created']      = time();
            $state['resp_output_index'] = 0;
            $state['resp_items']        = array();
            $state['resp_text']         = '';
            $state['resp_text_index']   = null;
            $state['resp_tool_items']   = array();
            $state['resp_completed']    = false;
            $state['resp_started']      = true;

            $response = self::responses_payload($state, $model, 'in_progress', false);
            return self::sse('response.created', array('type' => 'response.created', 'response' => $response))
                . self::sse('response.in_progress', array('type' => 'response.in_progress', 'response' => $response));
        }

        if ($inbound === 'anthropic') {
            $state['message_started']  = true;
            $state['next_block']       = 0;
            $state['current_block']    = null;
            $state['message_stop_sent'] = false;

            return self::sse('message_start', array(
                'type'    => 'message_start',
                'message' => array(
                    'id'      => self::new_id('msg_'),
                    'type'    => 'message',
                    'role'    => 'assistant',
                    'model'   => $model,
                    'content' => array(),
                    'usage'   => array(
                        'input_tokens'  => (int) ($state['prompt_tokens'] ?? 0),
                        'output_tokens' => 0,
                    ),
                ),
            ));
        }

        return '';
    }

    /**
     * 只发送一次结束事件。
     *
     * @param string               $inbound
     * @param string               $model
     * @param array<string, mixed> $state
     * @param array<string, mixed> $event
     * @return string
     */
    public static function finish_event($inbound, $model, array &$state, array $event) {
        if (!empty($state['finish_sent'])) {
            return '';
        }

        $event['type'] = 'finish';
        $out = self::encode_event($inbound, $model, $event, $state);
        $state['finish_sent'] = true;

        return $out;
    }

    /**
     * @param string               $model
     * @param array<string, mixed> $event
     * @param array<string, mixed> $state
     * @return string
     */
    private static function encode_openai_event($model, array $event, array &$state) {
        if (!isset($state['id'])) {
            $state['id']      = self::new_id('chatcmpl-');
            $state['created'] = time();
        }

        $type = (string) ($event['type'] ?? '');

        $base = array(
            'id'      => $state['id'],
            'object'  => 'chat.completion.chunk',
            'created' => $state['created'],
            'model'   => $model,
        );

        if ($type === 'done') {
            return "data: [DONE]\n\n";
        }

        if ($type === 'error') {
            return 'data: ' . self::json(array(
                'error' => array(
                    'message' => (string) ($event['message'] ?? '上游错误'),
                    'type'    => 'server_error',
                    'code'    => '502',
                ),
            )) . "\n\n";
        }

        if ($type === 'usage') {
            $base['choices'] = array();
            $base['usage']   = array(
                'prompt_tokens'     => (int) ($event['prompt'] ?? ($state['prompt_tokens'] ?? 0)),
                'completion_tokens' => (int) ($event['completion'] ?? ($state['completion_tokens'] ?? 0)),
                'total_tokens'      => (int) ($event['prompt'] ?? ($state['prompt_tokens'] ?? 0))
                    + (int) ($event['completion'] ?? ($state['completion_tokens'] ?? 0)),
            );
            return 'data: ' . self::json($base) . "\n\n";
        }

        if ($type === 'finish') {
            $reason = (string) ($event['reason'] ?? 'stop');
            if (!empty($state['had_tool']) && $reason === 'stop') {
                $reason = 'tool_calls';
            }
            $base['choices'] = array(array(
                'index'         => 0,
                'delta'         => (object) array(),
                'finish_reason' => $reason,
            ));
            return 'data: ' . self::json($base) . "\n\n";
        }

        $delta = array();
        if (empty($state['role_sent'])) {
            $delta['role'] = 'assistant';
            $state['role_sent'] = true;
        }

        if ($type === 'delta') {
            $delta['content'] = (string) ($event['text'] ?? '');
        } elseif ($type === 'reasoning') {
            $delta['reasoning_content'] = (string) ($event['text'] ?? '');
        } elseif ($type === 'tool_start') {
            $delta['tool_calls'] = array(array(
                'index'    => (int) ($event['index'] ?? 0),
                'id'       => (string) ($event['id'] ?? '') !== '' ? (string) $event['id'] : self::new_id('call_'),
                'type'     => 'function',
                'function' => array(
                    'name'      => (string) ($event['name'] ?? ''),
                    'arguments' => '',
                ),
            ));
        } elseif ($type === 'tool_args') {
            $delta['tool_calls'] = array(array(
                'index'    => (int) ($event['index'] ?? 0),
                'function' => array('arguments' => (string) ($event['delta'] ?? '')),
            ));
        } else {
            return '';
        }

        $base['choices'] = array(array(
            'index'         => 0,
            'delta'         => $delta,
            'finish_reason' => null,
        ));

        return 'data: ' . self::json($base) . "\n\n";
    }

    /**
     * @param string               $model
     * @param array<string, mixed> $event
     * @param array<string, mixed> $state
     * @return string
     */
    private static function encode_anthropic_event($model, array $event, array &$state) {
        $type = (string) ($event['type'] ?? '');

        if ($type === 'usage') {
            if (isset($event['completion'])) {
                $state['completion_tokens'] = (int) $event['completion'];
            }
            return '';
        }

        if ($type === 'error') {
            return self::sse('error', array(
                'type'  => 'error',
                'error' => array('type' => 'api_error', 'message' => (string) ($event['message'] ?? '上游错误')),
            ));
        }

        if ($type === 'delta' || $type === 'reasoning') {
            if ($type === 'reasoning') {
                return '';
            }

            $out = self::ensure_anthropic_text_block($state);
            return $out . self::sse('content_block_delta', array(
                'type'  => 'content_block_delta',
                'index' => (int) ($state['current_block']['index'] ?? 0),
                'delta' => array('type' => 'text_delta', 'text' => (string) ($event['text'] ?? '')),
            ));
        }

        if ($type === 'tool_start') {
            $out = self::close_anthropic_block($state);

            $index = (int) ($state['next_block'] ?? 0);
            $state['next_block'] = $index + 1;
            $state['current_block'] = array('type' => 'tool_use', 'index' => $index);
            $state['had_tool'] = true;

            return $out . self::sse('content_block_start', array(
                'type'          => 'content_block_start',
                'index'         => $index,
                'content_block' => array(
                    'type'  => 'tool_use',
                    'id'    => (string) ($event['id'] ?? '') !== '' ? (string) $event['id'] : self::new_id('toolu_'),
                    'name'  => (string) ($event['name'] ?? ''),
                    'input' => (object) array(),
                ),
            ));
        }

        if ($type === 'tool_args') {
            if (empty($state['current_block']) || ($state['current_block']['type'] ?? '') !== 'tool_use') {
                return '';
            }
            return self::sse('content_block_delta', array(
                'type'  => 'content_block_delta',
                'index' => (int) $state['current_block']['index'],
                'delta' => array('type' => 'input_json_delta', 'partial_json' => (string) ($event['delta'] ?? '')),
            ));
        }

        if ($type === 'tool_stop') {
            return self::close_anthropic_block($state);
        }

        if ($type === 'finish') {
            $out = '';
            if (empty($state['next_block'])) {
                // Anthropic 客户端期望至少有一个 content block；空响应也要补一个
                // 空文本块，否则 message_delta 会被部分 SDK 判为非法。
                $out .= self::ensure_anthropic_text_block($state);
            }
            $out .= self::close_anthropic_block($state);

            if (!empty($state['finish_sent'])) {
                return $out;
            }
            $state['finish_sent'] = true;

            $reason = (string) ($event['reason'] ?? ($state['pending_finish'] ?? 'stop'));
            if (!empty($state['had_tool']) && ($reason === 'stop' || $reason === 'tool_calls')) {
                $reason = 'tool_calls';
            }
            $stop = $reason === 'length' ? 'max_tokens' : ($reason === 'tool_calls' ? 'tool_use' : 'end_turn');

            return $out . self::sse('message_delta', array(
                'type'  => 'message_delta',
                'delta' => array('stop_reason' => $stop, 'stop_sequence' => null),
                'usage' => array('output_tokens' => (int) ($state['completion_tokens'] ?? 0)),
            ));
        }

        if ($type === 'done') {
            $out = '';
            if (empty($state['finish_sent'])) {
                $out .= self::finish_event('anthropic', $model, $state, array(
                    'type'   => 'finish',
                    'reason' => (string) ($state['pending_finish'] ?? 'stop'),
                ));
            }
            $out .= self::close_anthropic_block($state);

            if (!empty($state['message_stop_sent'])) {
                return $out;
            }
            $state['message_stop_sent'] = true;

            return $out . self::sse('message_stop', array('type' => 'message_stop'));
        }

        return '';
    }

    /**
     * @param array<string, mixed> $state
     * @return string
     */
    private static function ensure_anthropic_text_block(array &$state) {
        if (!empty($state['current_block']) && ($state['current_block']['type'] ?? '') === 'text') {
            return '';
        }

        $out = self::close_anthropic_block($state);
        $index = (int) ($state['next_block'] ?? 0);
        $state['next_block'] = $index + 1;
        $state['current_block'] = array('type' => 'text', 'index' => $index);

        return $out . self::sse('content_block_start', array(
            'type'          => 'content_block_start',
            'index'         => $index,
            'content_block' => array('type' => 'text', 'text' => ''),
        ));
    }

    /**
     * @param array<string, mixed> $state
     * @return string
     */
    private static function close_anthropic_block(array &$state) {
        if (empty($state['current_block'])) {
            return '';
        }

        $index = (int) ($state['current_block']['index'] ?? 0);
        $state['current_block'] = null;

        return self::sse('content_block_stop', array(
            'type'  => 'content_block_stop',
            'index' => $index,
        ));
    }

    /**
     * @param string               $model
     * @param array<string, mixed> $event
     * @param array<string, mixed> $state
     * @return string
     */
    private static function encode_responses_event($model, array $event, array &$state) {
        $type = (string) ($event['type'] ?? '');

        if ($type === 'error') {
            return self::sse('error', array(
                'type'    => 'error',
                'code'    => '502',
                'message' => (string) ($event['message'] ?? '上游错误'),
                'param'   => null,
            ));
        }

        if ($type === 'usage') {
            if (isset($event['prompt'])) {
                $state['prompt_tokens'] = (int) $event['prompt'];
            }
            if (isset($event['completion'])) {
                $state['completion_tokens'] = (int) $event['completion'];
            }
            return '';
        }

        if ($type === 'delta') {
            $out = '';
            if ($state['resp_text_index'] === null) {
                $out .= self::responses_start_text_item($state);
            }

            $text = (string) ($event['text'] ?? '');
            $state['resp_text'] .= $text;
            $state['resp_text_item_text'] = (string) ($state['resp_text_item_text'] ?? '') . $text;

            return $out . self::sse('response.output_text.delta', array(
                'type'          => 'response.output_text.delta',
                'item_id'       => (string) $state['resp_items'][$state['resp_text_index']]['id'],
                'output_index'  => (int) $state['resp_text_index'],
                'content_index' => 0,
                'delta'         => $text,
                'logprobs'      => array(),
            ));
        }

        if ($type === 'reasoning') {
            return '';
        }

        if ($type === 'tool_start') {
            $out = self::responses_close_text_item($state);

            $index = (int) $state['resp_output_index'];
            $state['resp_output_index'] = $index + 1;
            $item  = array(
                'type'      => 'function_call',
                'id'        => self::new_id('fc_'),
                'call_id'   => (string) ($event['id'] ?? '') !== '' ? (string) $event['id'] : self::new_id('call_'),
                'name'      => (string) ($event['name'] ?? ''),
                'arguments' => '',
                'status'    => 'in_progress',
            );
            $state['resp_items'][$index] = $item;
            $state['resp_tool_items'][(int) ($event['index'] ?? 0)] = $index;

            return $out . self::sse('response.output_item.added', array(
                'type'         => 'response.output_item.added',
                'output_index' => $index,
                'item'         => $item,
            ));
        }

        if ($type === 'tool_args') {
            $tool_index = (int) ($event['index'] ?? 0);
            if (!isset($state['resp_tool_items'][$tool_index])) {
                return '';
            }
            $index = (int) $state['resp_tool_items'][$tool_index];
            $delta = (string) ($event['delta'] ?? '');
            $state['resp_items'][$index]['arguments'] .= $delta;

            return self::sse('response.function_call_arguments.delta', array(
                'type'         => 'response.function_call_arguments.delta',
                'item_id'      => (string) $state['resp_items'][$index]['id'],
                'output_index' => $index,
                'delta'        => $delta,
            ));
        }

        if ($type === 'tool_stop') {
            $tool_index = (int) ($event['index'] ?? 0);
            if (!isset($state['resp_tool_items'][$tool_index])) {
                return '';
            }
            $index = (int) $state['resp_tool_items'][$tool_index];
            $item  = $state['resp_items'][$index];
            $item['status'] = 'completed';
            $state['resp_items'][$index] = $item;
            unset($state['resp_tool_items'][$tool_index]);

            return self::sse('response.function_call_arguments.done', array(
                'type'         => 'response.function_call_arguments.done',
                'item_id'      => (string) $item['id'],
                'output_index' => $index,
                'arguments'    => (string) $item['arguments'],
            )) . self::sse('response.output_item.done', array(
                'type'         => 'response.output_item.done',
                'output_index' => $index,
                'item'         => $item,
            ));
        }

        if ($type === 'finish') {
            $state['pending_finish'] = (string) ($event['reason'] ?? 'stop');
            return self::responses_close_text_item($state);
        }

        if ($type === 'done') {
            if (!empty($state['resp_completed'])) {
                return '';
            }
            $state['resp_completed'] = true;

            $out = self::responses_close_text_item($state);
            foreach (array_keys((array) ($state['resp_tool_items'] ?? array())) as $tool_index) {
                $out .= self::encode_responses_event($model, array(
                    'type'  => 'tool_stop',
                    'index' => (int) $tool_index,
                ), $state);
            }

            $response = self::responses_payload($state, $model, 'completed', true);

            return $out . self::sse('response.completed', array(
                'type'     => 'response.completed',
                'response' => $response,
            ));
        }

        return '';
    }

    /**
     * @param array<string, mixed> $state
     * @return string
     */
    private static function responses_start_text_item(array &$state) {
        $index = (int) $state['resp_output_index'];
        $state['resp_output_index'] = $index + 1;

        $item = array(
            'type'    => 'message',
            'id'      => self::new_id('msg_'),
            'status'  => 'in_progress',
            'role'    => 'assistant',
            'content' => array(),
        );
        $state['resp_items'][$index] = $item;
        $state['resp_text_index'] = $index;
        $state['resp_text_item_text'] = '';

        return self::sse('response.output_item.added', array(
            'type'         => 'response.output_item.added',
            'output_index' => $index,
            'item'         => $item,
        )) . self::sse('response.content_part.added', array(
            'type'          => 'response.content_part.added',
            'item_id'       => (string) $item['id'],
            'output_index'  => $index,
            'content_index' => 0,
            'part'          => array('type' => 'output_text', 'text' => '', 'annotations' => array()),
        ));
    }

    /**
     * @param array<string, mixed> $state
     * @return string
     */
    private static function responses_close_text_item(array &$state) {
        if ($state['resp_text_index'] === null) {
            return '';
        }

        $index = (int) $state['resp_text_index'];
        $item  = $state['resp_items'][$index];
        $text  = (string) ($state['resp_text_item_text'] ?? '');

        $item['status']  = 'completed';
        $item['content'] = array(array(
            'type'        => 'output_text',
            'text'        => $text,
            'annotations' => array(),
        ));
        $state['resp_items'][$index] = $item;
        $state['resp_text_index'] = null;

        return self::sse('response.output_text.done', array(
            'type'          => 'response.output_text.done',
            'item_id'       => (string) $item['id'],
            'output_index'  => $index,
            'content_index' => 0,
            'text'          => $text,
            'logprobs'      => array(),
        )) . self::sse('response.content_part.done', array(
            'type'          => 'response.content_part.done',
            'item_id'       => (string) $item['id'],
            'output_index'  => $index,
            'content_index' => 0,
            'part'          => $item['content'][0],
        )) . self::sse('response.output_item.done', array(
            'type'         => 'response.output_item.done',
            'output_index' => $index,
            'item'         => $item,
        ));
    }

    /**
     * @param array<string, mixed> $state
     * @param string               $model
     * @param string               $status
     * @param bool                 $include_usage
     * @return array<string, mixed>
     */
    private static function responses_payload(array $state, $model, $status, $include_usage) {
        $items = array();
        foreach ((array) ($state['resp_items'] ?? array()) as $index => $item) {
            $items[(int) $index] = $item;
        }
        ksort($items);

        $usage = null;
        if ($include_usage) {
            $prompt     = (int) ($state['prompt_tokens'] ?? 0);
            $completion = (int) ($state['completion_tokens'] ?? 0);
            $usage = array(
                'input_tokens'         => $prompt,
                'input_tokens_details' => array('cached_tokens' => 0),
                'output_tokens'        => $completion,
                'output_tokens_details'=> array('reasoning_tokens' => 0),
                'total_tokens'         => $prompt + $completion,
            );
        }

        return array(
            'id'                  => (string) ($state['resp_id'] ?? self::new_id('resp_')),
            'object'              => 'response',
            'created_at'          => (int) ($state['resp_created'] ?? time()),
            'status'              => (string) $status,
            'background'          => false,
            'error'               => null,
            'incomplete_details'  => null,
            'instructions'        => null,
            'max_output_tokens'   => null,
            'model'               => (string) $model,
            'output'              => array_values($items),
            'output_text'         => (string) ($state['resp_text'] ?? ''),
            'parallel_tool_calls' => true,
            'previous_response_id'=> null,
            'reasoning'           => array('effort' => null, 'summary' => null),
            'store'               => false,
            'temperature'         => 1.0,
            'text'                => array('format' => array('type' => 'text')),
            'tool_choice'         => 'auto',
            'tools'               => array(),
            'top_p'               => 1.0,
            'truncation'          => 'disabled',
            'usage'               => $usage,
            'user'                => null,
            'metadata'            => array(),
        );
    }

    /**
     * 发送 Responses / Anthropic 的 error 事件。
     *
     * @param string $inbound
     * @param string $message
     * @param int    $status
     * @return array<string, mixed>
     */
    public static function error_payload($inbound, $message, $status) {
        $status = (int) $status;

        if ($inbound === 'responses') {
            return array('error' => array(
                'message' => (string) $message,
                'type'    => $status >= 500 ? 'server_error' : 'invalid_request_error',
                'code'    => (string) $status,
                'param'   => null,
            ));
        }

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

    /**
     * 粗略 token 估算：CJK 按 1 字 1 token，其他按 4 字符 1 token。
     *
     * @param string $text
     * @return int
     */
    public static function estimate_tokens($text) {
        $text = (string) $text;
        if ($text === '') {
            return 0;
        }

        $length = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        $cjk    = preg_match_all('/[\x{4e00}-\x{9fff}\x{3040}-\x{30ff}\x{ac00}-\x{d7af}]/u', $text, $m);
        if ($cjk === false) {
            return (int) ceil($length / 4);
        }

        return (int) ceil($cjk + max(0, $length - $cjk) / 4);
    }

    /**
     * 估算一次请求的输入 token（没有 tokenizer 时的兜底）。
     *
     * @param array<string, mixed> $normalized
     * @return int
     */
    public static function estimate_request(array $normalized) {
        $tokens = self::estimate_tokens((string) ($normalized['system'] ?? ''));

        foreach ((array) ($normalized['messages'] ?? array()) as $message) {
            $tokens += 4;
            foreach ((array) ($message['content'] ?? array()) as $block) {
                if (!is_array($block)) {
                    $tokens += self::estimate_tokens((string) $block);
                    continue;
                }
                $type = (string) ($block['type'] ?? '');
                if ($type === 'text') {
                    $tokens += self::estimate_tokens((string) ($block['text'] ?? ''));
                } elseif ($type === 'image') {
                    $tokens += 800;
                } elseif ($type === 'tool_result') {
                    $tokens += 4 + self::estimate_tokens((string) ($block['content'] ?? ''));
                }
            }
            foreach ((array) ($message['tool_calls'] ?? array()) as $call) {
                $tokens += 8 + self::estimate_tokens((string) ($call['name'] ?? ''));
                $tokens += self::estimate_tokens(self::arguments_json($call));
            }
        }

        foreach ((array) ($normalized['tools'] ?? array()) as $tool) {
            $tokens += 8 + self::estimate_tokens(self::json($tool));
        }

        return max(1, $tokens);
    }

    /**
     * @param mixed $value
     * @return string
     */
    private static function json($value) {
        $json = wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return is_string($json) ? $json : '{}';
    }

    /**
     * @param string $prefix
     * @return string
     */
    private static function new_id($prefix) {
        return $prefix . wp_generate_password(20, false, false);
    }

    /**
     * @param string $event
     * @param array<string, mixed> $data
     * @return string
     */
    private static function sse($event, array $data) {
        return 'event: ' . $event . "\n"
            . 'data: ' . self::json($data) . "\n\n";
    }

    /**
     * @param string $text
     * @return list<array<string, mixed>>
     */
    private static function text_blocks($text) {
        $text = (string) $text;
        return $text === '' ? array() : array(array('type' => 'text', 'text' => $text));
    }

    /**
     * @param mixed $content
     * @return string
     */
    private static function text_of($content) {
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
            $type = (string) ($part['type'] ?? '');
            if (isset($part['text']) && is_string($part['text'])) {
                $parts[] = $part['text'];
            } elseif ($type === 'tool_result' && isset($part['content'])) {
                $parts[] = self::text_of($part['content']);
            }
        }

        return implode("\n", $parts);
    }

    /**
     * @param mixed $blocks
     * @return string
     */
    private static function text_of_blocks($blocks) {
        if (!is_array($blocks)) {
            return self::text_of($blocks);
        }

        $parts = array();
        foreach ($blocks as $block) {
            if (is_string($block)) {
                $parts[] = $block;
                continue;
            }
            if (!is_array($block)) {
                continue;
            }
            if ((string) ($block['type'] ?? '') === 'text') {
                $parts[] = (string) ($block['text'] ?? '');
            } elseif ((string) ($block['type'] ?? '') === 'tool_result') {
                $parts[] = (string) ($block['content'] ?? '');
            }
        }

        return implode("\n", $parts);
    }

    /**
     * @param array<string, mixed> $blocks
     * @return string|list<array<string, mixed>>
     */
    private static function openai_content($blocks) {
        if (!is_array($blocks)) {
            return (string) $blocks;
        }

        $parts  = array();
        $images = 0;
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $type = (string) ($block['type'] ?? '');
            if ($type === 'text' && (string) ($block['text'] ?? '') !== '') {
                $parts[] = array('type' => 'text', 'text' => (string) $block['text']);
            } elseif ($type === 'image') {
                $url = (string) ($block['url'] ?? '');
                if ($url === '' && (string) ($block['data'] ?? '') !== '') {
                    $url = 'data:' . (string) ($block['media_type'] ?? 'image/png') . ';base64,' . (string) $block['data'];
                }
                if ($url !== '') {
                    $parts[] = array('type' => 'image_url', 'image_url' => array('url' => $url));
                    $images++;
                }
            }
        }

        if ($parts === array()) {
            return '';
        }
        if ($images === 0 && count($parts) === 1 && ($parts[0]['type'] ?? '') === 'text') {
            return (string) $parts[0]['text'];
        }

        return $parts;
    }

    /**
     * @param array<string, mixed> $block
     * @return array<string, mixed>|null
     */
    private static function anthropic_image(array $block) {
        $media = (string) ($block['media_type'] ?? 'image/png');
        $data  = (string) ($block['data'] ?? '');
        $url   = (string) ($block['url'] ?? '');

        if ($data !== '') {
            return array(
                'type'   => 'image',
                'source' => array('type' => 'base64', 'media_type' => $media, 'data' => $data),
            );
        }
        if ($url !== '') {
            return array(
                'type'   => 'image',
                'source' => array('type' => 'url', 'url' => $url),
            );
        }

        return null;
    }

    /**
     * @param string $inbound
     * @param array<string, mixed> $choice
     * @return mixed
     */
    private static function encode_tool_choice($inbound, array $choice) {
        $mode = (string) ($choice['mode'] ?? 'auto');
        $name = (string) ($choice['name'] ?? '');

        if ($inbound === 'anthropic') {
            if ($mode === 'none') {
                return array('type' => 'none');
            }
            if ($mode === 'required') {
                return $name !== ''
                    ? array('type' => 'tool', 'name' => $name)
                    : array('type' => 'any');
            }
            return array('type' => 'auto');
        }

        if ($mode === 'required') {
            return $name !== ''
                ? array('type' => 'function', 'function' => array('name' => $name))
                : 'required';
        }

        return $mode === 'none' ? 'none' : 'auto';
    }

    /**
     * @param mixed $arguments
     * @return array<string, mixed>
     */
    private static function call_input(array $call) {
        if (isset($call['input']) && is_array($call['input'])) {
            return $call['input'];
        }
        if (array_key_exists('arguments', $call)) {
            return self::arguments_array($call['arguments']);
        }

        return array();
    }

    /**
     * @param mixed $arguments
     * @return array<string, mixed>
     */
    private static function arguments_array($arguments) {
        if (is_array($arguments)) {
            return $arguments;
        }
        if (!is_string($arguments) || trim($arguments) === '') {
            return array();
        }

        $decoded = json_decode($arguments, true);
        return is_array($decoded) ? $decoded : array();
    }

    /**
     * @param array<string, mixed> $call
     * @return string
     */
    private static function arguments_json(array $call) {
        if (isset($call['arguments']) && is_string($call['arguments']) && trim($call['arguments']) !== '') {
            return $call['arguments'];
        }
        if (isset($call['input']) && is_array($call['input'])) {
            return $call['input'] === array() ? '{}' : self::json($call['input']);
        }
        if (isset($call['arguments']) && is_array($call['arguments'])) {
            return $call['arguments'] === array() ? '{}' : self::json($call['arguments']);
        }

        return '{}';
    }

    /**
     * 供无 cURL 降级路径复用工具参数的 JSON 序列化。
     *
     * @param array<string, mixed> $call
     * @return string
     */
    public static function arguments_json_for(array $call) {
        return self::arguments_json($call);
    }
}
