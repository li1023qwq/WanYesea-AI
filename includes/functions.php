<?php
if (!defined('ABSPATH')) {
    die('禁止直接访问');
}

<<<<<<< HEAD
// 引入 functions/ 目录下的所有文件（按文件名数字前缀升序，保证依赖顺序稳定）
// 注意：本文件位于 includes/ 下，模块目录是 includes/functions/，不能写成 WANYESEA_AI_PATH . 'functions/'。
$functions_dir = __DIR__ . '/functions/';
if (is_dir($functions_dir)) {
    $function_files = scandir($functions_dir);

    if (is_array($function_files)) {
        // scandir 的返回顺序依赖文件系统，显式排序后再加载。
        sort($function_files, SORT_STRING);

        foreach ($function_files as $file) {
            if (in_array($file, array('.', '..'), true)) {
                continue;
            }
            if (pathinfo($file, PATHINFO_EXTENSION) === 'php') {
                require_once $functions_dir . $file;
            }
=======
// 引入functions目录下的所有文件
$functions_dir = plugin_dir_path(__FILE__) . 'functions/';
if (file_exists($functions_dir)) {
    $function_files = scandir($functions_dir);
    
    foreach ($function_files as $file) {
        if (in_array($file, array('.', '..'))) continue;
        if (pathinfo($file, PATHINFO_EXTENSION) === 'php') {
            require_once $functions_dir . $file;
>>>>>>> 722b81da7dc597250a1239cbe6c43324705723e9
        }
    }
}