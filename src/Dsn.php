<?php

namespace Magpie\WordPress;

use InvalidArgumentException;

/**
 * A Magpie DSN: https://<public key>@<ingest host>/<project number>
 */
final class Dsn
{
    /** @var string */
    public $scheme;

    /** @var string */
    public $host;

    /** @var int|null */
    public $port;

    /** @var string */
    public $publicKey;

    /** @var string */
    public $projectId;

    /** @var string */
    public $pathPrefix;

    private function __construct(string $scheme, string $host, ?int $port, string $publicKey, string $projectId, string $pathPrefix)
    {
        $this->scheme = $scheme;
        $this->host = $host;
        $this->port = $port;
        $this->publicKey = $publicKey;
        $this->projectId = $projectId;
        $this->pathPrefix = $pathPrefix;
    }

    public static function parse(string $dsn): self
    {
        $parts = parse_url(trim($dsn));

        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || empty($parts['user']) || ! in_array($parts['scheme'], ['http', 'https'], true)) {
            throw new InvalidArgumentException('The Magpie DSN is invalid. Expected https://<key>@<host>/<project>.');
        }

        // Events carry stack traces and request details, so they only travel unencrypted to a local ingest.
        if ($parts['scheme'] === 'http' && ! self::isLocal($parts['host'])) {
            throw new InvalidArgumentException('The Magpie DSN must use https unless the host is local.');
        }

        $segments = array_values(array_filter(explode('/', $parts['path'] ?? ''), static function ($s) {
            return $s !== '';
        }));
        $projectId = array_pop($segments);

        if ($projectId === null || ! ctype_digit($projectId)) {
            throw new InvalidArgumentException('The Magpie DSN is missing its numeric project number.');
        }

        return new self(
            $parts['scheme'],
            $parts['host'],
            isset($parts['port']) ? (int) $parts['port'] : null,
            $parts['user'],
            $projectId,
            $segments ? '/'.implode('/', $segments) : ''
        );
    }

    private static function isLocal(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        return $host === 'localhost' || $host === '::1' || $host === '127.0.0.1'
            || substr($host, -10) === '.localhost' || substr($host, -5) === '.test';
    }

    public function endpoint(string $path = 'events'): string
    {
        $port = $this->port ? ':'.$this->port : '';

        return "{$this->scheme}://{$this->host}{$port}{$this->pathPrefix}/api/{$this->projectId}/{$path}";
    }
}
