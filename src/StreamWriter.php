<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Stdlib\Exception\StreamWriteException;
use Componenta\Stdlib\Exception\StreamWriteExceptionInterface;
use Componenta\Stdlib\Exception\StreamWriteLimitException;
use Closure;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/** Complete writes to caller-owned PSR-7 streams. */
final class StreamWriter
{
    /** @use StreamWriteOperations<StreamInterface> */
    use StreamWriteOperations {
        writeBytes as private writeChunk;
    }

    private function __construct() {}

    /** @throws StreamWriteException */
    public static function write(StreamInterface $stream, string $content): void
    {
        self::validate($stream);
        self::writeBytes($stream, $content, strlen($content), false);
    }

    /**
     * @param iterable<string> $chunks
     * @throws InvalidArgumentException
     * @throws StreamWriteExceptionInterface
     */
    public static function writeChunks(StreamInterface $stream, iterable $chunks, ?int $maxBytes = null): void
    {
        self::requireLimit($maxBytes);
        self::validate($stream);
        self::writeChunkSequence($stream, $chunks, $maxBytes, false);
    }

    private static function validate(StreamInterface $stream): void
    {
        if (!$stream->isWritable()) {
            throw new StreamWriteException('Stream is not writable.');
        }
    }

    /** @param StreamInterface $stream */
    private static function writePart(mixed $stream, string $content): int
    {
        return $stream->write($content);
    }

    /** @param StreamInterface $stream
     *  @return Closure(string): int
     */
    private static function partialWriter(mixed $stream): Closure
    {
        return $stream->write(...);
    }

    private static function writeFailure(\Throwable $error): \Throwable
    {
        return $error instanceof RuntimeException
            ? new StreamWriteException('Unable to write to stream.', previous: $error)
            : $error;
    }

    private static function invalidProgress(): StreamWriteException
    {
        return new StreamWriteException('Stream did not accept a valid positive byte count.');
    }

    private static function limitFailure(int $limit): StreamWriteLimitException
    {
        return new StreamWriteLimitException($limit);
    }
}
