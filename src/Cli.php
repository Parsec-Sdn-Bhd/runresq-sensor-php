<?php

declare(strict_types=1);

namespace RunResq\Php;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RunResq\Php\Core\Platform;
use RunResq\Php\Core\Release\CommitReader;
use RunResq\Php\Core\Sensor as Package;
use RunResq\Php\Core\Transport\HttpTransport;
use RunResq\Php\Core\Transport\Result;
use Throwable;

/**
 * `vendor/bin/runresq-sensor send` (from cron, every minute, as the web server's user; silent unless something is wrong) and `verify` (once, after setting the keys: one line per check).
 * Neither prints the key or the hub's address.
 */
final class Cli
{
    private const NO_SETTINGS = 'RUNRESQ_ENDPOINT and RUNRESQ_API_KEY must both be set, in the environment or the app\'s .env or .env.local file, and the sensor must not be switched off.';

    private const NOT_THE_HUB = 'The answer is not from RunRESQ: check RUNRESQ_ENDPOINT, and whether a proxy or a sign-in page is in the way.';

    /** @param  list<string>  $arguments */
    public static function run(array $arguments, ?string $appDir = null): int
    {
        try {
            $settings = Settings::load($appDir ?? dirname(__DIR__, 4));

            return match ($arguments[1] ?? '') {
                'send' => self::send($settings),
                'verify' => self::verify($settings),
                default => self::fail('Usage: runresq-sensor send | verify'),
            };
        } catch (Throwable) {
            return self::fail('RunRESQ sensor: the command could not finish.');
        }
    }

    private static function send(?Settings $settings): int
    {
        if ($settings === null) {
            return self::fail('RunRESQ sensor: '.self::NO_SETTINGS);
        }
        if (($missing = Settings::missingFunction()) !== null) {
            return self::fail('RunRESQ sensor: '.self::switchedOff($missing));
        }

        return $settings->asStoreOwner(fn (): int => self::sendAll($settings));
    }

    private static function switchedOff(string $function): string
    {
        return 'PHP has '.$function.' switched off (disable_functions), so nothing is recorded or sent.';
    }

    private static function sendAll(Settings $settings): int
    {
        $location = $settings->location();
        $problem = $location === null ? null : self::storeProblem($location, $settings->storePath !== null);
        $store = $problem === null ? $settings->store() : null;
        if ($store === null) {
            return self::fail('RunRESQ sensor: '.($problem ?? 'no folder for waiting events is safe to use; set RUNRESQ_BUFFER_PATH to a folder outside the web root.'));
        }
        $unsent = (new Sender($settings, $store))->cron();

        return $unsent === null ? 0 : self::fail('RunRESQ sensor: '.$unsent);
    }

    private static function verify(?Settings $settings): int
    {
        if ($settings === null) {
            self::line('✗', self::NO_SETTINGS);

            return 1;
        }
        self::line('✓', 'Settings found.');
        if (($missing = Settings::missingFunction()) !== null) {
            self::line('✗', self::switchedOff($missing));

            return 1;
        }

        return $settings->asStoreOwner(fn (): int => self::check($settings));
    }

    private static function check(Settings $settings): int
    {
        $failed = false;
        // Looked at, never made: a folder first made by the wrong user would shut the web server out.
        $store = $settings->location();
        $problem = $store === null ? 'No folder for waiting events is safe to use; set RUNRESQ_BUFFER_PATH to a folder outside the web root.' : self::storeProblem($store, $settings->storePath !== null);
        $problem === null ? self::line('✓', 'This user can read and write the folder for waiting events.') : self::line('✗', ucfirst($problem));
        $failed = $problem !== null;

        $transport = new HttpTransport($settings->endpoint, $settings->apiKey, $settings->contractMajor);
        $handshake = $transport->handshake(Package::VERSION);
        // A 200 alone proves nothing: a sign-in page or a proxy answers that too.
        $reason = self::reason($handshake, 'connection check') ?? (is_string($handshake->body['data']['sensorInstallationId'] ?? null) ? null : self::NOT_THE_HUB);
        if ($reason === null) {
            self::line('✓', 'RunRESQ accepted the connection.');
            $sent = $transport->send(['sensor_version' => Package::VERSION, 'events' => [self::testEvent($settings)]]);
            $reason = self::reason($sent, 'test event') ?? match (true) {
                (int) ($sent->body['data']['rejected'] ?? 0) > 0 => 'RunRESQ rejected the test event.',
                ($sent->body['data']['accepted'] ?? null) !== 1 => self::NOT_THE_HUB,
                default => null,
            };
            if ($reason === null) {
                self::line('✓', 'RunRESQ accepted the test event.');
                // Without the client's privacy rules no event leaves the app, however well the rest goes.
                $rules = $transport->config();
                if ($rules->status === 200 && is_array($rules->body['data']['pii_rules'] ?? null)) {
                    self::line('✓', 'The privacy rules can be fetched.');
                } else {
                    $reason = Sender::NO_RULES.Sender::why($rules);
                }
            }
        }
        if ($reason !== null) {
            self::line('✗', $reason);
            $failed = true;
        }

        if ($store !== null && Settings::processUser($store) === 0) {
            self::line('!', $settings->storePath !== null && @fileowner($store) === 0 ? 'The folder belongs to root: errors are kept only if the website runs as root too.' : 'This runs as root. If your web server runs as another user, run this command as that user.');
        }
        if ($store !== null && Sender::waitingForName($store)) {
            self::line('!', "RunRESQ's address could not be looked up lately, so visitors' requests send nothing for a few minutes. Cron still tries.");
        }
        if (! Package::reportsFrom($settings->environment, $settings->reportEnvironments)) {
            self::line('!', 'Errors are not reported from the environment '.$settings->environment.'; see RUNRESQ_REPORT_ENVIRONMENTS.');
        }
        if ($store !== null) {
            if (! (new Sender($settings, $store))->cronSeenWithin(Sender::CRON_FRESH_SECONDS)) {
                self::line('!', 'Cron has not run the sensor yet. Add this line to the crontab of the user your web server runs as: * * * * * php '.$settings->root.'/vendor/bin/runresq-sensor send');
            }
            if ($settings->storeIsTemporary()) {
                self::line('!', 'Waiting events are kept in a temporary folder that only this user sees. Set RUNRESQ_BUFFER_PATH so that the web server and cron use one folder.');
            }
        }
        if (CommitReader::resolve($settings->releaseCommit, $settings->root)['commit'] === null) {
            self::line('!', 'No commit is known for this app. Set RUNRESQ_RELEASE_COMMIT from your deploy.');
        }

        return $failed ? 1 : 0;
    }

    /** Null when this user can use everything in the store; a folder that does not exist yet is fine. */
    private static function storeProblem(string $store, bool $chosen): ?string
    {
        $problem = 'this user cannot read and write every file in '.$store.'. Run the command as the user your web server runs as.';
        if (is_link($store)) {
            return $store.' is a link, which is not used. Set RUNRESQ_BUFFER_PATH to a real folder.';
        }
        $user = Settings::processUser($store);
        // Root never makes the folder, and what root wrote in another user's the web server could not read.
        if (! file_exists($store) || @fileowner($store) !== $user) {
            if ($user === 0) {
                return match (true) {
                    ! $chosen => 'it is running as root. Run it as the user your web server runs as, or make a folder outside the web root for that user and set RUNRESQ_BUFFER_PATH to it.',
                    ! file_exists($store) => 'the folder does not exist, and root never makes it. Make it for the user your website runs as: mkdir -m 700 '.$store.' && chown <website user> '.$store,
                    default => 'PHP cannot switch to the user that owns '.$store.' (the posix extension is needed). Run the command as that user.',
                };
            }

            return file_exists($store) ? $problem : self::cannotWrite($store);
        }
        try {
            if (! is_readable($store) || ! is_writable($store)) {
                return $problem;
            }
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($store, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $entry) {
                if (! is_readable($entry->getPathname()) || ($entry->isDir() && ! is_writable($entry->getPathname()))) {
                    return $problem;
                }
            }
        } catch (Throwable) {
            return $problem;
        }

        return self::cannotWrite($store);
    }

    /** A file really written and read back, in the store or, while it does not exist, in the nearest folder above it: the permission bits alone do not tell. */
    private static function cannotWrite(string $store): ?string
    {
        $dir = $store;
        while (! file_exists($dir) && dirname($dir) !== $dir) {
            $dir = dirname($dir);
        }
        $probe = $dir.'/.runresq-probe-'.bin2hex(random_bytes(4));
        set_error_handler(static fn (): bool => true);
        try {
            $ok = is_dir($dir) && file_put_contents($probe, 'ok') === 2 && file_get_contents($probe) === 'ok';
            if (is_file($probe)) {
                unlink($probe);
            }
        } finally {
            restore_error_handler();
        }

        return $ok ? null : 'this user cannot write and read a file in '.$dir.'. Run the command as the user your web server runs as. If it already is, make a folder outside the web root for that user and set RUNRESQ_BUFFER_PATH to it.';
    }

    /** @return array<string, mixed> the smallest event the hub accepts, marked as a test (it never becomes a ticket) */
    private static function testEvent(Settings $settings): array
    {
        return [
            'is_test' => true,
            'exception_class' => 'RunResq\\Php\\VerifyTestEvent',
            'environment_name' => $settings->environment,
            'release_version' => $settings->release ?? 'unknown',
            'occurred_at' => Platform::now()->format('Y-m-d\TH:i:s.uP'),
            'sensor_event_id' => Platform::uuid7(),
            'message' => 'RunRESQ sensor verification test event',
        ];
    }

    private static function reason(Result $r, string $step): ?string
    {
        return match (true) {
            $r->status >= 200 && $r->status < 300 => null,
            $r->status === 0 => "RunRESQ could not be reached for the {$step} (check RUNRESQ_ENDPOINT and the network).",
            $r->status === 401, $r->status === 403 => "RunRESQ did not accept the API key for the {$step} (check RUNRESQ_API_KEY).",
            $r->status === 404 => 'RunRESQ has no such address: check that RUNRESQ_ENDPOINT is your own address.',
            $r->status === 422 => "RunRESQ refused the {$step}; update the sensor.",
            $r->status === 426 => 'RunRESQ no longer takes this sensor version; update the sensor.',
            $r->status === 429 => "RunRESQ is limiting the {$step}; try again shortly.",
            default => "RunRESQ answered the {$step} with an unexpected status ({$r->status}).",
        };
    }

    private static function line(string $mark, string $text): void
    {
        fwrite(STDOUT, $mark.' '.$text.PHP_EOL);
    }

    private static function fail(string $text): int
    {
        fwrite(STDERR, $text.PHP_EOL);

        return 1;
    }
}
