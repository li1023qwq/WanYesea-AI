<?php
/**
 * Extract translatable strings from the official WordPress AI plugin.
 *
 * Usage:
 *   php extract-ai-strings.php [path-to-ai-plugin]
 *
 * The default path is ../../../ai relative to this directory.
 */

if (PHP_SAPI !== 'cli') {
    die('This script must be run from the command line.');
}

$plugin_dir = isset($argv[1])
    ? rtrim($argv[1], "\\/")
    : dirname(__DIR__, 3) . '/ai';

if (!is_dir($plugin_dir)) {
    fwrite(STDERR, "AI plugin directory not found: {$plugin_dir}\n");
    exit(1);
}

/**
 * @return list<string>
 */
function wanyesea_ai_i18n_source_files(string $plugin_dir): array
{
    $files = array();
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($plugin_dir, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }

        $path = str_replace('\\', '/', $file->getPathname());
        if (preg_match('#/(?:vendor|node_modules)/#i', $path)) {
            continue;
        }
        if (preg_match('#/includes/Vendor/#i', $path)) {
            continue;
        }

        $extension = strtolower($file->getExtension());
        if ($extension === 'php' || $extension === 'js') {
            $files[] = $path;
        }
    }

    sort($files, SORT_STRING);
    return $files;
}

function wanyesea_ai_i18n_decode_php_string(string $raw): string
{
    $quote = $raw[0];
    $value = substr($raw, 1, -1);
    if ($quote === "'") {
        return str_replace(array("\\\\", "\\'"), array("\\", "'"), $value);
    }
    return stripcslashes($value);
}

function wanyesea_ai_i18n_php_string(array $tokens, int $index): ?string
{
    for ($i = $index + 1, $count = count($tokens); $i < $count; $i++) {
        $token = $tokens[$i];
        if (is_array($token) && in_array($token[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
            continue;
        }
        if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
            return null;
        }

        return wanyesea_ai_i18n_decode_php_string($token[1]);
    }

    return null;
}

/**
 * Return top-level comma-separated argument token ranges for a PHP call.
 *
 * @return list<array{0:int,1:int}>
 */
function wanyesea_ai_i18n_php_arguments(array $tokens, int $open_index): array
{
    $ranges = array();
    $start = $open_index + 1;
    $depth = 0;

    for ($i = $start, $count = count($tokens); $i < $count; $i++) {
        $token = $tokens[$i];
        if ($token === '(' || $token === '[' || $token === '{') {
            $depth++;
        } elseif ($token === ')' || $token === ']' || $token === '}') {
            if ($token === ')' && $depth === 0) {
                if ($i > $start) {
                    $ranges[] = array($start, $i - 1);
                }
                return $ranges;
            }
            $depth--;
        } elseif ($token === ',' && $depth === 0) {
            $ranges[] = array($start, $i - 1);
            $start = $i + 1;
        }
    }

    return $ranges;
}

function wanyesea_ai_i18n_php_literal(array $tokens, array $range): ?string
{
    for ($i = $range[0]; $i <= $range[1]; $i++) {
        $token = $tokens[$i];
        if (is_array($token) && in_array($token[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
            continue;
        }
        if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
            return wanyesea_ai_i18n_decode_php_string($token[1]);
        }
        return null;
    }

    return null;
}

/**
 * @return list<string>
 */
function wanyesea_ai_i18n_extract_php(string $path): array
{
    $source = file_get_contents($path);
    if ($source === false) {
        return array();
    }

    $tokens = token_get_all($source);
    $domain_indexes = array(
        '__'                              => 1,
        '_e'                              => 1,
        'esc_html__'                      => 1,
        'esc_html_e'                      => 1,
        'esc_attr__'                      => 1,
        'esc_attr_e'                      => 1,
        'translate'                       => 1,
        '_x'                              => 2,
        '_ex'                             => 2,
        'esc_html_x'                      => 2,
        'esc_attr_x'                      => 2,
        'translate_with_gettext_context'  => 2,
        '_n'                              => 3,
        '_nx'                             => 3,
    );
    $strings = array();

    foreach ($tokens as $index => $token) {
        if (!is_array($token) || $token[0] !== T_STRING) {
            continue;
        }

        $function = strtolower($token[1]);
        if (!isset($domain_indexes[$function])) {
            continue;
        }

        $open_index = null;
        for ($i = $index + 1, $count = count($tokens); $i < $count; $i++) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
                continue;
            }
            if ($tokens[$i] === '(') {
                $open_index = $i;
            }
            break;
        }
        if ($open_index === null) {
            continue;
        }

        $args = wanyesea_ai_i18n_php_arguments($tokens, $open_index);
        $domain_arg = $domain_indexes[$function];
        if (!isset($args[$domain_arg])) {
            continue;
        }

        $domain = wanyesea_ai_i18n_php_literal($tokens, $args[$domain_arg]);
        if ($domain !== 'ai') {
            continue;
        }

        $text = isset($args[0]) ? wanyesea_ai_i18n_php_literal($tokens, $args[0]) : null;
        if (is_string($text) && $text !== '') {
            $strings[] = $text;
        }

        if (($function === '_n' || $function === '_nx') && isset($args[1])) {
            $plural = wanyesea_ai_i18n_php_literal($tokens, $args[1]);
            if (is_string($plural) && $plural !== '') {
                $strings[] = $plural;
            }
        }
    }

    return $strings;
}

function wanyesea_ai_i18n_js_literal(string $source, int &$offset): ?string
{
    $length = strlen($source);
    while ($offset < $length && ctype_space($source[$offset])) {
        $offset++;
    }
    if ($offset >= $length) {
        return null;
    }

    $quote = $source[$offset];
    if ($quote !== '"' && $quote !== "'" && $quote !== '`') {
        return null;
    }

    $offset++;
    $value = '';
    while ($offset < $length) {
        $char = $source[$offset++];
        if ($char === $quote) {
            return $value;
        }
        if ($char === '`' && $source[$offset] === '$' && $source[$offset + 1] === '{') {
            return null;
        }
        if ($char !== '\\') {
            $value .= $char;
            continue;
        }
        if ($offset >= $length) {
            return null;
        }

        $escape = $source[$offset++];
        switch ($escape) {
            case 'n':
                $value .= "\n";
                break;
            case 'r':
                $value .= "\r";
                break;
            case 't':
                $value .= "\t";
                break;
            case 'b':
                $value .= "\x08";
                break;
            case 'f':
                $value .= "\f";
                break;
            case 'v':
                $value .= "\v";
                break;
            case '0':
                $value .= "\0";
                break;
            case 'x':
                $hex = substr($source, $offset, 2);
                if (strlen($hex) === 2 && ctype_xdigit($hex)) {
                    $value .= chr(hexdec($hex));
                    $offset += 2;
                }
                break;
            case 'u':
                if ($source[$offset] === '{') {
                    $end = strpos($source, '}', $offset);
                    if ($end !== false) {
                        $hex = substr($source, $offset + 1, $end - $offset - 1);
                        $value .= html_entity_decode('&#x' . $hex . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        $offset = $end + 1;
                    }
                } else {
                    $hex = substr($source, $offset, 4);
                    if (strlen($hex) === 4 && ctype_xdigit($hex)) {
                        $value .= html_entity_decode('&#x' . $hex . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        $offset += 4;
                    }
                }
                break;
            case "\n":
                break;
            case "\r":
                if ($source[$offset] === "\n") {
                    $offset++;
                }
                break;
            default:
                $value .= $escape;
                break;
        }
    }

    return null;
}

/**
 * @return list<string>
 */
function wanyesea_ai_i18n_js_arguments(string $source, int $offset): array
{
    $args = array();
    $length = strlen($source);

    while ($offset < $length) {
        while ($offset < $length && ctype_space($source[$offset])) {
            $offset++;
        }

        $value = wanyesea_ai_i18n_js_literal($source, $offset);
        $args[] = $value;

        $depth = 0;
        $quote = null;
        $escaped = false;
        while ($offset < $length) {
            $char = $source[$offset++];
            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($char === '"' || $char === "'" || $char === '`') {
                $quote = $char;
                continue;
            }
            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
                continue;
            }
            if ($char === ')' || $char === ']' || $char === '}') {
                if ($char === ')' && $depth === 0) {
                    return $args;
                }
                $depth--;
                continue;
            }
            if ($char === ',' && $depth === 0) {
                break;
            }
        }
    }

    return $args;
}

/**
 * @return list<string>
 */
function wanyesea_ai_i18n_extract_js(string $path): array
{
    $source = file_get_contents($path);
    if ($source === false) {
        return array();
    }

    $domain_indexes = array(
        '__' => 1,
        '_x' => 2,
        '_n' => 3,
        '_nx' => 4,
    );
    $strings = array();

    // Build output may use `__("text", "ai")`, `(0,o.__)("text", "ai")`,
    // or `(0,o._x)("text", "context", "ai")`.
    if (!preg_match_all('/(?<![A-Za-z0-9_$])(__|_x|_n|_nx)\)?\(\s*/', $source, $matches, PREG_OFFSET_CAPTURE)) {
        return array();
    }

    foreach ($matches[1] as $index => $match) {
        $function = $match[0];
        $offset = $matches[0][$index][1] + strlen($matches[0][$index][0]);
        $args = wanyesea_ai_i18n_js_arguments($source, $offset);
        $domain_arg = $domain_indexes[$function];
        if (!isset($args[$domain_arg]) || $args[$domain_arg] !== 'ai') {
            continue;
        }

        // `_x` and `_nx` use context + "\004" + text in gettext lookup tables.
        if (($function === '_x' || $function === '_nx')
            && isset($args[0], $args[1])
            && is_string($args[0])
            && is_string($args[1])
            && $args[0] !== ''
            && $args[1] !== ''
        ) {
            $strings[] = $args[1] . "\004" . $args[0];
        } elseif (isset($args[0]) && is_string($args[0]) && $args[0] !== '') {
            $strings[] = $args[0];
        }
        if (($function === '_n' || $function === '_nx') && isset($args[1]) && is_string($args[1]) && $args[1] !== '') {
            $strings[] = $args[1];
        }
    }

    return $strings;
}

$strings = array();
foreach (wanyesea_ai_i18n_source_files($plugin_dir) as $file) {
    $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $found = $extension === 'php'
        ? wanyesea_ai_i18n_extract_php($file)
        : wanyesea_ai_i18n_extract_js($file);
    foreach ($found as $string) {
        $string = trim((string) preg_replace('/\s+/u', ' ', $string));
        if ($string !== '') {
            $strings[$string] = true;
        }
    }
}

$strings = array_keys($strings);
usort($strings, 'strcasecmp');

$output = __DIR__ . '/_extracted-ai-strings.txt';
$contents = implode("\n", $strings) . "\n";
if (file_put_contents($output, $contents) === false) {
    fwrite(STDERR, "Could not write {$output}\n");
    exit(1);
}

echo 'Extracted ' . count($strings) . " strings to {$output}\n";
