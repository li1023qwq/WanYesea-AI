<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

use WordPress\AiClient\AiClient;
use WordPress\AiClient\Common\Exception\RuntimeException;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\Http\Contracts\RequestAuthenticationInterface;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\ModelRequirements;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\AiClient\Providers\OpenAiCompatibleImplementation\AbstractOpenAiCompatibleModelMetadataDirectory;
use WordPress\AiClient\Providers\OpenAiCompatibleImplementation\AbstractOpenAiCompatibleTextGenerationModel;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;

/**
 * 判断 OpenAI 兼容 /models 列表中的模型是否应跳过（非对话类）。
 */
function wanyesea_ai_should_skip_openai_compatible_model($model_id) {
    $model_id = strtolower((string) $model_id);
    if ($model_id === '') {
        return true;
    }

    // Non-chat model families take precedence over keyword based inference.
    if (class_exists('WanYesea_AI_Provider_Models')) {
        $capabilities = WanYesea_AI_Provider_Models::infer_capabilities_for_provider('nvidia', $model_id);
        if (in_array('embedding', $capabilities, true)
            || in_array('rerank', $capabilities, true)
            || in_array('audio', $capabilities, true)) {
            return true;
        }
    }

    $skip_patterns = array(
        'embed',
        'embedding',
        'whisper',
        'tts',
        'dall-e',
        'dalle',
        'moderation',
        'davinci',
        'babbage',
        'realtime',
        'audio',
        'transcribe',
        'sora',
        'rerank',
    );

    foreach ($skip_patterns as $pattern) {
        if (strpos($model_id, $pattern) !== false) {
            return true;
        }
    }

    return (bool) apply_filters('wanyesea_ai_skip_openai_compatible_model', false, $model_id);
}

/**
 * NVIDIA NIM 实体/PII 抽取模型（如 nvidia/gliner-pii），走 chat/completions 但非对话生成。
 */
function wanyesea_ai_is_nvidia_nim_entity_extraction_model($model_id) {
    $model_id = strtolower((string) $model_id);

    return strpos($model_id, 'gliner') !== false
        || (bool) apply_filters('wanyesea_ai_is_nvidia_nim_entity_extraction_model', false, $model_id);
}

/**
 * 从 OpenAI 兼容 messages.content 提取纯文本（string 或 [{type,text}] 数组）。
 *
 * @param string|array<int|string, mixed>|null $content
 */
function wanyesea_ai_extract_openai_message_text_content($content) {
    if (is_string($content)) {
        return $content;
    }
    if (!is_array($content)) {
        return '';
    }

    $text = '';
    foreach ($content as $part) {
        if (is_string($part)) {
            $text .= $part;
            continue;
        }
        if (is_array($part) && isset($part['text'])) {
            $text .= (string) $part['text'];
        }
    }

    return $text;
}

/**
 * 解析 GLiNER-PII chat/completions 返回的 JSON 内容。
 *
 * @return array{total_entities: int, entities: list<array<string, mixed>>, tagged_text: string, formatted: string}|null
 */
function wanyesea_ai_parse_nvidia_gliner_pii_response($raw) {
    $raw  = trim((string) $raw);
    $data = json_decode($raw, true);

    if (!is_array($data) || (!array_key_exists('tagged_text', $data) && !array_key_exists('entities', $data))) {
        return null;
    }

    $entities = isset($data['entities']) && is_array($data['entities']) ? $data['entities'] : array();

    return array(
        'total_entities' => (int) ($data['total_entities'] ?? count($entities)),
        'entities'       => $entities,
        'tagged_text'    => (string) ($data['tagged_text'] ?? ''),
        'formatted'      => wanyesea_ai_format_nvidia_gliner_pii_text($raw),
    );
}

/**
 * 将 GLiNER-PII JSON 转为可读文本（测试页与 generate_text 展示）。
 */
function wanyesea_ai_format_nvidia_gliner_pii_text($raw) {
    $parsed = wanyesea_ai_parse_nvidia_gliner_pii_response($raw);
    if ($parsed === null) {
        return (string) $raw;
    }

    $lines   = array();
    $lines[] = '标注文本：' . $parsed['tagged_text'];
    $lines[] = '实体数量：' . $parsed['total_entities'];

    if ($parsed['entities'] !== array()) {
        $lines[] = '检测到的实体：';
        foreach ($parsed['entities'] as $entity) {
            if (!is_array($entity)) {
                continue;
            }
            $score = isset($entity['score']) ? round((float) $entity['score'], 3) : null;
            $lines[] = sprintf(
                '- [%s] %s（%s–%s%s）',
                (string) ($entity['label'] ?? '?'),
                (string) ($entity['text'] ?? ''),
                (string) ($entity['start'] ?? '?'),
                (string) ($entity['end'] ?? '?'),
                $score !== null ? '，置信度 ' . $score : ''
            );
        }
    } else {
        $lines[] = '未检测到实体。';
    }

    return implode("\n", $lines);
}

/**
 * 写文章等场景使用的对话模型 ID（排除 GLiNER 等 NIM 抽取模型）。
 *
 * @param list<string> $model_ids
 * @return list<string>
 */
function wanyesea_ai_filter_chat_text_model_ids(array $model_ids) {
    return array_values(array_filter($model_ids, function ($model_id) {
        return !wanyesea_ai_is_nvidia_nim_entity_extraction_model($model_id);
    }));
}

/**
 * 某自定义厂商「已知可用」的文本模型 ID（按可信度排序）。
 *
 * 为什么要这个函数：原先各处都只看 `preferred_model_hint` 这一个写死的字符串，
 * 于是厂商下线/改名一个模型，整个插件就只认那个不存在的 ID —— 真实模型全被
 * 挡在门外（`wanyesea_ai_text_developer_model_pair_is_allowed()` 只认 hint 表里的
 * 键，管理员在开发者模式里选任何真实模型都会被清成那个死 ID）。
 *
 * 模型 ID 优先来自管理员在「厂商设置 → 模型」里勾选启用、且元数据声明支持
 * 文本输出的模型。模型库为空时退回 Connector 配置里的默认模型；没有 Key 时
 * 仍返回空数组，由调用方按“未知”处理。
 *
 * **只读本地选项，不发 HTTP**：这个函数会从「读取开发者选项」这条热路径上被调到，
 * 在那里探测 `/models` 会让每次读设置都等一次网络。
 *
 * 返回空数组表示「不知道有哪些模型」，而不是「没有可用模型」。调用方必须区分这两者：
 * 拿不到信息时不要拿它当白名单去拒绝，否则就会重演「厂商下线一个模型、真实模型全被拒」。
 *
 * @param string $provider_id
 * @return list<string>
 */
function wanyesea_ai_custom_provider_known_text_model_ids($provider_id) {
    $provider_id = sanitize_key((string) $provider_id);

    if ($provider_id === '') {
        return array();
    }

    if (function_exists('wanyesea_ai_get_custom_connector_api_key_resolved')
        && wanyesea_ai_get_custom_connector_api_key_resolved($provider_id) === '') {
        return array();
    }

    $ids          = array();
    $has_library  = class_exists('WanYesea_AI_Provider_Models')
        && WanYesea_AI_Provider_Models::has_data($provider_id);

    if ($has_library) {
        $ids = WanYesea_AI_Provider_Models::active_ids($provider_id, 'text');
    }

    /*
     * 只有模型库完全没有数据时才回退配置默认值。
     *
     * 模型库有数据但管理员取消了全部文本模型勾选，是明确的“没有可用模型”；
     * 此时不能再把 preferred_model_hint 加回来，否则会绕过管理员的禁用选择。
     */
    if (!$has_library && class_exists('WanYesea_AI_Custom_Connectors')) {
        $defs = WanYesea_AI_Custom_Connectors::definitions();
        $def  = isset($defs[$provider_id]) && is_array($defs[$provider_id])
            ? $defs[$provider_id]
            : array();

        $fallback = '';
        if (!empty($def['preferred_model_hint'])) {
            $fallback = trim((string) $def['preferred_model_hint']);
        } elseif (!empty($def['default_model'])) {
            $fallback = trim((string) $def['default_model']);
        }

        if ($fallback !== '') {
            $ids = array($fallback);
        }
    }

    $ids = array_values(array_unique(array_filter(array_map('strval', $ids), function ($id) {
        return $id !== '' && !wanyesea_ai_is_nvidia_nim_entity_extraction_model($id);
    })));

    return apply_filters('wanyesea_ai_custom_provider_known_text_model_ids', $ids, $provider_id);
}

/**
 * 自定义 Provider 的静态文本模型表（/models 被跳过或失败时写入 Registry）。
 *
 * 这张表是「没有网络、也不能读模型库时」的最后兜底，所以只放**已知存在**的模型。
 * 早先只放 `preferred_model_hint` 一个，一旦厂商下线它，整张表就只剩一个死 ID ——
 * 而这张表同时被当成「允许哪些模型」的白名单（见
 * `wanyesea_ai_text_developer_model_pair_is_allowed()`），后果是真实模型全被拒绝。
 *
 * @return array<string, ModelMetadata>
 */
function wanyesea_ai_custom_provider_text_models_fallback_map($provider_id) {
    $provider_id = sanitize_key((string) $provider_id);

    if (!function_exists('wanyesea_ai_get_custom_connector_api_key_resolved')
        || wanyesea_ai_get_custom_connector_api_key_resolved($provider_id) === '') {
        return array();
    }

    if (!class_exists('WanYesea_AI_Custom_Connectors')
        || !WanYesea_AI_Custom_Connectors::is_custom_provider($provider_id)) {
        return array();
    }

    $ids = wanyesea_ai_custom_provider_known_text_model_ids($provider_id);

    if ($ids === array()) {
        return array();
    }

    $map = array();
    foreach ($ids as $model_id) {
        $model_data = WanYesea_AI_Provider_Models::get_model($provider_id, $model_id);
        $model_data = is_array($model_data) ? $model_data : array('id' => $model_id);
        $map[$model_id] = new ModelMetadata(
            $model_id,
            (string) ($model_data['name'] ?? $model_id),
            array(CapabilityEnum::textGeneration(), CapabilityEnum::chatHistory()),
            wanyesea_ai_openai_compatible_chat_text_model_options(
                wanyesea_ai_openai_compatible_model_supports_image_input($model_data, $provider_id),
                $model_data
            )
        );
    }

    return apply_filters('wanyesea_ai_custom_provider_text_models_fallback_map', $map, $provider_id);
}

/**
 * 自定义 Connector 的默认文本模型 ID（不触发 /models）。
 *
 * 只返回管理员在厂商设置里勾选启用的第一个文本模型。
 */
function wanyesea_ai_get_text_model_hint_for_provider($provider_id) {
    $provider_id = sanitize_key((string) $provider_id);

    if ($provider_id === '') {
        return '';
    }

    if (function_exists('wanyesea_ai_custom_provider_known_text_model_ids')) {
        $known = wanyesea_ai_custom_provider_known_text_model_ids($provider_id);
        if ($known !== array()) {
            return (string) $known[0];
        }
    }

    return '';
}

/**
 * 自定义 Connector 的 Provider 类名。
 *
 * @return class-string<WanYesea_AI_Custom_Api_Provider_Base>|null
 */
function wanyesea_ai_custom_provider_class_for_id($provider_id) {
    $provider_id = sanitize_key((string) $provider_id);

    if (!class_exists('WanYesea_AI_Custom_Ai_Providers')) {
        return null;
    }

    foreach (WanYesea_AI_Custom_Ai_Providers::provider_classes() as $class_name) {
        if (!is_string($class_name) || !class_exists($class_name)) {
            continue;
        }
        if ($class_name::providerId() === $provider_id) {
            return $class_name;
        }
    }

    return null;
}

/**
 * 用 hint / 所选模型 ID 构建自定义 Connector 文本模型并写入 Registry（不依赖 GET /models）。
 *
 * @return \WordPress\AiClient\Providers\Models\Contracts\ModelInterface|null
 */
function wanyesea_ai_create_custom_text_model_for_id($provider_id, $model_id) {
    $provider_id = sanitize_key((string) $provider_id);
    $model_id    = function_exists('wanyesea_ai_normalize_model_id')
        ? wanyesea_ai_normalize_model_id($model_id)
        : trim((string) $model_id);

    if ($provider_id === '' || $model_id === ''
        || wanyesea_ai_is_nvidia_nim_entity_extraction_model($model_id)) {
        return null;
    }

    if (!class_exists('WanYesea_AI_Custom_Connectors')
        || !WanYesea_AI_Custom_Connectors::is_custom_provider($provider_id)) {
        return null;
    }

    $provider_class = wanyesea_ai_custom_provider_class_for_id($provider_id);
    if ($provider_class === null || !class_exists('WanYesea_AI_OpenAi_Compatible_Text_Generation_Model')) {
        return null;
    }

    try {
        $model_data = class_exists('WanYesea_AI_Provider_Models')
            ? WanYesea_AI_Provider_Models::get_model($provider_id, $model_id)
            : null;
        $model_data = is_array($model_data) ? $model_data : array('id' => $model_id);
        $options    = wanyesea_ai_openai_compatible_chat_text_model_options(
            wanyesea_ai_openai_compatible_model_supports_image_input($model_data, $provider_id),
            $model_data
        );

        $metadata = new ModelMetadata(
            $model_id,
            $model_id,
            array(CapabilityEnum::textGeneration(), CapabilityEnum::chatHistory()),
            $options
        );

        $model = new WanYesea_AI_OpenAi_Compatible_Text_Generation_Model(
            $metadata,
            $provider_class::metadata(),
            $provider_class
        );

        if (class_exists('WordPress\AiClient\AiClient')) {
            WordPress\AiClient\AiClient::defaultRegistry()->bindModelDependencies($model);
        }

        return $model;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * OpenAI 兼容对话模型的 SupportedOption。
 *
 * 采样参数、工具与结构化输出选项只根据 /models 元数据声明生成；没有元数据时
 * 不添加相应选项，避免把厂商不支持的参数发给接口。
 *
 * @return list<SupportedOption>
 */
function wanyesea_ai_openai_compatible_chat_text_model_options($include_image_input = false, array $model_data = array()) {
    $input_modalities = array(array(ModalityEnum::text()));
    if ($include_image_input) {
        $input_modalities[] = array(ModalityEnum::text(), ModalityEnum::image());
        $input_modalities[] = array(ModalityEnum::image());
    }

    $sampling = wanyesea_ai_model_string_list($model_data['supported_sampling_parameters'] ?? array());
    $features = wanyesea_ai_model_string_list($model_data['supported_features'] ?? array());

    $options = array(
        new SupportedOption(OptionEnum::systemInstruction()),
        new SupportedOption(OptionEnum::inputModalities(), $input_modalities),
        new SupportedOption(OptionEnum::outputModalities(), array(array(ModalityEnum::text()))),
        new SupportedOption(OptionEnum::customOptions()),
    );

    $option_by_sampling_key = array(
        'temperature'       => OptionEnum::temperature(),
        'top_p'             => OptionEnum::topP(),
        'top_k'             => OptionEnum::topK(),
        'stop'              => OptionEnum::stopSequences(),
        'presence_penalty'  => OptionEnum::presencePenalty(),
        'frequency_penalty' => OptionEnum::frequencyPenalty(),
    );
    foreach ($option_by_sampling_key as $key => $option) {
        if (in_array($key, $sampling, true)) {
            $options[] = new SupportedOption($option);
        }
    }
    if (!empty($model_data['max_output_length']) || in_array('max_tokens', $sampling, true)) {
        $options[] = new SupportedOption(OptionEnum::maxTokens());
    }
    if (in_array('tools', $features, true)) {
        $options[] = new SupportedOption(OptionEnum::functionDeclarations());
    }
    if (in_array('json_mode', $features, true) || in_array('json_schema', $features, true)) {
        $options[] = new SupportedOption(OptionEnum::outputMimeType());
        $options[] = new SupportedOption(OptionEnum::outputSchema());
    }

    return $options;
}

/**
 * 合并文本与图像能力，保证同一个模型 ID 只产生一份元数据。
 *
 * @param list<SupportedOption> $text_options
 * @param list<SupportedOption> $image_options
 * @return list<SupportedOption>
 */
function wanyesea_ai_merge_openai_compatible_text_image_options(array $text_options, array $image_options) {
    $options = array();
    foreach (array_merge($text_options, $image_options) as $option) {
        if (!$option instanceof SupportedOption) {
            continue;
        }
        $options[$option->getName()->value] = $option;
    }

    $options[OptionEnum::inputModalities()->value] = new SupportedOption(
        OptionEnum::inputModalities(),
        array(
            array(ModalityEnum::text()),
            array(ModalityEnum::text(), ModalityEnum::image()),
            array(ModalityEnum::image()),
        )
    );
    $options[OptionEnum::outputModalities()->value] = new SupportedOption(
        OptionEnum::outputModalities(),
        array(
            array(ModalityEnum::text()),
            array(ModalityEnum::image()),
        )
    );

    return array_values($options);
}

/**
 * 自定义 Connector 是否有任一模型声明支持图像输入。
 */
function wanyesea_ai_custom_provider_supports_vision_input($provider_id) {
    $provider_id = sanitize_key((string) $provider_id);

    if ($provider_id === '' || !class_exists('WanYesea_AI_Provider_Models')) {
        return false;
    }

    foreach (WanYesea_AI_Provider_Models::active_models($provider_id) as $model) {
        if (wanyesea_ai_openai_compatible_model_supports_image_input($model, $provider_id)) {
            return true;
        }
    }

    return false;
}

/**
 * 模型元数据是否声明支持图像输入（Alt 文本等）。
 */
function wanyesea_ai_model_metadata_supports_image_input($metadata) {
    if (!$metadata instanceof ModelMetadata) {
        return false;
    }

    foreach ($metadata->getSupportedOptions() as $option) {
        if (!$option->getName()->isInputModalities()) {
            continue;
        }
        foreach ($option->getSupportedValues() as $combination) {
            if (!is_array($combination)) {
                continue;
            }
            foreach ($combination as $modality) {
                if ($modality instanceof ModalityEnum && $modality->isImage()) {
                    return true;
                }
            }
        }
    }

    return false;
}

/**
 * Alt 文本等场景使用的视觉模型 ID（不触发 /models）。
 *
 * 只从模型库中查找声明了图像输入的已启用模型。
 */
function wanyesea_ai_get_vision_model_hint_for_provider($provider_id) {
    $provider_id = sanitize_key((string) $provider_id);

    if ($provider_id === '' || !class_exists('WanYesea_AI_Provider_Models')) {
        return '';
    }
    foreach (WanYesea_AI_Provider_Models::active_models($provider_id) as $model) {
        if (in_array('text', (array) ($model['capabilities'] ?? array()), true)
            && wanyesea_ai_openai_compatible_model_supports_image_input($model, $provider_id)) {
            return (string) $model['id'];
        }
    }

    return '';
}

/**
 * /models 条目是否明确支持文本输出。
 *
 * @param array<string, mixed> $model_data
 */
function wanyesea_ai_openai_compatible_model_supports_text_output($model_data, $provider_id = '') {
    if (!is_array($model_data)) {
        return false;
    }

    if (!empty($model_data['output_modalities']) && is_array($model_data['output_modalities'])) {
        foreach ($model_data['output_modalities'] as $modality) {
            if (strtolower((string) $modality) === 'text') {
                return true;
            }
        }

        return false;
    }

    if (class_exists('WanYesea_AI_Provider_Models')) {
        $permission = WanYesea_AI_Provider_Models::normalize_permission_map($model_data);
        foreach (array('allow_chat', 'allow_completion', 'allow_character') as $key) {
            if (!empty($permission[$key])) {
                return true;
            }
        }
        // Explicit permission metadata is authoritative even when it denies chat.
        if ($permission !== array()) {
            return false;
        }
    }

    $model_id = '';
    if (!empty($model_data['id'])) {
        $model_id = (string) $model_data['id'];
    } elseif (!empty($model_data['model'])) {
        $model_id = (string) $model_data['model'];
    }

    if ($model_id !== '' && class_exists('WanYesea_AI_Provider_Models')) {
        $capabilities = WanYesea_AI_Provider_Models::infer_capabilities_for_provider($provider_id, $model_id);
        if (in_array('text', $capabilities, true) || in_array('vision', $capabilities, true)) {
            return true;
        }
    }

    return false;
}

/**
 * 规范化模型元数据中的字符串列表。
 *
 * @param mixed $value
 * @return list<string>
 */
function wanyesea_ai_model_string_list($value) {
    if (is_string($value)) {
        $value = preg_split('/[\s,]+/', $value);
    }
    if (!is_array($value)) {
        return array();
    }

    $out = array();
    foreach ($value as $item) {
        if (is_string($item) || is_numeric($item)) {
            $item = sanitize_key((string) $item);
            if ($item !== '') {
                $out[] = $item;
            }
        }
    }

    return array_values(array_unique($out));
}

/**
 * 模型元数据是否声明某个能力特性。
 *
 * @param array<string, mixed> $model_data
 */
function wanyesea_ai_model_data_has_feature(array $model_data, $feature) {
    return in_array(sanitize_key((string) $feature), wanyesea_ai_model_string_list($model_data['supported_features'] ?? array()), true);
}

/**
 * 模型元数据是否明确允许指定采样参数。
 *
 * @param array<string, mixed> $model_data
 */
function wanyesea_ai_model_data_supports_sampling(array $model_data, $parameter) {
    $parameters = wanyesea_ai_model_string_list($model_data['supported_sampling_parameters'] ?? array());

    return in_array(sanitize_key((string) $parameter), $parameters, true);
}

/**
 * 从模型库读取完整模型元数据。
 *
 * @return array<string, mixed>
 */
function wanyesea_ai_model_data_for_provider_model($provider_id, $model_id) {
    if (class_exists('WanYesea_AI_Provider_Models')) {
        $model = WanYesea_AI_Provider_Models::get_model($provider_id, $model_id);
        if (is_array($model)) {
            return $model;
        }
    }

    return array('id' => (string) $model_id);
}

/**
 * 模型是否明确声明支持工具调用。
 */
function wanyesea_ai_model_supports_tools($provider_id, $model_id) {
    return wanyesea_ai_model_data_has_feature(
        wanyesea_ai_model_data_for_provider_model($provider_id, $model_id),
        'tools'
    );
}

/**
 * 模型是否明确声明支持 json_schema。
 */
function wanyesea_ai_model_supports_json_schema($provider_id, $model_id) {
    return wanyesea_ai_model_data_has_feature(
        wanyesea_ai_model_data_for_provider_model($provider_id, $model_id),
        'json_schema'
    );
}

/**
 * 模型是否明确声明支持 json_mode。
 */
function wanyesea_ai_model_supports_json_mode($provider_id, $model_id) {
    return wanyesea_ai_model_data_has_feature(
        wanyesea_ai_model_data_for_provider_model($provider_id, $model_id),
        'json_mode'
    );
}

/**
 * 按模型元数据裁剪请求参数。
 *
 * @param array<string, mixed> $params
 * @return array<string, mixed>
 */
function wanyesea_ai_filter_text_params_by_model_metadata(array $params, $provider_id, $model_id, $config = null) {
    $model_data = wanyesea_ai_model_data_for_provider_model($provider_id, $model_id);
    $sampling   = wanyesea_ai_model_string_list($model_data['supported_sampling_parameters'] ?? array());

    $parameter_keys = array(
        'temperature'       => 'temperature',
        'top_p'             => 'top_p',
        'stop'              => 'stop',
        'presence_penalty'  => 'presence_penalty',
        'frequency_penalty' => 'frequency_penalty',
        'logprobs'          => 'logprobs',
        'top_logprobs'      => 'top_logprobs',
    );
    foreach ($parameter_keys as $key => $param) {
        if (!in_array($key, $sampling, true)) {
            unset($params[$param]);
        }
    }
    if (empty($model_data['max_output_length']) && !in_array('max_tokens', $sampling, true)) {
        unset($params['max_tokens']);
    }
    if (!in_array('n', $sampling, true) && empty($model_data['candidate_count'])) {
        unset($params['n']);
    }
    if (!wanyesea_ai_model_data_has_feature($model_data, 'tools')) {
        unset($params['tools']);
    }

    if (array_key_exists('response_format', $params)) {
        if (wanyesea_ai_model_data_has_feature($model_data, 'json_schema')) {
            // prepareResponseFormatParam() 已按 json_schema 构建。
        } elseif (wanyesea_ai_model_data_has_feature($model_data, 'json_mode')) {
            $params['response_format'] = array('type' => 'json_object');
        } else {
            unset($params['response_format']);
        }
    }

    if (in_array('top_k', $sampling, true) && is_object($config) && method_exists($config, 'getTopK')) {
        $top_k = $config->getTopK();
        if ($top_k !== null) {
            $params['top_k'] = $top_k;
        }
    }

    return $params;
}

/**
 * /models 条目是否声明支持图像输入（视觉模型，用于 Alt 文本等场景）。
 *
 * 与 wanyesea_ai_openai_compatible_model_supports_text_output() 成对使用，
 * 判定依据同为中转返回的 input_modalities 字段；字段缺失时保守返回 false。
 *
 * @param array<string, mixed> $model_data /models 返回的单个模型条目。
 * @return bool
 */
function wanyesea_ai_openai_compatible_model_supports_image_input($model_data, $provider_id = '') {
    if (!is_array($model_data)) {
        return false;
    }

    if (!empty($model_data['input_modalities']) && is_array($model_data['input_modalities'])) {
        foreach ($model_data['input_modalities'] as $modality) {
            if (strtolower((string) $modality) === 'image') {
                return true;
            }
        }

        // Explicit input modalities without image mean no vision input.
        return false;
    }

    if (in_array('vision', (array) ($model_data['capabilities'] ?? array()), true)) {
        return true;
    }

    $model_id = '';
    if (!empty($model_data['id'])) {
        $model_id = (string) $model_data['id'];
    } elseif (!empty($model_data['model'])) {
        $model_id = (string) $model_data['model'];
    }

    if ($model_id !== ''
        && class_exists('WanYesea_AI_Provider_Models')
        && in_array(
            'vision',
            WanYesea_AI_Provider_Models::infer_capabilities_for_provider($provider_id, $model_id),
            true
        )) {
        return true;
    }

    return false;
}

/**
 * 自定义 Connector 解析后的 API Key（本插件选项 → Connectors 选项）。
 */
function wanyesea_ai_get_custom_connector_api_key_resolved($provider_id) {
    if (!class_exists('WanYesea_AI_Custom_Connectors')) {
        return '';
    }

    $provider_id = sanitize_key((string) $provider_id);
    $key         = WanYesea_AI_Custom_Connectors::get_api_key($provider_id);
    if ($key !== '') {
        return $key;
    }

    $wp_option = WanYesea_AI_Custom_Connectors::wp_option_name($provider_id);
    if ($wp_option !== '') {
        $stored = get_option($wp_option, '');
        if (is_string($stored) && trim($stored) !== '') {
            return trim($stored);
        }
    }

    return '';
}

/**
 * 从 /models 响应中解析模型条目列表（兼容 data / models 等字段）。
 *
 * @param array<string, mixed> $response_data
 * @return list<array<string, mixed>>
 */
function wanyesea_ai_parse_openai_compatible_models_payload($response_data) {
    if (!is_array($response_data)) {
        return array();
    }

    foreach (array('data', 'models', 'model_list') as $key) {
        if (!empty($response_data[$key]) && is_array($response_data[$key])) {
            return array_values($response_data[$key]);
        }
    }

    return array();
}

/**
 * 从 hint 静态表构建 [[provider, model], ...]（不发起 HTTP /models）。
 *
 * @return list<array{0: string, 1: string}>
 */
function wanyesea_ai_hints_only_text_model_preferences($provider_id) {
    $provider_id = sanitize_key((string) $provider_id);
    if ($provider_id === '' || !function_exists('wanyesea_ai_custom_provider_text_models_fallback_map')) {
        return array();
    }

    $pairs = array();
    foreach (array_keys(wanyesea_ai_custom_provider_text_models_fallback_map($provider_id)) as $model_id) {
        if ($model_id !== '') {
            $pairs[] = array($provider_id, $model_id);
        }
    }

    return $pairs;
}

/**
 * 文本 Ability REST 执行中是否应跳过 GET /models 探测。
 */
function wanyesea_ai_text_ability_should_skip_models_discovery() {
    return !empty($GLOBALS['wanyesea_ai_text_ability_running']);
}

/**
 * 从 /models 响应中解析端点声明的默认模型 ID（中转网关常见字段）。
 *
 * @param array<string, mixed> $response_data
 * @return string
 */
function wanyesea_ai_parse_openai_compatible_default_model_id($response_data) {
    if (!is_array($response_data)) {
        return '';
    }

    foreach (array('default_model', 'default_model_id', 'default', 'defaultModel') as $key) {
        if (!empty($response_data[$key]) && is_string($response_data[$key])) {
            return trim($response_data[$key]);
        }
    }

    return (string) apply_filters('wanyesea_ai_openai_compatible_default_model_id', '', $response_data);
}

/**
 * 对已发现的模型 ID 排序：端点默认 → 配置提示 → 其余按 /models 返回顺序。
 *
 * @param list<string> $model_ids
 * @return list<string>
 */
function wanyesea_ai_rank_custom_text_model_ids($provider_id, array $model_ids, $endpoint_default = '', $hint = '') {
    $provider_id = sanitize_key((string) $provider_id);
    $model_ids   = array_values(array_unique(array_filter(array_map('strval', $model_ids))));

    if ($model_ids === array()) {
        return array();
    }

    $primary = '';
    if ($endpoint_default !== '' && in_array($endpoint_default, $model_ids, true)) {
        $primary = $endpoint_default;
    } elseif ($hint !== '' && in_array($hint, $model_ids, true)) {
        $primary = $hint;
    } else {
        $primary = $model_ids[0];
    }

    $ordered = array($primary);
    foreach ($model_ids as $model_id) {
        if ($model_id !== $primary) {
            $ordered[] = $model_id;
        }
    }

    $max = (int) apply_filters('wanyesea_ai_custom_text_model_preference_limit', 12, $provider_id);
    if ($max > 0 && count($ordered) > $max) {
        $ordered = array_slice($ordered, 0, $max);
    }

    return apply_filters('wanyesea_ai_rank_custom_text_model_ids', $ordered, $provider_id, $endpoint_default, $hint);
}

/**
 * 从已配置的自定义 Provider 拉取文本模型 ID（顺序与 /models 一致）。
 *
 * @return list<string>
 */
function wanyesea_ai_discover_custom_provider_text_model_ids($provider_id) {
    $provider_id = sanitize_key((string) $provider_id);

    if (wanyesea_ai_text_ability_should_skip_models_discovery()) {
        $pairs = wanyesea_ai_hints_only_text_model_preferences($provider_id);
        return array_map(static function ($pair) {
            return $pair[1];
        }, $pairs);
    }

    if (!class_exists(AiClient::class) || wanyesea_ai_get_custom_connector_api_key_resolved($provider_id) === '') {
        return array();
    }

    try {
        $registry = AiClient::defaultRegistry();
    } catch (Throwable $e) {
        return array();
    }

    if (!$registry->hasProvider($provider_id)) {
        return array();
    }

    try {
        if (!$registry->isProviderConfigured($provider_id)) {
            return array();
        }
    } catch (Throwable $e) {
        return array();
    }

    try {
        $requirements = new ModelRequirements(array(CapabilityEnum::textGeneration()), array());
        $metadata_list = $registry->findProviderModelsMetadataForSupport($provider_id, $requirements);
    } catch (Throwable $e) {
        return array();
    }

    $ids = array();
    foreach ($metadata_list as $metadata) {
        if ($metadata instanceof ModelMetadata) {
            $ids[] = $metadata->getId();
        }
    }

    $ids = wanyesea_ai_filter_chat_text_model_ids($ids);

    return apply_filters('wanyesea_ai_discovered_custom_text_model_ids', $ids, $provider_id);
}

/**
 * 构建自定义 Provider 的文本生成模型优先列表 [[provider, model], ...]。
 *
 * @return list<array{0: string, 1: string}>
 */
function wanyesea_ai_get_custom_provider_text_model_preferences($provider_id) {
    $provider_id = sanitize_key((string) $provider_id);

    if (wanyesea_ai_text_ability_should_skip_models_discovery()) {
        return wanyesea_ai_hints_only_text_model_preferences($provider_id);
    }

    $model_ids   = wanyesea_ai_discover_custom_provider_text_model_ids($provider_id);

    if ($model_ids === array()) {
        return array();
    }

    $defs = class_exists('WanYesea_AI_Custom_Connectors') ? WanYesea_AI_Custom_Connectors::definitions() : array();
    $def  = isset($defs[$provider_id]) && is_array($defs[$provider_id]) ? $defs[$provider_id] : array();

    $hint = '';
    if (!empty($def['preferred_model_hint'])) {
        $hint = trim((string) $def['preferred_model_hint']);
    } elseif (!empty($def['default_model'])) {
        $hint = trim((string) $def['default_model']);
    }

    $endpoint_default = '';
    if (class_exists('WanYesea_AI_OpenAi_Compatible_Model_Metadata_Directory')) {
        $endpoint_default = WanYesea_AI_OpenAi_Compatible_Model_Metadata_Directory::getLastListedDefaultModelId($provider_id);
    }

    $ranked = wanyesea_ai_rank_custom_text_model_ids($provider_id, $model_ids, $endpoint_default, $hint);
    $pairs  = array();

    foreach ($ranked as $model_id) {
        $pairs[] = array($provider_id, $model_id);
    }

    return apply_filters('wanyesea_ai_custom_provider_text_model_preferences', $pairs, $provider_id);
}

/**
 * 解析文本生成 HTTP 超时（须传入 Request，否则 WordPress HTTP 默认 5 秒会触发 cURL 28）。
 *
 * @param WanYesea_AI_OpenAi_Compatible_Text_Generation_Model $model
 */
function wanyesea_ai_resolve_text_request_options($model) {
    $provider_id = '';
    if (method_exists($model, 'providerMetadata')) {
        $provider_id = sanitize_key((string) $model->providerMetadata()->getId());
    }

    $minimum = (float) apply_filters(
        'wanyesea_ai_text_generation_timeout',
        60.0,
        $provider_id
    );

    $options = $model->getRequestOptions();
    if ($options === null) {
        $options = new RequestOptions();
    }

    $current = $options->getTimeout();
    if ($current === null || $current < $minimum) {
        $options->setTimeout($minimum);
    }

    if ($options->getConnectTimeout() === null) {
        $options->setConnectTimeout(30.0);
    }

    return apply_filters('wanyesea_ai_text_generation_request_options', $options, $provider_id, $model);
}

/**
 * GET /models 等无 Model 实例时的默认 RequestOptions。
 */
function wanyesea_ai_default_text_request_options($provider_id = '') {
    $provider_id = sanitize_key((string) $provider_id);
    $minimum     = (float) apply_filters(
        'wanyesea_ai_text_generation_timeout',
        60.0,
        $provider_id
    );

    $options = new RequestOptions();
    $options->setTimeout($minimum);
    $options->setConnectTimeout(30.0);

    return apply_filters('wanyesea_ai_text_generation_request_options', $options, $provider_id, null);
}

/**
 * OpenAI 兼容厂商的模型元数据目录（GET /v1/models + chat/completions）。
 */
final class WanYesea_AI_OpenAi_Compatible_Model_Metadata_Directory extends AbstractOpenAiCompatibleModelMetadataDirectory {

    /** @var array<string, string> */
    private static $last_default_model_by_provider = array();

    /** @var class-string<WanYesea_AI_Custom_Api_Provider_Base> */
    private $provider_class;

    /** @var string */
    private $provider_id;

    /**
     * @param class-string<WanYesea_AI_Custom_Api_Provider_Base> $provider_class
     * @param string                                           $provider_id
     */
    public function __construct($provider_class, $provider_id) {
        $this->provider_class = $provider_class;
        $this->provider_id    = sanitize_key((string) $provider_id);
    }

    public static function getLastListedDefaultModelId($provider_id) {
        $provider_id = sanitize_key((string) $provider_id);
        return isset(self::$last_default_model_by_provider[$provider_id])
            ? self::$last_default_model_by_provider[$provider_id]
            : '';
    }

    protected function createRequest(HttpMethodEnum $method, string $path, array $headers = array(), $data = null): Request {
        return new Request(
            $method,
            call_user_func(array($this->provider_class, 'url'), $path),
            $headers,
            $data,
            wanyesea_ai_default_text_request_options($this->provider_id)
        );
    }

    /**
     * /models 失败时（中转异常、网络超时等）对已配置密钥的 SenseNova 返回静态模型表，避免出图能力被判定为不可用。
     *
     * @return array<string, ModelMetadata>
     */
    protected function sendListModelsRequest(): array {
        return $this->filter_enabled_metadata_map($this->sendListModelsRequestUnfiltered());
    }

    /**
     * 勾选过滤：模型库里没有该厂商数据时是空操作。
     *
     * @param array<string, ModelMetadata> $map
     * @return array<string, ModelMetadata>
     */
    private function filter_enabled_metadata_map(array $map) {
        if (!class_exists('WanYesea_AI_Provider_Models') || !WanYesea_AI_Provider_Models::has_data($this->provider_id)) {
            return $map;
        }

        $out = array();
        foreach ($map as $id => $metadata) {
            $model_id = $metadata instanceof ModelMetadata ? $metadata->getId() : (string) $id;
            if (WanYesea_AI_Provider_Models::is_enabled($this->provider_id, $model_id)) {
                $out[$id] = $metadata;
            }
        }

        return $out;
    }

    /**
     * @return array<string, ModelMetadata>
     */
    private function sendListModelsRequestUnfiltered(): array {
        if (!empty($GLOBALS['wanyesea_ai_text_ability_running'])
            && function_exists('wanyesea_ai_custom_provider_text_models_fallback_map')
            && function_exists('wanyesea_ai_get_connector_api_key_resolved')
            && wanyesea_ai_get_connector_api_key_resolved($this->provider_id) !== '') {
            $text_fallback = wanyesea_ai_custom_provider_text_models_fallback_map($this->provider_id);
            if ($text_fallback !== array()) {
                return $text_fallback;
            }
        }

        if (function_exists('wanyesea_ai_editor_ai_image_flow_is_active')
            && wanyesea_ai_editor_ai_image_flow_is_active()) {
            if (function_exists('wanyesea_ai_custom_provider_models_fallback_map')
                && function_exists('wanyesea_ai_get_connector_api_key_resolved')
                && wanyesea_ai_get_connector_api_key_resolved($this->provider_id) !== '') {
                $fallback = wanyesea_ai_custom_provider_models_fallback_map($this->provider_id);
                if ($fallback !== array()) {
                    return $fallback;
                }
            }
            if (function_exists('wanyesea_ai_custom_provider_text_models_fallback_map')) {
                $text_fallback = wanyesea_ai_custom_provider_text_models_fallback_map($this->provider_id);
                if ($text_fallback !== array()) {
                    return $text_fallback;
                }
            }

            return array();
        }

        if (function_exists('wanyesea_ai_image_generation_rest_is_active')
            && wanyesea_ai_image_generation_rest_is_active()
            && function_exists('wanyesea_ai_text_only_custom_provider_ids')
            && in_array($this->provider_id, wanyesea_ai_text_only_custom_provider_ids(), true)) {
            $text_fallback = function_exists('wanyesea_ai_custom_provider_text_models_fallback_map')
                ? wanyesea_ai_custom_provider_text_models_fallback_map($this->provider_id)
                : array();
            if ($text_fallback !== array()) {
                return $text_fallback;
            }

            return array();
        }

        if (function_exists('wanyesea_ai_custom_provider_models_fallback_map')
            && function_exists('wanyesea_ai_get_connector_api_key_resolved')
            && wanyesea_ai_get_connector_api_key_resolved($this->provider_id) !== '') {
            $fallback = wanyesea_ai_custom_provider_models_fallback_map($this->provider_id);
            if ($fallback !== array()) {
                return $fallback;
            }
        }

        if (function_exists('wanyesea_ai_custom_provider_text_models_fallback_map')
            && function_exists('wanyesea_ai_get_connector_api_key_resolved')
            && wanyesea_ai_get_connector_api_key_resolved($this->provider_id) !== '') {
            $text_only_ids = function_exists('wanyesea_ai_text_only_custom_provider_ids')
                ? wanyesea_ai_text_only_custom_provider_ids()
                : array();
            if (in_array($this->provider_id, $text_only_ids, true)) {
                $text_fallback = wanyesea_ai_custom_provider_text_models_fallback_map($this->provider_id);
                if ($text_fallback !== array()) {
                    return $text_fallback;
                }
            }
        }

        try {
            return parent::sendListModelsRequest();
        } catch (Throwable $e) {
            if (function_exists('wanyesea_ai_custom_provider_text_models_fallback_map')) {
                $text_fallback = wanyesea_ai_custom_provider_text_models_fallback_map($this->provider_id);
                if ($text_fallback !== array()) {
                    return $text_fallback;
                }
            }

            $fallback = wanyesea_ai_custom_provider_models_fallback_map($this->provider_id);
            if ($fallback !== array()) {
                return $fallback;
            }

            throw $e;
        }
    }

    protected function parseResponseToModelMetadataList(Response $response): array {
        $models = $this->parseResponseToModelMetadataListUnfiltered($response);
        if (!class_exists('WanYesea_AI_Provider_Models') || !WanYesea_AI_Provider_Models::has_data($this->provider_id)) {
            return $models;
        }

        $out = array();
        foreach ($models as $metadata) {
            if ($metadata instanceof ModelMetadata
                && WanYesea_AI_Provider_Models::is_enabled($this->provider_id, $metadata->getId())) {
                $out[] = $metadata;
            }
        }

        return $out;
    }

    /**
     * @return list<ModelMetadata>
     */
    private function parseResponseToModelMetadataListUnfiltered(Response $response): array {
        $response_data = $response->getData();
        $items         = wanyesea_ai_parse_openai_compatible_models_payload($response_data);

        if ($items === array()) {
            throw ResponseException::fromMissingData($this->provider_id, 'data');
        }

        $endpoint_default = wanyesea_ai_parse_openai_compatible_default_model_id($response_data);
        self::$last_default_model_by_provider[$this->provider_id] = $endpoint_default;

        $capabilities = array(
            CapabilityEnum::textGeneration(),
            CapabilityEnum::chatHistory(),
        );

        $models = array();
        foreach ($items as $model_data) {
            if (!is_array($model_data)) {
                continue;
            }
            $model_id = '';
            if (!empty($model_data['id'])) {
                $model_id = (string) $model_data['id'];
            } elseif (!empty($model_data['model'])) {
                $model_id = (string) $model_data['model'];
            }
            if ($model_id === ''
                || wanyesea_ai_should_skip_openai_compatible_model($model_id)
                || !wanyesea_ai_openai_compatible_model_supports_text_output($model_data, $this->provider_id)) {
                continue;
            }
            if ($endpoint_default === '' && !empty($model_data['default']) && filter_var($model_data['default'], FILTER_VALIDATE_BOOLEAN)) {
                $endpoint_default = $model_id;
                self::$last_default_model_by_provider[$this->provider_id] = $model_id;
            }
            /*
             * 能力集合必须按模型逐个计算：视觉能力取决于该条目是否声明
             * input_modalities 含 image。此前在循环外计算，引用的 $model_data
             * 尚未定义，导致所有模型都被当作纯文本模型。
             */
            $options = wanyesea_ai_openai_compatible_chat_text_model_options(
                wanyesea_ai_openai_compatible_model_supports_image_input($model_data, $this->provider_id),
                $model_data
            );

            $models[$model_id] = new ModelMetadata(
                $model_id,
                isset($model_data['name']) ? (string) $model_data['name'] : $model_id,
                $capabilities,
                $options
            );
        }

        if (function_exists('wanyesea_ai_build_openai_compatible_image_model_metadata')) {
            foreach (wanyesea_ai_build_openai_compatible_image_model_metadata($items, $this->provider_id) as $image_metadata) {
                if (!$image_metadata instanceof ModelMetadata) {
                    continue;
                }
                $model_id = $image_metadata->getId();
                if (isset($models[$model_id])) {
                    $text_metadata = $models[$model_id];
                    $models[$model_id] = new ModelMetadata(
                        $model_id,
                        $text_metadata->getName(),
                        array(CapabilityEnum::textGeneration(), CapabilityEnum::chatHistory(), CapabilityEnum::imageGeneration()),
                        wanyesea_ai_merge_openai_compatible_text_image_options(
                            $text_metadata->getSupportedOptions(),
                            $image_metadata->getSupportedOptions()
                        )
                    );
                } else {
                    $models[$model_id] = $image_metadata;
                }
            }
        }

        if ($models === array()) {
            throw ResponseException::fromMissingData($this->provider_id, 'data');
        }

        return array_values($models);
    }
}

/**
 * 从助手回复中提取 JSON（含 ```json 代码块）。
 */
function wanyesea_ai_extract_json_payload_from_text($content) {
    $content = trim((string) $content);
    if ($content === '') {
        return '';
    }

    if (preg_match('/```(?:json)?\s*([\s\S]*?)\s*```/i', $content, $matches)) {
        $content = trim($matches[1]);
    }

    if ($content !== '' && ($content[0] === '{' || $content[0] === '[')) {
        return $content;
    }

    $object_pos = strpos($content, '{');
    $array_pos  = strpos($content, '[');
    $start      = false;
    if ($object_pos !== false && $array_pos !== false) {
        $start = min($object_pos, $array_pos);
    } elseif ($object_pos !== false) {
        $start = $object_pos;
    } elseif ($array_pos !== false) {
        $start = $array_pos;
    }

    if ($start === false) {
        return '';
    }

    $candidate  = trim(substr($content, $start));
    $last_object = strrpos($candidate, '}');
    $last_array  = strrpos($candidate, ']');
    $end         = false;
    if ($last_object !== false && $last_array !== false) {
        $end = max($last_object, $last_array);
    } elseif ($last_object !== false) {
        $end = $last_object;
    } elseif ($last_array !== false) {
        $end = $last_array;
    }

    return $end === false ? '' : trim(substr($candidate, 0, $end + 1));
}

/**
 * 判断 JSON 列表是否为内容分类的 suggestions 条目。
 *
 * @param array<mixed> $items
 */
function wanyesea_ai_looks_like_taxonomy_suggestions_list(array $items) {
    if ($items === array()) {
        return false;
    }

    foreach ($items as $item) {
        if (!is_array($item) || empty($item['term'])) {
            return false;
        }
    }

    return true;
}

/**
 * 将松散 JSON 规范为 Ability 期望格式。
 */
function wanyesea_ai_normalize_structured_json_text($content) {
    $content = trim((string) $content);
    if ($content === '') {
        return $content;
    }

    $json = wanyesea_ai_extract_json_payload_from_text($content);
    if ($json === '') {
        return $content;
    }

    $decoded = json_decode($json, true);
    if (!is_array($decoded)) {
        return $content;
    }

    if (array_is_list($decoded) && wanyesea_ai_looks_like_taxonomy_suggestions_list($decoded)) {
        $encoded = wp_json_encode(array('suggestions' => $decoded), JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? $encoded : $content;
    }

    if (isset($decoded['suggestions']) && is_array($decoded['suggestions'])) {
        $encoded = wp_json_encode($decoded, JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? $encoded : $content;
    }

    return $json;
}

/**
 * 规范化 chat/completions 结构化 JSON 回复（SenseNova 常返回数组或 markdown 包裹的 JSON）。
 */
function wanyesea_ai_normalize_openai_compatible_structured_json_response(Response $response) {
    $response_data = $response->getData();
    if (!is_array($response_data) || empty($response_data['choices']) || !is_array($response_data['choices'])) {
        return $response;
    }

    $changed = false;
    foreach ($response_data['choices'] as $index => $choice) {
        if (!is_array($choice) || empty($choice['message']) || !is_array($choice['message'])) {
            continue;
        }

        $message_content = isset($choice['message']['content']) && is_string($choice['message']['content'])
            ? trim($choice['message']['content'])
            : '';
        if ($message_content === '') {
            continue;
        }

        $normalized = wanyesea_ai_normalize_structured_json_text($message_content);
        if ($normalized !== $message_content) {
            $response_data['choices'][$index]['message']['content'] = $normalized;
            $changed = true;
        }
    }

    if (!$changed) {
        return $response;
    }

    $body = wp_json_encode($response_data);

    return is_string($body)
        ? new Response($response->getStatusCode(), $response->getHeaders(), $body)
        : $response;
}

/**
 * 将 ModelConfig 中的 outputSchema 转为 OpenAI 兼容的 response_format。
 * WordPress AI Client 传入的是裸 JSON Schema（无 name）。
 *
 * @param array<string, mixed>|null $output_schema
 * @param string                    $fallback_name
 * @return array<string, mixed>
 */
function wanyesea_ai_prepare_openai_compatible_response_format(
    ?array $output_schema,
    $fallback_name = 'structured_output'
) {
    if (!is_array($output_schema) || $output_schema === array()) {
        return array('type' => 'json_object');
    }

    if (isset($output_schema['name'], $output_schema['schema']) && is_array($output_schema['schema'])) {
        $envelope = $output_schema;
        if (!isset($envelope['strict'])) {
            $envelope['strict'] = false;
        }

        return array(
            'type'        => 'json_schema',
            'json_schema' => $envelope,
        );
    }

    $name = is_string($fallback_name) ? trim($fallback_name) : 'structured_output';
    if ($name === '' && isset($output_schema['title']) && is_string($output_schema['title'])) {
        $name = trim($output_schema['title']);
    }
    if ($name === '' && isset($output_schema['properties']['suggestions'])) {
        $name = 'taxonomy_suggestions';
    }
    if ($name === '') {
        $name = 'structured_output';
    }

    $name = preg_replace('/[^a-zA-Z0-9_]/', '_', $name);
    $name = substr((string) $name, 0, 64);
    if ($name === '') {
        $name = 'structured_output';
    }

    return array(
        'type'        => 'json_schema',
        'json_schema' => array(
            'name'   => $name,
            'strict' => false,
            'schema' => $output_schema,
        ),
    );
}

/**
 * OpenAI 兼容 chat/completions 文本生成模型。
 */
final class WanYesea_AI_OpenAi_Compatible_Text_Generation_Model extends AbstractOpenAiCompatibleTextGenerationModel {

    /** @var class-string<WanYesea_AI_Custom_Api_Provider_Base> */
    private $provider_class;

    /**
     * @param class-string<WanYesea_AI_Custom_Api_Provider_Base> $provider_class
     */
    public function __construct($model_metadata, $provider_metadata, $provider_class) {
        parent::__construct($model_metadata, $provider_metadata);
        $this->provider_class = $provider_class;
    }

    public function getRequestAuthentication(): RequestAuthenticationInterface {
        try {
            return parent::getRequestAuthentication();
        } catch (RuntimeException $e) {
            if (!function_exists('wanyesea_ai_get_registry_provider_request_authentication')) {
                throw $e;
            }

            $auth = wanyesea_ai_get_registry_provider_request_authentication(
                $this->providerMetadata()->getId()
            );
            $this->setRequestAuthentication($auth);

            return $auth;
        }
    }

    protected function createRequest(HttpMethodEnum $method, string $path, array $headers = array(), $data = null): Request {
        return new Request(
            $method,
            call_user_func(array($this->provider_class, 'url'), $path),
            $headers,
            $data,
            wanyesea_ai_resolve_text_request_options($this)
        );
    }

    /**
     * @param array<string, mixed>|null $outputSchema
     * @return array<string, mixed>
     */
    protected function prepareResponseFormatParam(?array $outputSchema): array {
        return wanyesea_ai_prepare_openai_compatible_response_format($outputSchema, 'structured_output');
    }

    /**
     * 规范化 SenseNova 等返回的松散 JSON，避免内容分类解析失败。
     */
    protected function parseResponseToGenerativeAiResult(Response $response): GenerativeAiResult {
        return parent::parseResponseToGenerativeAiResult(
            wanyesea_ai_normalize_openai_compatible_structured_json_response($response)
        );
    }

    /**
     * NVIDIA GLiNER-PII：仅最后一条 user 消息、content 为纯字符串，省略对话类采样参数。
     *
     * @param list<\WordPress\AiClient\Messages\DTO\Message> $prompt
     * @return array<string, mixed>
     */
    protected function prepareGenerateTextParams(array $prompt): array {
        $params = parent::prepareGenerateTextParams($prompt);

        $provider_id = is_string($this->provider_class) && method_exists($this->provider_class, 'providerId')
            ? sanitize_key((string) call_user_func(array($this->provider_class, 'providerId')))
            : '';
        $params = wanyesea_ai_filter_text_params_by_model_metadata(
            $params,
            $provider_id,
            $this->metadata()->getId(),
            $this->getConfig()
        );

        if (!wanyesea_ai_is_nvidia_nim_entity_extraction_model($this->metadata()->getId())) {
            return $params;
        }

        $last_user_text = '';
        foreach (array_reverse($prompt) as $message) {
            if (!$message->getRole()->isUser()) {
                continue;
            }
            foreach ($message->getParts() as $part) {
                if ($part->getType()->isText() && !$part->getChannel()->isThought()) {
                    $text = $part->getText();
                    if ($text !== '') {
                        $last_user_text = $text;
                    }
                }
            }
            break;
        }

        if ($last_user_text === '' && !empty($params['messages']) && is_array($params['messages'])) {
            $messages = $params['messages'];
            for ($i = count($messages) - 1; $i >= 0; $i--) {
                if (!is_array($messages[$i]) || ($messages[$i]['role'] ?? '') !== 'user') {
                    continue;
                }
                $last_user_text = wanyesea_ai_extract_openai_message_text_content($messages[$i]['content'] ?? '');
                break;
            }
        }

        $params['messages'] = array(
            array(
                'role'    => 'user',
                'content' => $last_user_text !== '' ? $last_user_text : ' ',
            ),
        );

        unset(
            $params['max_tokens'],
            $params['temperature'],
            $params['top_p'],
            $params['stop'],
            $params['presence_penalty'],
            $params['frequency_penalty']
        );

        return $params;
    }
}

/**
 * 为已配置的自定义 Provider 注入 AI Client 鉴权。
 */
function wanyesea_ai_inject_custom_provider_auth() {
    if (!class_exists('WordPress\AiClient\AiClient') || !class_exists('WanYesea_AI_Custom_Connectors')) {
        return;
    }

    try {
        $registry = WordPress\AiClient\AiClient::defaultRegistry();
    } catch (Throwable $e) {
        return;
    }

    foreach (WanYesea_AI_Custom_Connectors::provider_ids() as $provider_id) {
        if (!$registry->hasProvider($provider_id)) {
            continue;
        }
        $key = wanyesea_ai_get_custom_connector_api_key_resolved($provider_id);
        if ($key === '') {
            continue;
        }
        $auth = function_exists('wanyesea_ai_create_custom_provider_authentication')
            ? wanyesea_ai_create_custom_provider_authentication($provider_id, $key)
            : new WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication($key);
        if ($auth === null) {
            continue;
        }
        $registry->setProviderRequestAuthentication($provider_id, $auth);
    }
}

add_action('init', 'wanyesea_ai_inject_custom_provider_auth', 21);

/**
 * 带请求内缓存的文本模型优先列表。
 *
 * @return list<array{0: string, 1: string}>
 */
function wanyesea_ai_get_custom_provider_text_model_preferences_cached($provider_id) {
    static $cache = null;

    $provider_id = sanitize_key((string) $provider_id);

    if ($cache === null) {
        $cache = array();
        if (function_exists('wanyesea_ai_ensure_ai_client_auth')) {
            wanyesea_ai_ensure_ai_client_auth();
        }
    }

    if (array_key_exists($provider_id, $cache)) {
        return $cache[$provider_id];
    }

    if (wanyesea_ai_text_ability_should_skip_models_discovery()) {
        $cache[$provider_id] = wanyesea_ai_hints_only_text_model_preferences($provider_id);
        return $cache[$provider_id];
    }

    $pairs = wanyesea_ai_get_custom_provider_text_model_preferences($provider_id);

    $cache[$provider_id] = $pairs;

    return $pairs;
}

/**
 * 将已配置且可用的自定义厂商模型加入文本生成优先列表（排在官方模型之前）。
 * 模型 ID 来自 /models 端点；优先端点默认，否则按列表顺序依次回退。
 */
function wanyesea_ai_prepend_custom_text_models($preferred_models) {
    if (!is_array($preferred_models)) {
        $preferred_models = array();
    }
    if (!class_exists('WanYesea_AI_Custom_Connectors')) {
        return $preferred_models;
    }

    $prepend = array();
    foreach (WanYesea_AI_Custom_Connectors::provider_ids() as $provider_id) {
        if (function_exists('wanyesea_ai_get_custom_connector_api_key_resolved')
            && wanyesea_ai_get_custom_connector_api_key_resolved($provider_id) === '') {
            continue;
        }
        $pairs = wanyesea_ai_get_custom_provider_text_model_preferences_cached($provider_id);
        if ($pairs !== array()) {
            $prepend = array_merge($prepend, $pairs);
        }
    }

    $prepend = array_values(array_filter($prepend, function ($pair) {
        return is_array($pair)
            && isset($pair[0], $pair[1])
            && is_string($pair[0])
            && is_string($pair[1])
            && $pair[1] !== ''
            && !wanyesea_ai_is_nvidia_nim_entity_extraction_model($pair[1]);
    }));

    if ($prepend === array()) {
        return $preferred_models;
    }

    $max = (int) apply_filters('wanyesea_ai_custom_text_model_preference_total_limit', 18);
    if ($max > 0 && count($prepend) > $max) {
        $prepend = array_slice($prepend, 0, $max);
    }

    return array_merge($prepend, $preferred_models);
}

add_filter('wpai_preferred_text_models', 'wanyesea_ai_prepend_custom_text_models', 20);

/**
 * 仅保留已配置密钥或 Registry 可用的文本模型，避免「仅 SenseNova」时仍优先尝试未连接的官方厂商。
 *
 * @param array<int, array{0: string, 1: string}> $preferred_models
 * @return array<int, array{0: string, 1: string}>
 */
function wanyesea_ai_filter_wpai_preferred_text_models_to_configured($preferred_models) {
    if (!is_array($preferred_models) || $preferred_models === array()) {
        return is_array($preferred_models) ? $preferred_models : array();
    }

    $filtered = array();

    foreach ($preferred_models as $pair) {
        if (!is_array($pair) || !isset($pair[0], $pair[1]) || $pair[1] === '') {
            continue;
        }

        $provider_id = sanitize_key((string) $pair[0]);
        if ($provider_id === '') {
            continue;
        }

        $has_key = function_exists('wanyesea_ai_get_connector_api_key_resolved')
            && wanyesea_ai_get_connector_api_key_resolved($provider_id) !== '';

        $registry_ok = false;
        if (!$has_key
            && function_exists('wanyesea_ai_is_provider_registry_configured')
            && !wanyesea_ai_text_ability_should_skip_models_discovery()) {
            $registry_ok = wanyesea_ai_is_provider_registry_configured($provider_id);
        }

        if (!$has_key && !$registry_ok) {
            continue;
        }

        $filtered[] = array($provider_id, (string) $pair[1]);
    }

    return $filtered !== array() ? $filtered : $preferred_models;
}

add_filter('wpai_preferred_text_models', 'wanyesea_ai_filter_wpai_preferred_text_models_to_configured', 99);
