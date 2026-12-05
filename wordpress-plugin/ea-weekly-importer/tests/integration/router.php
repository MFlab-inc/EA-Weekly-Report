<?php
// php -S 用のルーター（存在するファイルはそのまま返し、それ以外は WordPress へ）
$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( '/' !== $path && file_exists( __DIR__ . $path ) && ! is_dir( __DIR__ . $path ) ) {
	return false;
}
require __DIR__ . '/index.php';
