<?php

declare(strict_types=1);

namespace RunResq\Php;

use RunResq\Php\Core\Contracts\CapturedRequest;

/**
 * A plain PHP request: the method and the script that ran, nothing the visitor wrote. Without a framework there is no route pattern, and an address such as `/profile/ahmad-bin-ali` would carry a
 * person's name; headers, query, body and cookies are not collected.
 */
final class PhpRequest implements CapturedRequest
{
    /** @param  string|null  $pattern  the route's pattern as a framework declares it (`/orders/{id}`), never an address */
    public function __construct(private readonly ?string $pattern = null) {}

    public function method(): string
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';

        return is_string($method) && preg_match('/^[A-Z]{3,10}$/D', $method) === 1 ? $method : 'GET';
    }

    public function path(): string
    {
        if ($this->pattern !== null && $this->pattern !== '') {
            return ltrim($this->pattern, '/');
        }
        $script = $_SERVER['SCRIPT_FILENAME'] ?? '';

        return is_string($script) && $script !== '' ? basename($script) : 'index.php';
    }

    public function routeUri(): string
    {
        return $this->path();
    }

    public function headers(): array
    {
        return [];
    }

    public function input(): array
    {
        return [];
    }

    public function startedAt(): mixed
    {
        return $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
    }
}
