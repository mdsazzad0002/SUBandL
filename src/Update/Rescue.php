<?php

namespace SUBandL\Update;

use SUBandL\Support\Platform;

/**
 * Keeps what an update replaces until the new version has proved it starts, so
 * a release that breaks the site can be undone without the site.
 *
 * Every change is written to a journal BEFORE it is made, together with a copy
 * of the old file (a hard link where the disk allows: no time, no space).
 * resources/rescue/subandl-rescue.php puts them back; the updater uses the same
 * functions, and places that script in public/ and the project root for when
 * the updater itself no longer runs.
 *
 * States: open (files only, can be undone), then migrating (the database is
 * changing: old code may not fit it any more, so never undone automatically).
 */
class Rescue
{
    public const SCRIPT = 'subandl-rescue.php';

    /** @var array<string, true> paths already in the journal */
    private array $kept = [];
    private int $next = 1;
    private bool $active = false;

    public function __construct(private readonly string $root)
    {
        // Loaded up front: later this package's own files may be the ones being replaced.
        if (! function_exists('subandl_rescue_read')) {
            defined('SUBANDL_RESCUE_LIBRARY') || define('SUBANDL_RESCUE_LIBRARY', true);
            require __DIR__ . '/../../resources/rescue/subandl-rescue.php';
        }
    }

    public static function dir(): string
    {
        return storage_path('app/update-rescue');
    }

    /**
     * Starts keeping files for $run, or carries on a run already started. An
     * earlier update that stopped half way is continued too: its journal holds
     * the last complete version, this one's would hold the mix it left.
     */
    public function start(string $run, string $token, string $from, string $to, string $staging): bool
    {
        $dir = self::dir();
        $state = \subandl_rescue_read($dir);

        if ($state === null || ($state['run'] !== $run && $state['state'] !== 'open')) {
            \subandl_rescue_clear($dir);
            if ((! is_dir($dir . '/files') && ! @mkdir($dir . '/files', 0755, true) && ! is_dir($dir . '/files'))
                || @file_put_contents($dir . '/journal.txt', '') === false) {
                return false;
            }
            $state = null;
        }

        if ($state === null || $state['run'] !== $run) {
            // Copies of source files and maybe of the database: never to be served.
            @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
            $scripts = $this->placeScripts($dir);
            @copy(__DIR__ . '/../../resources/rescue/subandl-rescue.php', $dir . '/library.php');
            $state = [
                'format' => 1, 'state' => 'open', 'run' => $run, 'token_hash' => hash('sha256', $token),
                'root' => $this->root, 'staging' => $staging, 'from' => $state['from'] ?? $from, 'to' => $to,
                'scripts' => $scripts, 'created_at' => time(),
            ] + array_intersect_key($state ?? [], ['index' => 1, 'guard' => 1]);
            if (! $this->write($state)) {
                return false;
            }
        }

        foreach (\subandl_rescue_journal($dir) as $rel => $number) {
            $this->kept[$rel] = true;
            $this->next = max($this->next, (int) $number + 1);
        }

        return $this->active = true;
    }

    public function active(): bool
    {
        return $this->active;
    }

    public function state(): ?string
    {
        return \subandl_rescue_read(self::dir())['state'] ?? null;
    }

    /** Whether the browser can reach the script (it could be placed in public/). */
    public function reachable(): bool
    {
        return is_file(public_path(self::SCRIPT));
    }

    /**
     * Call before replacing, deleting or adding $rel.
     *
     * @param bool $copy  a real copy, for a file about to be written in place (a hard link would change with it)
     * @return string|null the error; the change must then not be made
     */
    public function keep(string $rel, bool $copy = false): ?string
    {
        if (! $this->active || isset($this->kept[$rel])) {
            return null;
        }

        $source = $this->root . '/' . $rel;
        $entry = ['rel' => $rel];
        if (is_file($source)) {
            $backup = self::dir() . '/files/' . $this->next;
            @unlink($backup);
            $linked = ! $copy && ! is_link($source) && Platform::functionEnabled('link') && @link($source, $backup);
            if (! $linked) {
                clearstatcache(true, $source);
                if (! @copy($source, $backup) || @filesize($backup) !== @filesize($source)) {
                    @unlink($backup);

                    return "could not keep a copy of '{$rel}' (disk full?)";
                }
                @chmod($backup, fileperms($source) & 0777);
            }
            $entry['bak'] = $this->next++;
        }

        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        if (@file_put_contents(self::dir() . '/journal.txt', $line, FILE_APPEND) !== strlen($line)) {
            return 'could not write the rescue journal (disk full?)';
        }
        $this->kept[$rel] = true;

        return null;
    }

    /**
     * Makes public/index.php include the guard, which undoes the update as soon
     * as any request finds that the app no longer starts. Called again after
     * the release's own index.php went in.
     */
    public function guard(): void
    {
        $dir = self::dir();
        $index = public_path('index.php');
        $state = \subandl_rescue_read($dir);
        $code = (string) @file_get_contents($index);
        if (! $this->active || $state === null || ! str_starts_with($index, $this->root)
            || preg_match('/declare\s*\(|^\s*namespace\s/mi', $code) || ! preg_match('/^<\?php\s/', $code)) {
            return;
        }

        $line = ' @include ' . var_export($dir . '/guard.php', true) . ';';
        if (str_contains($code, $line)) {
            return;
        }
        $rel = ltrim(str_replace('\\', '/', substr($index, strlen($this->root))), '/');
        if (! @copy(__DIR__ . '/../../resources/rescue/guard.php', $dir . '/guard.php') && ! is_file($dir . '/guard.php')) {
            return;
        }
        if ($this->keep($rel) !== null || ! $this->write(['index' => $index, 'guard' => $line] + $state)) {
            return;
        }

        $code = '<?php' . $line . substr($code, 5);
        $temp = $index . '.subandl.tmp';
        if (@file_put_contents($temp, $code) === strlen($code)) {
            @chmod($temp, fileperms($index) & 0777);
            if (@rename($temp, $index)) {
                Platform::functionEnabled('opcache_invalidate') && @opcache_invalidate($index, true);

                return;
            }
        }
        @unlink($temp);
    }

    /** All files are in place; requests from here on show whether the new version works. */
    public function settled(): void
    {
        $this->active && @touch(self::dir() . '/settled');
    }

    /** Turns $rel's hard-linked copy into a real one, before the file is written in place. */
    public function detach(string $rel): void
    {
        $number = $this->active ? (\subandl_rescue_journal(self::dir())[$rel] ?? null) : null;
        $backup = self::dir() . '/files/' . $number;
        if ($number !== null && @copy($backup, $backup . '.tmp')) {
            @rename($backup . '.tmp', $backup);
        }
    }

    /** The database is about to change: from here on the old files are not put back by themselves. */
    public function databaseChanges(): void
    {
        $state = \subandl_rescue_read(self::dir());
        if ($state !== null) {
            $this->write(['state' => 'migrating'] + $state);
        }
    }

    /**
     * Undoes the file changes of a failed update.
     *
     * @return array|null the restore's result, or null when there was nothing to undo
     */
    public function undo(): ?array
    {
        $dir = self::dir();
        if ($this->state() !== 'open') {
            return null;
        }
        if (\subandl_rescue_journal($dir) === []) {
            $this->finish();

            return null;
        }

        $result = \subandl_rescue_restore($dir);
        if ($result['ok']) {
            $this->finish();
        }

        return $result;
    }

    /** The copy of the database made before risky migrations, kept until an update succeeds. */
    public static function databaseCopy(): string
    {
        return self::dir() . '/database-before-update.sql';
    }

    public function finish(): void
    {
        \subandl_rescue_clear(self::dir());
        $this->active = false;
        $this->kept = [];
        $this->next = 1;
    }

    /** What the script did while the app was down, once. */
    public static function takeReport(): ?array
    {
        $path = self::dir() . '/restored.json';
        if (! is_file($path)) {
            return null;
        }
        $report = json_decode((string) @file_get_contents($path), true);
        @unlink($path);

        return is_array($report) ? $report : null;
    }

    /** @return list<string> */
    private function placeScripts(string $dir): array
    {
        $code = (string) @file_get_contents(__DIR__ . '/../../resources/rescue/subandl-rescue.php');
        $code = str_replace("'%%RESCUE_DIR%%'", var_export($dir, true), $code);

        $placed = [];
        foreach ([base_path(self::SCRIPT), public_path(self::SCRIPT)] as $path) {
            if ($code !== '' && @file_put_contents($path, $code) === strlen($code)) {
                $placed[] = $path;
                if (Platform::functionEnabled('opcache_invalidate')) {
                    @opcache_invalidate($path, true);
                }
            }
        }

        return $placed;
    }

    private function write(array $state): bool
    {
        $path = self::dir() . '/rescue.json';
        $temp = $path . '.tmp';

        return @file_put_contents($temp, json_encode($state)) !== false && @rename($temp, $path);
    }
}
