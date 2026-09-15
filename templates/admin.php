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

$tab_is = static function ($id) use ($active_tab) {
    return $active_tab === $id ? ' is-active' : '';
};

$official_base = static function ($pid) {
    if (!class_exists('WanYesea_AI_Relay')) {
        return '';
    }
    $urls = WanYesea_AI_Relay::official_base_urls();
    return isset($urls[$pid]) ? $urls[$pid] : '';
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
                <p class="wy-adm__desc">AI 连接与中转、统一网关、草稿声明、评论回复与能力测试。</p>
                <p class="wy-adm__stats">
                    <span class="wy-adm__stat<?php echo !empty($val('relay_enabled')) ? ' is-on' : ' is-off'; ?>">
                        <?php echo !empty($val('relay_enabled')) ? 'API 中转已开' : 'API 中转关闭'; ?>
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
            <button type="button" class="wy-adm__tab<?php echo $tab_is('connect'); ?>" data-wy-adm-tab="connect">AI 连接</button>
            <button type="button" class="wy-adm__tab<?php echo $tab_is('gateway'); ?>" data-wy-adm-tab="gateway">统一网关</button>
            <button type="button" class="wy-adm__tab<?php echo $tab_is('i18n'); ?>" data-wy-adm-tab="i18n">界面汉化</button>
            <button type="button" class="wy-adm__tab<?php echo $tab_is('draft'); ?>" data-wy-adm-tab="draft">AI 草稿</button>
            <button type="button" class="wy-adm__tab<?php echo $tab_is('comment'); ?>" data-wy-adm-tab="comment">评论回复</button>
            <button type="button" class="wy-adm__tab<?php echo $tab_is('test'); ?>" data-wy-adm-tab="test">AI 测试</button>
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
                        <ol class="wya-welcome-steps">
                            <li>打开 <strong>AI 连接</strong>，确认环境检测就绪；</li>
                            <li>开启 <strong>启用 API 中转</strong>，为需走网关的厂商打开中转；</li>
                            <li>填写 API Key 与 Base URL 后保存（同步至 Connectors）；</li>
                            <li>用 <strong>AI 测试</strong> Tab 验证文本 / 出图；</li>
                            <li>在 WordPress「设置 → AI」启用所需实验功能。</li>
                        </ol>
                        <p class="wy-adm__fnote">
                            <a href="<?php echo esc_url($ai_settings); ?>">设置 → AI</a>
                            · <a href="<?php echo esc_url($connectors); ?>">设置 → 连接</a>
                            · <a href="https://github.com/WordPress/ai" target="_blank" rel="noopener noreferrer">WordPress AI</a>
                        </p>
                    </div>
                </section>
            </div>

            <?php /* ========== AI 连接 ========== */ ?>
            <div class="wy-adm__panel<?php echo $tab_is('connect'); ?> wya-section-ai-connect" data-wy-adm-panel="connect">
                <section class="wy-adm__card">
                    <header class="wy-adm__cardhead">
                        <h2 class="wy-adm__cardtitle">AI 连接与中转</h2>
                        <p class="wy-adm__carddesc">默认走官方 API；开启中转后可为各厂商填写网关 Base URL 与密钥。</p>
                    </header>
                    <div class="wy-adm__cardbody">
                        <p class="wy-adm__fnote" style="margin-top:0">
                            <a class="button button-secondary" href="<?php echo esc_url($ai_settings); ?>">AI 功能设置</a>
                            <a class="button" href="<?php echo esc_url($connectors); ?>">官方连接页</a>
                        </p>

                        <p class="wy-adm__fname" style="margin:16px 0 8px">环境检测</p>
                        <p class="wy-adm__fdesc" style="margin:0 0 12px">可使用表单中尚未保存的 API Key 做连通检测。</p>
                        <div id="wya-connect-env-grid" class="wya-connect-env-grid-mount">
                            <p class="muted-3-color em09">正在加载环境状态…</p>
                        </div>
                    </div>
                </section>

                <section class="wy-adm__card">
                    <header class="wy-adm__cardhead">
                        <h2 class="wy-adm__cardtitle">API 中转</h2>
                        <p class="wy-adm__carddesc">关闭时隐藏厂商配置；开启后按厂商单独启用中转。</p>
                    </header>
                    <div class="wy-adm__cardbody">
                        <div class="wy-adm__field wya-relay-master-field">
                            <div class="wy-adm__fmeta">
                                <span class="wy-adm__fname">启用 API 中转</span>
                                <span class="wy-adm__fdesc">总开关。关闭后全部厂商配置区隐藏。</span>
                            </div>
                            <div class="wy-adm__fctrl">
                                <label class="wy-adm__switch">
                                    <input type="checkbox" name="<?php echo $nm('relay_enabled'); ?>" value="1"
                                           data-depend-id="relay_enabled"<?php echo $chk('relay_enabled'); ?>>
                                    <span class="wy-adm__track" aria-hidden="true"></span>
                                </label>
                            </div>
                        </div>

                        <?php foreach ($provider_ids as $pid) :
                            $pid   = sanitize_key((string) $pid);
                            $meta  = isset($meta_all[$pid]) ? $meta_all[$pid] : array(
                                'label'   => ucfirst($pid),
                                'icon'    => 'fa fa-plug',
                                'tagline' => '',
                                'color'   => $pid,
                            );
                            $is_custom = function_exists('wanyesea_ai_is_custom_connect_provider')
                                && wanyesea_ai_is_custom_connect_provider($pid);
                            $key_field = 'connector_' . $pid . '_api_key';
                            $key_set   = !empty($val($key_field));
                            if (!$key_set && class_exists('WanYesea_AI_Connectors') && !$is_custom) {
                                $key_set = WanYesea_AI_Connectors::is_configured($pid);
                            }
                            if (!$key_set && $is_custom && class_exists('WanYesea_AI_Custom_Connectors')) {
                                $key_set = WanYesea_AI_Custom_Connectors::is_configured($pid);
                            }
                            $official = $official_base($pid);
                            $block    = 'wya-provider-' . sanitize_html_class($pid);
                            $show_if  = esc_attr($on . '[relay_enabled]');
                            $cred_if  = esc_attr($on . '[relay_enabled]|' . $on . '[relay_' . $pid . '_enabled]');
                            ?>
                            <div class="wya-provider-block <?php echo esc_attr($block); ?>" data-wy-adm-show-if="<?php echo $show_if; ?>">
                                <div class="wya-provider-head wya-provider-head--<?php echo esc_attr($meta['color']); ?>">
                                    <div class="wya-provider-head__main">
                                        <div class="wya-provider-head__brand">
                                            <span class="wya-provider-head__icon"><i class="<?php echo esc_attr($meta['icon']); ?>"></i></span>
                                            <span class="wya-provider-head__text">
                                                <span class="wya-provider-head__title"><?php echo esc_html($meta['label']); ?></span>
                                                <span class="wya-provider-head__tagline"><?php echo esc_html($meta['tagline']); ?></span>
                                            </span>
                                        </div>
                                        <div class="wya-provider-head__actions">
                                            <?php if ($key_set) : ?>
                                                <span class="wya-badge wya-badge--ok">已配置</span>
                                            <?php else : ?>
                                                <span class="wya-badge wya-badge--warn">未配置</span>
                                            <?php endif; ?>
                                            <button type="button" class="button button-small wya-provider-probe-btn"
                                                    data-wya-probe-run="<?php echo esc_attr($pid); ?>" data-wya-probe-in-card="1">
                                                检测连通
                                            </button>
                                        </div>
                                    </div>
                                    <div class="wya-provider-head__meta">
                                        <?php if ($official !== '') : ?>
                                            官方 API：<code><?php echo esc_html($official); ?></code>
                                        <?php endif; ?>
                                    </div>
                                    <div class="wya-provider-probe-inline" data-wya-probe-inline="<?php echo esc_attr($pid); ?>" hidden></div>
                                </div>

                                <div class="wy-adm__field wya-provider-block-field wya-provider-block-field--relay <?php echo esc_attr($block); ?>">
                                    <div class="wy-adm__fmeta">
                                        <span class="wy-adm__fname">启用中转</span>
                                        <span class="wy-adm__fdesc">关闭时使用官方 API</span>
                                    </div>
                                    <div class="wy-adm__fctrl">
                                        <label class="wy-adm__switch">
                                            <input type="checkbox"
                                                   name="<?php echo $nm('relay_' . $pid . '_enabled'); ?>"
                                                   value="1"
                                                   data-depend-id="relay_<?php echo esc_attr($pid); ?>_enabled"
                                                <?php echo $chk('relay_' . $pid . '_enabled'); ?>>
                                            <span class="wy-adm__track" aria-hidden="true"></span>
                                        </label>
                                    </div>
                                </div>

                                <div class="wy-adm__field wya-provider-block-field wya-provider-block-field--key <?php echo esc_attr($block); ?>"
                                     data-wy-adm-show-if="<?php echo $cred_if; ?>">
                                    <div class="wy-adm__fmeta">
                                        <span class="wy-adm__fname">API Key</span>
                                        <span class="wy-adm__fdesc">留空保存保持原密钥，输入 REMOVE 可清除</span>
                                    </div>
                                    <div class="wy-adm__fctrl">
                                        <input class="wy-adm__input" type="password"
                                               name="<?php echo $nm($key_field); ?>"
                                               value=""
                                               autocomplete="new-password"
                                               placeholder="<?php echo $key_set ? esc_attr('留空则不修改') : 'sk-...'; ?>"
                                               data-wya-key-input="<?php echo esc_attr($pid); ?>"
                                               data-depend-id="<?php echo esc_attr($key_field); ?>">
                                    </div>
                                </div>

                                <div class="wy-adm__field wya-provider-block-field wya-provider-block-field--url <?php echo esc_attr($block); ?>"
                                     data-wy-adm-show-if="<?php echo $cred_if; ?>">
                                    <div class="wy-adm__fmeta">
                                        <span class="wy-adm__fname">中转 Base URL</span>
                                        <span class="wy-adm__fdesc">须含版本路径，末尾不要 <code>/</code></span>
                                    </div>
                                    <div class="wy-adm__fctrl">
                                        <input class="wy-adm__input" type="url"
                                               name="<?php echo $nm('relay_' . $pid . '_base_url'); ?>"
                                               value="<?php echo esc_attr($val('relay_' . $pid . '_base_url')); ?>"
                                               placeholder="<?php echo esc_attr($official !== '' ? $official : 'https://your-proxy.com/v1'); ?>"
                                               data-depend-id="relay_<?php echo esc_attr($pid); ?>_base_url">
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>

                        <details class="wya-ai-tips" style="margin-top:16px">
                            <summary>使用说明</summary>
                            <ul>
                                <li>未开启「启用中转」或 Base URL 留空时，保持各厂商官方域名。</li>
                                <li>自定义 Connector 的 API Key 与「设置 → 连接」双向同步。</li>
                                <li>多网关集中管理见「统一网关」Tab。</li>
                            </ul>
                        </details>
                    </div>
                </section>
            </div>

            <?php /* ========== 统一网关 ========== */ ?>
            <div class="wy-adm__panel<?php echo $tab_is('gateway'); ?> wya-section-ai-gateway" data-wy-adm-panel="gateway">
                <section class="wy-adm__card">
                    <header class="wy-adm__cardhead">
                        <h2 class="wy-adm__cardtitle">多中转统一网关</h2>
                        <p class="wy-adm__carddesc">独立 Provider（wanyesea-gateway*），支持 OpenAI Compatible 与 Anthropic Messages。修改后自动保存。</p>
                    </header>
                    <div class="wy-adm__cardbody">
                        <div class="wy-adm__callout wy-adm__callout--info">
                            根地址填 <code>https://你的网关.com</code>，勿填完整 <code>/v1/chat/completions</code>。
                            API Key 同步至 <a href="<?php echo esc_url($connectors); ?>">设置 → 连接</a>。
                        </div>
                        <div id="wya-gateway-app" class="wya-gateway-app" data-wya-gateway-app>
                            <p class="muted-3-color em09">正在加载网关配置…</p>
                        </div>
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

            <?php /* ========== 草稿 ========== */ ?>
            <div class="wy-adm__panel<?php echo $tab_is('draft'); ?>" data-wy-adm-panel="draft">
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
            </div>

            <?php /* ========== 评论回复 ========== */ ?>
            <div class="wy-adm__panel<?php echo $tab_is('comment'); ?>" data-wy-adm-panel="comment">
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

            <?php /* ========== AI 测试（合并原设置子页面） ========== */ ?>
            <div class="wy-adm__panel<?php echo $tab_is('test'); ?>" data-wy-adm-panel="test">
                <section class="wy-adm__card">
                    <header class="wy-adm__cardhead">
                        <h2 class="wy-adm__cardtitle">AI 能力测试</h2>
                        <p class="wy-adm__carddesc">真实调用 WP AI Client，与写文章生成标题 / 出图相同链路。</p>
                    </header>
                    <div class="wy-adm__cardbody --flush">
                        <div class="wya-test-lab-wrap wya-test-lab-wrap--embedded">
                            <div class="wya-test-lab-panels">
                                <section class="wya-test-lab-panel" id="wya-test-panel-text">
                                    <h3>文本模型测试</h3>
                                    <p class="description">选择模型并发送短提示词，验证 chat/completions。</p>
                                    <div class="wya-test-lab-grid">
                                        <?php
                                        if (function_exists('wanyesea_ai_test_lab_text_provider_ids')
                                            && function_exists('wanyesea_ai_test_lab_render_provider_card')) {
                                            foreach (wanyesea_ai_test_lab_text_provider_ids() as $tp) {
                                                wanyesea_ai_test_lab_render_provider_card($tp, 'text');
                                            }
                                        }
                                        ?>
                                    </div>
                                </section>
                                <section class="wya-test-lab-panel" id="wya-test-panel-image">
                                    <h3>图像能力测试</h3>
                                    <p class="description">出图可能需 30～180 秒。</p>
                                    <div class="wya-test-lab-grid">
                                        <?php
                                        if (function_exists('wanyesea_ai_test_lab_image_provider_ids')
                                            && function_exists('wanyesea_ai_test_lab_render_provider_card')) {
                                            foreach (wanyesea_ai_test_lab_image_provider_ids() as $ip) {
                                                wanyesea_ai_test_lab_render_provider_card($ip, 'image');
                                            }
                                        }
                                        ?>
                                    </div>
                                </section>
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
            <span class="wy-adm__footnote">网关配置通过 REST 自动保存，无需点此按钮。</span>
        </div>
    </form>
</div>
