<?php
/*
 * SUBandL guard: while an update may still be undone, the first line of
 * public/index.php includes this file. When a request shows that the app no
 * longer starts, whoever made it, the previous version is put back at once:
 * nobody has to keep the update window open. PHP 7.0+, nothing of the app.
 */
register_shutdown_function(function () {
    $dir = __DIR__;
    $state = json_decode((string) @file_get_contents($dir . '/rescue.json'), true);
    if (!is_array($state) || !isset($state['state']) || $state['state'] !== 'open') {
        return;
    }

    // Nobody has carried the update on for a while (window closed, server
    // restarted): undo it, or the site stays on new files and old tables.
    // An update still at work holds its lock, and then nothing is undone.
    $job = isset($state['staging']) ? @filemtime($state['staging'] . '/job.json') : false;
    $changed = max((int) @filemtime($dir . '/journal.txt'), (int) @filemtime($dir . '/settled'));
    $abandoned = max((int) $job, $changed) < time() - 150;

    // A request that began while the files were being switched proves nothing.
    if (!$abandoned && (!isset($_SERVER['REQUEST_TIME']) || (int) $_SERVER['REQUEST_TIME'] <= $changed)) {
        return;
    }

    // An error in one page of an app that did start is not the update's doing.
    $container = 'Illuminate\Container\Container';
    $app = class_exists($container, false) ? $container::getInstance() : null;
    $booted = $app && method_exists($app, 'isBooted') && $app->isBooted();
    $error = error_get_last();
    $fatal = $error && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true);
    // Only 500: `php artisan down` answers 503 without starting the app.
    $broken = !$booted && ($fatal || (int) http_response_code() === 500);
    if (!$broken && !$abandoned) {
        return;
    }

    if (!function_exists('subandl_rescue_run')) {
        if (!defined('SUBANDL_RESCUE_LIBRARY')) {
            define('SUBANDL_RESCUE_LIBRARY', true);
        }
        require $dir . '/library.php';
    }
    @ignore_user_abort(true);
    $result = subandl_rescue_run($dir, false);

    // Show the visitor the working site instead of the error, unless an error page went out already.
    $page = isset($_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_ACCEPT']) && $_SERVER['REQUEST_METHOD'] === 'GET'
        && strpos($_SERVER['HTTP_ACCEPT'], 'text/html') !== false && empty($_SERVER['HTTP_X_REQUESTED_WITH']);
    if ($broken && $result['ok'] && $page && !headers_sent()) {
        http_response_code(503);
        header('Retry-After: 2');
        header('Content-Type: text/html; charset=utf-8');
        echo '<p>One moment, the site is being restored.</p><script>setTimeout(function(){location.reload()},1500)</script>';
    }
});
