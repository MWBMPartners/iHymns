<?php
/**
 * iHymns - test-only router for the pretend-phones / real-browser tests (#2423)
 * ELI5: the real site's .htaccess turns /api into api.php and sends every other
 * address to the page shell. php -S has no .htaccess, so this does the same two
 * things for the throw-away test server. It is never deployed.
 */
$path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$root = __DIR__ . '/../../../appWeb/public_html';
if ($path === '/api') { $_SERVER['SCRIPT_NAME'] = '/api.php'; require $root . '/api.php'; return true; }
if ($path === '/qr') { http_response_code(503); return true; }
if ($path !== '/' && is_file($root . $path) && !str_ends_with($path, '.php')) { return false; }
if (str_ends_with($path, '.php') && is_file($root . $path)) { return false; }
$_SERVER['SCRIPT_NAME'] = '/index.php';
require $root . '/index.php';
return true;
