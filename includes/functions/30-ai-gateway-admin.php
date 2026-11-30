<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

/**
 * 入站网关的后台管理（密钥 CRUD、日志清理、面板渲染）。
 */

/**
 * @return string
 */
function wanyesea_ai_gateway_admin_nonce() {
    return wp_create_nonce('wanyesea_ai_gateway_admin');
}

/**
 * AJAX 守卫：权限 + nonce。
 */
function wanyesea_ai_gateway_admin_guard() {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('msg' => '权限不足'), 403);
    }

    $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
    if (!wp_verify_nonce($nonce, 'wanyesea_ai_gateway_admin')) {
        wp_send_json_error(array('msg' => '安全验证失败，请刷新页面重试'), 403);
    }
}

/**
 * 创建访问密钥（明文仅返回一次）。
 */
function wanyesea_ai_ajax_gateway_key_create() {
    wanyesea_ai_gateway_admin_guard();

    $result = WanYesea_AI_Gateway_Store::create_key(array(
        'name'          => isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '',
        'scopes'        => isset($_POST['scopes']) ? sanitize_text_field(wp_unslash($_POST['scopes'])) : '*',
        'rpm_limit'     => isset($_POST['rpm_limit']) ? absint($_POST['rpm_limit']) : 0,
        'quota_tokens'  => isset($_POST['quota_tokens']) ? absint($_POST['quota_tokens']) : 0,
        'owner_user_id' => get_current_user_id(),
    ));

    if (is_wp_error($result)) {
        wp_send_json_error(array('msg' => $result->get_error_message()));
    }

    wp_send_json_success(array(
        'msg'   => '密钥已创建，请立即复制保存（明文只显示这一次）。',
        'token' => $result['token'],
        'id'    => $result['id'],
    ));
}
add_action('wp_ajax_wanyesea_ai_gateway_key_create', 'wanyesea_ai_ajax_gateway_key_create');

/**
 * 启用 / 吊销。
 */
function wanyesea_ai_ajax_gateway_key_status() {
    wanyesea_ai_gateway_admin_guard();

    $key_id = isset($_POST['key_id']) ? absint($_POST['key_id']) : (isset($_POST['id']) ? absint($_POST['id']) : 0);
    $status = isset($_POST['status']) ? absint($_POST['status']) : 0;

    if ($key_id <= 0) {
        wp_send_json_error(array('msg' => '缺少密钥 ID'));
    }

    WanYesea_AI_Gateway_Store::set_key_status($key_id, $status === 1 ? 1 : 0);
    wp_send_json_success(array('msg' => $status === 1 ? '密钥已启用' : '密钥已吊销'));
}
add_action('wp_ajax_wanyesea_ai_gateway_key_status', 'wanyesea_ai_ajax_gateway_key_status');

/**
 * 删除。
 */
function wanyesea_ai_ajax_gateway_key_delete() {
    wanyesea_ai_gateway_admin_guard();

    $key_id = isset($_POST['key_id']) ? absint($_POST['key_id']) : (isset($_POST['id']) ? absint($_POST['id']) : 0);
    if ($key_id <= 0) {
        wp_send_json_error(array('msg' => '缺少密钥 ID'));
    }

    WanYesea_AI_Gateway_Store::delete_key($key_id);
    wp_send_json_success(array('msg' => '密钥已删除'));
}
add_action('wp_ajax_wanyesea_ai_gateway_key_delete', 'wanyesea_ai_ajax_gateway_key_delete');

/**
 * 清理日志。
 */
function wanyesea_ai_ajax_gateway_logs_purge() {
    wanyesea_ai_gateway_admin_guard();

    global $wpdb;
    $wpdb->query('DELETE FROM ' . WanYesea_AI_Gateway_Store::logs_table());
    delete_transient('wanyesea_ai_gateway_logs_purged');

    wp_send_json_success(array('msg' => '调用日志已清空'));
}
add_action('wp_ajax_wanyesea_ai_gateway_logs_purge', 'wanyesea_ai_ajax_gateway_logs_purge');

/**
 * 刷新「访问密钥 / 最近调用」两块表格，避免整页重载。
 */
function wanyesea_ai_ajax_gateway_panel_refresh() {
    wanyesea_ai_gateway_admin_guard();

    wp_send_json_success(array(
        'keys_html'    => wanyesea_ai_gateway_keys_table_html(),
        'logs_html'    => wanyesea_ai_gateway_logs_table_html(30),
        'endpoint'     => WanYesea_AI_Gateway_Config::is_enabled(),
        'access_html'  => wanyesea_ai_gateway_access_html(),
    ));
}
add_action('wp_ajax_wanyesea_ai_gateway_panel_refresh', 'wanyesea_ai_ajax_gateway_panel_refresh');

/**
 * 管理页每天最多按保留策略清理一次旧日志。
 */
function wanyesea_ai_gateway_admin_maybe_purge() {
    if (!current_user_can('manage_options')) {
        return;
    }

    $config = WanYesea_AI_Gateway_Config::get();
    WanYesea_AI_Gateway_Store::maybe_purge_logs((int) $config['log_retention_days']);
}
add_action('admin_init', 'wanyesea_ai_gateway_admin_maybe_purge');

/**
 * 端点总开关（AJAX）。
 *
 * 「网关」Tab 的开关不能走主表单：主表单只在页面底部提交一次，
 * 而这里需要即时反馈。关掉后所有 /wp-json/wanyesea-gateway/v1/* 直接 404。
 */
function wanyesea_ai_ajax_gateway_endpoint_toggle() {
    wanyesea_ai_gateway_admin_guard();

    if (!class_exists('WanYesea_AI_Gateway_Config')) {
        wp_send_json_error(array('msg' => '网关配置模块未加载'), 500);
    }

    $enabled = !empty($_POST['enabled']);
    $config  = WanYesea_AI_Gateway_Config::get();
    $config['enabled'] = $enabled;
    WanYesea_AI_Gateway_Config::save($config);

    wp_send_json_success(array(
        'msg'     => $enabled ? '网关已启用' : '网关已关闭',
        'enabled' => $enabled,
    ));
}
add_action('wp_ajax_wanyesea_ai_gateway_endpoint_toggle', 'wanyesea_ai_ajax_gateway_endpoint_toggle');

/**
 * 入站端点地址摘要。
 *
 * @return string
 */
function wanyesea_ai_gateway_endpoints_html() {
    $config = WanYesea_AI_Gateway_Config::get();
    $state  = !empty($config['enabled'])
        ? '<span class="wya-badge wya-badge--ok">已启用</span>'
        : '<span class="wya-badge wya-badge--warn">已关闭</span>';

    $html  = '<div class="wya-gateway-endpoints">';
    $html .= '<p style="margin:0 0 8px">状态：' . $state . '</p>';
    $html .= '<p style="margin:0 0 4px"><code>' . esc_html(WanYesea_AI_Gateway_Config::endpoint_url('openai')) . '</code></p>';
    $html .= '<p style="margin:0 0 4px"><code>' . esc_html(WanYesea_AI_Gateway_Config::endpoint_url('anthropic')) . '</code></p>';
    $html .= '<p style="margin:0"><code>' . esc_html(WanYesea_AI_Gateway_Config::endpoint_url('responses')) . '</code></p>';
    $html .= '</div>';

    return $html;
}

/**
 * 可复制的代码块。
 *
 * @param string $id     唯一标识（复制按钮用）
 * @param string $code
 * @return string
 */
function wanyesea_ai_gateway_code_block($id, $code) {
    return '<div class="wya-code">'
        . '<button type="button" class="wya-code__copy" data-wya-copy="' . esc_attr($id) . '">复制</button>'
        . '<pre class="wya-code__pre" id="' . esc_attr($id) . '"><code>' . esc_html($code) . '</code></pre>'
        . '</div>';
}

/**
 * 接入指引：API 方式、地址、密钥、模型列表、示例代码。
 *
 * 让「网关」Tab 自解释 —— 管理员不必翻 README 就知道把哪段代码发给谁。
 * 结构对齐常见的本地网关面板：顶部一句状态 + 一个可直接复制的地址，
 * 下面才是协议矩阵、密钥与示例，不需要管理员自己拼 URL。
 *
 * @return string
 */
function wanyesea_ai_gateway_access_html() {
    $openai_url    = WanYesea_AI_Gateway_Config::endpoint_url('openai');
    $anthropic_url = WanYesea_AI_Gateway_Config::endpoint_url('anthropic');
    $responses_url = WanYesea_AI_Gateway_Config::endpoint_url('responses');
    $models_url    = WanYesea_AI_Gateway_Config::models_url();
    $base_url      = WanYesea_AI_Gateway_Config::base_url();
    $count_url     = untrailingslashit($anthropic_url) . '/count_tokens';

    $models = class_exists('WanYesea_AI_Provider_Registry')
        ? WanYesea_AI_Provider_Registry::all_model_ids('text')
        : array();

    // 已创建的密钥里取一个默认的，用来把示例代码填成「拿来即用」。
    $keys        = WanYesea_AI_Gateway_Store::list_keys();
    $active_keys = array();
    foreach ($keys as $key_row) {
        if ((int) ($key_row['status'] ?? 0) === 1) {
            $active_keys[] = $key_row;
        }
    }
    // 明文只在创建时可见，这里只能给前缀；示例里改成明确的占位提示。
    $key_hint = $active_keys === array()
        ? 'wyk-你的密钥'
        : 'wyk-…（' . esc_html((string) ($active_keys[0]['key_prefix'] ?? '')) . '…，见下方访问密钥）';

    $html  = '<div class="wya-access">';

    // 0. 一句话状态 + 主地址（本地网关面板的核心信息位）
    $stats = class_exists('WanYesea_AI_Gateway_Store') ? WanYesea_AI_Gateway_Store::stats_24h() : array('calls' => 0, 'tokens' => 0, 'errors' => 0);
    $model_count = count($models);
    $state_text  = WanYesea_AI_Gateway_Config::is_enabled()
        ? sprintf(
            '%d 个模型 · %d 个密钥 · %d 次调用',
            $model_count,
            count($active_keys),
            (int) $stats['calls']
        )
        : '未启用';

    $html .= '<div class="wya-access__hero">';
    $html .= '<div class="wya-access__hero-text">';
    $html .= '<span class="wya-access__dot' . (WanYesea_AI_Gateway_Config::is_enabled() ? ' is-on' : '') . '" aria-hidden="true"></span>';
    $html .= '<span class="wya-access__hero-state">网关 ' . esc_html($state_text) . '</span>';
    $html .= '</div>';
    $html .= '<code class="wya-access__hero-url" title="Base URL">' . esc_html($base_url) . '</code>';
    $html .= '<button type="button" class="button button-small wya-access__hero-copy" data-wya-copy-text="'
        . esc_attr($base_url) . '"><i class="fa fa-copy"></i> 复制</button>';
    $html .= '</div>';

    // 1. 端点矩阵
    $html .= '<table class="widefat striped wya-gateway-table wya-access__table">';
    $html .= '<thead><tr><th class="wya-access__col-proto">协议</th><th class="wya-access__col-method">方法</th><th>地址</th></tr></thead><tbody>';
    $html .= '<tr><td>OpenAI 兼容</td><td><code>POST</code></td><td><code>' . esc_html($openai_url) . '</code></td></tr>';
    $html .= '<tr><td>OpenAI Responses</td><td><code>POST</code></td><td><code>' . esc_html($responses_url) . '</code></td></tr>';
    $html .= '<tr><td>Anthropic Messages</td><td><code>POST</code></td><td><code>' . esc_html($anthropic_url) . '</code></td></tr>';
    $html .= '<tr><td>Anthropic Token 计数</td><td><code>POST</code></td><td><code>' . esc_html($count_url) . '</code></td></tr>';
    $html .= '<tr><td>模型列表</td><td><code>GET</code></td><td><code>' . esc_html($models_url) . '</code></td></tr>';
    $html .= '</tbody></table>';

    $html .= '<ul class="wya-access__facts">';
    $html .= '<li><strong>Base URL</strong>（OpenAI 兼容客户端）：<code>' . esc_html($base_url) . '</code></li>';
    $html .= '<li><strong>鉴权</strong>：OpenAI 兼容用 <code>Authorization: Bearer wyk-…</code>，'
        . 'Anthropic 客户端用 <code>x-api-key: wyk-…</code>；密钥在下方「访问密钥」创建。</li>';
    $html .= '<li><strong>model</strong>：填下面任一模型 ID；填 <code>auto</code> 或留空则由「路由」Tab 决定上游。</li>';
    $html .= '<li><strong>流式</strong>：请求体带 <code>"stream": true</code> 即按 SSE 返回，三种协议都支持。</li>';
    $html .= '<li><strong>Agent 能力</strong>：<code>tools</code> / <code>tool_choice</code>、工具结果、图片与流式工具参数会在 OpenAI、Anthropic、Google 上游之间自动转换。</li>';
    $html .= '</ul>';

    // 2. 可用模型
    $html .= '<h3 class="wya-access__title">可用模型（' . count($models) . '）</h3>';
    if ($models === array()) {
        $html .= '<p class="muted-3-color em09" style="margin:0 0 4px">还没有可用模型：先到「供应商」配置密钥并在模型池里勾选，再回来看这里。</p>';
    } else {
        $html .= '<details class="wya-access__models-details">';
        $html .= '<summary>展开全部 ' . count($models) . ' 个模型 ID</summary>';
        $html .= '<div class="wya-access__models">';
        foreach ($models as $model_id) {
            $html .= '<code class="wya-access__model">' . esc_html($model_id) . '</code>';
        }
        $html .= '</div>';
        $html .= '</details>';
        $html .= '<p class="wy-adm__fnote" style="margin:6px 0 0">'
            . '这是当前可路由的全部文本模型（与 <code>' . esc_html($models_url) . '</code> 返回一致）。'
            . '</p>';
    }

    // 3. 示例代码
    $samples = array(
        'openai-env' => array(
            'label' => '环境变量 · OpenAI 兼容',
            'code'  => "OPENAI_BASE_URL=\"{$base_url}\"\n"
                . "OPENAI_API_KEY=\"{$key_hint}\"",
        ),
        'anthropic-env' => array(
            'label' => '环境变量 · Anthropic',
            'code'  => "ANTHROPIC_BASE_URL=\"" . WanYesea_AI_Gateway_Config::anthropic_base_url() . "\"\n"
                . "ANTHROPIC_API_KEY=\"{$key_hint}\"",
        ),
        'curl-openai' => array(
            'label' => 'cURL · OpenAI 兼容',
            'code'  => "curl {$openai_url} \\\n"
                . "  -H \"Authorization: Bearer {$key_hint}\" \\\n"
                . "  -H \"Content-Type: application/json\" \\\n"
                . "  -d '{\n"
                . "    \"model\": \"auto\",\n"
                . "    \"messages\": [{\"role\": \"user\", \"content\": \"你好，介绍一下你自己\"}]\n"
                . "  }'",
        ),
        'curl-responses' => array(
            'label' => 'cURL · OpenAI Responses',
            'code'  => "curl {$responses_url} \\\n"
                . "  -H \"Authorization: Bearer {$key_hint}\" \\\n"
                . "  -H \"Content-Type: application/json\" \\\n"
                . "  -d '{\n"
                . "    \"model\": \"auto\",\n"
                . "    \"input\": \"你好\"\n"
                . "  }'",
        ),
        'curl-anthropic' => array(
            'label' => 'cURL · Anthropic Messages',
            'code'  => "curl {$anthropic_url} \\\n"
                . "  -H \"x-api-key: {$key_hint}\" \\\n"
                . "  -H \"anthropic-version: 2023-06-01\" \\\n"
                . "  -H \"Content-Type: application/json\" \\\n"
                . "  -d '{\n"
                . "    \"model\": \"auto\",\n"
                . "    \"max_tokens\": 1024,\n"
                . "    \"messages\": [{\"role\": \"user\", \"content\": \"你好\"}]\n"
                . "  }'",
        ),
        'python-openai' => array(
            'label' => 'Python · OpenAI SDK',
            'code'  => "from openai import OpenAI\n\n"
                . "client = OpenAI(\n"
                . "    base_url=\"{$base_url}\",\n"
                . "    api_key=\"{$key_hint}\",\n"
                . ")\n\n"
                . "resp = client.chat.completions.create(\n"
                . "    model=\"auto\",\n"
                . "    messages=[{\"role\": \"user\", \"content\": \"你好\"}],\n"
                . ")\n"
                . "print(resp.choices[0].message.content)",
        ),
        'node-openai' => array(
            'label' => 'Node.js · OpenAI SDK',
            'code'  => "import OpenAI from 'openai';\n\n"
                . "const client = new OpenAI({\n"
                . "  baseURL: '{$base_url}',\n"
                . "  apiKey: '{$key_hint}',\n"
                . "});\n\n"
                . "const resp = await client.chat.completions.create({\n"
                . "  model: 'auto',\n"
                . "  messages: [{ role: 'user', content: '你好' }],\n"
                . "});\n"
                . "console.log(resp.choices[0].message.content);",
        ),
        'python-anthropic' => array(
            'label' => 'Python · Anthropic SDK',
            'code'  => "from anthropic import Anthropic\n\n"
                . "client = Anthropic(\n"
                . "    base_url=\"" . WanYesea_AI_Gateway_Config::anthropic_base_url() . "\",\n"
                . "    api_key=\"{$key_hint}\",\n"
                . ")\n\n"
                . "msg = client.messages.create(\n"
                . "    model=\"auto\",\n"
                . "    max_tokens=1024,\n"
                . "    messages=[{\"role\": \"user\", \"content\": \"你好\"}],\n"
                . ")\n"
                . "print(msg.content[0].text)",
        ),
        'count-tokens' => array(
            'label' => 'Anthropic · Token 计数',
            'code'  => "curl {$count_url} \\\n"
                . "  -H \"x-api-key: {$key_hint}\" \\\n"
                . "  -H \"anthropic-version: 2023-06-01\" \\\n"
                . "  -H \"Content-Type: application/json\" \\\n"
                . "  -d '{\n"
                . "    \"model\": \"auto\",\n"
                . "    \"messages\": [{\"role\": \"user\", \"content\": \"你好\"}]\n"
                . "  }'",
        ),
        'models' => array(
            'label' => '查询模型列表',
            'code'  => "curl {$models_url} \\\n"
                . "  -H \"Authorization: Bearer {$key_hint}\"",
        ),
    );

    $html .= '<h3 class="wya-access__title">示例代码</h3>';
    $html .= '<div class="wya-access__samples" data-wya-samples>';
    $html .= '<div class="wya-access__tabs" role="tablist">';
    $first = true;
    foreach ($samples as $sid => $sample) {
        $html .= '<button type="button" class="wya-access__tab' . ($first ? ' is-active' : '') . '"'
            . ' data-wya-sample-tab="' . esc_attr($sid) . '" role="tab">' . esc_html($sample['label']) . '</button>';
        $first = false;
    }
    $html .= '</div>';

    $first = true;
    foreach ($samples as $sid => $sample) {
        $html .= '<div class="wya-access__pane' . ($first ? ' is-active' : '') . '" data-wya-sample-pane="' . esc_attr($sid) . '">';
        $html .= wanyesea_ai_gateway_code_block('wya-code-' . $sid, $sample['code']);
        $html .= '</div>';
        $first = false;
    }
    $html .= '</div>';

    $html .= '<p class="wy-adm__fnote" style="margin:12px 0 0">'
        . '示例里的密钥是占位符：在下方「访问密钥」创建后，用创建时显示的明文替换。'
        . '忘了就吊销重建。'
        . '</p>';

    $html .= '</div>';

    return $html;
}

/**
 * 密钥表格。
 *
 * @return string
 */
function wanyesea_ai_gateway_keys_table_html() {
    $keys = WanYesea_AI_Gateway_Store::list_keys();

    // 头部创建表单：名称 + 按钮；创建后弹出的明文只在当次可见。
    $html  = '<div class="wya-gateway-keys__create">';
    $html .= '<input type="text" class="regular-text" data-wya-gateway-key-name'
        . '" placeholder="密钥名称（如：Codex 桌面端）" maxlength="100">';
    $html .= ' <button type="button" class="button button-primary" data-wya-gateway-key-create>'
        . '<i class="fa fa-plus"></i> 创建密钥</button>';
    $html .= '</div>';

    $html .= '<div class="wya-gateway-keys__token" data-wya-gateway-key-token-wrap style="display:none">';
    $html .= '<label>新密钥（只显示这一次，请立即复制）</label>';
    $html .= '<input type="text" class="regular-text" readonly="readonly" data-wya-gateway-key-token>';
    $html .= ' <button type="button" class="button" data-wya-gateway-key-token-copy>复制</button>';
    $html .= '</div>';

    if ($keys === array()) {
        return $html . '<p class="muted-3-color em09" style="margin:10px 0 0">'
            . '还没有访问密钥。创建后即可在任何支持 OpenAI / Anthropic 的客户端中使用。</p>';
    }

    $html  = '<div class="wya-gateway-table-wrap"><table class="widefat striped wya-gateway-table">';
    $html .= '<thead><tr>';
    $html .= '<th>名称</th><th>前缀</th><th>能力</th><th>RPM</th><th>配额</th><th>已用</th><th>最近使用</th><th>状态</th><th>操作</th>';
    $html .= '</tr></thead><tbody>';

    foreach ($keys as $row) {
        $id        = (int) $row['id'];
        $active    = (int) $row['status'] === 1;
        $last_used = !empty($row['last_used_at']) ? get_date_from_gmt((string) $row['last_used_at'], 'Y-m-d H:i') : '—';
        $quota     = (int) $row['quota_tokens'];
        $used      = (int) $row['used_tokens'];

        $html .= '<tr>';
        $html .= '<td>' . esc_html((string) $row['name']) . '</td>';
        $html .= '<td><code>' . esc_html((string) $row['key_prefix']) . '…</code></td>';
        $html .= '<td>' . esc_html((string) $row['scopes']) . '</td>';
        $html .= '<td>' . ((int) $row['rpm_limit'] > 0 ? esc_html((string) (int) $row['rpm_limit']) : '不限') . '</td>';
        $html .= '<td>' . ($quota > 0 ? esc_html((string) $quota) : '不限') . '</td>';
        $html .= '<td>' . esc_html((string) $used) . '</td>';
        $html .= '<td>' . esc_html($last_used) . '</td>';
        $html .= '<td>' . ($active
            ? '<span class="wya-badge wya-badge--ok">启用</span>'
            : '<span class="wya-badge wya-badge--warn">已吊销</span>') . '</td>';
        $html .= '<td>';
        $html .= '<button type="button" class="button button-small"'
            . ' data-wya-gateway-key-status="' . esc_attr((string) $id) . '"'
            . ' data-wya-gateway-key-status-value="' . ($active ? '0' : '1') . '">';
        $html .= $active ? '吊销' : '启用';
        $html .= '</button> ';
        $html .= '<button type="button" class="button button-small" data-wya-gateway-key-delete="' . esc_attr((string) $id) . '">删除</button>';
        $html .= '</td>';
        $html .= '</tr>';
    }

    $html .= '</tbody></table></div>';

    return $html;
}

/**
 * 最近调用日志表格。
 *
 * @param int $limit
 * @return string
 */
function wanyesea_ai_gateway_logs_table_html($limit = 30) {
    $logs = WanYesea_AI_Gateway_Store::recent_logs($limit);

    if ($logs === array()) {
        return '<p class="muted-3-color em09" style="margin:0">暂无调用记录。</p>';
    }

    $html  = '<div class="wya-gateway-table-wrap"><table class="widefat striped wya-gateway-table">';
    $html .= '<thead><tr>';
    $html .= '<th>时间</th><th>密钥</th><th>协议</th><th>Provider / 模型</th><th>状态</th><th>Token</th><th>耗时</th><th>流式</th><th>IP</th>';
    $html .= '</tr></thead><tbody>';

    foreach ($logs as $row) {
        $ip = '';
        if (!empty($row['ip']) && function_exists('inet_ntop')) {
            $decoded = @inet_ntop((string) $row['ip']);
            $ip      = is_string($decoded) ? $decoded : '';
        }

        $tokens = (int) $row['prompt_tokens'] + (int) $row['completion_tokens'];
        $status = (int) $row['status'];

        $html .= '<tr>';
        $html .= '<td>' . esc_html(get_date_from_gmt((string) $row['created_at'], 'Y-m-d H:i:s')) . '</td>';
        $html .= '<td>' . esc_html(($row['key_name'] ?? '') !== '' ? (string) $row['key_name'] : '—') . '</td>';
        $html .= '<td>' . esc_html((string) $row['protocol']) . '</td>';
        $html .= '<td><code>' . esc_html((string) $row['provider_id']) . '</code> / ' . esc_html((string) $row['model_id']) . '</td>';
        $html .= '<td>' . esc_html((string) $status) . '</td>';
        $html .= '<td>' . esc_html((string) $tokens) . '</td>';
        $html .= '<td>' . esc_html((string) (int) $row['latency_ms']) . 'ms</td>';
        $html .= '<td>' . (!empty($row['stream']) ? '是' : '否') . '</td>';
        $html .= '<td>' . esc_html($ip) . '</td>';
        $html .= '</tr>';
    }

    $html .= '</tbody></table></div>';

    return $html;
}
