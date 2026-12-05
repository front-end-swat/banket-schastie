<?php
declare(strict_types=1);

$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '');
if (preg_match('~^/api/private(?:/|$)~D', $path)) {
    http_response_code(403);
    return true;
}
return false;
