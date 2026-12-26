<?php

declare(strict_types=1);

namespace RunResq\Php;

use Closure;

/**
 * The sensor's settings: each `RUNRESQ_*` name from the environment, else from the app's own `.env.local` (where Symfony keeps a server's own values), else from its `.env`. Of those files only the `RUNRESQ_*` lines are kept: every other line is read past and dropped at once, never
 * stored, loaded into the environment or reported.
 */
final class Settings
{
    private const ENV_FILE_BYTES = 1_048_576;

    public function __construct(
        public readonly string $root,
        public readonly string $environment,
        public readonly ?string $release,
        public readonly ?string $releaseCommit,
        public readonly ?string $reportEnvironments,
        public readonly ?string $fingerprintKey,
        public readonly ?string $instance,
        public readonly ?string $storePath,
        public readonly string $endpoint = '',
        public readonly string $apiKey = '',
        public readonly int $contractMajor = 4,
    ) {}

    /** Null when the sensor must do nothing: switched off, or no usable hub address and key. */
    public static function load(string $appDir): ?self
    {
        $root = @realpath($appDir);
        if ($root === false) {
            return null;
        }
        $file = array_filter(self::fromEnvFile($root.'/.env.local'), fn (string $value): bool => trim($value) !== '') + self::fromEnvFile($root.'/.env');
        $get = function (string $name) use ($file): ?string {
            $value = self::fromEnvironment($name) ?? $file[$name] ?? '';

            return trim($value) === '' ? null : trim($value);
        };
        $enabled = $get('RUNRESQ_SENSOR_ENABLED');
        $key = $get('RUNRESQ_API_KEY');
        $endpoint = $get('RUNRESQ_ENDPOINT');
        if (($enabled !== null && in_array(strtolower($enabled), ['false', '0', 'off', 'no', '(false)'], true))
            || $key === null || preg_match('/^[\x21-\x7E]+$/D', $key) !== 1 || $endpoint === null || ! self::secureEndpoint($endpoint)) {
            return null;
        }

        return new self(
            $root,
            $get('RUNRESQ_ENVIRONMENT') ?? self::fromEnvironment('APP_ENV') ?? 'production',
            $get('RUNRESQ_RELEASE'),
            $get('RUNRESQ_RELEASE_COMMIT'),
            $get('RUNRESQ_REPORT_ENVIRONMENTS'),
            $get('RUNRESQ_FINGERPRINT_KEY'),
            $get('RUNRESQ_INSTANCE'),
            $get('RUNRESQ_BUFFER_PATH'),
            $endpoint,
            $key,
            (int) ($get('RUNRESQ_CONTRACT') ?? 4),
        );
    }

    /** Folders inside an app that a web server commonly serves. */
    private const WEB_FOLDERS = ['public', 'web', 'public_html', 'htdocs', 'www'];

    private const DENY = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";

    /**
     * The folder events are kept in, or null when there is none that is safe: then nothing is kept.
     * RUNRESQ_BUFFER_PATH when set; else `<app>/var/runresq-sensor` for an app whose web root is its own `public` or `web` folder; else a private folder of this user's in the system temp folder.
     * It must be a real folder (not a link), owned by the user PHP runs as, closed to everyone else, with no link in it, and outside every web folder.
     */
    public function store(): ?string
    {
        $path = $this->location();
        if ($path === null) {
            return null;
        }
        $user = self::processUser($path);

        return $user !== null && self::ownFolder($path, $user) ? $path : null;
    }

    /**
     * Root, on the command line, with a folder set by hand that is another user's (the website's): `$work` is done AS that user, so that every file it makes is theirs. Writing there as root and handing
     * the files over afterwards would let that user point root's writes anywhere with a link. Anyone else, or any other folder: `$work` as it is.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function asStoreOwner(Closure $work): mixed
    {
        $path = PHP_SAPI === 'cli' && $this->storePath !== null ? $this->location() : null;
        clearstatcache();
        if ($path === null || ! function_exists('posix_seteuid') || ! function_exists('posix_setegid') || ! function_exists('posix_getegid') || ! is_dir($path) || is_link($path)) {
            return $work();
        }
        $owner = @fileowner($path);
        $group = @filegroup($path);
        if ($owner === false || $owner === 0 || $group === false || self::processUser($path) !== 0) {
            return $work();
        }
        $before = posix_getegid();
        try {
            posix_setegid($group);
            posix_seteuid($owner);

            return $work();
        } finally {
            posix_seteuid(0);
            posix_setegid($before);
        }
    }

    /** A function the store cannot be checked without, switched off on this host (`disable_functions`); null when both are there. */
    public static function missingFunction(): ?string
    {
        foreach (['fileowner', 'unlink'] as $function) {
            if (! function_exists($function)) {
                return $function;
            }
        }

        return null;
    }

    /**
     * {@see store()} for the line every request writes: a folder that is there, is this user's and is closed to others is taken without looking through all that is in it; anything else gets the full proof.
     */
    public function storeForAppending(): ?string
    {
        $path = $this->location();
        if ($path === null || self::missingFunction() !== null) {
            return null;
        }
        clearstatcache();
        $closed = PHP_OS_FAMILY === 'Windows' || ((int) @fileperms($path) & 0777) === 0700;

        return $closed && is_dir($path) && ! is_link($path) && ! is_link($path.'/requests') && @fileowner($path) === self::processUser($path) ? $path : $this->store();
    }

    /** Where {@see store()} would be, without making or proving anything. */
    public function location(): ?string
    {
        if ($this->storePath !== null) {
            $path = str_starts_with($this->storePath, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $this->storePath) === 1 ? $this->storePath : $this->root.'/'.$this->storePath;
        } elseif ((is_dir($this->root.'/public') || is_dir($this->root.'/web')) && ! $this->servedFromWeb($this->root.'/var/runresq-sensor')) {
            $path = $this->root.'/var/runresq-sensor';
        } else {
            $temp = rtrim(sys_get_temp_dir(), '/');
            $user = self::processUser($temp.'/runresq-sensor');
            if ($user === null) {
                return null;
            }
            $path = $temp.'/runresq-sensor-'.$user.'-'.substr(sha1($this->root), 0, 16);
        }
        $path = rtrim($path, '/');

        return $this->servedFromWeb($path) ? null : $path;
    }

    /** True when {@see store()} is this user's own folder in the system temp folder: another user (cron, a shell) then keeps a different one. */
    public function storeIsTemporary(): bool
    {
        return $this->storePath === null && str_starts_with((string) $this->location(), rtrim(sys_get_temp_dir(), '/').'/runresq-sensor-');
    }

    /**
     * The user PHP really runs as, learned from a file it makes: the posix functions are often switched off, and `getmyuid()` names the script's owner. The file is made beside the store (in the nearest folder
     * above it that is there), not in the system temp folder, which `open_basedir` may close; in the store itself where only that can be written.
     */
    public static function processUser(string $store): ?int
    {
        // Without them no probe file is made: it could not be read, or would stay behind.
        if (self::missingFunction() !== null) {
            return null;
        }
        $dir = dirname($store);
        while (! is_dir($dir) && dirname($dir) !== $dir) {
            $dir = dirname($dir);
        }

        return self::ownerOfNewFile($dir) ?? (is_link($store) || ! is_dir($store) ? null : self::ownerOfNewFile($store));
    }

    private static function ownerOfNewFile(string $dir): ?int
    {
        $file = $dir.'/rr'.bin2hex(random_bytes(8));
        $handle = @fopen($file, 'x');
        if ($handle === false) {
            return null;
        }
        fclose($handle);
        $owner = @fileowner($file);
        @unlink($file);

        return $owner === false ? null : $owner;
    }

    /** Makes the folder when it is not there, then proves it is this user's alone. */
    private static function ownFolder(string $path, int $user): bool
    {
        clearstatcache();
        if (! file_exists($path) && ! is_link($path)) {
            // Root on the command line never makes it: a cron job or script that runs first would shut the website out.
            if ($user === 0 && PHP_SAPI === 'cli') {
                return false;
            }
            @mkdir(dirname($path), 0775, true);
            @mkdir($path, 0700);
        }
        if (is_link($path) || ! is_dir($path) || @fileowner($path) !== $user) {
            return false;
        }
        // Windows has no such bits.
        if (PHP_OS_FAMILY !== 'Windows' && ((int) @fileperms($path) & 0777) !== 0700) {
            if (! function_exists('chmod') || ! @chmod($path, 0700)) {
                return false;
            }
            clearstatcache();
            if (((int) @fileperms($path) & 0777) !== 0700) {
                return false;
            }
        }
        if (self::holdsLink($path)) {
            return false;
        }
        // Should a web server reach it all the same.
        foreach (['.htaccess' => self::DENY, 'index.html' => ''] as $name => $content) {
            if (! is_file($path.'/'.$name) && @file_put_contents($path.'/'.$name, $content) !== false && function_exists('chmod')) {
                @chmod($path.'/'.$name, 0600);
            }
        }

        return true;
    }

    private static function holdsLink(string $dir): bool
    {
        foreach (@scandir($dir) ?: [] as $entry) {
            $path = $dir.'/'.$entry;
            if ($entry !== '.' && $entry !== '..' && (is_link($path) || (is_dir($path) && self::holdsLink($path)))) {
                return true;
            }
        }

        return false;
    }

    /** True inside the web server's document root (a request knows it) or a usual web folder of the app (the command line must go by the name). */
    private function servedFromWeb(string $path): bool
    {
        $path = self::resolved($path);
        foreach (self::WEB_FOLDERS as $folder) {
            if (str_starts_with(strtolower($path).'/', strtolower($this->root.'/'.$folder).'/')) {
                return true;
            }
        }
        $web = $_SERVER['DOCUMENT_ROOT'] ?? '';
        $web = is_string($web) && $web !== '' ? @realpath($web) : false;

        return $web !== false && str_starts_with($path.'/', rtrim($web, '/').'/');
    }

    /** The real path, also for a folder that is not there yet: `..` taken out, then its nearest parent that exists resolved. */
    private static function resolved(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }
        $path = (str_starts_with($path, '/') ? '/' : '').implode('/', $parts);
        $rest = '';
        while (($real = @realpath($path)) === false && dirname($path) !== $path) {
            $rest = '/'.basename($path).$rest;
            $path = dirname($path);
        }

        return ($real === false ? $path : $real).$rest;
    }

    private static function fromEnvironment(string $name): ?string
    {
        foreach ([getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null] as $value) {
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /** @return array<string, string> the file's `RUNRESQ_*` lines and nothing else */
    private static function fromEnvFile(string $path): array
    {
        if (! @is_file($path) || ($handle = @fopen($path, 'rb')) === false) {
            return [];
        }
        $found = [];
        $read = 0;
        while ($read < self::ENV_FILE_BYTES && ($line = fgets($handle, 8192)) !== false) {
            $read += strlen($line);
            if (preg_match('/^\s*(?:export\s+)?(RUNRESQ_[A-Z0-9_]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\r\n]*?))\s*(?:\s#.*)?$/D', rtrim($line, "\r\n"), $m) === 1) {
                $found[$m[1]] = ($m[4] ?? '') !== '' ? $m[4] : (($m[3] ?? '') !== '' ? $m[3] : ($m[2] ?? ''));
            }
        }
        fclose($handle);

        return $found;
    }

    /** The transport's own rule: https, or http to this machine. */
    private static function secureEndpoint(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';

        return $host !== '' && ($scheme === 'https' || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)));
    }
}
