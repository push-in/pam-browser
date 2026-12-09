<?php

declare(strict_types=1);

namespace Pam\Stream;

interface DuplexStream
{
    public function read(?int $length = null, ?float $timeout = null): string;

    public function write(string $data, ?float $timeout = null): int;

    public function close(): void;
}

interface ReadableStream
{
    public function read(?int $length = null, ?float $timeout = null): string;

    public function eof(): bool;

    public function close(): void;
}

interface WritableStream
{
    public function write(string $data, ?float $timeout = null): int;

    public function close(): void;
}

class Readable implements ReadableStream
{
    /** @param resource $resource */
    public function __construct($resource, int $highWaterMark = 65_536);

    public function read(?int $length = null, ?float $timeout = null): string;

    public function eof(): bool;

    public function close(): void;
}

class Writable implements WritableStream
{
    /** @param resource $resource */
    public function __construct($resource, int $highWaterMark = 65_536);

    public function write(string $data, ?float $timeout = null): int;

    public function close(): void;
}

final class Streams
{
    /** @param resource $resource */
    public static function readable($resource, int $highWaterMark = 65_536): Readable;

    /** @param resource $resource */
    public static function writable($resource, int $highWaterMark = 65_536): Writable;

    public static function connect(
        string $address,
        float $timeout = 10.0,
        bool $tls = false,
        int $highWaterMark = 65_536,
    ): DuplexStream;
}
