<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

/**
 * 厂商模型库：缓存「获取到的模型」并保存勾选结果。
 *
 * - `fetched_at` 记录获取时间，供后台展示缓存时间；
 * - `models` 是最近一次获取/手工添加的完整列表；
 * - `enabled` 是勾选启用的模型 ID；为 null 表示「未设置」，等价于全部启用。
 *
 * 勾选结果会影响：统一 Provider 注册表（路由 / 入站 /models）、测试页模型列表、
 * 自定义 Connector 与中转 Provider 的 AI Client 模型目录。
 */
final class WanYesea_AI_Provider_Models {

    const OPTION_KEY = 'wanyesea_ai_provider_models';

    /** @var array<string, array<string, mixed>>|null */
    private static $cache = null;

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function all() {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $stored = get_option(self::OPTION_KEY, array());
        $stored = is_array($stored) ? $stored : array();
        $out    = array();

        foreach ($stored as $provider_id => $entry) {
            $provider_id = sanitize_key((string) $provider_id);
            if ($provider_id === '' || !is_array($entry)) {
                continue;
            }
            $out[$provider_id] = self::normalize_entry($entry, $provider_id);
        }

        self::$cache = $out;

        return self::$cache;
    }

    public static function flush() {
        self::$cache = null;
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private static function normalize_entry(array $entry, $provider_id = '') {
        $models = array();
        foreach ((array) ($entry['models'] ?? array()) as $model) {
            $normalized = self::normalize_model($model, $provider_id);
            if ($normalized !== null) {
                $models[$normalized['id']] = $normalized;
            }
        }

        $enabled = null;
        if (array_key_exists('enabled', $entry) && is_array($entry['enabled'])) {
            $enabled = array();
            foreach ($entry['enabled'] as $id) {
                $id = (string) $id;
                if ($id !== '' && isset($models[$id])) {
                    $enabled[] = $id;
                }
            }
            $enabled = array_values(array_unique($enabled));
        }

        return array(
            'fetched_at' => isset($entry['fetched_at']) ? (int) $entry['fetched_at'] : 0,
            'models'     => array_values($models),
            'enabled'    => $enabled,
        );
    }

    /**
     * @param mixed $model
     * @return array<string, mixed>|null
     */
    private static function normalize_model($model, $provider_id = '') {
        if (is_string($model)) {
            $model = array('id' => $model);
        }
        if (!is_array($model) || empty($model['id'])) {
            return null;
        }

        $id   = sanitize_text_field((string) $model['id']);
        $name = isset($model['name']) && $model['name'] !== '' ? sanitize_text_field((string) $model['name']) : $id;
        if ($id === '') {
            return null;
        }

        $input_modalities  = self::normalize_string_list($model['input_modalities'] ?? array());
        $output_modalities = self::normalize_string_list($model['output_modalities'] ?? array());
        $supported_features = self::normalize_string_list($model['supported_features'] ?? array());
        $supported_sampling_parameters = self::normalize_string_list($model['supported_sampling_parameters'] ?? array());
        $permission        = self::normalize_permission_map($model);

        $metadata = array_merge(
            $model,
            array(
                'id'                 => $id,
                'input_modalities'   => $input_modalities,
                'output_modalities'  => $output_modalities,
                'supported_features' => $supported_features,
                'supported_sampling_parameters' => $supported_sampling_parameters,
                'permission'         => $permission,
            )
        );
        $has_authoritative_metadata = self::has_capability_metadata($metadata);

        /*
         * 手工能力优先。其余情况下，权威元数据必须重新派生能力，不能沿用上一次
         * 保存的 capabilities，避免厂商修正 /models 后旧缓存继续误导路由。
         */
        $stored_source = isset($model['capabilities_source'])
            ? sanitize_key((string) $model['capabilities_source'])
            : '';
        $is_manual = $stored_source === 'manual';

        if ($is_manual && isset($model['capabilities']) && is_array($model['capabilities'])) {
            $capabilities = self::sanitize_capabilities($model['capabilities']);
            $source       = 'manual';
        } elseif ($has_authoritative_metadata) {
            $capabilities = self::capabilities_from_model_data($metadata, $provider_id);
            $source       = 'metadata';
            if ($capabilities === array('unknown')) {
                $inferred = self::infer_capabilities_for_provider($provider_id, $id);
                if ($inferred !== array('unknown')) {
                    $capabilities = $inferred;
                    $source       = 'inferred';
                }
            }
        } elseif (isset($model['capabilities']) && is_array($model['capabilities'])) {
            $legacy = self::sanitize_capabilities($model['capabilities']);
            $legacy = array_values(array_diff($legacy, array('unknown')));
            if ($legacy !== array()) {
                $capabilities = $legacy;
                $source       = $stored_source === 'inferred' ? 'inferred' : 'legacy';
            } else {
                $capabilities = self::infer_capabilities_for_provider($provider_id, $id);
                $source       = $capabilities === array('unknown') ? 'legacy' : 'inferred';
            }
        } else {
            $capabilities = self::infer_capabilities_for_provider($provider_id, $id);
            $source       = $capabilities === array('unknown') ? 'unknown' : 'inferred';
        }

        return array(
            'id'                   => $id,
            'name'                 => $name,
            'capabilities'         => $capabilities,
            'capabilities_source'  => $source,
            'input_modalities'     => $input_modalities,
            'output_modalities'    => $output_modalities,
            'supported_features'   => $supported_features,
            'supported_sampling_parameters' => $supported_sampling_parameters,
            'permission'           => $permission,
            'context_length'       => self::normalize_non_negative_int($model['context_length'] ?? null),
            'max_output_length'    => self::normalize_non_negative_int($model['max_output_length'] ?? null),
            'pricing'              => self::normalize_scalar_map($model['pricing'] ?? array()),
            'description'          => isset($model['description']) ? sanitize_text_field((string) $model['description']) : '',
            'created'              => self::normalize_non_negative_int($model['created'] ?? null),
            'quantization'         => isset($model['quantization']) ? sanitize_text_field((string) $model['quantization']) : '',
            'hugging_face_id'      => isset($model['hugging_face_id']) ? sanitize_text_field((string) $model['hugging_face_id']) : '',
            'openrouter'           => self::normalize_nested_array($model['openrouter'] ?? array()),
            'datacenters'          => self::normalize_nested_array($model['datacenters'] ?? array()),
        );
    }

    /**
     * @param array<string, mixed> $model_data
     */
    private static function has_capability_metadata(array $model_data) {
        foreach (array('input_modalities', 'output_modalities', 'permission', 'permissions') as $key) {
            if (!empty($model_data[$key])) {
                return true;
            }
        }

        foreach (array_keys($model_data) as $key) {
            if (strpos((string) $key, 'allow_') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $value
     * @return int|null
     */
    private static function normalize_non_negative_int($value) {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            return null;
        }

        return max(0, (int) $value);
    }

    /**
     * @param mixed $value
     * @return array<string, mixed>
     */
    private static function normalize_scalar_map($value) {
        if (!is_array($value)) {
            return array();
        }

        $out = array();
        foreach ($value as $key => $item) {
            $key = sanitize_key((string) $key);
            if ($key === '') {
                continue;
            }
            if (is_bool($item) || is_int($item) || is_float($item) || $item === null) {
                $out[$key] = $item;
            } elseif (is_string($item)) {
                $out[$key] = sanitize_text_field($item);
            }
        }

        return $out;
    }

    /**
     * 保留厂商返回的嵌套元数据（openrouter / datacenters 等）。
     *
     * @param mixed $value
     * @return array<mixed>
     */
    private static function normalize_nested_array($value) {
        if (!is_array($value)) {
            return array();
        }

        $out = array();
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $out[$key] = self::normalize_nested_array($item);
            } elseif (is_bool($item) || is_int($item) || is_float($item) || $item === null) {
                $out[$key] = $item;
            } elseif (is_string($item)) {
                $out[$key] = sanitize_text_field($item);
            }
        }

        return $out;
    }

    /**
     * @param mixed $value
     * @return list<string>
     */
    public static function normalize_string_list($value) {
        if (is_string($value)) {
            $value = preg_split('/[\s,]+/', $value);
        }
        if (!is_array($value)) {
            return array();
        }

        $out = array();
        foreach ($value as $item) {
            if (!is_string($item) && !is_numeric($item)) {
                continue;
            }
            $item = sanitize_key((string) $item);
            if ($item !== '') {
                $out[] = $item;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * 兼容 SenseCore 的 permission.allow_* 与常见顶层 allow_* 字段。
     *
     * @param array<string, mixed> $model_data
     * @return array<string, bool>
     */
    public static function normalize_permission_map(array $model_data) {
        $raw = array();
        foreach (array('permission', 'permissions') as $key) {
            if (isset($model_data[$key]) && is_array($model_data[$key])) {
                $raw = array_merge($raw, $model_data[$key]);
            }
        }
        foreach ($model_data as $key => $value) {
            if (strpos((string) $key, 'allow_') === 0) {
                $raw[(string) $key] = $value;
            }
        }

        $out = array();
        foreach ($raw as $key => $value) {
            if (is_int($key) && is_string($value)) {
                $key = strpos($value, 'allow_') === 0 ? $value : 'allow_' . $value;
            }
            $key = sanitize_key((string) $key);
            if ($key === '') {
                continue;
            }

            if (is_bool($value)) {
                $out[$key] = $value;
                continue;
            }
            if (is_numeric($value)) {
                $out[$key] = (int) $value !== 0;
                continue;
            }
            if (is_string($value)) {
                $normalized = strtolower(trim($value));
                if (in_array($normalized, array('1', 'true', 'yes', 'allow', 'allowed', 'enabled', 'on'), true)) {
                    $out[$key] = true;
                } elseif (in_array($normalized, array('0', 'false', 'no', 'deny', 'denied', 'disabled', 'off'), true)) {
                    $out[$key] = false;
                }
            }
        }

        return $out;
    }

    /**
     * 从 /models 条目解析能力。元数据优先，不再按具体模型名猜 SenseNova 能力。
     *
     * @param array<string, mixed> $model_data
     * @return list<string>
     */
    public static function capabilities_from_model_data(array $model_data, $provider_id = '') {
        unset($provider_id);
        $input       = self::normalize_string_list($model_data['input_modalities'] ?? array());
        $output      = self::normalize_string_list($model_data['output_modalities'] ?? array());
        $permission  = self::normalize_permission_map($model_data);
        $caps        = array();

        foreach ($output as $modality) {
            if ($modality === 'text') {
                $caps[] = 'text';
            } elseif ($modality === 'image') {
                $caps[] = 'image';
            } elseif (in_array($modality, array('embedding', 'rerank', 'audio'), true)) {
                $caps[] = $modality;
            }
        }

        if (in_array('text', $caps, true) && in_array('image', $input, true)) {
            $caps[] = 'vision';
        }

        if (!empty($permission['allow_chat'])
            || !empty($permission['allow_completion'])
            || !empty($permission['allow_character'])) {
            $caps[] = 'text';
            if (in_array('image', $input, true)) {
                $caps[] = 'vision';
            }
        }
        if (!empty($permission['allow_embedding'])) {
            $caps[] = 'embedding';
        }
        if (!empty($permission['allow_rerank'])) {
            $caps[] = 'rerank';
        }
        if (!empty($permission['allow_audio'])) {
            $caps[] = 'audio';
        }
        if (!empty($permission['allow_image_generation']) || !empty($permission['allow_image'])) {
            $caps[] = 'image';
        }

        return $caps !== array() ? self::sanitize_capabilities($caps) : array('unknown');
    }

    /**
     * 在没有 /models 能力元数据时，根据常见模型 ID 推断能力。
     *
     * 这里只做保守推断：明确属于嵌入、重排、音频或图像生成的模型不会被
     * 当作普通文本模型；无法识别的模型返回 unknown，交给探测分桶或管理员
     * 手工设置能力。
     *
     * @param string $model_id
     * @return list<string>
     */
    public static function infer_capabilities($model_id) {
        $id = strtolower(trim((string) $model_id));
        if ($id === '') {
            return array('unknown');
        }

        if (preg_match('/(embedding|embed-|text-embedding|rerank|reranker|bge-reranker)/', $id)) {
            return array(strpos($id, 'rerank') !== false ? 'rerank' : 'embedding');
        }

        if (preg_match('/(whisper|transcrib|speech|tts|audio|realtime)/', $id)) {
            return array('audio');
        }

        if (preg_match('/(dall-e|gpt-image|imagen|flux|stable-diffusion|sdxl|midjourney|sensenova-u1|-image)/', $id)) {
            // 图像生成模型通常也接受文本提示词；显式保留 text，避免探测结果
            // 被误判为“只能出图”而无法用于需要文本提示的调用。
            return array('image', 'text');
        }

        if (preg_match('/(gpt-|chatgpt|claude-|gemini-|deepseek-|moonshot-|kimi|glm-|mimo|sensenova-|qwen|llama|mistral|mixtral|command-r|o[1-9](?:-|$))/', $id)) {
            return array('text');
        }

        return array('unknown');
    }

    /**
     * 厂商感知的能力推断。NVIDIA NIM 的 /models 只返回 ID，因此需要按
     * 模型家族区分对话、视觉、嵌入、重排与语音模型。
     *
     * @param string $provider_id
     * @param string $model_id
     * @return list<string>
     */
    public static function infer_capabilities_for_provider($provider_id, $model_id) {
        $provider_id = sanitize_key((string) $provider_id);
        $id          = strtolower(trim((string) $model_id));

        if ($id === '') {
            return array('unknown');
        }

        if ($provider_id === 'nvidia') {
            $capabilities = self::infer_nvidia_capabilities($id);
            if ($capabilities !== array('unknown')) {
                return $capabilities;
            }
        }

        // OpenAI-compatible gateways commonly expose vendor-specific model IDs.
        // After excluding known non-chat families, treat those as text models.
        if (strpos($provider_id, 'wanyesea-gateway-') === 0) {
            $capabilities = self::infer_capabilities($id);
            return $capabilities === array('unknown') ? array('text') : $capabilities;
        }

        return self::infer_capabilities($id);
    }

    /**
     * Resolve capabilities and their source from a /models item.
     *
     * Explicit metadata wins. When metadata is absent (NVIDIA NIM only returns
     * id/object/created/owned_by) or cannot determine capabilities, infer from
     * the provider and model id instead.
     *
     * @param array<string, mixed> $model_data
     * @param string               $provider_id
     * @return array{0: list<string>, 1: string}
     */
    public static function resolve_capabilities(array $model_data, $provider_id = '') {
        $model_id = '';
        if (!empty($model_data['id'])) {
            $model_id = (string) $model_data['id'];
        } elseif (!empty($model_data['model'])) {
            $model_id = (string) $model_data['model'];
        }

        if (self::has_capability_metadata($model_data)) {
            $capabilities = self::capabilities_from_model_data($model_data, $provider_id);
            if ($capabilities !== array('unknown')) {
                return array($capabilities, 'metadata');
            }
        }

        if (!empty($model_data['capabilities']) && is_array($model_data['capabilities'])) {
            $declared = self::sanitize_capabilities($model_data['capabilities']);
            $declared = array_values(array_diff($declared, array('unknown')));
            if ($declared !== array()) {
                return array($declared, 'metadata');
            }
        }

        $capabilities = self::infer_capabilities_for_provider($provider_id, $model_id);

        return array(
            $capabilities,
            $capabilities === array('unknown') ? 'unknown' : 'inferred',
        );
    }

    /**
     * NVIDIA NIM 模型 ID 分类。
     *
     * 顺序很重要：嵌入 / 重排 / 语音必须先于文本家族匹配；视觉模型保留
     * text 能力，因为绝大多数 NIM 视觉模型同时支持文本输出。
     *
     * @param string $id
     * @return list<string>
     */
    private static function infer_nvidia_capabilities($id) {
        if (strpos($id, 'ai-synthetic-video-detector') !== false) {
            return array('vision');
        }

        if (preg_match('/(?:embed|embedqa|nv-embed|nvclip|arctic-embed)/', $id)) {
            return array('embedding');
        }

        if (preg_match('/(?:rerank|rerankqa|reward)/', $id)) {
            return array('rerank');
        }

        if (preg_match('/(?:parakeet|canary|whisper|transcrib|speech|audio|realtime|(?:^|[\/_-])stt(?:[\/_-]|$)|(?:^|[\/_-])asr(?:[\/_-]|$)|(?:^|[\/_-])tts(?:[\/_-]|$))/', $id)) {
            return array('audio');
        }

        if (preg_match('/(?:stable-diffusion|sdxl|flux|imagen|dall-e|gpt-image|(?:^|[\/_-])image(?:[\/_-]|$))/', $id)) {
            return array('image', 'text');
        }

        if (preg_match('/(?:vision|fuyu|deplot|kosmos|neva|vila|vlm|omni|parse|llava|internvl|pixtral|cosmos-reason|(?:^|[\/_-])vl(?:[\/_-]|$))/', $id)) {
            return array('text', 'vision');
        }

        if (preg_match('/(?:llama|nemotron|gemma|phi|granite|jamba|palmyra|starcoder|codegemma|codestral|mistral|mixtral|dbrx|minimax|zamba|chatqa|riva-translate|laguna|step|glm|kimi|gpt-oss|deepseek|sea-lion|muse-glimmer|ising|nemoguard|(?:^|[\/_-])yi(?:[\/_-]|$))/', $id)) {
            return array('text');
        }

        return array('unknown');
    }

    /**
     * 把探测结果所在分桶转换为模型能力。
     *
     * text / image 分桶由响应结构决定，不能仅凭模型名猜测；other 分桶
     * 只保留可以确认的非文本能力，未知模型继续标记为 unknown。
     *
     * @param string $model_id
     * @param string $bucket text|image|other
     * @return list<string>
     */
    public static function capabilities_for_probe_bucket($model_id, $bucket, $provider_id = '') {
        $bucket = sanitize_key((string) $bucket);

        if ($bucket === 'text') {
            return array('text');
        }
        if ($bucket === 'image') {
            return array('image');
        }

        $capabilities = self::infer_capabilities_for_provider($provider_id, $model_id);
        if (self::is_definitely_non_text_model($model_id, $provider_id)) {
            return $capabilities;
        }

        return array('unknown');
    }

    /**
     * 模型是否明确属于非文本能力（嵌入 / 重排 / 音频）。
     *
     * 图像模型不算“明确非文本”：它可能同时接受文本提示词。未知模型也不能
     * 被武断地排除，否则厂商新增文本模型后会永远进不了文本路由。
     *
     * @param string $model_id
     * @return bool
     */
    public static function is_definitely_non_text_model($model_id, $provider_id = '') {
        $capabilities = self::infer_capabilities_for_provider($provider_id, $model_id);

        return in_array('embedding', $capabilities, true)
            || in_array('rerank', $capabilities, true)
            || in_array('audio', $capabilities, true);
    }

    /**
     * @param mixed $capabilities
     * @return list<string>
     */
    public static function sanitize_capabilities($capabilities) {
        $allowed = array('text', 'vision', 'image', 'embedding', 'rerank', 'audio', 'unknown');
        $out     = array();

        foreach ((array) $capabilities as $cap) {
            $cap = sanitize_key((string) $cap);
            if ($cap === 'text_generation') {
                $cap = 'text';
            } elseif ($cap === 'image_generation') {
                $cap = 'image';
            } elseif ($cap === 'chat') {
                $cap = 'text';
            }
            if (in_array($cap, $allowed, true)) {
                $out[] = $cap;
            }
        }

        if ($out === array()) {
            return array('unknown');
        }

        return array_values(array_unique($out));
    }

    /**
     * @param string $provider_id
     * @param string $model_id
     * @return array<string, mixed>|null
     */
    public static function get_model($provider_id, $model_id) {
        $provider_id = sanitize_key((string) $provider_id);
        $model_id    = (string) $model_id;

        foreach (self::fetched($provider_id) as $model) {
            if ((string) $model['id'] === $model_id) {
                return $model;
            }
        }

        return null;
    }

    /**
     * @param string $provider_id
     * @param string $model_id
     * @return list<string>
     */
    public static function capabilities_for_model($provider_id, $model_id) {
        $model = self::get_model($provider_id, $model_id);

        return $model !== null ? (array) $model['capabilities'] : array();
    }

    /**
     * 模型是否明确声明支持文本输出。
     *
     * @param string $provider_id
     * @param string $model_id
     */
    public static function supports_text_output($provider_id, $model_id) {
        return in_array('text', self::capabilities_for_model($provider_id, $model_id), true);
    }

    /**
     * 模型是否明确声明支持图像输出。
     *
     * @param string $provider_id
     * @param string $model_id
     */
    public static function supports_image_output($provider_id, $model_id) {
        return in_array('image', self::capabilities_for_model($provider_id, $model_id), true);
    }

    /**
     * 模型是否明确声明支持图像输入。
     *
     * @param string $provider_id
     * @param string $model_id
     */
    public static function supports_image_input($provider_id, $model_id) {
        $model = self::get_model($provider_id, $model_id);
        if ($model === null) {
            return false;
        }

        return in_array('image', (array) $model['input_modalities'], true)
            || in_array('vision', (array) $model['capabilities'], true);
    }

    /**
     * 模型元数据是否声明某个能力特性（tools / json_mode 等）。
     *
     * @param string $provider_id
     * @param string $model_id
     * @param string $feature
     */
    public static function has_feature($provider_id, $model_id, $feature) {
        $feature = sanitize_key((string) $feature);
        $model   = self::get_model($provider_id, $model_id);
        if ($model === null || $feature === '') {
            return false;
        }

        return in_array($feature, (array) $model['supported_features'], true);
    }

    /**
     * 模型明确声明的采样参数列表；空数组表示厂商未提供该元数据。
     *
     * @param string $provider_id
     * @param string $model_id
     * @return list<string>
     */
    public static function sampling_parameters($provider_id, $model_id) {
        $model = self::get_model($provider_id, $model_id);

        return $model !== null ? (array) $model['supported_sampling_parameters'] : array();
    }

    /**
     * @param string $provider_id
     * @return array<string, mixed>
     */
    public static function get($provider_id) {
        $provider_id = sanitize_key((string) $provider_id);
        $all         = self::all();

        return isset($all[$provider_id])
            ? $all[$provider_id]
            : array('fetched_at' => 0, 'models' => array(), 'enabled' => null);
    }

    /**
     * @param string $provider_id
     * @return bool
     */
    public static function has_data($provider_id) {
        $provider_id = sanitize_key((string) $provider_id);
        $all         = self::all();

        return isset($all[$provider_id]) && $all[$provider_id]['models'] !== array();
    }

    /**
     * @param string $provider_id
     * @return list<array<string, mixed>>
     */
    public static function fetched($provider_id) {
        $entry = self::get($provider_id);
        return $entry['models'];
    }

    /**
     * 勾选启用的模型（未设置过勾选时返回全部）。
     *
     * @param string $provider_id
     * @return list<array<string, mixed>>
     */
    public static function active_models($provider_id) {
        $entry = self::get($provider_id);
        if ($entry['models'] === array()) {
            return array();
        }
        if ($entry['enabled'] === null) {
            return $entry['models'];
        }

        $out = array();
        foreach ($entry['models'] as $model) {
            if (in_array($model['id'], $entry['enabled'], true)) {
                $out[] = $model;
            }
        }

        return $out;
    }

    /**
     * @param string $provider_id
     * @param string $model_id
     * @return bool
     */
    public static function is_enabled($provider_id, $model_id) {
        $entry = self::get($provider_id);
        if ($entry['models'] === array() || $entry['enabled'] === null) {
            return true;
        }

        return in_array((string) $model_id, $entry['enabled'], true);
    }

    /**
     * 模型库存在时，模型必须已启用并声明对应能力；模型库没有数据时保持旧行为。
     *
     * @param string $provider_id
     * @param string $model_id
     * @param string $capability text|image
     * @return bool
     */
    public static function allows_model($provider_id, $model_id, $capability = 'text') {
        if (!self::has_data($provider_id)) {
            return true;
        }

        $model_id   = (string) $model_id;
        $capability = sanitize_key((string) $capability);
        if ($capability === 'image_generation') {
            $capability = 'image';
        } elseif ($capability === 'text_generation' || $capability === 'chat') {
            $capability = 'text';
        }

        if ($model_id === '' || !self::is_enabled($provider_id, $model_id)) {
            return false;
        }

        return in_array($capability, self::capabilities_for_model($provider_id, $model_id), true);
    }

    /**
     * @param string $provider_id
     * @param string $capability text|image
     * @return list<string>
     */
    public static function active_ids($provider_id, $capability = 'text') {
        $capability = sanitize_key((string) $capability);
        $ids        = array();

        foreach (self::active_models($provider_id) as $model) {
            if (in_array($capability, $model['capabilities'], true)) {
                $ids[] = $model['id'];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * 保存一次「获取模型」的结果。
     *
     * @param string                            $provider_id
     * @param list<array<string, mixed>|string>  $models
     * @param bool                              $auto_select_all 首次（未设置过勾选）时是否默认全选
     */
    public static function set_fetched($provider_id, array $models, $auto_select_all = true) {
        $provider_id = sanitize_key((string) $provider_id);
        $all         = self::all();
        $previous    = isset($all[$provider_id]) ? $all[$provider_id] : null;

        $rows = array();
        foreach ($models as $model) {
            $normalized = self::normalize_model($model, $provider_id);
            if ($normalized !== null) {
                if ($previous !== null) {
                    foreach ($previous['models'] as $old_model) {
                        if ($old_model['id'] === $normalized['id']
                            && ($old_model['capabilities_source'] ?? '') === 'manual') {
                            $normalized['capabilities'] = (array) $old_model['capabilities'];
                            $normalized['capabilities_source'] = 'manual';
                            break;
                        }
                    }
                }
                $rows[$normalized['id']] = $normalized;
            }
        }
        $rows = array_values($rows);

        $enabled = null;
        if ($previous !== null && $previous['enabled'] !== null) {
            // 保留用户已勾选的项，新出现的模型默认不勾选。
            $enabled = array();
            foreach ($rows as $row) {
                if (in_array($row['id'], $previous['enabled'], true)) {
                    $enabled[] = $row['id'];
                }
            }
        } elseif ($auto_select_all) {
            $enabled = array();
            foreach ($rows as $row) {
                $enabled[] = $row['id'];
            }
        }

        $all[$provider_id] = array(
            'fetched_at' => time(),
            'models'     => $rows,
            'enabled'    => $enabled,
        );

        self::save_all($all);
    }

    /**
     * 覆盖勾选。
     *
     * @param string       $provider_id
     * @param list<string> $ids
     */
    public static function set_enabled($provider_id, array $ids) {
        $provider_id = sanitize_key((string) $provider_id);
        $all         = self::all();
        $entry       = self::get($provider_id);

        $valid = array();
        foreach ($entry['models'] as $model) {
            if (in_array($model['id'], array_map('strval', $ids), true)) {
                $valid[] = $model['id'];
            }
        }

        $all[$provider_id] = array(
            'fetched_at' => $entry['fetched_at'],
            'models'     => $entry['models'],
            'enabled'    => array_values(array_unique($valid)),
        );

        self::save_all($all);
    }

    /**
     * 手工添加一个模型 ID。
     *
     * @param string $provider_id
     * @param string $model_id
     * @param mixed  $capabilities
     * @return bool
     */
    public static function add_manual($provider_id, $model_id, $capabilities = array()) {
        $provider_id = sanitize_key((string) $provider_id);
        $model_id    = sanitize_text_field((string) $model_id);
        if ($provider_id === '' || $model_id === '') {
            return false;
        }

        $all   = self::all();
        $entry = self::get($provider_id);

        $models = array();
        $exists = false;
        foreach ($entry['models'] as $model) {
            if ($model['id'] === $model_id && $capabilities !== array()) {
                $model['capabilities'] = self::sanitize_capabilities($capabilities);
                $model['capabilities_source'] = 'manual';
            }
            $models[] = $model;
            if ($model['id'] === $model_id) {
                $exists = true;
            }
        }

        if (!$exists) {
            $models[] = array(
                'id'           => $model_id,
                'name'         => $model_id,
                'capabilities' => $capabilities !== array()
                    ? self::sanitize_capabilities($capabilities)
                    : array('unknown'),
                'capabilities_source' => $capabilities !== array() ? 'manual' : 'unknown',
                'input_modalities'    => array(),
                'output_modalities'   => array(),
                'supported_features'  => array(),
                'supported_sampling_parameters' => array(),
                'permission'          => array(),
                'context_length'      => null,
                'max_output_length'   => null,
                'pricing'             => array(),
                'description'         => '',
                'created'             => null,
                'quantization'        => '',
                'hugging_face_id'     => '',
                'openrouter'          => array(),
                'datacenters'         => array(),
            );
        }

        $enabled = $entry['enabled'];
        if ($enabled === null) {
            $enabled = array();
            foreach ($models as $model) {
                $enabled[] = $model['id'];
            }
        } elseif (!$exists) {
            $enabled[] = $model_id;
        }

        $all[$provider_id] = array(
            'fetched_at' => $entry['fetched_at'] > 0 ? $entry['fetched_at'] : time(),
            'models'     => $models,
            'enabled'    => array_values(array_unique($enabled)),
        );

        self::save_all($all);

        return true;
    }

    /**
     * 覆盖一个已有模型的能力标签。
     *
     * @param string $provider_id
     * @param string $model_id
     * @param mixed  $capabilities
     * @return bool
     */
    public static function set_capabilities($provider_id, $model_id, $capabilities) {
        $provider_id = sanitize_key((string) $provider_id);
        $model_id    = sanitize_text_field((string) $model_id);
        if ($provider_id === '' || $model_id === '' || !self::has_data($provider_id)) {
            return false;
        }

        $all    = self::all();
        $entry  = self::get($provider_id);
        $models = array();
        $found  = false;

        foreach ($entry['models'] as $model) {
            if ($model['id'] === $model_id) {
                $model['capabilities'] = self::sanitize_capabilities($capabilities);
                $model['capabilities_source'] = 'manual';
                $found                 = true;
            }
            $models[] = $model;
        }

        if (!$found) {
            return false;
        }

        $all[$provider_id] = array(
            'fetched_at' => $entry['fetched_at'],
            'models'     => $models,
            'enabled'    => $entry['enabled'],
        );

        self::save_all($all);

        return true;
    }

    /**
     * 删除一个模型（同时从勾选里移除）。
     *
     * @param string $provider_id
     * @param string $model_id
     * @return bool
     */
    public static function remove_model($provider_id, $model_id) {
        $provider_id = sanitize_key((string) $provider_id);
        $model_id    = (string) $model_id;
        if ($provider_id === '' || $model_id === '' || !self::has_data($provider_id)) {
            return false;
        }

        $all   = self::all();
        $entry = self::get($provider_id);

        $models = array();
        foreach ($entry['models'] as $model) {
            if ($model['id'] !== $model_id) {
                $models[] = $model;
            }
        }

        $enabled = $entry['enabled'];
        if ($enabled !== null) {
            $enabled = array_values(array_filter($enabled, static function ($id) use ($model_id) {
                return $id !== $model_id;
            }));
        }

        $all[$provider_id] = array(
            'fetched_at' => $entry['fetched_at'],
            'models'     => $models,
            'enabled'    => $enabled,
        );

        self::save_all($all);

        return true;
    }

    /**
     * 清除缓存（下次重新获取）。
     *
     * @param string $provider_id
     */
    public static function clear($provider_id) {
        $provider_id = sanitize_key((string) $provider_id);
        $all         = self::all();
        unset($all[$provider_id]);
        self::save_all($all);
    }

    /**
     * 近 30 天各模型的 token 用量（「仅看用量」用）。
     *
     * @param string $provider_id
     * @return array<string, int>
     */
    public static function usage($provider_id) {
        $provider_id = sanitize_key((string) $provider_id);
        if ($provider_id === '' || !class_exists('WanYesea_AI_Gateway_Store')) {
            return array();
        }

        global $wpdb;
        $table = WanYesea_AI_Gateway_Store::logs_table();
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT model_id, COALESCE(SUM(prompt_tokens + completion_tokens), 0) AS tokens
                 FROM ' . $table . '
                 WHERE provider_id = %s AND created_at >= %s AND model_id != %s
                 GROUP BY model_id',
                $provider_id,
                gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS),
                ''
            ),
            ARRAY_A
        );

        $out = array();
        foreach ((array) $rows as $row) {
            $out[(string) $row['model_id']] = (int) $row['tokens'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function save_all(array $all) {
        update_option(self::OPTION_KEY, $all, false);
        self::$cache = $all;
        if (function_exists('wanyesea_ai_provider_registry_flush')) {
            wanyesea_ai_provider_registry_flush();
        }
    }

    /**
     * 旧网关 slot 的模型池平移到模型库（每个 slot 只做一次）。
     */
    public static function migrate_gateway_slots() {
        if (!class_exists('WanYesea_AI_Gateway_Settings')) {
            return;
        }

        foreach (WanYesea_AI_Gateway_Settings::get_slots() as $slot_id => $slot) {
            $pid = WanYesea_AI_Gateway_Settings::provider_id_for_slot($slot_id);
            if (self::has_data($pid) || empty($slot['models']) || !is_array($slot['models'])) {
                continue;
            }

            $models = array();
            foreach ($slot['models'] as $model) {
                if (is_array($model) && !empty($model['id'])) {
                    $models[] = array(
                        'id'           => $model['id'],
                        'name'         => $model['name'] ?? $model['id'],
                        'capabilities' => $model['capabilities'] ?? array(),
                    );
                }
            }

            if ($models !== array()) {
                self::set_fetched($pid, $models, true);
            }
        }
    }
}

add_action('plugins_loaded', array('WanYesea_AI_Provider_Models', 'migrate_gateway_slots'), 7);
