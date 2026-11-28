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
    private const int CHUNK_SIZE = 65536;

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
        if ($maxBytes !== null && $maxBytes < 0) {
            throw new InvalidArgumentException('Maximum bytes must be nonnegative.');
        }
        self::validate($stream);
        $remaining = $maxBytes;
        foreach ($chunks as $chunk) {
            // PHPDoc generics are not enforced on incoming iterables.
            // @phpstan-ignore function.alreadyNarrowedType
            if (!is_string($chunk)) {
                throw new InvalidArgumentException('Every chunk must be a string.');
            }
            $size = strlen($chunk);
            if ($maxBytes !== null && $remaining !== null && $size > $remaining) {
                throw new StreamWriteLimitException($maxBytes);
            }
            self::writeBytes($stream, $chunk);
            if ($remaining !== null) {
                $remaining -= $size;
            }
        }
    }

    private static function validate(StreamInterface $stream): void
    {
        if (!$stream->isWritable()) {
            throw new StreamWriteException('Stream is not writable.');
        }
    }

    private static function writeBytes(StreamInterface $stream, string $content): void
    {
        $length = strlen($content);
        for ($offset = 0; $offset < $length;) {
            $chunk = substr($content, $offset, self::CHUNK_SIZE);
            $size = strlen($chunk);
            for ($position = 0; $position < $size;) {
                try {
                    $written = $stream->write($position === 0 ? $chunk : substr($chunk, $position));
                } catch (RuntimeException $error) {
                    throw new StreamWriteException('Unable to write to stream.', previous: $error);
                }
                if ($written <= 0 || $written > $size - $position) {
                    throw new StreamWriteException('Stream did not accept a valid positive byte count.');
                }
                $position += $written;
            }
            $offset += $size;
        }
    }
}
