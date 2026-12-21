<?php
/*
 * SUBandL rescue: puts the previous version's files back when an update left
 * the site unable to start. It uses nothing of the site (no vendor/, no
 * Laravel) and runs on PHP 7.0+, because it is needed exactly when those are
 * broken, and a host's terminal often has an older PHP than its web server.
 *
 * The updater places this file (project root and public/) when it starts to
 * change files and removes it when the update is over.
 *
 *   Browser:  the update window calls it with the update's one-time token.
 *   Terminal: php subandl-rescue.php
 *
 * It only ever puts back the copies the updater itself kept: it takes no path,
 * file or command from the request.
 */

if (!function_exists('subandl_rescue_read')) {
    /** The state of the update in progress, or null. */
    function subandl_rescue_read($dir)
    {
        $state = json_decode((string) @file_get_contents($dir . '/rescue.json'), true);

        return is_array($state) && isset($state['format'], $state['state'], $state['root'], $state['token_hash']) && $state['format'] === 1
            ? $state
            : null;
    }

    /**
     * What every changed file was before the update: path => backup number, or
     * null for a file the update added. The first record of a path counts.
     */
    function subandl_rescue_journal($dir)
    {
        $files = array();
        foreach (@file($dir . '/journal.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: array() as $line) {
            $entry = json_decode($line, true); // a line cut off by a crash was never acted on
            if (!is_array($entry) || !isset($entry['rel']) || !is_string($entry['rel']) || $entry['rel'] === ''
                || preg_match('#(^|/)\.\.(/|$)|^/|^[A-Za-z]:|\\\\|\0#', $entry['rel'])
                || array_key_exists($entry['rel'], $files)) {
                continue;
            }
            $files[$entry['rel']] = isset($entry['bak']) ? (int) $entry['bak'] : null;
        }

        return $files;
    }

    /** Writes the previous files back. Safe to repeat: the copies are kept until every file is done. */
    function subandl_rescue_restore($dir)
    {
        $state = subandl_rescue_read($dir);
        if ($state === null) {
            return array('ok' => false, 'state' => 'none', 'message' => 'No unfinished update to undo.');
        }

        $root = rtrim($state['root'], '/\\');
        $files = subandl_rescue_journal($dir);
        $restored = $removed = 0;
        $failed = array();

        foreach ($files as $rel => $number) {
            $target = $root . '/' . $rel;
            if ($number === null) {
                if (is_file($target) && !@unlink($target)) {
                    $failed[] = $rel;
                } else {
                    $removed++;
                }
            } else {
                $error = subandl_rescue_put($dir . '/files/' . $number, $target);
                if ($error) {
                    $failed[] = $rel;
                } else {
                    $restored++;
                }
            }
            if (substr($rel, -4) === '.php' && function_exists('opcache_invalidate')) {
                @opcache_invalidate($target, true);
            }
        }

        // The updater's record of what it wrote: a file put back within the same
        // second and of the same size would pass for the new one next time.
        if (isset($state['staging'])) {
            @unlink(rtrim($state['staging'], '/\\') . '/installed-files.json');
        }

        // What Laravel cached from the new files; it works without, and rebuilds the package lists by itself.
        foreach (array('packages.php', 'services.php', 'config.php', 'events.php', 'routes-v7.php') as $name) {
            $cache = $root . '/bootstrap/cache/' . $name;
            if (is_file($cache) && is_writable(dirname($cache))) {
                @unlink($cache);
                if (function_exists('opcache_invalidate')) {
                    @opcache_invalidate($cache, true);
                }
            }
        }

        if ($failed) {
            return array('ok' => false, 'state' => $state['state'], 'message' => count($failed) . ' of ' . count($files)
                . ' files could not be put back (disk full or no permission), starting with ' . $failed[0] . '. Run it again after fixing that.');
        }

        return array('ok' => true, 'state' => 'restored', 'restored' => $restored, 'removed' => $removed, 'from' => $state['from'], 'to' => $state['to'],
            'message' => 'Version ' . $state['to'] . ' could not be installed. The previous version (' . $state['from'] . ') was put back and is running.');
    }

    /** Copies next to the target first, then switches, so the target is never half written. */
    function subandl_rescue_put($backup, $target)
    {
        if (!is_file($backup)) {
            return 'the copy is missing';
        }
        $folder = dirname($target);
        if (!is_dir($folder) && !@mkdir($folder, 0755, true) && !is_dir($folder)) {
            return 'no folder';
        }
        clearstatcache();
        $size = filesize($backup);
        $temp = $folder . '/.subandl-' . md5(uniqid('', true)) . '.tmp';
        if (@copy($backup, $temp) && filesize($temp) === $size) {
            @chmod($temp, fileperms($backup) & 0777);
            if (@rename($temp, $target)) {
                return null;
            }
        }
        @unlink($temp);

        // The folder is not writable but the file may be.
        clearstatcache();
        if (is_file($target) && is_writable($target) && fileinode($target) !== fileinode($backup)
            && @copy($backup, $target)) {
            clearstatcache();

            return filesize($target) === $size ? null : 'cut off';
        }

        return 'not writable';
    }

    /** Takes the guard's line out of public/index.php again. */
    function subandl_rescue_unguard($index, $line)
    {
        $code = (string) @file_get_contents($index);
        if ($line === '' || strpos($code, $line) === false) {
            return;
        }
        $code = str_replace($line, '', $code);
        $temp = $index . '.' . md5(uniqid('', true)) . '.tmp';
        if (@file_put_contents($temp, $code) === strlen($code)) {
            @chmod($temp, fileperms($index) & 0777);
            if (@rename($temp, $index)) {
                if (function_exists('opcache_invalidate')) {
                    @opcache_invalidate($index, true);
                }

                return;
            }
        }
        @unlink($temp); // the line stays; without guard.php it does nothing
    }

    /** Removes the kept copies and this script's own two files. */
    function subandl_rescue_clear($dir)
    {
        $state = subandl_rescue_read($dir);
        @unlink($dir . '/rescue.json'); // first: without it nothing can be undone any more
        if ($state !== null && isset($state['index'], $state['guard'])) {
            subandl_rescue_unguard($state['index'], $state['guard']);
        }
        @unlink($dir . '/guard.php');
        @unlink($dir . '/library.php');
        @unlink($dir . '/settled');
        foreach (@scandir($dir . '/files') ?: array() as $name) {
            if ($name !== '.' && $name !== '..') {
                @unlink($dir . '/files/' . $name);
            }
        }
        @rmdir($dir . '/files');
        @unlink($dir . '/journal.txt');
        foreach ($state !== null && isset($state['scripts']) ? (array) $state['scripts'] : array() as $script) {
            if (basename($script) === 'subandl-rescue.php') {
                @unlink($script);
            }
        }
    }

    /** Undoes the update from outside the app: takes the update's lock, ends its job, leaves a note for the app. */
    function subandl_rescue_run($dir, $force)
    {
        $state = subandl_rescue_read($dir);
        if ($state === null) {
            return array('ok' => false, 'state' => 'none', 'message' => 'No unfinished update to undo.');
        }
        if ($state['state'] !== 'open' && !$force) {
            return array('ok' => false, 'state' => $state['state'], 'message' => 'The update had already started changing the database, so the old files were not put back: they may not work with the new tables.');
        }

        $staging = rtrim($state['staging'], '/\\');
        $lock = @fopen($staging . '/update.lock', 'c');
        if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
            return array('ok' => false, 'busy' => true, 'state' => $state['state'], 'message' => 'The update is still working.');
        }

        $result = subandl_rescue_restore($dir);
        if ($result['ok']) {
            @unlink($staging . '/job.json');
            // The update window asks for this run's outcome: a failure, not a run to start again.
            @file_put_contents($staging . '/last-run.json', json_encode(array('run' => $state['run'], 'at' => time(), 'result' => array(
                'ok' => false, 'extracted' => false, 'restored' => true, 'message' => $result['message'], 'from_version' => $state['from'],
            ))));
            @file_put_contents($dir . '/restored.json', json_encode($result + array('at' => time())));
            subandl_rescue_clear($dir);
        }
        if ($lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $result;
    }
}

if (defined('SUBANDL_RESCUE_LIBRARY')) {
    return;
}

$subandlDir = '%%RESCUE_DIR%%';
@set_time_limit(0);
@ignore_user_abort(true);

if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
    $result = subandl_rescue_run($subandlDir, in_array('--force', $argv, true));
    echo $result['message'], "\n";
    if (!$result['ok'] && $result['state'] === 'migrating') {
        echo "To put them back anyway (restore the database backup as well): php subandl-rescue.php --force\n";
    }
    exit($result['ok'] ? 0 : 1);
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$state = subandl_rescue_read($subandlDir);
$token = isset($_POST['token']) && is_string($_POST['token']) ? $_POST['token'] : '';
if ($state === null || $token === '' || (int) $state['created_at'] < time() - 86400
    || !hash_equals($state['token_hash'], hash('sha256', $token))) {
    http_response_code(404);
    echo '{"ok":false}';
    exit;
}

$result = subandl_rescue_run($subandlDir, false);
http_response_code($result['ok'] ? 200 : 409);
echo json_encode($result);
