<?php
/**
 * WanYesea AI 设置页模板（WanYesea UI 卡片式）。
 *
 * @var array  $opt
 * @var array  $ctx
 * @var string $active_tab
 */

if (!defined('ABSPATH')) {
    exit;
}

$on  = WANYESEA_AI_OPTION;
$nm  = static function ($key) use ($on) {
    return esc_attr($on . '[' . $key . ']');
};
$val = static function ($key, $default = '') use ($opt) {
    return isset($opt[$key]) ? $opt[$key] : $default;
};
$chk = static function ($key) use ($val) {
    return !empty($val($key)) ? ' checked' : '';
};

$plugin_name   = !empty($ctx['title']) ? $ctx['title'] : 'WanYesea AI';
$version       = !empty($ctx['version']) ? $ctx['version'] : '';
$ai_settings   = admin_url('options-general.php?page=ai-wp-admin');
$connectors    = admin_url('options-connectors.php');
$provider_ids  = function_exists('wanyesea_ai_connect_provider_ids') ? wanyesea_ai_connect_provider_ids() : array();
$meta_all      = function_exists('wanyesea_ai_connect_provider_meta') ? wanyesea_ai_connect_provider_meta() : array();

$locale_label = function_exists('get_user_locale') ? get_user_locale() : get_locale();
$zh_site      = function_exists('wanyesea_ai_i18n_locale_is_chinese') && wanyesea_ai_i18n_locale_is_chinese();

$backups      = get_option($on . '_backup', array());
$backup_count = is_array($backups) ? count($backups) : 0;

$gateway_routing = class_exists('WanYesea_AI_Router') ? WanYesea_AI_Router::get() : array('default' => array('text' => array('provider' => '', 'model' => ''), 'image' => array('provider' => '', 'model' => ''), 'overrides' => array()), 'overrides' => array());
$provider_choices = class_exists('WanYesea_AI_Provider_Registry') ? WanYesea_AI_Provider_Registry::choices() : array();
// 「网关」Tab 是本站对外的接入点，统计也按接入点口径来。
$gateway_online  = class_exists('WanYesea_AI_Gateway_Config') && WanYesea_AI_Gateway_Config::is_enabled();
$gateway_keys    = class_exists('WanYesea_AI_Gateway_Store') ? WanYesea_AI_Gateway_Store::list_keys() : array();
$gateway_active_keys = 0;
foreach ($gateway_keys as $gateway_key_row) {
    if ((int) ($gateway_key_row['status'] ?? 0) === 1) {
        $gateway_active_keys++;
    }
}
$gateway_models = class_exists('WanYesea_AI_Provider_Registry')
    ? WanYesea_AI_Provider_Registry::all_model_ids('text')
    : array();

$tab_is = static function ($id) use ($active_tab) {
    return $active_tab === $id ? ' is-active' : '';
};

?>
<div class="wrap wy-adm wy-adm--ai<?php echo !empty($ctx['is_dark']) ? ' wy-adm--dark' : ''; ?>"
     style="--wy-adm-accent:<?php echo esc_attr($ctx['accent']); ?>;<?php echo esc_attr($ctx['accent_vars']); ?>"
     data-wya-active-tab="<?php echo esc_attr($active_tab); ?>">

    <p class="wy-adm__crumb">
        <span><?php echo esc_html($ctx['crumb_group']); ?></span>
        <span class="wy-adm__crumbsep" aria-hidden="true"></span>
        <span class="wy-adm__crumbnow"><?php echo esc_html($plugin_name); ?></span>
    </p>

    <hr class="wp-header-end">

    <?php if (!empty($ctx['saved'])) : ?>
        <div class="notice notice-success is-dismissible"><p>设置已保存。</p></div>
    <?php endif; ?>

    <form method="post" action="<?php echo esc_url(admin_url('admin.php?page=' . WANYESEA_AI_SLUG)); ?>" class="wy-adm__form">
        <?php wp_nonce_field('wanyesea_ai_save'); ?>
        <input type="hidden" name="wanyesea_ai_save" value="1">
        <input type="hidden" name="_wanyesea_ai_page" value="<?php echo esc_attr(WANYESEA_AI_SLUG); ?>">

        <header class="wy-adm__head">
            <span class="wy-adm__tile">
                <span class="dashicons dashicons-superhero" aria-hidden="true"></span>
            </span>
            <div class="wy-adm__meta">
                <h1 class="wy-adm__title">
                    <?php echo esc_html($plugin_name); ?>
                    <?php if ($version !== '') : ?>
                        <span class="wy-adm__ver">v<?php echo esc_html($version); ?></span>
                    <?php endif; ?>
                </h1>
                <p class="wy-adm__desc">上游供应商、对外 AI 网关、统一路由、草稿与评论回复。</p>
                <p class="wy-adm__stats">
                    <span class="wy-adm__stat<?php echo !empty($gateway_online) ? ' is-on' : ' is-off'; ?>">
                        <?php echo !empty($gateway_online) ? '网关运行中' : '网关已关闭'; ?>
                    </span>
                    <span class="wy-adm__stat">作者：晚夜深秋</span>
                </p>
            </div>
            <div class="wy-adm__actions">
                <button type="submit" class="button button-primary">保存设置</button>
            </div>
        </header>

        <nav class="wy-adm__tabs" aria-label="设置分区">
            <button type="button" class="wy-adm__tab<?php echo $tab_is('start'); ?>" data-wy-adm-tab="start">开始</button>
            <button type="button" class="wy-adm__tab<?php echo $tab_is('provider'); ?>" data-wy-adm-tab="provider">供应商</button>
            <button type="button" class="wy-adm__tab<?php echo $tab_is('gateway'); ?>" data-wy-adm-tab="gateway">网关</button>
            <button type="button" class="wy-adm__tab<?php echo $tab_is('routing'); ?>" data-wy-adm-tab="routing">路由</button>
            <button type="button" class="wy-adm__tab<?php echo $tab_is('features'); ?>" data-wy-adm-tab="features">功能</button>
            <button type="button" class="wy-adm__tab<?php echo $tab_is('i18n'); ?>" data-wy-adm-tab="i18n">界面汉化</button>
            <button type="button" class="wy-adm__tab<?php echo $tab_is('log'); ?>" data-wy-adm-tab="log">更新日志</button>
            <button type="button" class="wy-adm__tab<?php echo $tab_is('backup'); ?>" data-wy-adm-tab="backup">备份导入</button>
        </nav>

        <div class="wy-adm__main">

            <?php /* ========== 开始 ========== */ ?>
            <div class="wy-adm__panel<?php echo $tab_is('start'); ?>" data-wy-adm-panel="start">
                <section class="wy-adm__card">
                    <header class="wy-adm__cardhead">
                        <h2 class="wy-adm__cardtitle">欢迎使用 <?php echo esc_html($plugin_name); ?></h2>
                        <p class="wy-adm__carddesc">
                            <?php
                            if (class_exists('WanYesea_AI_Config')) {
                                echo esc_html(WanYesea_AI_Config::get_description());
                            }
                            ?>
                        </p>
                    </header>
                    <div class="wy-adm__cardbody">
                        <div class="wy-adm__callout wy-adm__callout--info">
                            <strong>环境要求</strong>：
                            <?php
                            echo class_exists('WanYesea_AI_Config')
                                ? wp_kses_post(WanYesea_AI_Config::get_env_requirements_html())
                                : 'WordPress 7.0+、WanYesea UI';
                            ?>。
                        </div>

                        <div class="wya-gateway-overview">
                            <div class="wya-gateway-overview__item">
                                <span class="wya-gateway-overview__label">网关</span>
                                <span class="wya-gateway-overview__value">
                                    <?php echo $gateway_online
                                        ? '<span class="wya-badge wya-badge--ok">运行中</span>'
                                        : '<span class="wya-badge wya-badge--warn">已关闭</span>'; ?>
                                </span>
                            </div>
                            <div class="wya-gateway-overview__item">
                                <span class="wya-gateway-overview__label">可用模型</span>
                                <span class="wya-gateway-overview__value"><?php echo esc_html((string) count($gateway_models)); ?> 个</span>
                            </div>
                            <div class="wya-gateway-overview__item">
                                <span class="wya-gateway-overview__label">访问密钥</span>
                                <span class="wya-gateway-overview__value"><?php echo esc_html((string) $gateway_active_keys); ?> 个启用</span>
                            </div>
                        </div>

                        <p class="wy-adm__fname" style="margin:0 0 8px">系统与能力</p>
                        <div class="wya-start-env">
                            <?php
                            if (function_exists('wanyesea_ai_connect_system_env_html')) {
                                echo wp_kses_post(wanyesea_ai_connect_system_env_html());
                            }
                            if (function_exists('wanyesea_ai_connect_text_gen_env_html')) {
                                echo wp_kses_post(wanyesea_ai_connect_text_gen_env_html());
                            }
                            if (function_exists('wanyesea_ai_connect_image_gen_env_html')) {
                                echo wp_kses_post(wanyesea_ai_connect_image_gen_env_html());
                            }
                            ?>
                        </div>

                        <ol class="wya-welcome-steps">
                            <li>打开 <strong>供应商</strong>，确认环境检测就绪并配置上游 API Key；</li>
                            <li>打开 <strong>网关</strong>，打开端点开关并创建访问密钥；</li>
                            <li>在 <strong>路由</strong> 中设置默认文本 / 图像模型（可留空自动兜底）；</li>
                            <li>在 <strong>供应商详情</strong>里「获取模型」「测试模型」，验证文本 / 出图链路。</li>
                        </ol>
                        <p class="wy-adm__fnote">
                            <a href="<?php echo esc_url($ai_settings); ?>">设置 → AI</a>
                            · <a href="<?php echo esc_url($connectors); ?>">设置 → 连接</a>
                            · <a href="https://github.com/WordPress/ai" target="_blank" rel="noopener noreferrer">WordPress AI</a>
                        </p>
                    </div>
                </section>
            </div>

<?php /* ========== 供应商 Provider ========== */ ?>
            <div class="wy-adm__panel<?php echo $tab_is('provider'); ?>" data-wy-adm-panel="provider">
                <section class="wy-adm__card">
                    <header class="wy-adm__cardhead">
                        <h2 class="wy-adm__cardtitle">上游供应商</h2>
                        <p class="wy-adm__carddesc">已配置的供应商显示在上方；未配置的厂商放在下方「添加供应商」里，点开即可填密钥与模型。</p>
                    </header>
                    <div class="wy-adm__cardbody --flush">
                        <div class="wya-prov" id="wya-providers" data-wya-providers>
                            <div class="wya-prov__toolbar">
                                <input type="search" class="wya-prov__search" data-wya-provider-search placeholder="查找供应商">
                            </div>
                            <div class="wya-prov__list" data-wya-provider-list>
                                <p class="muted-3-color em09">正在加载供应商…</p>
                            </div>
                        </div>
                        <p class="wy-adm__fnote" style="margin:12px 0 0">
                            <a href="<?php echo esc_url($ai_settings); ?>">AI 功能设置</a>
                            · <a href="<?php echo esc_url($connectors); ?>">官方连接页</a>
                        </p>
                    </div>
                </section>
            </div>
            <?php /* ========== 网关（对外接入点） ========== */ ?>
            <div class="wy-adm__panel<?php echo $tab_is('gateway'); ?> wya-section-ai-gateway" data-wy-adm-panel="gateway">
                <section class="wy-adm__card">
                    <header class="wy-adm__cardhead">
                        <h2 class="wy-adm__cardtitle">网关</h2>
                        <p class="wy-adm__carddesc">
                            本站对外提供的 OpenAI / Anthropic 兼容接入点。
                            把下面的 <strong>Base URL</strong> 与 <strong>API 密钥</strong> 填进任何客户端
                            （Codex、Cherry Studio、Cline、Roo Code 等）即可直接使用，模型填
                            <code>auto</code> 或下面列出的任一 ID。
                        </p>
                    </header>
                    <div class="wy-adm__cardbody">
                        <?php if (function_exists('wanyesea_ai_gateway_access_html')) : ?>
                            <div class="wya-gateway-access" data-wya-gateway-access>
                                <?php echo wanyesea_ai_gateway_access_html(); // 自产转义 HTML，不过 wp_kses_post（会掉 input） ?>
                            </div>
                        <?php endif; ?>

                        <?php if (function_exists('wanyesea_ai_gateway_keys_table_html')) : ?>
                            <h3 class="wya-access__title" style="margin-top:20px">访问密钥</h3>
                            <p class="wy-adm__fnote" style="margin:0 0 10px">
                                密钥用于其他端接入本站网关。创建后明文只显示一次，请立即复制保存。
                            </p>
                            <div class="wya-gateway-keys" data-wya-gateway-keys
                                 data-nonce="<?php echo esc_attr(function_exists('wanyesea_ai_gateway_admin_nonce') ? wanyesea_ai_gateway_admin_nonce() : ''); ?>"
                                 data-ajax="<?php echo esc_attr(admin_url('admin-ajax.php')); ?>">
                                <?php echo wanyesea_ai_gateway_keys_table_html(); ?>
                            </div>
                        <?php endif; ?>

                        <?php if (function_exists('wanyesea_ai_gateway_logs_table_html')) : ?>
                            <h3 class="wya-access__title" style="margin-top:20px">最近调用</h3>
                            <div class="wya-gateway-logs" data-wya-gateway-logs>
                                <?php echo wanyesea_ai_gateway_logs_table_html(30); ?>
                            </div>
                        <?php endif; ?>

                        <?php /* 端点总开关：关掉后所有 /wp-json/wanyesea-gateway/v1/* 返回 404 */ ?>
                        <div class="wya-gateway-endpoint" data-wya-gateway-endpoint
                             data-nonce="<?php echo esc_attr(function_exists('wanyesea_ai_gateway_admin_nonce') ? wanyesea_ai_gateway_admin_nonce() : ''); ?>"
                             data-ajax="<?php echo esc_attr(admin_url('admin-ajax.php')); ?>"
                             data-on="<?php echo class_exists('WanYesea_AI_Gateway_Config') && WanYesea_AI_Gateway_Config::is_enabled() ? '1' : '0'; ?>">
                            <label class="wy-adm__switch">
                                <input type="checkbox" data-wya-gateway-endpoint-toggle
                                    <?php checked(class_exists('WanYesea_AI_Gateway_Config') && WanYesea_AI_Gateway_Config::is_enabled()); ?>>
                                <span class="wy-adm__track" aria-hidden="true"></span>
                            </label>
                            <span class="wy-adm__fname" style="margin-left:8px">启用网关</span>
                            <span class="wya-gateway-endpoint__hint muted-3-color em09" data-wya-gateway-endpoint-hint
                                  style="margin-left:10px"></span>
                            <p class="wy-adm__fnote" style="margin:8px 0 0">
                                关闭后所有接入地址返回 404，已发给别人的客户端会立即失效。
                            </p>
                        </div>
                    </div>
                </section>
            </div>

            <?php /* ========== 路由 ========== */ ?>
            <div class="wy-adm__panel<?php echo $tab_is('routing'); ?>" data-wy-adm-panel="routing">
                <section class="wy-adm__card">
                    <header class="wy-adm__cardhead">
                        <h2 class="wy-adm__cardtitle">全局默认</h2>
                        <p class="wy-adm__carddesc">请求指定模型时优先按模型反查 Provider；模型填 <code>auto</code> 或留空则按这里选择。</p>
                    </header>
                    <div class="wy-adm__cardbody">
                        <?php
                        $routing_defaults = isset($gateway_routing['default']) && is_array($gateway_routing['default'])
                            ? $gateway_routing['default']
                            : array();
                        foreach (array('text' => '文本', 'image' => '图像') as $cap => $cap_label) :
                            $row = isset($routing_defaults[$cap]) ? $routing_defaults[$cap] : array('provider' => '', 'model' => '');
                            ?>
                            <div class="wy-adm__field">
                                <div class="wy-adm__fmeta">
                                    <span class="wy-adm__fname">默认<?php echo esc_html($cap_label); ?> Provider</span>
                                    <span class="wy-adm__fdesc">留空则使用首个可用 Provider</span>
                                </div>
                                <div class="wy-adm__fctrl">
                                    <select class="wy-adm__select" name="<?php echo $nm('routing[default][' . $cap . '][provider]'); ?>">
                                        <option value="">— 自动 —</option>
                                        <?php foreach ($provider_choices as $pid => $plabel) : ?>
                                            <option value="<?php echo esc_attr($pid); ?>"<?php selected($row['provider'], $pid); ?>>
                                                <?php echo esc_html($plabel); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input class="wy-adm__input" type="text"
                                           name="<?php echo $nm('routing[default][' . $cap . '][model]'); ?>"
                                           value="<?php echo esc_attr($row['model']); ?>"
                                           list="wya-routing-<?php echo esc_attr($cap); ?>-models"
                                           placeholder="模型 ID，留空自动选择">
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>

                <section class="wy-adm__card">
                    <header class="wy-adm__cardhead">
                        <h2 class="wy-adm__cardtitle">特例覆盖</h2>
                        <p class="wy-adm__carddesc">优先级：ability &gt; feature &gt; source；每行只覆盖指定能力。</p>
                    </header>
                    <div class="wy-adm__cardbody">
                        <datalist id="wya-routing-text-models">
                            <?php foreach (WanYesea_AI_Provider_Registry::all_model_ids('text') as $model_id) : ?>
                                <option value="<?php echo esc_attr($model_id); ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                        <datalist id="wya-routing-image-models">
                            <?php foreach (WanYesea_AI_Provider_Registry::all_model_ids('image') as $model_id) : ?>
                                <option value="<?php echo esc_attr($model_id); ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                        <div class="wya-routing-rows" data-wya-routing-rows>
                            <?php
                            $overrides = isset($gateway_routing['overrides']) && is_array($gateway_routing['overrides'])
                                ? $gateway_routing['overrides']
                                : array();
                            if ($overrides === array()) {
                                $overrides = array(array('match' => 'source', 'value' => '', 'capability' => 'text', 'provider' => '', 'model' => '', 'enabled' => 1));
                            }
                            foreach ($overrides as $index => $override) :
                                ?>
                                <div class="wya-routing-row" data-wya-routing-row>
                                    <select name="<?php echo $nm('routing[overrides][' . $index . '][match]'); ?>">
                                        <?php
                                        $match_types = array('source' => '来源', 'feature' => '功能', 'ability' => 'Ability');
                                        foreach ($match_types as $mk => $ml) :
                                            ?>
                                            <option value="<?php echo esc_attr($mk); ?>"<?php selected($override['match'] ?? 'source', $mk); ?>><?php echo esc_html($ml); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="text" name="<?php echo $nm('routing[overrides][' . $index . '][value]'); ?>"
                                           value="<?php echo esc_attr((string) ($override['value'] ?? '')); ?>"
                                           list="wya-routing-values" placeholder="如 inbound / title-generation / ai/title-generation">
                                    <select name="<?php echo $nm('routing[overrides][' . $index . '][capability]'); ?>"
                                            data-wya-routing-capability>
                                        <option value="text"<?php selected($override['capability'] ?? 'text', 'text'); ?>>文本</option>
                                        <option value="image"<?php selected($override['capability'] ?? 'text', 'image'); ?>>图像</option>
                                    </select>
                                    <select name="<?php echo $nm('routing[overrides][' . $index . '][provider]'); ?>">
                                        <option value="">— 不覆盖 —</option>
                                        <?php foreach ($provider_choices as $pid => $plabel) : ?>
                                            <option value="<?php echo esc_attr($pid); ?>"<?php selected($override['provider'] ?? '', $pid); ?>>
                                                <?php echo esc_html($plabel); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="text" name="<?php echo $nm('routing[overrides][' . $index . '][model]'); ?>"
                                           value="<?php echo esc_attr((string) ($override['model'] ?? '')); ?>"
                                           list="wya-routing-<?php echo esc_attr(($override['capability'] ?? 'text') === 'image' ? 'image' : 'text'); ?>-models"
                                           data-wya-routing-model placeholder="模型，留空自动">
                                    <input type="hidden" name="<?php echo $nm('routing[overrides][' . $index . '][enabled]'); ?>" value="0">
                                    <label><input type="checkbox" name="<?php echo $nm('routing[overrides][' . $index . '][enabled]'); ?>" value="1"
                                        <?php echo !empty($override['enabled']) ? ' checked' : ''; ?>> 启用</label>
                                    <button type="button" class="button button-small" data-wya-routing-remove>移除</button>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <datalist id="wya-routing-values">
                            <option value="inbound"></option>
                            <option value="draft"></option>
                            <option value="comment"></option>
                            <option value="im"></option>
                            <?php
                            if (function_exists('wanyesea_ai_text_generation_ability_names')) {
                                foreach (wanyesea_ai_text_generation_ability_names() as $ability_name) {
                                    echo '<option value="' . esc_attr($ability_name) . '"></option>';
                                    $feature = strpos($ability_name, 'ai/') === 0 ? substr($ability_name, 3) : '';
                                    if ($feature !== '') {
                                        echo '<option value="' . esc_attr($feature) . '"></option>';
                                    }
                                }
                            }
                            ?>
                        </datalist>
                        <p style="margin-top:12px">
                            <button type="button" class="button" data-wya-routing-add>添加覆盖</button>
                        </p>
                    </div>
                </section>
            </div>

            <?php /* ========== 汉化 ========== */ ?>
            <div class="wy-adm__panel<?php echo $tab_is('i18n'); ?>" data-wy-adm-panel="i18n">
                <section class="wy-adm__card">
                    <header class="wy-adm__cardhead">
                        <h2 class="wy-adm__cardtitle">WordPress AI 界面汉化</h2>
                        <p class="wy-adm__carddesc">通过 gettext + wp.i18n + DOM 替换翻译「设置 → AI」等界面。</p>
                    </header>
                    <div class="wy-adm__cardbody">
                        <div class="wy-adm__callout wy-adm__callout--info">
                            当前界面语言：<code><?php echo esc_html($locale_label); ?></code>
                            <?php echo $zh_site ? '（已识别为中文）' : '（非中文环境时本功能不生效）'; ?>
                        </div>
                        <div class="wy-adm__field">
                            <div class="wy-adm__fmeta">
                                <span class="wy-adm__fname">启用界面汉化</span>
                                <span class="wy-adm__fdesc">仅 zh_* 语言生效；关闭后恢复英文原文</span>
                            </div>
                            <div class="wy-adm__fctrl">
                                <label class="wy-adm__switch">
                                    <input type="checkbox" name="<?php echo $nm('wp_ai_zh_i18n_enabled'); ?>" value="1"<?php echo $chk('wp_ai_zh_i18n_enabled'); ?>>
                                    <span class="wy-adm__track" aria-hidden="true"></span>
                                </label>
                            </div>
                        </div>
                    </div>
                </section>
            </div>

            <?php /* ========== 功能（草稿 / 评论回复） ========== */ ?>
            <div class="wy-adm__panel<?php echo $tab_is('features'); ?>" data-wy-adm-panel="features">
                <section class="wy-adm__card">
                    <header class="wy-adm__cardhead">
                        <h2 class="wy-adm__cardtitle">AI 文章草稿</h2>
                        <p class="wy-adm__carddesc">前台文章底部 AI 生成提示（样式对齐子比版权声明）。</p>
                    </header>
                    <div class="wy-adm__cardbody">
                        <div class="wy-adm__field">
                            <div class="wy-adm__fmeta">
                                <span class="wy-adm__fname">文章底部 AI 生成提示</span>
                            </div>
                            <div class="wy-adm__fctrl">
                                <label class="wy-adm__switch">
                                    <input type="checkbox" name="<?php echo $nm('post_draft_ai_notice_s'); ?>" value="1"<?php echo $chk('post_draft_ai_notice_s'); ?>>
                                    <span class="wy-adm__track" aria-hidden="true"></span>
                                </label>
                            </div>
                        </div>
                        <div class="wy-adm__field" data-wy-adm-show-if="<?php echo esc_attr($on . '[post_draft_ai_notice_s]'); ?>">
                            <div class="wy-adm__fmeta"><span class="wy-adm__fname">提示标题</span></div>
                            <div class="wy-adm__fctrl">
                                <input class="wy-adm__input" type="text" name="<?php echo $nm('post_draft_ai_notice_title'); ?>"
                                       value="<?php echo esc_attr($val('post_draft_ai_notice_title', 'AI 内容声明')); ?>">
                            </div>
                        </div>
                        <div class="wy-adm__field" data-wy-adm-show-if="<?php echo esc_attr($on . '[post_draft_ai_notice_s]'); ?>">
                            <div class="wy-adm__fmeta"><span class="wy-adm__fname">提示正文</span></div>
                            <div class="wy-adm__fctrl">
                                <textarea class="wy-adm__input" rows="3" name="<?php echo $nm('post_draft_ai_notice_text'); ?>"><?php
                                    echo esc_textarea($val('post_draft_ai_notice_text', '本文由 AI 辅助生成，内容仅供参考，请核实后使用。'));
                                ?></textarea>
                            </div>
                        </div>
                    </div>
                </section>

                <section class="wy-adm__card">
                    <header class="wy-adm__cardhead">
                        <h2 class="wy-adm__cardtitle">AI 评论回复</h2>
                        <p class="wy-adm__carddesc">读者评论过审后异步生成个性化回复。</p>
                    </header>
                    <div class="wy-adm__cardbody">
                        <?php
                        $cr_if = esc_attr($on . '[comment_reply_enabled]');
                        ?>
                        <div class="wy-adm__field">
                            <div class="wy-adm__fmeta">
                                <span class="wy-adm__fname">启用 AI 评论回复</span>
                            </div>
                            <div class="wy-adm__fctrl">
                                <label class="wy-adm__switch">
                                    <input type="checkbox" name="<?php echo $nm('comment_reply_enabled'); ?>" value="1"<?php echo $chk('comment_reply_enabled'); ?>>
                                    <span class="wy-adm__track" aria-hidden="true"></span>
                                </label>
                            </div>
                        </div>

                        <?php
                        $cr_switches = array(
                            'comment_reply_auto_on_approve' => array('新评论自动回复', '评论过审后异步生成并发布'),
                            'comment_reply_auto_approve'    => array('AI 回复自动过审', '关闭时以待审核写入'),
                            'comment_reply_show_badge'      => array('前台显示 AI 标识', '用户名旁显示 AI 小标签'),
                            'comment_reply_block_zibll_quick'=> array('屏蔽子比快捷回复', '与快捷回复完全一致时跳过'),
                        );
                        foreach ($cr_switches as $ck => $clabel) :
                            ?>
                            <div class="wy-adm__field" data-wy-adm-show-if="<?php echo $cr_if; ?>">
                                <div class="wy-adm__fmeta">
                                    <span class="wy-adm__fname"><?php echo esc_html($clabel[0]); ?></span>
                                    <span class="wy-adm__fdesc"><?php echo esc_html($clabel[1]); ?></span>
                                </div>
                                <div class="wy-adm__fctrl">
                                    <label class="wy-adm__switch">
                                        <input type="checkbox" name="<?php echo $nm($ck); ?>" value="1"<?php echo $chk($ck); ?>>
                                        <span class="wy-adm__track" aria-hidden="true"></span>
                                    </label>
                                </div>
                            </div>
                        <?php endforeach; ?>

                        <div class="wy-adm__field" data-wy-adm-show-if="<?php echo $cr_if; ?>">
                            <div class="wy-adm__fmeta">
                                <span class="wy-adm__fname">回复身份</span>
                            </div>
                            <div class="wy-adm__fctrl">
                                <select class="wy-adm__select" name="<?php echo $nm('comment_reply_author_mode'); ?>">
                                    <?php
                                    $modes = array(
                                        'post_author' => '文章作者',
                                        'site_admin'  => '站点管理员',
                                        'custom'      => '指定用户',
                                    );
                                    $cur = $val('comment_reply_author_mode', 'post_author');
                                    foreach ($modes as $mk => $ml) :
                                        ?>
                                        <option value="<?php echo esc_attr($mk); ?>"<?php selected($cur, $mk); ?>><?php echo esc_html($ml); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="wy-adm__field" data-wya-author-custom>
                            <div class="wy-adm__fmeta"><span class="wy-adm__fname">指定用户 ID</span></div>
                            <div class="wy-adm__fctrl">
                                <input class="wy-adm__input wy-adm__input--sm" type="number" min="1"
                                       name="<?php echo $nm('comment_reply_custom_user_id'); ?>"
                                       value="<?php echo esc_attr($val('comment_reply_custom_user_id', 1)); ?>">
                            </div>
                        </div>

                        <div class="wy-adm__field" data-wy-adm-show-if="<?php echo $cr_if; ?>">
                            <div class="wy-adm__fmeta">
                                <span class="wy-adm__fname">回复最大字数</span>
                                <span class="wy-adm__fdesc">建议 200–800</span>
                            </div>
                            <div class="wy-adm__fctrl">
                                <input class="wy-adm__input wy-adm__input--sm" type="number" min="50" max="2000"
                                       name="<?php echo $nm('comment_reply_max_chars'); ?>"
                                       value="<?php echo esc_attr($val('comment_reply_max_chars', 500)); ?>">
                            </div>
                        </div>

                        <div class="wy-adm__field" data-wy-adm-show-if="<?php echo $cr_if; ?>">
                            <div class="wy-adm__fmeta">
                                <span class="wy-adm__fname">自定义屏蔽语句</span>
                                <span class="wy-adm__fdesc">每行一条，完全一致则跳过</span>
                            </div>
                            <div class="wy-adm__fctrl">
                                <textarea class="wy-adm__input" rows="5" name="<?php echo $nm('comment_reply_block_phrases'); ?>"
                                          placeholder="例如：&#10;感谢分享&#10;学习了"><?php echo esc_textarea($val('comment_reply_block_phrases')); ?></textarea>
                            </div>
                        </div>

                        <div class="wy-adm__field" data-wy-adm-show-if="<?php echo $cr_if; ?>">
                            <div class="wy-adm__fmeta">
                                <span class="wy-adm__fname">默认补充说明</span>
                                <span class="wy-adm__fdesc">注入每次生成提示词</span>
                            </div>
                            <div class="wy-adm__fctrl">
                                <textarea class="wy-adm__input" rows="3" name="<?php echo $nm('comment_reply_extra_instructions'); ?>"><?php
                                    echo esc_textarea($val(
                                        'comment_reply_extra_instructions',
                                        '保持真诚、简洁，避免营销腔；不确定的内容请引导读者以文章为准。'
                                    ));
                                ?></textarea>
                            </div>
                        </div>
                    </div>
                </section>
            </div>


            <?php /* ========== 更新日志 ========== */ ?>
            <div class="wy-adm__panel<?php echo $tab_is('log'); ?>" data-wy-adm-panel="log">
                <section class="wy-adm__card">
                    <header class="wy-adm__cardhead">
                        <h2 class="wy-adm__cardtitle">更新日志</h2>
                        <p class="wy-adm__carddesc">
                            当前版本
                            <?php
                            if (class_exists('WanYesea_AI_Config')) {
                                echo wp_kses_post(WanYesea_AI_Config::get_version_badge_html());
                            }
                            ?>
                        </p>
                    </header>
                    <div class="wy-adm__cardbody">
                        <?php
                        if (class_exists('WanYesea_AI_Github_Updater')) {
                            echo wp_kses_post(WanYesea_AI_Github_Updater::get_status_panel_html());
                        }
                        if (class_exists('WanYesea_AI_UpdateLog')) {
                            $log_html = WanYesea_AI_UpdateLog::get_update_log_html();
                            echo '<div class="wya-update-log" id="update_log">';
                            echo $log_html !== '' ? wp_kses_post($log_html) : '<p class="muted-3-color">暂无更新日志</p>';
                            echo '</div>';
                        }
                        ?>
                    </div>
                </section>
            </div>

            <?php /* ========== 备份 ========== */ ?>
            <div class="wy-adm__panel<?php echo $tab_is('backup'); ?>" data-wy-adm-panel="backup">
                <section class="wy-adm__card">
                    <header class="wy-adm__cardhead">
                        <h2 class="wy-adm__cardtitle">自动备份</h2>
                        <p class="wy-adm__carddesc">定时留档，以及在恢复 / 导入 / 保存设置前自动留档。</p>
                    </header>
                    <div class="wy-adm__cardbody">
                        <div class="wy-adm__field">
                            <div class="wy-adm__fmeta">
                                <span class="wy-adm__fname">启用定时自动备份</span>
                                <span class="wy-adm__fdesc">按下方周期自动保存一份配置快照。依赖 WP-Cron，需要站点有访问触发。</span>
                            </div>
                            <div class="wy-adm__fctrl">
                                <label class="wy-adm__switch">
                                    <input type="checkbox" name="<?php echo $nm('backup_auto_cron'); ?>" value="1"
                                           data-depend-id="backup_auto_cron"<?php echo $chk('backup_auto_cron'); ?>>
                                    <span class="wy-adm__track" aria-hidden="true"></span>
                                </label>
                            </div>
                        </div>

                        <div class="wy-adm__field" data-wy-adm-show-if="<?php echo esc_attr($on . '[backup_auto_cron]'); ?>">
                            <div class="wy-adm__fmeta">
                                <span class="wy-adm__fname">执行周期</span>
                                <span class="wy-adm__fdesc">修改后保存设置即生效。</span>
                            </div>
                            <div class="wy-adm__fctrl">
                                <select class="wy-adm__select" name="<?php echo $nm('backup_auto_frequency'); ?>">
                                    <?php
                                    $freqs = function_exists('wanyesea_ai_backup_frequencies')
                                        ? wanyesea_ai_backup_frequencies()
                                        : array('daily' => '每日');
                                    $cur_freq = $val('backup_auto_frequency', 'daily');
                                    foreach ($freqs as $fk => $fl) :
                                        if ($fk === '') {
                                            continue;
                                        }
                                        ?>
                                        <option value="<?php echo esc_attr($fk); ?>"<?php selected($cur_freq, $fk); ?>><?php echo esc_html($fl); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="wy-adm__field" data-wy-adm-show-if="<?php echo esc_attr($on . '[backup_auto_cron]'); ?>">
                            <div class="wy-adm__fmeta">
                                <span class="wy-adm__fname">下次执行</span>
                                <span class="wy-adm__fdesc">WP-Cron 到点后由下一次访问触发，时间可能略有延迟。</span>
                            </div>
                            <div class="wy-adm__fctrl">
                                <code class="wya-badge"><?php
                                    echo esc_html(
                                        function_exists('wanyesea_ai_backup_next_run_label')
                                            ? wanyesea_ai_backup_next_run_label()
                                            : '—'
                                    );
                                ?></code>
                            </div>
                        </div>

                        <div class="wy-adm__field">
                            <div class="wy-adm__fmeta">
                                <span class="wy-adm__fname">保存设置时自动备份</span>
                                <span class="wy-adm__fdesc">每次点「保存设置」前留档。配置与最近一份完全相同时会自动跳过，不会产生冗余备份。</span>
                            </div>
                            <div class="wy-adm__fctrl">
                                <label class="wy-adm__switch">
                                    <input type="checkbox" name="<?php echo $nm('backup_auto_on_save'); ?>" value="1"
                                           data-depend-id="backup_auto_on_save"<?php echo $chk('backup_auto_on_save'); ?>>
                                    <span class="wy-adm__track" aria-hidden="true"></span>
                                </label>
                            </div>
                        </div>

                        <div class="wy-adm__field">
                            <div class="wy-adm__fmeta">
                                <span class="wy-adm__fname">手动备份保留份数</span>
                                <span class="wy-adm__fdesc">手动备份与自动备份分开计数，自动备份不会挤掉手动备份。</span>
                            </div>
                            <div class="wy-adm__fctrl">
                                <input class="wy-adm__input" type="number" min="1" max="50" step="1"
                                       name="<?php echo $nm('backup_keep_manual'); ?>"
                                       value="<?php echo esc_attr($val('backup_keep_manual', 10)); ?>">
                            </div>
                        </div>

                        <div class="wy-adm__field">
                            <div class="wy-adm__fmeta">
                                <span class="wy-adm__fname">自动备份保留份数</span>
                            </div>
                            <div class="wy-adm__fctrl">
                                <input class="wy-adm__input" type="number" min="1" max="50" step="1"
                                       name="<?php echo $nm('backup_keep_auto'); ?>"
                                       value="<?php echo esc_attr($val('backup_keep_auto', 5)); ?>">
                            </div>
                        </div>

                        <p style="margin-top:12px">
                            <button type="button" class="button" data-wya-backup-runnow>立即执行一次自动备份</button>
                        </p>
                        <div class="wya-backup-notice" data-wya-autobackup-notice aria-live="polite"></div>
                    </div>
                </section>

                <section class="wy-adm__card">
                    <header class="wy-adm__cardhead">
                        <h2 class="wy-adm__cardtitle">备份与恢复</h2>
                        <p class="wy-adm__carddesc">
                            手动保留 <?php echo esc_html(function_exists('wanyesea_ai_backup_keep_manual') ? wanyesea_ai_backup_keep_manual() : 10); ?> 份、自动保留 <?php echo esc_html(function_exists('wanyesea_ai_backup_keep_auto') ? wanyesea_ai_backup_keep_auto() : 5); ?> 份；长期归档请导出 JSON。
                        </p>
                    </header>
                    <div class="wy-adm__cardbody">
                        <div class="wy-adm__callout wy-adm__callout--warn">
                            <strong>敏感信息提示：</strong>备份与导出文件包含供应商账号中的上游 API Key 明文，以及模型、路由和端点配置。请只保存到可信位置，不要上传到公开网盘或仓库。入站访问密钥不会导出。
                        </div>
                        <div class="wy-adm__callout wy-adm__callout--warn">
                            恢复备份后请先保存一次设置，再做其它操作。
                        </div>
                        <div class="wya-backup-list" data-wya-backup-list>
                            <?php if (!$backup_count) : ?>
                                <p class="muted-3-color em09">暂无备份数据</p>
                            <?php else :
                                $rows = array_reverse($backups, true);
                                foreach ($rows as $bkey => $bval) :
                                    if (!is_array($bval)) {
                                        continue;
                                    }
                                    $b_kind  = function_exists('wanyesea_ai_backup_kind_of')
                                        ? wanyesea_ai_backup_kind_of($bval)
                                        : 'manual';
                                    $b_label = $b_kind === 'auto' ? '自动' : '手动';
                                    ?>
                                    <div class="wya-backup-row" data-wya-backup-key="<?php echo esc_attr($bkey); ?>">
                                        <div>
                                            <strong><?php echo esc_html(isset($bval['time']) ? $bval['time'] : $bkey); ?></strong>
                                            <span class="wya-badge wya-badge--<?php echo $b_kind === 'auto' ? 'warn' : 'ok'; ?>"><?php echo esc_html($b_label); ?></span>
                                            <span class="muted-3-color em09">
                                                [<?php echo esc_html(isset($bval['type']) ? $bval['type'] : ''); ?>
                                                <?php if (!empty($bval['version'])) : ?>
                                                    · v<?php echo esc_html($bval['version']); ?>
                                                <?php endif; ?>]
                                            </span>
                                        </div>
                                        <span>
                                            <button type="button" class="button button-small" data-wya-backup-restore="<?php echo esc_attr($bkey); ?>">恢复</button>
                                            <button type="button" class="button button-small" data-wya-backup-delete="<?php echo esc_attr($bkey); ?>">删除</button>
                                        </span>
                                    </div>
                                <?php endforeach;
                            endif; ?>
                        </div>
                        <p style="margin-top:12px">
                            <button type="button" class="button button-primary" data-wya-backup-create>备份当前配置</button>
                            <?php if ($backup_count > 3) : ?>
                                <button type="button" class="button" data-wya-backup-surplus>按保留策略清理多余备份</button>
                            <?php endif; ?>
                        </p>
                        <div class="wya-backup-notice" data-wya-backup-notice aria-live="polite"></div>
                    </div>
                </section>

                <section class="wy-adm__card">
                    <header class="wy-adm__cardhead">
                        <h2 class="wy-adm__cardtitle">导入与导出</h2>
                        <p class="wy-adm__carddesc">JSON 中包含上游 API Key 明文；导入会覆盖当前供应商、模型与路由配置，并在覆盖前自动备份。</p>
                    </header>
                    <div class="wy-adm__cardbody">
                        <textarea class="wy-adm__input" rows="8" data-wya-import-json
                                  placeholder="粘贴导出的 JSON 数据以进行导入"></textarea>
                        <p style="margin-top:12px">
                            <button type="button" class="button button-primary" data-wya-import-run>导入配置</button>
                            <button type="button" class="button" data-wya-export-run>导出当前配置</button>
                        </p>
                        <div class="wya-backup-notice" data-wya-import-notice aria-live="polite"></div>
                    </div>
                </section>
            </div>

        </div>

        <div class="wy-adm__foot">
            <button type="submit" class="button button-primary button-hero">保存设置</button>
            <span class="wy-adm__footnote">出站网关的卡片会自动保存，其余设置仍由页面底部统一保存。</span>
        </div>
    </form>
</div>
