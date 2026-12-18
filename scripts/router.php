<?php

// Router for the PHP development server. Only application entry points and static assets are public.
$root = getenv('STUDY_KANBOARD_ROOT');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/' || $path === '/index.php' || $path === '/jsonrpc.php') {
    $entry = $path === '/jsonrpc.php' ? $path : '/index.php';
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $entry;
    require $root.$entry;
    return true;
}
if ($path === '/plugins/StudyPlanner/Asset/planner.css') {
    header('Content-Type: text/css; charset=UTF-8');
    readfile(getenv('PLUGINS_DIR').'/StudyPlanner/Asset/planner.css');
    return true;
}
if (is_string($path) && preg_match('~^/assets/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_.-]+\.(?:css|js|png|svg|ico|woff2?|ttf|otf|eot|map)$~D', $path) && is_file($root.$path)) {
    return false;
}
if ($path === '/favicon.ico') {
    return false;
}
http_response_code(404);
header('Content-Type: text/plain; charset=UTF-8');
echo 'Not found';
return true;
