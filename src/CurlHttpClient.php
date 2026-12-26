<?php

declare(strict_types=1);

namespace RunResq\Php;

use CURLStringFile;
use RunResq\Php\Core\Contracts\HttpClient;
use RunResq\Php\Core\Platform;
use RunResq\Php\Core\Transport\Result;
use RuntimeException;

/** The transport's HTTP calls through PHP's own cURL. Redirects are not followed: the key goes to the address set and nowhere else. */
final class CurlHttpClient implements HttpClient
{
    /** @param  float|null  $deadline  the moment by which the call must be over, whatever the transport asks for */
    public function __construct(private readonly ?float $deadline = null) {}

    public function request(string $method, string $url, string $token, array $headers, ?array $body, int $connectTimeout, int $timeout): Result
    {
        $options = $method === 'GET' ? [] : [CURLOPT_POSTFIELDS => json_encode($body ?? [], JSON_THROW_ON_ERROR)];

        return $this->call($method, $url, $token, $headers + ['Content-Type' => 'application/json'], $options, $connectTimeout, $timeout);
    }

    public function upload(string $url, string $token, array $headers, array $fields, string $filename, string $bytes, int $connectTimeout, int $timeout): Result
    {
        return $this->call('POST', $url, $token, $headers, [CURLOPT_POSTFIELDS => $fields + ['files' => new CURLStringFile($bytes, $filename)]], $connectTimeout, $timeout);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<int, mixed>  $options
     */
    private function call(string $method, string $url, string $token, array $headers, array $options, int $connectTimeout, int $timeout): Result
    {
        $lines = ['Authorization: Bearer '.$token, 'Accept: application/json', 'Expect:'];
        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }
        $left = $this->deadline === null ? PHP_INT_MAX : (int) (($this->deadline - microtime(true)) * 1000);
        if ($left < 50) {
            throw new RuntimeException('no time left');
        }
        $retryAfter = null;
        $curl = curl_init($url);
        curl_setopt_array($curl, $options + [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOSIGNAL => true, // limits under a second work
            CURLOPT_CONNECTTIMEOUT_MS => min($connectTimeout * 1000, $left),
            CURLOPT_TIMEOUT_MS => min($timeout * 1000, $left),
            CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$retryAfter): int {
                if (preg_match('/^Retry-After:\s*(\d+)/i', $line, $m) === 1) {
                    $retryAfter = (int) $m[1];
                }

                return strlen($line);
            },
        ]);
        $answer = curl_exec($curl);
        if ($this->deadline !== null && (curl_errno($curl) === CURLE_COULDNT_RESOLVE_HOST || microtime(true) > $this->deadline + 0.5)) {
            Platform::$httpOverran = true;
        }
        if (! is_string($answer)) {
            throw new RuntimeException('no answer');
        }
        $json = json_decode($answer, true);

        return new Result((int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $retryAfter, is_array($json) ? $json : null);
    }
}
