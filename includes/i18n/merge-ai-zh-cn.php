<?php
/**
 * Merge the maintained translation layers into the runtime lookup table.
 *
 * Usage:
 *   php merge-ai-zh-cn.php
 */

if (PHP_SAPI !== 'cli') {
    die('This script must be run from the command line.');
}

define('ABSPATH', dirname(__DIR__, 4) . '/');

$directory = __DIR__;
$sources = array(
    $directory . '/ai-zh-cn-strings.php',
    $directory . '/ai-zh-cn-strings-1.4.php',
    $directory . '/ai-zh-cn-strings-1.5.php',
);
$strings = array();

foreach ($sources as $source) {
    if (!is_readable($source)) {
        fwrite(STDERR, "Translation source not found: {$source}\n");
        exit(1);
    }

    $loaded = require $source;
    if (!is_array($loaded)) {
        fwrite(STDERR, "Translation source did not return an array: {$source}\n");
        exit(1);
    }

    foreach ($loaded as $english => $chinese) {
        if (!is_string($english) || !is_string($chinese) || $english === '' || $chinese === '') {
            continue;
        }
        $strings[$english] = $chinese;
    }
}

/**
 * Return sprintf placeholders in a stable order for comparison.
 *
 * @return list<string>
 */
function wanyesea_ai_i18n_placeholders(string $value): array
{
    preg_match_all('/%(?:\d+\$)?[sd]|%%/', $value, $matches);
    $placeholders = $matches[0] ?? array();
    sort($placeholders, SORT_STRING);

    return $placeholders;
}

$placeholder_errors = array();
foreach ($strings as $english => $chinese) {
    $source_placeholders = wanyesea_ai_i18n_placeholders($english);
    $translated_placeholders = wanyesea_ai_i18n_placeholders($chinese);
    if ($source_placeholders !== $translated_placeholders) {
        $placeholder_errors[] = sprintf(
            "%s\n  source: %s\n  translation: %s",
            $english,
            implode(' ', $source_placeholders),
            implode(' ', $translated_placeholders)
        );
    }
}

if ($placeholder_errors !== array()) {
    fwrite(
        STDERR,
        "Translation placeholders do not match:\n\n"
        . implode("\n\n", $placeholder_errors)
        . "\n"
    );
    exit(1);
}

uksort(
    $strings,
    static function ($left, $right) {
        return strcasecmp($left, $right);
    }
);

$escape = static function ($value) {
    return str_replace(
        array('\\', "'"),
        array('\\\\', "\\'"),
        $value
    );
};

$lines = array(
    '<?php',
    '/**',
    ' * WordPress 官方 AI 插件（text domain: ai）中文词条表。',
    ' * 运行时中文翻译表（DOM + gettext + wp.i18n）。',
    ' *',
    ' * 由 includes/i18n/merge-ai-zh-cn.php 生成，请勿手工编辑。',
    ' *',
    ' * @return array<string, string>',
    ' */',
    "if (!defined('ABSPATH')) {",
    "    die('禁止直接访问');",
    '}',
    '',
    'return array(',
);

foreach ($strings as $english => $chinese) {
    $lines[] = "    '{$escape($english)}' => '{$escape($chinese)}',";
}

$lines[] = ');';
$lines[] = '';

$output = $directory . '/ai-zh-cn-strings.php';
if (file_put_contents($output, implode("\n", $lines)) === false) {
    fwrite(STDERR, "Could not write {$output}\n");
    exit(1);
}

echo 'Wrote ' . count($strings) . " translations to {$output}\n";
