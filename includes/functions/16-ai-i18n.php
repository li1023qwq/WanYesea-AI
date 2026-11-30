<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

/**
 * WordPress 官方 AI 插件界面汉化（运行时翻译）。
 *
 * 参考 gettext + wp.i18n.setLocaleData + DOM 动态文案替换。
 * 官方 ai 插件发布完整 zh_CN 语言包后，可关闭本功能并移除相关模块。
 */

function wanyesea_ai_i18n_locale_is_chinese() {
    $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
    $locale = strtolower(str_replace('_', '-', (string) $locale));

    return strpos($locale, 'zh') === 0;
}

function wanyesea_ai_i18n_enabled() {
    if (!wanyesea_ai_i18n_locale_is_chinese()) {
        return false;
    }

    if (!function_exists('wanyesea_ai_switcher_on')) {
        return false;
    }

    $enabled = wanyesea_ai_switcher_on('wp_ai_zh_i18n_enabled', true);
    return (bool) apply_filters('wanyesea_ai_i18n_enabled', $enabled);
}

/**
 * @return array<string, string>
 */
function wanyesea_ai_i18n_strings() {
    static $strings = null;

    if ($strings !== null) {
        return $strings;
    }

    $file = WANYESEA_AI_PATH . 'includes/i18n/ai-zh-cn-strings.php';
    if (!is_readable($file)) {
        $strings = array();
        return $strings;
    }

    $loaded = require $file;
    $strings = is_array($loaded) ? $loaded : array();

    return (array) apply_filters('wanyesea_ai_i18n_strings', $strings);
}

function wanyesea_ai_i18n_normalize_space($text) {
    return trim((string) preg_replace('/\s+/', ' ', (string) $text));
}

/**
 * @param string $text
 * @param array<string, string> $map
 * @param string $fallback
 */
function wanyesea_ai_i18n_translate_from_map($text, array $map, $fallback) {
    if (isset($map[$text])) {
        return $map[$text];
    }

    $normalized = wanyesea_ai_i18n_normalize_space($text);
    if (isset($map[$normalized])) {
        return $map[$normalized];
    }

    $trimmed_colon = rtrim($normalized, ':');
    if (isset($map[$trimmed_colon])) {
        return $map[$trimmed_colon] . ':';
    }
    if (isset($map[$trimmed_colon . ':'])) {
        return $map[$trimmed_colon . ':'];
    }

    return $fallback;
}

function wanyesea_ai_i18n_filter_gettext($translated, $text, $domain) {
    if ($domain !== 'ai' || !wanyesea_ai_i18n_enabled()) {
        return $translated;
    }

    return wanyesea_ai_i18n_translate_from_map($text, wanyesea_ai_i18n_strings(), $translated);
}

function wanyesea_ai_i18n_filter_gettext_with_context($translated, $text, $context, $domain) {
    if ($domain !== 'ai' || !wanyesea_ai_i18n_enabled()) {
        return $translated;
    }

    $map = wanyesea_ai_i18n_strings();
    $context_key = $context . "\004" . $text;
    if (isset($map[$context_key])) {
        return $map[$context_key];
    }

    return wanyesea_ai_i18n_translate_from_map($text, $map, $translated);
}

function wanyesea_ai_i18n_filter_ngettext($translation, $single, $plural, $number, $domain) {
    if ($domain !== 'ai' || !wanyesea_ai_i18n_enabled()) {
        return $translation;
    }

    $map = wanyesea_ai_i18n_strings();
    $source = (int) $number === 1 ? $single : $plural;
    return wanyesea_ai_i18n_translate_from_map($source, $map, $translation);
}

function wanyesea_ai_i18n_filter_ngettext_with_context($translation, $single, $plural, $number, $context, $domain) {
    if ($domain !== 'ai' || !wanyesea_ai_i18n_enabled()) {
        return $translation;
    }

    $map = wanyesea_ai_i18n_strings();
    $source = (int) $number === 1 ? $single : $plural;
    $context_key = $context . "\004" . $source;
    if (isset($map[$context_key])) {
        return $map[$context_key];
    }

    return wanyesea_ai_i18n_translate_from_map($source, $map, $translation);
}

/**
 * @param array<string, string> $map
 */
function wanyesea_ai_i18n_build_set_locale_data_script($domain, array $map) {
    $messages = array(
        '' => array(
            'domain'       => $domain,
            'lang'         => 'zh_CN',
            'plural-forms' => 'nplurals=1; plural=0;',
            'Plural-Forms' => 'nplurals=1; plural=0;',
        ),
    );

    foreach ($map as $source => $translated) {
        if ($source === '' || $translated === '') {
            continue;
        }
        $messages[$source] = array($translated);
    }

    $data = wp_json_encode(
        $messages,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    if (!is_string($data) || $data === '') {
        return '';
    }

    return 'window.__wanyeseaAiI18nLocaleData=' . $data
        . ';window.wp&&wp.i18n&&wp.i18n.setLocaleData(window.__wanyeseaAiI18nLocaleData,'
        . wp_json_encode($domain)
        . ');';
}

/**
 * @param array<string, string> $map
 */
function wanyesea_ai_i18n_build_dom_translation_script(array $map, array $root_ids) {
    $plain_map = array();
    foreach ($map as $source => $translated) {
        if (strpos($source, "\004") === false) {
            $plain_map[$source] = $translated;
        }
    }

    $config = wp_json_encode(
        array(
            'map'       => $plain_map,
            'rootIds'   => array_values($root_ids),
            'selectors' => array(
                '#ai-app',
                '#ai-wp-admin-app',
                '#ai-request-logs-root',
                '#ai-comment-moderation-root',
                '#ai-connector-approval-root',
                '#ai-image-generation-root',
                '#ai-mcp-access-root',
                '#ai-abilities-explorer-root',
                '.ai-abilities-explorer',
                '.ai-connector-approval',
                '.ai-content-classification',
                '.ai-content-resizing-modal',
                '.ai-content-translation-plugin',
                '.ai-dashboard-capabilities',
                '.ai-dashboard-status',
                '.ai-featured-image',
                '.ai-generate-image-inline-modal',
                '.ai-generate-image-standalone',
                '.ai-mcp-access',
                '.ai-media-library-editor',
                '.ai-meta-description-modal',
                '.ai-meta-description-panel',
                '.ai-request-logs__app',
                '.ai-revision-change-summary',
                '.ai-settings-page',
                '.ai-slug-generation-modal',
                '.ai-summarization-summary',
                '.ai-text-to-speech-panel',
                '.ai-title-generation-modal',
                '.ai-type-ahead-overlay',
                '.ai-block-container-label-generation-list-view-header',
            ),
        ),
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    if (!is_string($config) || $config === '') {
        return '';
    }

    $script = <<<'JS'
(function(){
    if(window.__wanyeseaAiI18nDom){return;}
    window.__wanyeseaAiI18nDom=true;
    var config=__WANYESEA_AI_I18N_CONFIG__;
    var map=config.map||{};
    var rootIds=config.rootIds||[];
    var selectors=config.selectors||[];
    var observedDocs=new WeakSet();
    var boundFrames=new WeakSet();
    var timer=0;
    function norm(v){return String(v||"").replace(/&amp;/g,"&").replace(/\u00a0/g," ").replace(/\s+/g," ").trim()}
    function t(v){var n=norm(v);if(Object.prototype.hasOwnProperty.call(map,n))return map[n];if(Object.prototype.hasOwnProperty.call(map,n.replace(/:$/,"")))return map[n.replace(/:$/,"")]+":";if(Object.prototype.hasOwnProperty.call(map,n+":"))return map[n+":"];return v}
    function isSkipped(el){
        if(!el||!el.closest){return false;}
        var editable=el.closest("[contenteditable]");
        if(editable&&String(editable.getAttribute("contenteditable")).toLowerCase()!=="false"){return true;}
        return !!el.closest("[data-ai-i18n-skip]");
    }
    function shouldSkip(node){
        var p=node.parentNode;
        if(!p||/^(SCRIPT|STYLE|TEXTAREA|INPUT)$/i.test(p.nodeName)){return true;}
        return isSkipped(p);
    }
    function translateAttributes(el){
        if(!el||!el.getAttribute||isSkipped(el)){return;}
        if(el.placeholder){el.placeholder=t(el.placeholder);}
        var aria=el.getAttribute("aria-label");
        if(aria){el.setAttribute("aria-label",t(aria));}
        if(el.tagName==="OPTION"){el.textContent=t(el.textContent);}
    }
    function walk(root){
        if(!root||isSkipped(root)){return;}
        var doc=root.ownerDocument||document;
        var filter=doc.defaultView&&doc.defaultView.NodeFilter||NodeFilter;
        var tw=doc.createTreeWalker(root,filter.SHOW_TEXT,{acceptNode:function(node){
            if(!norm(node.nodeValue)||shouldSkip(node)){return filter.FILTER_REJECT;}
            return filter.FILTER_ACCEPT;
        }});
        var nodes=[];
        while(tw.nextNode()){nodes.push(tw.currentNode);}
        nodes.forEach(function(node){
            var next=t(node.nodeValue);
            if(next!==node.nodeValue){node.nodeValue=next;}
        });
        translateAttributes(root);
        Array.prototype.forEach.call(root.querySelectorAll("input[placeholder],textarea[placeholder],[aria-label],option"),translateAttributes);
    }
    function addRoots(doc,found){
        rootIds.forEach(function(id){
            var el=doc.getElementById(id);
            if(el&&found.indexOf(el)===-1){found.push(el);}
        });
        selectors.forEach(function(selector){
            Array.prototype.forEach.call(doc.querySelectorAll(selector),function(el){
                if(found.indexOf(el)===-1){found.push(el);}
            });
        });
    }
    function ensureObserver(doc){
        if(!doc||!doc.body||observedDocs.has(doc)){return;}
        observedDocs.add(doc);
        var Observer=doc.defaultView&&doc.defaultView.MutationObserver||MutationObserver;
        new Observer(schedule).observe(doc.body,{childList:true,subtree:true});
    }
    function collectDocuments(doc,docs){
        if(!doc||docs.indexOf(doc)!==-1){return;}
        docs.push(doc);
        var frames=[];
        try{
            frames=doc.querySelectorAll('iframe[name="editor-canvas"],iframe.wp-block-editor-iframe__iframe');
        }catch(e){return;}
        Array.prototype.forEach.call(frames,function(frame){
            if(!boundFrames.has(frame)){
                boundFrames.add(frame);
                frame.addEventListener("load",schedule,true);
            }
            try{
                if(frame.contentDocument){collectDocuments(frame.contentDocument,docs);}
            }catch(e){}
        });
    }
    function run(){
        timer=0;
        var docs=[];
        collectDocuments(document,docs);
        docs.forEach(function(doc){
            ensureObserver(doc);
            var found=[];
            try{addRoots(doc,found);}catch(e){return;}
            found.forEach(walk);
        });
    }
    function schedule(){
        if(timer){return;}
        timer=window.setTimeout(run,40);
    }
    if(document.readyState==="loading"){
        document.addEventListener("DOMContentLoaded",schedule,{once:true});
    }else{
        schedule();
    }
    schedule();
})();
JS;

    return str_replace('__WANYESEA_AI_I18N_CONFIG__', $config, $script);
}

function wanyesea_ai_i18n_enqueue_runtime_translations() {
    if (!wanyesea_ai_i18n_enabled()) {
        return;
    }

    $map = wanyesea_ai_i18n_strings();
    if ($map === array()) {
        return;
    }

    if (wp_script_is('wp-i18n', 'registered')) {
        wp_enqueue_script('wp-i18n');
        wp_add_inline_script('wp-i18n', wanyesea_ai_i18n_build_set_locale_data_script('ai', $map), 'after');
        wp_add_inline_script(
            'wp-i18n',
            wanyesea_ai_i18n_build_dom_translation_script(
                $map,
                array(
                    'ai-app',
                    'ai-wp-admin-app',
                    'ai-request-logs-root',
                    'ai-mcp-access-root',
                    'ai-abilities-explorer-root',
                    'ai-connector-approval-root',
                    'ai-image-generation-root',
                )
            ),
            'after'
        );
    }
}

function wanyesea_ai_i18n_print_admin_footer_translations() {
    if (!wanyesea_ai_i18n_enabled()) {
        return;
    }

    $map = wanyesea_ai_i18n_strings();
    if ($map === array()) {
        return;
    }

    echo '<script>' . wanyesea_ai_i18n_build_dom_translation_script(
        $map,
        array(
            'ai-app',
            'ai-wp-admin-app',
            'ai-request-logs-root',
            'ai-mcp-access-root',
            'ai-abilities-explorer-root',
            'ai-connector-approval-root',
            'ai-image-generation-root',
        )
    ) . '</script>';
}

function wanyesea_ai_i18n_print_late_locale_data() {
    static $printed = false;

    if ($printed || !wanyesea_ai_i18n_enabled()) {
        return;
    }

    $printed = true;
    wp_print_inline_script_tag(
        'window.wp&&wp.i18n&&window.__wanyeseaAiI18nLocaleData&&wp.i18n.setLocaleData(window.__wanyeseaAiI18nLocaleData,"ai");',
        array('id' => 'wanyesea-ai-i18n-locale-data-late')
    );
}

function wanyesea_ai_i18n_bootstrap() {
    if (!wanyesea_ai_i18n_enabled()) {
        return;
    }

    add_filter('gettext', 'wanyesea_ai_i18n_filter_gettext', 20, 3);
    add_filter('gettext_with_context', 'wanyesea_ai_i18n_filter_gettext_with_context', 20, 4);
    add_filter('ngettext', 'wanyesea_ai_i18n_filter_ngettext', 20, 5);
    add_filter('ngettext_with_context', 'wanyesea_ai_i18n_filter_ngettext_with_context', 20, 6);
    add_action('admin_enqueue_scripts', 'wanyesea_ai_i18n_enqueue_runtime_translations', 100);
    add_action('enqueue_block_editor_assets', 'wanyesea_ai_i18n_enqueue_runtime_translations', 100);
    add_action('admin_footer', 'wanyesea_ai_i18n_print_admin_footer_translations', 100);
    add_action('admin_print_footer_scripts', 'wanyesea_ai_i18n_print_late_locale_data', 12);
}

add_action('plugins_loaded', 'wanyesea_ai_i18n_bootstrap', 30);
