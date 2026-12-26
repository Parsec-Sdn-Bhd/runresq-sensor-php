<?php

declare(strict_types=1);

namespace RunResq\Php;

use RunResq\Php\Core\Buffer\ClosingReport;
use RunResq\Php\Core\Buffer\CountsReport;
use RunResq\Php\Core\Buffer\Flusher;
use RunResq\Php\Core\Buffer\RingBuffer;
use RunResq\Php\Core\Counters\FileCounter;
use RunResq\Php\Core\Facts\FactsAggregator;
use RunResq\Php\Core\Facts\FactsDrain;
use RunResq\Php\Core\Facts\FactsRecorder;
use RunResq\Php\Core\Facts\FactsSupport;
use RunResq\Php\Core\Facts\InstalledPackages;
use RunResq\Php\Core\Metrics\Collectors\DiskCollector;
use RunResq\Php\Core\Metrics\Collectors\LoadCollector;
use RunResq\Php\Core\Metrics\Collectors\MemoryCollector;
use RunResq\Php\Core\Metrics\MetricBatch;
use RunResq\Php\Core\Metrics\MetricBatchSchema;
use RunResq\Php\Core\Metrics\MetricBuffer;
use RunResq\Php\Core\Metrics\MetricDrain;
use RunResq\Php\Core\Metrics\RequestAggregator;
use RunResq\Php\Core\Metrics\RequestRecorder;
use RunResq\Php\Core\Metrics\RequestsSupport;
use RunResq\Php\Core\Metrics\Scope;
use RunResq\Php\Core\Platform;
use RunResq\Php\Core\Release\CommitReader;
use RunResq\Php\Core\Scrub\PiiRulesStore;
use RunResq\Php\Core\Sensor as Package;
use RunResq\Php\Core\Sinks\HttpSink;
use RunResq\Php\Core\Transport\ContractMajors;
use RunResq\Php\Core\Transport\HttpTransport;
use RunResq\Php\Core\Transport\Result;
use Throwable;

/**
 * Sends what is on disk. From cron (`runresq-sensor send`) everything goes, with one server reading a run. After an error in a request, the event goes at once where PHP can let the visitor go first
 * (PHP-FPM, LiteSpeed). Elsewhere it is left for cron; with no cron it is sent before the request ends, under a hard short limit.
 */
final class Sender
{
    /** Where the visitor waits: everything sent in one request shares this. */
    public const WAITING_LIMIT_SECONDS = 1.0;

    /** In the store: the hub's name could not be looked up in time, so no visitor waits for it for a while. */
    private const NO_WAITING = 'no-waiting-send';

    /** After this long a visitor's request tries the name once more. */
    private const NO_WAITING_SECONDS = 300;

    public const NO_RULES = 'The privacy rules could not be fetched, so nothing is sent.';

    public const OLD_VERSION = 'RunRESQ no longer takes this sensor version; update the sensor.';

    /** Cron runs every minute: a mark this old means it is not running. */
    public const CRON_FRESH_SECONDS = 300;

    private static bool $scheduled = false;

    public function __construct(private readonly Settings $settings, private readonly string $store) {}

    public function transport(): HttpTransport
    {
        return new HttpTransport($this->settings->endpoint, $this->settings->apiKey, $this->settings->contractMajor, new ContractMajors($this->store.'/contract-major.json', $this->settings->contractMajor));
    }

    public function cronSeenWithin(int $seconds): bool
    {
        clearstatcache(true, $this->store.'/sent');
        $at = @filemtime($this->store.'/sent');

        return $at !== false && time() - $at <= $seconds;
    }

    /** True while no visitor's request sends, because the hub's name could not be looked up lately. */
    public static function waitingForName(string $store): bool
    {
        clearstatcache(true, $store.'/'.self::NO_WAITING);
        $at = @filemtime($store.'/'.self::NO_WAITING);

        return $at !== false && time() - $at < self::NO_WAITING_SECONDS;
    }

    /**
     * One cron run: the waiting events (and the client's privacy rules with them), then one reading of this server.
     *
     * @return string|null what was not sent and why; null when nothing is left unsent
     */
    public function cron(): ?string
    {
        @touch($this->store.'/sent');
        $counter = new FileCounter($this->store.'/counters.json');
        // What the hub refuses for good is dropped and counted: a count that rose during this run is something lost.
        $refusals = fn (): array => [$counter->value(Flusher::REJECTED), $counter->value(MetricDrain::REJECTED) + $counter->value(MetricDrain::CONTRACT), $counter->value(FactsDrain::REJECTED)];
        [$errorsBefore, $readingsBefore, $factsBefore] = $refusals();
        $noRules = $this->send(Flusher::COMMAND_BUDGET_SECONDS);

        $events = new RingBuffer($this->store.'/buffer');
        $metrics = new MetricBuffer($this->store.'/metrics');
        $unreadable = $this->read($metrics, $events);
        (new RequestAggregator(new RequestRecorder($this->store.'/requests', $counter), $metrics, $events, $counter,
            $requests = new RequestsSupport($this->store.'/requests-support.json'), $this->settings->instance, null, identity: $this->identity()))->drain();
        (new MetricDrain($metrics, $this->transport(), $events, $counter,
            requests: $requests, identity: new RequestsSupport($this->store.'/identity-support.json'), runtime: new RequestsSupport($this->store.'/runtime-support.json')))->drain();
        $factsUnsent = $this->facts($events, $counter);
        $unsent = $metrics->peek(1) !== [];
        // A batch that left is the proof that the name resolves again.
        if (! $unsent && is_file($this->store.'/'.self::NO_WAITING)) {
            @unlink($this->store.'/'.self::NO_WAITING);
        }
        $state = $events->state();
        [$errors, $readings, $facts] = $refusals();

        return match (true) {
            $state['halted_version'] === Package::VERSION => ($noRules === null ? '' : self::NO_RULES.' ').self::OLD_VERSION,
            $noRules !== null => $noRules,
            $errors > $errorsBefore => 'RunRESQ refused waiting errors, and they were dropped.',
            $state['attempt'] > 0 && $events->peek(1) !== [] => 'Waiting errors could not be sent; they are kept and tried again.',
            $readings > $readingsBefore => 'RunRESQ refused the server reading, and it was dropped.',
            $facts > $factsBefore => 'RunRESQ refused the app facts, and they were dropped.',
            $unsent => 'The server reading could not be sent; it is kept and tried again.',
            $factsUnsent => 'The app facts could not be sent; they are kept and tried again.',
            default => $unreadable,
        };
    }

    /** Asks for one send after the app has finished: after every shutdown function registered so far, so none of them loses its output. */
    public function sendAtShutdown(): void
    {
        if (self::$scheduled) {
            return;
        }
        self::$scheduled = true;
        register_shutdown_function(fn () => register_shutdown_function($this->afterRequest(...)));
    }

    private function afterRequest(): void
    {
        self::$scheduled = false;
        set_error_handler(static fn (): bool => true);
        try {
            $this->settings->asStoreOwner(function (): void {
                if (HttpSink::detachesClient()) {
                    function_exists('fastcgi_finish_request') ? fastcgi_finish_request() : litespeed_finish_request();
                    // The visitor has the page; their next one must not wait for the session while the hub is slow. Only now: closing it earlier would be the app's to notice.
                    if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
                        session_write_close();
                    }
                    $this->logOnce($this->send(Flusher::AFTER_RESPONSE_BUDGET_SECONDS));
                } elseif (! $this->cronSeenWithin(self::CRON_FRESH_SECONDS) && ! self::waitingForName($this->store)) {
                    Platform::$httpDeadline = microtime(true) + self::WAITING_LIMIT_SECONDS;
                    Platform::$httpOverran = false;
                    $this->logOnce($this->send(1)); // one batch
                    if (Platform::$httpOverran) {
                        @touch($this->store.'/'.self::NO_WAITING);
                    } else {
                        @unlink($this->store.'/'.self::NO_WAITING);
                    }
                }
            });
            // Stopped by a 426 that another run met: said here too, once.
            if ((new RingBuffer($this->store.'/buffer'))->state()['halted_version'] === Package::VERSION) {
                $this->logOnce('RunRESQ requires a newer contract (426); sending is stopped until the sensor package is upgraded.', 'upgrade_required');
            }
        } catch (Throwable) {
            // Never into the app.
        } finally {
            Platform::$httpDeadline = null;
            restore_error_handler();
        }
    }

    /**
     * The waiting events, with the client's privacy rules fetched FIRST. Until rules have been stored once, no event is sent: they wait, and the next try is later.
     * While the hub asks to wait, or has stopped taking this version, no call is made at all.
     *
     * @return string|null why the rules are not there; null when they are, or when no call was due and they were fetched before
     */
    private function send(int $budgetSeconds): ?string
    {
        $buffer = new RingBuffer($this->store.'/buffer');
        $state = $buffer->state();
        $stored = $this->store.'/pii-rules.json';
        if ($state['halted_version'] === Package::VERSION || microtime(true) < $state['next_attempt_at']) {
            return is_file($stored) ? null : self::NO_RULES;
        }
        $transport = $this->transport();
        $rules = new PiiRulesStore($stored, fn (): float => microtime(true));
        $asked = new RulesAnswer($transport);
        $rules->refreshIfStale($asked);
        clearstatcache(true, $stored);
        $held = is_file($stored) ? null : ($asked->answer ?? new Result(0));
        $counter = new FileCounter($this->store.'/counters.json');
        $alarmed = $state['alarms'];
        Platform::$unlogged = false;
        // The flusher cleans what waits with the stored rules on its way out; the rules were asked for just now, so it does not ask again.
        (new Flusher($buffer, $held !== null ? new HeldTransport($held) : $transport, $counter, $this->store.'/flush.lock',
            closing: $held !== null ? null : new ClosingReport($buffer, $transport, $counter),
            counts: $held !== null || Platform::$httpDeadline !== null ? null : new CountsReport($this->store.'/counts-report.json', $transport, $counter),
            piiRules: $held !== null ? null : $rules, fetchesRules: false))->flushIfDue($budgetSeconds);
        // An alarm that reached no log (the command line without one) is given again later, by whoever can write it.
        if (Platform::$unlogged) {
            $buffer->mutate(function (array &$meta) use ($alarmed): void {
                $meta['alarms'] = array_values(array_intersect($meta['alarms'], $alarmed));
            });
        }

        return $held === null ? null : self::NO_RULES.self::why($held);
    }

    public static function why(Result $answer): string
    {
        return match (true) {
            $answer->status === 0 => ' RunRESQ did not answer.',
            in_array($answer->status, [401, 403], true) => ' RunRESQ did not accept the API key; check RUNRESQ_API_KEY.',
            $answer->status === 404 => ' RunRESQ has no such address; check RUNRESQ_ENDPOINT.',
            $answer->status === 426 => ' '.self::OLD_VERSION,
            $answer->status === 200 => ' The answer holds no rules; check RUNRESQ_ENDPOINT.',
            default => ' RunRESQ answered with status '.$answer->status.'.',
        };
    }

    /** From a request the reason goes to the server's log once, until something is delivered again, not on every request. */
    private function logOnce(?string $problem, string $kind = 'no_rules'): void
    {
        if ($problem === null || ! Platform::canLog()) {
            return;
        }
        $first = false;
        (new RingBuffer($this->store.'/buffer'))->mutate(function (array &$meta) use (&$first, $kind): void {
            if (! in_array($kind, $meta['alarms'], true)) {
                $meta['alarms'][] = $kind;
                $first = true;
            }
        });
        if ($first) {
            Platform::critical('RunRESQ sensor: '.$problem);
        }
    }

    /** @return array<string, mixed> what every metrics batch says about the app that sends it: the running commit among it */
    private function identity(): array
    {
        return array_filter([
            'release' => MetricBatch::release($this->settings->release, CommitReader::resolve($this->settings->releaseCommit, $this->settings->root)['commit']),
            'environment' => $this->settings->environment,
            'runtime' => ['php' => PHP_VERSION],
            'hostname' => function_exists('gethostname') ? (gethostname() ?: null) : null,
        ], fn (mixed $v): bool => $v !== null);
    }

    /** PHP's version, the framework and the installed packages, once a day. True when a document is still waiting to be taken. */
    private function facts(RingBuffer $events, FileCounter $counter): bool
    {
        $release = $this->settings->release;
        $versions = fn (): array => ['php' => PHP_VERSION] + (Framework::detect() ?? [])
            + (is_string($release) && preg_match('/^[A-Za-z0-9._+~-]{1,64}$/D', $release) === 1 ? ['app' => $release] : []);
        $pending = $this->store.'/facts-pending.json';
        $transport = $this->transport();
        (new FactsDrain(
            new FactsAggregator(new FactsRecorder($this->store.'/facts', $counter), $versions, $this->settings->instance,
                packages: InstalledPackages::list(...), environment: $this->settings->environment, packagesTotal: InstalledPackages::totalNow(...)),
            $transport, new FactsSupport($this->store.'/facts-support.json'), $events, $counter, $pending,
            environment: new RequestsSupport($this->store.'/facts-environment-support.json')))->drain();

        return is_file($pending);
    }

    /** @return string|null why no reading could be queued */
    private function read(MetricBuffer $metrics, RingBuffer $events): ?string
    {
        $at = MetricBatch::rfc(microtime(true));
        $samples = [];
        foreach ([new LoadCollector, new MemoryCollector, new DiskCollector($this->settings->root)] as $collector) {
            try {
                foreach ($collector->collect() as [$metric, $subject, $value]) {
                    $samples[] = ['metric' => $metric] + ($subject === null ? [] : ['subject' => $subject]) + ['scope' => Scope::host(), 'value' => $value, 'sampled_at' => $at];
                }
            } catch (Throwable) {
                // One reading that fails costs only itself.
            }
        }
        if ($samples === []) {
            return null; // nothing this host lets be read
        }
        $batch = MetricBatch::build($samples, $this->settings->instance, null, $at, null, $this->identity());
        // The mark of a cron run, from which the hub learns that cron is there. A run by hand, in a terminal, is not one. A deploy or CI step without a terminal marks its batch too: accepted, as the hub asks
        // for five arrivals at regular times before it believes in cron, and one such run changes nothing.
        if (! (defined('STDIN') && function_exists('stream_isatty') && stream_isatty(STDIN))) {
            $batch['scheduled'] = true;
        }
        if (MetricBatchSchema::errors($batch) !== []) {
            return 'The server reading is not in a form RunRESQ takes, so it is not sent.';
        }
        $metrics->offer($batch, $events);

        return null;
    }
}
