<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Stdlib\Exception\StreamWriteException;
use Componenta\Stdlib\Exception\StreamWriteExceptionInterface;
use Componenta\Stdlib\Exception\StreamWriteLimitException;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/** Complete writes to caller-owned PSR-7 streams. */
final class StreamWriter
{
    private function __construct() {}

    /** @throws StreamWriteException */
    public static function write(StreamInterface $stream, string $content): void
    {
        self::validate($stream);
        self::writeBytes($stream, $content);
    }

    /**
     * @param iterable<string> $chunks
     * @throws InvalidArgumentException
     * @throws StreamWriteExceptionInterface
     */
    public static function writeChunks(StreamInterface $stream, iterable $chunks, ?int $maxBytes = null): void
    {
        StreamWriteOperations::requireLimit($maxBytes);
        self::validate($stream);
        StreamWriteOperations::writeChunks(
            $chunks,
            $maxBytes,
            static function (string $chunk) use ($stream): void {
                self::writeBytes($stream, $chunk);
            },
            static fn (int $limit): StreamWriteLimitException => new StreamWriteLimitException($limit),
        );
    }

    private static function validate(StreamInterface $stream): void
    {
        if (!$stream->isWritable()) {
            throw new StreamWriteException('Stream is not writable.');
        }
    }

    private static function writeBytes(StreamInterface $stream, string $content): void
    {
        StreamWriteOperations::write(
            $content,
            static function (string $chunk) use ($stream): int {
                try {
                    return $stream->write($chunk);
                } catch (RuntimeException $error) {
                    throw new StreamWriteException('Unable to write to stream.', previous: $error);
                }
            },
            static fn (): StreamWriteException => new StreamWriteException(
                'Stream did not accept a valid positive byte count.',
            ),
        );
    }
}
