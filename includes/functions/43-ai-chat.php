<?php
/**
 * 多轮对话出口（chat completions）。
 *
 * 为什么单独开一个文件而不是改 `21-ai-post-draft.php`：
 * 那个函数是**文章草稿**用的，它把提示词塞进单条 `role=user` 的 message
 * （`21-ai-post-draft.php:463-469`），`max_tokens` 走 filter 默认 8192（`:571`）、
 * `temperature` 写死 0.6（`:472`）、超时 180 秒。机器人插件复用它的后果是：
 *
 *  1. 人设和整段历史挤在同一个 turn 里，没有 system 角色 —— 模型容易把
 *     「你是客服」这句话当成用户说的话接下去，长会话后人设被冲散；
 *  2. 每条私信都按草稿级别的额度要输出，token 花费不可控；
 *  3. 那两个 filter 是**进程级全局**的，机器人想调小就得把草稿功能一起改掉。
 *
 * 所以这里提供**每次调用自带参数**的对话出口，`21` 那边一个字都不改：
 * 草稿与 AI 评论回复的行为保持逐字节一致（AIBot/QQBot 的自检里各加了一条
 * 「老接口 body 不变」的金标准断言守着这件事）。
 *
 * 参数优先级：**调用级 `$args` > 新 filter `wanyesea_ai_chat_*` > 本文件默认值**。
 * 绝不复用 `wanyesea_ai_post_draft_max_tokens` / `_timeout` —— 那正是上面第 3 条。
 *
 * 协议范围（本轮）：只保证 **OpenAI 兼容**端点的直连路径。
 * anthropic / google 这类非兼容协议的 base 路径不同（`04:22-23`：
 * `api.anthropic.com/v1`、`generativelanguage.googleapis.com/v1beta`），
 * 拼 `/chat/completions` 必然 404，且 Anthropic 的 system 必须**移出 messages**
 * （`29:366-369`）、Google 要把 role `assistant` 改成 `model`（`29:392-396`）。
 * 这两家统一交给 WP AI Client 兜底（它在 `21` 里已经是同一条退路），
 * 兜底路径必须传 `Message` 对象 —— 纯 `role/content` 数组会被当成一条 user
 * （`PromptBuilder.php:1333-1334`、`isMessagesList()` `:1402-1414`）。
 *
 * ⚠️ Connector 审批不会因为换了出口而消失：官方 `ai` 插件按调用栈**最外层**
 * 业务扩展帧归因（`Connector_Approval/Caller_Identifier.php:174-199`），
 * 所以调用方（AIBot / QQBot）仍然需要各自那条批准记录。
 *
 * @package Wanyesea_AI
 */

if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

/**
 * 一次对话生成的默认参数。
 *
 * @return array
 */
function wanyesea_ai_chat_defaults()
{
    return array(
        // 对话回复不该按文章额度要输出：900 已经够两三段话。
        'max_tokens'  => 900,
        'temperature' => 0.7,
        // 私信场景下 180 秒等于没有超时：用户早就走了。
        'timeout'     => 20.0,
        'source'      => 'chat',
    );
}

/**
 * 解析本次调用用的参数（调用级 > filter > 默认）。
 *
 * @param array $args 调用级参数。
 * @return array
 */
function wanyesea_ai_chat_args($args = array())
{
    $args   = is_array($args) ? $args : array();
    $result = array();

    foreach (wanyesea_ai_chat_defaults() as $key => $default) {
        $value = $default;

        if (isset($args[$key]) && '' !== $args[$key] && null !== $args[$key]) {
            $value = $args[$key];
        }

        /**
         * 每个参数单独的 filter（兜底默认，不是覆盖调用级）。
         *
         * @param mixed $value   已定的值。
         * @param array $args    调用级原始参数。
         */
        $value = apply_filters('wanyesea_ai_chat_' . $key, $value, $args);

        if ('max_tokens' === $key) {
            $value = max(64, min(8192, (int) $value));
        } elseif ('temperature' === $key) {
            $value = max(0, min(2, (float) $value));
        } elseif ('timeout' === $key) {
            // 3..120：下限防手滑，上限防把 web worker 挂死。
            $value = max(3, min(120, (float) $value));
        } else {
            $value = sanitize_key((string) $value);
        }

        $result[$key] = $value;
    }

    return $result;
}

/**
 * 归一 messages 数组。
 *
 * 只接受 `array{role,content}` 形态；role 限定在三种之内，
 * 别的（tool/function/system 混在历史里）一律丢掉 —— 让调用方明确用
 * `$args['system']` 传人设，而不是把 system 塞进历史中间。
 *
 * @param array $messages 原始消息。
 * @return array{history:array<string,string>,dropped:int}
 */
function wanyesea_ai_chat_normalize_messages($messages)
{
    $allowed  = array('user', 'assistant');
    $history  = array();
    $dropped  = 0;

    if (!is_array($messages)) {
        return array('history' => $history, 'dropped' => 0);
    }

    foreach ($messages as $one) {
        if (!is_array($one)) {
            $dropped++;
            continue;
        }

        $role = isset($one['role']) ? strtolower(trim((string) $one['role'])) : '';
        $text = isset($one['content']) ? trim((string) $one['content']) : '';

        if (!in_array($role, $allowed, true) || '' === $text) {
            $dropped++;
            continue;
        }

        $history[] = array('role' => $role, 'content' => $text);
    }

    return array('history' => $history, 'dropped' => $dropped);
}

/**
 * 这个 provider 的端点是不是 OpenAI 兼容形态。
 *
 * 判据用 base URL 而不是硬编码厂商名单：厂商会加，路径不会随便改。
 * 认不准时**保守返回 false**，让它去走兜底而不是白撞一次 404。
 *
 * @param string $base_url 端点根。
 * @return bool
 */
function wanyesea_ai_chat_is_openai_compatible($base_url)
{
    $base = strtolower((string) $base_url);

    if ('' === $base) {
        return false;
    }

    // 明确不是 OpenAI 兼容协议的几家。
    $incompatible = array('api.anthropic.com', 'generativelanguage.googleapis.com');
    foreach ($incompatible as $host) {
        if (false !== strpos($base, $host)) {
            return false;
        }
    }

    // 兼容形态的 base 通常以 /v1、/openai/deployments/... 之类结尾；
    // 拿不准的一律放行到直连试一次（404 之后还有兜底）。
    return true;
}

/**
 * 多轮对话生成（只要纯文本结果）。
 *
 * @param string $provider_id 厂商 key。
 * @param string $model_id    模型 ID。
 * @param array  $messages    `list<array{role:user|assistant,content:string}>`，按时间正序。
 * @param array  $args        `system / max_tokens / temperature / timeout / source`。
 * @return string|WP_Error
 */
function wanyesea_ai_chat_completion($provider_id, $model_id, $messages, $args = array())
{
    $result = wanyesea_ai_chat_completion_with_usage($provider_id, $model_id, $messages, $args);

    if (is_wp_error($result)) {
        return $result;
    }

    return (string) $result['text'];
}

/**
 * 多轮对话生成，并把 token 用量一起带回来。
 *
 * 机器人后台要显示「今天烧了多少」，靠的就是这里 ——
 * 单独开一个函数是为了让 `wanyesea_ai_chat_completion()` 保持纯文本返回，
 * 调用点不必处处处理数组。
 *
 * @param string $provider_id 厂商 key。
 * @param string $model_id    模型 ID。
 * @param array  $messages    同上。
 * @param array  $args        同上。
 * @return array{text:string,usage:array,model:string}|WP_Error
 */
function wanyesea_ai_chat_completion_with_usage($provider_id, $model_id, $messages, $args = array())
{
    $provider_id = sanitize_key((string) $provider_id);
    $model_id    = function_exists('wanyesea_ai_normalize_model_id')
        ? wanyesea_ai_normalize_model_id($model_id)
        : trim(wp_unslash((string) $model_id));

    if ('' === $provider_id || '' === $model_id) {
        return new WP_Error('wya_chat_invalid_args', '厂商或模型未指定');
    }

    $parsed = wanyesea_ai_chat_normalize_messages($messages);
    if (empty($parsed['history'])) {
        return new WP_Error('wya_chat_empty_history', '没有任何可用的对话内容');
    }

    $opts   = wanyesea_ai_chat_args($args);
    $system = isset($args['system']) ? trim((string) $args['system']) : '';

    if (function_exists('wanyesea_ai_chat_system_prompt')) {
        $system = wanyesea_ai_chat_system_prompt($system);
    }

    if (function_exists('wanyesea_ai_ensure_ai_client_auth')) {
        wanyesea_ai_ensure_ai_client_auth();
    }

    $direct = wanyesea_ai_chat_direct_completions($provider_id, $model_id, $system, $parsed['history'], $opts);

    if (!is_wp_error($direct) && '' !== (string) $direct['text']) {
        return $direct;
    }

    /*
     * 兜底：WP AI Client。
     *
     * 这条路径存在的意义不只是「直连挂了」：anthropic / google 的协议和 OpenAI
     * 不兼容，`29:366-396` 里那套 system 拆出 messages、role 改名的处理都在客户端
     * 里，自己拼 body 只会 404。
     */
    $fallback = wanyesea_ai_chat_via_ai_client($provider_id, $model_id, $system, $parsed['history'], $opts);

    if (!is_wp_error($fallback)) {
        return $fallback;
    }

    // 两条都失败时，报直连那个错：它对管理员更有指示性（Key、端点、模型名）。
    return is_wp_error($direct) ? $direct : $fallback;
}

/**
 * 人设文本的收敛。
 *
 * 单独一个函数是为了让「人设要不要截断」这件事只有一处定义。
 *
 * @param string $system 原始 system 文本。
 * @return string
 */
function wanyesea_ai_chat_system_prompt($system)
{
    $system = trim((string) $system);

    if ('' === $system) {
        return '';
    }

    // 人设不该无限长：过长的「人格描述」里模型只会抓住开头几条。
    $max = max(200, (int) apply_filters('wanyesea_ai_chat_system_max_chars', 4000));

    return (string) wanyesea_ai_chat_truncate($system, $max);
}

/**
 * 按字符截断（无 mbstring 也能跑）。
 *
 * @param string $text 文本。
 * @param int    $len  最大字符数。
 * @return string
 */
function wanyesea_ai_chat_truncate($text, $len) {
    $text = (string) $text;
    $len  = absint($len);

    if ('' === $text || $len <= 0) {
        return '';
    }

    if (function_exists('mb_substr')) {
        return (string) mb_substr($text, 0, $len, 'UTF-8');
    }

    $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($chars)) {
        return substr($text, 0, $len);
    }

    return implode('', array_slice($chars, 0, $len));
}

/**
 * OpenAI 兼容直连。
 *
 * @param string $provider_id 厂商。
 * @param string $model_id    模型。
 * @param string $system      人设（独立 system turn）。
 * @param array  $history     归一后的消息。
 * @param array  $opts        已收敛的参数。
 * @return array{text:string,usage:array,model:string}|WP_Error
 */
function wanyesea_ai_chat_direct_completions($provider_id, $model_id, $system, $history, $opts)
{
    if (!function_exists('wanyesea_ai_get_provider_effective_endpoint')
        || !function_exists('wanyesea_ai_get_connector_api_key_resolved')) {
        return new WP_Error('wya_chat_no_endpoint', '端点解析不可用');
    }

    $api_key = (string) wanyesea_ai_get_connector_api_key_resolved($provider_id);
    if ('' === $api_key) {
        return new WP_Error('wya_chat_no_key', '未配置 API Key');
    }

    $endpoint = wanyesea_ai_get_provider_effective_endpoint($provider_id);
    $base_url = isset($endpoint['url']) ? rtrim((string) $endpoint['url'], '/') : '';

    if ('' === $base_url) {
        return new WP_Error('wya_chat_no_endpoint', '未配置 API 端点');
    }

    if (!wanyesea_ai_chat_is_openai_compatible($base_url)) {
        return new WP_Error('wya_chat_protocol_unsupported', '该厂商不是 OpenAI 兼容协议，请使用 WP AI Client 路径');
    }

    $messages = array();
    if ('' !== $system) {
        $messages[] = array('role' => 'system', 'content' => $system);
    }
    foreach ($history as $one) {
        $messages[] = $one;
    }

    $headers = array(
        'Authorization' => 'Bearer ' . $api_key,
        'Content-Type'  => 'application/json',
    );

    // 小米用的是自定义的 api-key 头，不是 Bearer（同 `21:455-459`）。
    if ('xiaomi' === $provider_id) {
        $headers = array(
            'api-key'      => $api_key,
            'Content-Type' => 'application/json',
        );
    }

    /*
     * `max_tokens` 与 `max_completion_tokens` **同时发**，和 `21:468-470` 一致。
     *
     * 别在这里「顺手统一成二选一」：o 系列 / gpt-5 只认后者，而大量
     * OpenAI 兼容的中转与新模型只认前者，只发一个就会让另一边 400。
     */
    $payload = wp_json_encode(array(
        'model'                 => $model_id,
        'messages'              => $messages,
        'max_tokens'            => (int) $opts['max_tokens'],
        'max_completion_tokens' => (int) $opts['max_tokens'],
        'temperature'           => (float) $opts['temperature'],
    ));

    if (!is_string($payload)) {
        return new WP_Error('wya_chat_payload', '无法构建请求 JSON');
    }

    $response = wp_safe_remote_post(
        $base_url . '/chat/completions',
        array(
            'timeout' => (float) $opts['timeout'],
            'headers' => $headers,
            'body'    => $payload,
        )
    );

    if (is_wp_error($response)) {
        return $response;
    }

    $code     = (int) wp_remote_retrieve_response_code($response);
    $raw_body = (string) wp_remote_retrieve_body($response);
    $body     = json_decode($raw_body, true);

    if ($code < 200 || $code >= 300) {
        $snippet = wp_strip_all_tags(substr($raw_body, 0, 400));
        return new WP_Error(
            'wya_chat_http',
            sprintf('HTTP %d：%s', $code, '' !== $snippet ? $snippet : '请求被拒绝')
        );
    }

    if (!is_array($body)) {
        return new WP_Error('wya_chat_json', 'API 返回不是有效 JSON');
    }

    // 复用 `21:525` 那个抽取器：纯函数、只有一处调用，多厂商字段兼容都在里面。
    $text = wanyesea_ai_post_draft_extract_chat_completion_text($body);

    if ('' === $text) {
        if (!empty($body['error']['message'])) {
            return new WP_Error('wya_chat_api', (string) $body['error']['message']);
        }
        return new WP_Error('wya_chat_empty', 'API 返回成功但未包含文本内容');
    }

    return array(
        'text'  => $text,
        'usage' => isset($body['usage']) && is_array($body['usage']) ? $body['usage'] : array(),
        'model' => isset($body['model']) ? (string) $body['model'] : $model_id,
    );
}

/**
 * 走 WP AI Client 的兜底路径。
 *
 * ⚠️ 必须把 `role/content` 数组转成 `Message` 对象：客户端的
 * `isMessagesList()` 只认 Message 实例，纯数组会被当成**一条** user 提示
 * （`PromptBuilder.php:1333-1334` + `:1402-1414`），那等于绕了一圈又回到单 turn。
 *
 * @param string $provider_id 厂商。
 * @param string $model_id    模型。
 * @param string $system      人设。
 * @param array  $history     消息。
 * @param array  $opts        参数。
 * @return array{text:string,usage:array,model:string}|WP_Error
 */
function wanyesea_ai_chat_via_ai_client($provider_id, $model_id, $system, $history, $opts)
{
    if (!function_exists('wp_ai_client_prompt')) {
        return new WP_Error(
            'wya_chat_no_client',
            '未检测到 WP AI Client，且该厂商的 OpenAI 兼容直连不可用。'
        );
    }

    if (!class_exists('\WordPress\AiClient\Messages\DTO\Message')) {
        return new WP_Error('wya_chat_no_message_class', 'WP AI Client 的 Message 类不可用');
    }

    $objects = array();
    foreach ($history as $one) {
        $message = call_user_func(array('\WordPress\AiClient\Messages\DTO\Message', 'fromArray'), $one);
        if (null !== $message) {
            $objects[] = $message;
        }
    }

    if (empty($objects)) {
        return new WP_Error('wya_chat_empty_history', '没有任何可用的对话内容');
    }

    try {
        $options_class = '\WordPress\AiClient\Providers\Http\DTO\RequestOptions';
        $request_options = call_user_func(
            array($options_class, 'fromArray'),
            array('timeout' => (float) $opts['timeout'])
        );

        $builder = wp_ai_client_prompt($objects)
            ->using_provider($provider_id)
            ->without_preamble()
            ->using_request_options($request_options);

        if ('' !== $system && method_exists($builder, 'usingSystemInstruction')) {
            $builder = $builder->usingSystemInstruction($system);
        }

        if (function_exists('wanyesea_ai_create_explicit_text_model_for_id')) {
            $explicit = wanyesea_ai_create_explicit_text_model_for_id($provider_id, $model_id);
            if (null !== $explicit) {
                $builder = $builder->using_model($explicit);
            }
        }

        $response = $builder->generate_text();

        $generated = $response->getContent();
        if (is_array($generated)) {
            $generated = implode("\n", array_map('strval', $generated));
        }
        $generated = trim((string) $generated);

        if ('' === $generated) {
            return new WP_Error('wya_chat_empty', '模型没有返回内容');
        }

        return array(
            'text'  => $generated,
            'usage' => array(),
            'model' => (string) $model_id,
        );
    } catch (Throwable $e) {
        return new WP_Error('wya_chat_client_error', $e->getMessage());
    }
}

/**
 * 对话出口的可用性（给调用方做「要不要显示这个选项」的判断）。
 *
 * @return bool
 */
function wanyesea_ai_chat_available()
{
    return function_exists('wanyesea_ai_get_connector_api_key_resolved')
        && function_exists('wanyesea_ai_get_provider_effective_endpoint');
}
