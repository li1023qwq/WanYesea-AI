<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

/**
 * 入站网关的数据层：访问密钥与调用日志。
 *
 * 现状插件没有任何自定义表，密钥与每次调用的日志都不适合塞进 wp_options，
 * 因此统一在这里建表并提供读写入口；表名只在类内拼装，避免散落。
 */
final class WanYesea_AI_Gateway_Store {

    const SCHEMA_VERSION = '1';

    const SCHEMA_OPTION = 'wanyesea_ai_schema_version';

    const TOKEN_PREFIX = 'wyk-';

    /**
     * @return string
     */
    public static function keys_table() {
        global $wpdb;
        return $wpdb->prefix . 'wanyesea_ai_gateway_keys';
    }

    /**
     * @return string
     */
    public static function logs_table() {
        global $wpdb;
        return $wpdb->prefix . 'wanyesea_ai_gateway_logs';
    }

    /**
     * 建表 / 升级（幂等，可重复调用）。
     */
    public static function install() {
        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $keys            = self::keys_table();
        $logs            = self::logs_table();

        $sql = array();

        $sql[] = "CREATE TABLE {$keys} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(100) NOT NULL DEFAULT '',
  key_hash char(64) NOT NULL,
  key_prefix varchar(12) NOT NULL DEFAULT '',
  status tinyint(1) NOT NULL DEFAULT 1,
  scopes varchar(255) NOT NULL DEFAULT '*',
  rpm_limit int(10) unsigned NOT NULL DEFAULT 0,
  quota_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
  used_tokens bigint(20) unsigned NOT NULL DEFAULT 0,
  owner_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  last_used_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uniq_key_hash (key_hash),
  KEY idx_status (status)
) {$charset_collate};";

        $sql[] = "CREATE TABLE {$logs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  key_id bigint(20) unsigned NOT NULL DEFAULT 0,
  protocol varchar(16) NOT NULL DEFAULT 'openai',
  provider_id varchar(64) NOT NULL DEFAULT '',
  model_id varchar(128) NOT NULL DEFAULT '',
  source varchar(32) NOT NULL DEFAULT '',
  status smallint(6) NOT NULL DEFAULT 0,
  prompt_tokens int(10) unsigned NOT NULL DEFAULT 0,
  completion_tokens int(10) unsigned NOT NULL DEFAULT 0,
  latency_ms int(10) unsigned NOT NULL DEFAULT 0,
  stream tinyint(1) NOT NULL DEFAULT 0,
  ip varbinary(16) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY idx_key_time (key_id,created_at),
  KEY idx_created (created_at)
) {$charset_collate};";

        foreach ($sql as $statement) {
            dbDelta($statement);
        }

        update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, false);
    }

    /**
     * 版本变化时补建/升级表（不依赖激活钩子，覆盖直接覆盖文件升级的场景）。
     */
    public static function maybe_upgrade() {
        $installed = (string) get_option(self::SCHEMA_OPTION, '');
        if ($installed === self::SCHEMA_VERSION) {
            return;
        }

        self::install();
    }

    /**
     * 生成访问密钥。明文只在此刻返回一次，库里只存 sha256。
     *
     * @param array<string, mixed> $args name/scopes/rpm_limit/quota_tokens/owner_user_id
     * @return array{id:int, token:string, prefix:string}|WP_Error
     */
    public static function create_key(array $args) {
        global $wpdb;

        $name = isset($args['name']) ? sanitize_text_field((string) $args['name']) : '';
        if ($name === '') {
            $name = '未命名密钥';
        }

        $scopes = isset($args['scopes']) ? self::normalize_scopes($args['scopes']) : '*';

        $token   = self::TOKEN_PREFIX . wp_generate_password(40, false, false);
        $hash    = hash('sha256', $token);
        $prefix  = substr($token, 0, 12);
        $now     = gmdate('Y-m-d H:i:s');
        $user_id = isset($args['owner_user_id']) ? absint($args['owner_user_id']) : (int) get_current_user_id();

        $ok = $wpdb->insert(
            self::keys_table(),
            array(
                'name'          => $name,
                'key_hash'      => $hash,
                'key_prefix'    => $prefix,
                'status'        => 1,
                'scopes'        => $scopes,
                'rpm_limit'     => isset($args['rpm_limit']) ? absint($args['rpm_limit']) : 0,
                'quota_tokens'  => isset($args['quota_tokens']) ? absint($args['quota_tokens']) : 0,
                'used_tokens'   => 0,
                'owner_user_id' => $user_id,
                'last_used_at'  => null,
                'created_at'    => $now,
            ),
            array('%s', '%s', '%s', '%d', '%s', '%d', '%d', '%d', '%d', '%s', '%s')
        );

        if (!$ok) {
            return new WP_Error('wanyesea_ai_key_create_failed', '密钥写入失败。', array('status' => 500));
        }

        return array(
            'id'     => (int) $wpdb->insert_id,
            'token'  => $token,
            'prefix' => $prefix,
        );
    }

    /**
     * @param mixed $scopes 逗号/空格分隔的能力白名单；* 表示全部
     * @return string
     */
    public static function normalize_scopes($scopes) {
        if (is_array($scopes)) {
            $scopes = implode(',', array_map('strval', $scopes));
        }
        $scopes = trim((string) $scopes);
        if ($scopes === '' || $scopes === '*') {
            return '*';
        }

        $allowed = array('text', 'text_generation', 'vision', 'image', 'image_generation');
        $parts   = preg_split('/[\s,]+/', strtolower($scopes)) ?: array();
        $parts   = array_values(array_intersect($allowed, array_map('sanitize_key', $parts)));

        return $parts === array() ? '*' : implode(',', array_unique($parts));
    }

    /**
     * @param int $key_id
     * @param string $capability text|image
     * @return bool
     */
    public static function scope_allows($key_row, $capability) {
        if (!is_array($key_row)) {
            return false;
        }
        $scopes = isset($key_row['scopes']) ? (string) $key_row['scopes'] : '*';
        if ($scopes === '' || $scopes === '*') {
            return true;
        }

        $need = $capability === 'image'
            ? array('image', 'image_generation')
            : array('text', 'text_generation', 'vision');

        foreach (explode(',', $scopes) as $scope) {
            if (in_array(trim($scope), $need, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 按明文 key 查找可用记录。
     *
     * @param string $token
     * @return array<string, mixed>|null
     */
    public static function find_by_token($token) {
        global $wpdb;

        $token = trim((string) $token);
        if ($token === '' || strlen($token) > 200) {
            return null;
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM ' . self::keys_table() . ' WHERE key_hash = %s LIMIT 1',
                hash('sha256', $token)
            ),
            ARRAY_A
        );

        if (!is_array($row) || (int) $row['status'] !== 1) {
            return null;
        }

        return $row;
    }

    /**
     * @param int $key_id
     * @param int $tokens
     */
    public static function add_usage($key_id, $tokens) {
        global $wpdb;

        $key_id = absint($key_id);
        if ($key_id <= 0) {
            return;
        }

        $wpdb->query(
            $wpdb->prepare(
                'UPDATE ' . self::keys_table() . ' SET used_tokens = used_tokens + %d, last_used_at = %s WHERE id = %d',
                max(0, (int) $tokens),
                gmdate('Y-m-d H:i:s'),
                $key_id
            )
        );
    }

    /**
     * 最近 N 秒内真正发往上游的调用次数（滑动窗口限流，不依赖 WP-Cron）。
     *
     * 只统计 provider_id 非空的日志：鉴权失败、能力不足、RPM / 配额拒绝等
     * 本地拦截的请求也会写日志，如果把它们算进窗口，客户端持续重试就会让
     * 429 日志不断续期，Key 会被自己永久锁死。
     *
     * @param int $key_id
     * @param int $seconds
     * @return int
     */
    public static function count_recent_requests($key_id, $seconds = 60) {
        global $wpdb;

        $key_id = absint($key_id);
        if ($key_id <= 0) {
            return 0;
        }

        $since = gmdate('Y-m-d H:i:s', time() - max(1, (int) $seconds));

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . self::logs_table() . " WHERE key_id = %d AND created_at >= %s AND provider_id <> ''",
                $key_id,
                $since
            )
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return int 日志 ID
     */
    public static function add_log(array $row) {
        global $wpdb;

        $ip = isset($row['ip']) ? (string) $row['ip'] : '';
        $ip = $ip !== '' && function_exists('inet_pton') ? (string) @inet_pton($ip) : '';

        $ok = $wpdb->insert(
            self::logs_table(),
            array(
                'key_id'            => isset($row['key_id']) ? absint($row['key_id']) : 0,
                'protocol'          => isset($row['protocol']) ? sanitize_key((string) $row['protocol']) : 'openai',
                'provider_id'       => isset($row['provider_id']) ? sanitize_key((string) $row['provider_id']) : '',
                'model_id'          => isset($row['model_id']) ? sanitize_text_field((string) $row['model_id']) : '',
                'source'            => isset($row['source']) ? sanitize_key((string) $row['source']) : '',
                'status'            => isset($row['status']) ? (int) $row['status'] : 0,
                'prompt_tokens'     => isset($row['prompt_tokens']) ? absint($row['prompt_tokens']) : 0,
                'completion_tokens' => isset($row['completion_tokens']) ? absint($row['completion_tokens']) : 0,
                'latency_ms'        => isset($row['latency_ms']) ? absint($row['latency_ms']) : 0,
                'stream'            => !empty($row['stream']) ? 1 : 0,
                'ip'                => $ip,
                'created_at'        => gmdate('Y-m-d H:i:s'),
            ),
            array('%d', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s')
        );

        return $ok ? (int) $wpdb->insert_id : 0;
    }

    /**
     * @param int $limit
     * @return list<array<string, mixed>>
     */
    public static function recent_logs($limit = 50) {
        global $wpdb;

        $limit = max(1, min(200, (int) $limit));
        $keys  = self::keys_table();

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT l.*, k.name AS key_name, k.key_prefix
                 FROM ' . self::logs_table() . ' l
                 LEFT JOIN ' . $keys . ' k ON k.id = l.key_id
                 ORDER BY l.id DESC
                 LIMIT %d',
                $limit
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : array();
    }

    /**
     * 近 24 小时概览。
     *
     * @return array{calls:int,tokens:int,errors:int}
     */
    public static function stats_24h() {
        global $wpdb;

        $since = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS);
        $row   = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT COUNT(*) AS calls,
                        COALESCE(SUM(prompt_tokens + completion_tokens), 0) AS tokens,
                        COALESCE(SUM(CASE WHEN status >= 400 OR status = 0 THEN 1 ELSE 0 END), 0) AS errors
                 FROM ' . self::logs_table() . '
                 WHERE created_at >= %s',
                $since
            ),
            ARRAY_A
        );

        return array(
            'calls'  => isset($row['calls']) ? (int) $row['calls'] : 0,
            'tokens' => isset($row['tokens']) ? (int) $row['tokens'] : 0,
            'errors' => isset($row['errors']) ? (int) $row['errors'] : 0,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function list_keys() {
        global $wpdb;

        $rows = $wpdb->get_results('SELECT * FROM ' . self::keys_table() . ' ORDER BY id DESC', ARRAY_A);

        return is_array($rows) ? $rows : array();
    }

    /**
     * @param int $key_id
     * @param int $status 1 启用 0 吊销
     * @return bool
     */
    public static function set_key_status($key_id, $status) {
        global $wpdb;

        return (bool) $wpdb->update(
            self::keys_table(),
            array('status' => ((int) $status) === 1 ? 1 : 0),
            array('id' => absint($key_id)),
            array('%d'),
            array('%d')
        );
    }

    /**
     * @param int $key_id
     * @return bool
     */
    public static function delete_key($key_id) {
        global $wpdb;

        return (bool) $wpdb->delete(self::keys_table(), array('id' => absint($key_id)), array('%d'));
    }

    /**
     * 按保留天数清理日志（管理页每天最多执行一次）。
     *
     * @param int $days
     */
    public static function maybe_purge_logs($days = 30) {
        $days = max(1, min(365, (int) $days));

        if (get_transient('wanyesea_ai_gateway_logs_purged')) {
            return;
        }

        global $wpdb;
        $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM ' . self::logs_table() . ' WHERE created_at < %s',
                gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)
            )
        );

        set_transient('wanyesea_ai_gateway_logs_purged', 1, DAY_IN_SECONDS);
    }

    /**
     * 脱敏的密钥元数据（备份/导出用，绝不包含 hash 或明文）。
     *
     * @return list<array<string, mixed>>
     */
    public static function keys_for_export() {
        $out = array();
        foreach (self::list_keys() as $row) {
            $out[] = array(
                'name'        => isset($row['name']) ? (string) $row['name'] : '',
                'key_prefix'  => isset($row['key_prefix']) ? (string) $row['key_prefix'] : '',
                'status'      => isset($row['status']) ? (int) $row['status'] : 0,
                'scopes'      => isset($row['scopes']) ? (string) $row['scopes'] : '*',
                'rpm_limit'   => isset($row['rpm_limit']) ? (int) $row['rpm_limit'] : 0,
                'quota_tokens'=> isset($row['quota_tokens']) ? (int) $row['quota_tokens'] : 0,
                'used_tokens' => isset($row['used_tokens']) ? (int) $row['used_tokens'] : 0,
                'created_at'  => isset($row['created_at']) ? (string) $row['created_at'] : '',
            );
        }
        return $out;
    }
}

add_action('plugins_loaded', array('WanYesea_AI_Gateway_Store', 'maybe_upgrade'), 4);
