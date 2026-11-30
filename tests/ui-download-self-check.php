<?php
/**
 * 离线自检：未安装 UI 时的正式安装包下载提示。
 *
 * 运行：D:/phpstudy_pro/Extensions/php/php8.2.9nts/php.exe tests/ui-download-self-check.php
 */

define('ABSPATH', dirname(__DIR__) . '/');
define('WANYESEA_AI_VERSION', 'test');
define('MINUTE_IN_SECONDS', 60);

$GLOBALS['plugins'] = array();
$GLOBALS['screen_id'] = 'toplevel_page_wanyesea-ai';
$GLOBALS['can_manage'] = true;
$GLOBALS['ui_active'] = false;
$GLOBALS['response'] = array('code' => 404, 'body' => '');
$GLOBALS['requests'] = 0;
$GLOBALS['transients'] = array();
$GLOBALS['cache_ttl'] = 0;

function add_action($hook, $callback, $priority = 10)
{
}

function current_user_can($capability)
{
    return $GLOBALS['can_manage'];
}

function get_current_screen()
{
    return (object) array('id' => $GLOBALS['screen_id']);
}

function wanyesea_ui_is_available()
{
    return $GLOBALS['ui_active'];
}

function get_plugins()
{
    return $GLOBALS['plugins'];
}

function wp_remote_get($url, $args)
{
    if ($url !== 'https://api.github.com/repos/li1023qwq/WanYesea-UI/releases/latest') {
        throw new RuntimeException('请求地址不正确：' . $url);
    }
    $GLOBALS['requests']++;
    return $GLOBALS['response'];
}

function is_wp_error($response)
{
    return $response === false;
}

function wp_remote_retrieve_response_code($response)
{
    return $response['code'];
}

function wp_remote_retrieve_body($response)
{
    return $response['body'];
}

function get_site_transient($key)
{
    return isset($GLOBALS['transients'][$key]) ? $GLOBALS['transients'][$key] : false;
}

function set_site_transient($key, $value, $ttl)
{
    $GLOBALS['transients'][$key] = $value;
    $GLOBALS['cache_ttl'] = $ttl;
}

function esc_html__($text, $domain)
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function esc_html($text)
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function esc_url($url)
{
    return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
}

require dirname(__DIR__) . '/includes/admin.php';

function check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function notice()
{
    ob_start();
    wanyesea_ai_admin_notice_ui();
    return ob_get_clean();
}

function reset_release($code, $body = '')
{
    $GLOBALS['response'] = array('code' => $code, 'body' => $body);
    $GLOBALS['transients'] = array();
    $GLOBALS['requests'] = 0;
}

$url = 'https://github.com/li1023qwq/WanYesea-UI/releases/download/v1.8.0/WanYesea-UI.zip';
$release = array(
    'tag_name' => 'v1.8.0',
    'draft' => false,
    'prerelease' => false,
    'assets' => array(array('name' => 'WanYesea-UI.zip', 'browser_download_url' => $url)),
);

reset_release(404);
$html = notice();
check(strpos($html, '尚未发布正式安装包') !== false, '无 Release 应显示未发布');
check(strpos($html, '查看官方发布页') !== false && strpos($html, '下载最新版') === false, '无包时只提供发布页');
notice();
check($GLOBALS['requests'] === 1 && $GLOBALS['cache_ttl'] === 300, '失败状态应缓存五分钟');

reset_release(200, json_encode($release));
$html = notice();
check(strpos($html, 'href="' . $url . '"') !== false && strpos($html, '下载最新版安装包（v1.8.0）') !== false, '正式安装包应提供下载链接和版本');
check(strpos($html, '上传插件') !== false, '应说明手动上传步骤');
notice();
check($GLOBALS['requests'] === 1 && $GLOBALS['cache_ttl'] === 1800, '成功状态应缓存三十分钟');

$release['assets'][0]['browser_download_url'] = 'https://evil.example/WanYesea-UI.zip';
reset_release(200, json_encode($release));
$html = notice();
check(strpos($html, '下载最新版') === false && strpos($html, '尚无 WanYesea-UI.zip') !== false, '不应链接第三方安装包');

$release['assets'] = array(array('name' => 'Source code (zip)', 'browser_download_url' => $url));
reset_release(200, json_encode($release));
check(strpos(notice(), '下载最新版') === false, '不应将源码 ZIP 作为安装包');

$release['assets'] = array(array('name' => 'WanYesea-UI.zip', 'browser_download_url' => $url));
$release['prerelease'] = true;
reset_release(200, json_encode($release));
check(strpos(notice(), '下载最新版') === false, '不应链接预发布版本');

$release['prerelease'] = false;
$release['draft'] = true;
reset_release(200, json_encode($release));
check(strpos(notice(), '下载最新版') === false, '不应链接草稿版本');

$release['draft'] = false;
$release['tag_name'] = 'v1.8.0/other';
reset_release(200, json_encode($release));
check(strpos(notice(), '下载最新版') === false, '不应链接无效版本标签');

$release['tag_name'] = 'v1.8.1';
reset_release(200, json_encode($release));
check(strpos(notice(), '下载最新版') === false, '安装包链接必须与最新版本标签一致');

reset_release(500);
check(strpos(notice(), '暂时无法核实') !== false, 'API 异常应解释原因而不是提供下载');

$GLOBALS['plugins'] = array('WanYesea-UI/wanyesea-ui.php' => array('TextDomain' => 'wanyesea-ui'));
reset_release(200, json_encode($release));
$html = notice();
check(strpos($html, '已安装') !== false && strpos($html, '下载最新版') === false && $GLOBALS['requests'] === 0, '已安装未启用不应请求下载包');

$GLOBALS['plugins'] = array('custom-dir/wanyesea-ui.php' => array('TextDomain' => 'wanyesea-ui'));
check(strpos(notice(), '已安装') !== false, '安装在非默认目录的 UI 不应被视作缺失');

$GLOBALS['ui_active'] = true;
check(notice() === '', '启用的 UI 不显示提示');
$GLOBALS['ui_active'] = false;
$GLOBALS['plugins'] = array();
$GLOBALS['screen_id'] = 'dashboard';
check(notice() === '' && $GLOBALS['requests'] === 0, '其他页面不显示提示或发出请求');
$GLOBALS['screen_id'] = 'plugins';
$GLOBALS['can_manage'] = false;
check(notice() === '' && $GLOBALS['requests'] === 0, '权限不足时不显示提示或发出请求');

print "UI download notice: OK\n";
