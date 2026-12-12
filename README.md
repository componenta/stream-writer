# Componenta Stream Writer

[Русский](README.ru.md)

Complete binary-safe writes to PSR-7 streams owned by the caller. Requires PHP 8.4+ within PHP 8.x, `psr/http-message` 2.x and `componenta/resource-stream-writer` ^1.1. No stream implementation is required by the library.

## Installation

```sh
composer require componenta/stream-writer:^1.1
```

## Quick start

```php
use Componenta\Stdlib\StreamWriter;

// $response is a PSR-7 response with a writable body.
StreamWriter::write($response->getBody(), "hello\n");
```

## API

### write()

`write(StreamInterface $stream, string $content): void`

Writes the complete binary string at the current position, respecting the stream's own append behavior.

| Argument | Description |
| --- | --- |
| $stream | Caller-owned writable PSR-7 stream. |
| $content | Binary bytes; an empty string is allowed. |

Returns nothing on complete success. Throws `StreamWriteException` for a nonwritable stream, a PSR-7 write failure or an invalid/no-progress byte count.

### writeChunks()

`writeChunks(StreamInterface $stream, iterable $chunks, ?int $maxBytes = null): void`

Writes the iterable once, in order, without collecting its contents.

| Argument | Description |
| --- | --- |
| $stream | Caller-owned writable PSR-7 stream. |
| $chunks | Iterable of strings, including empty strings. |
| $maxBytes | Nonnegative cumulative byte limit; null (default) means unlimited. |

Returns nothing on complete success. Throws `InvalidArgumentException` for a negative limit or non-string chunk, `StreamWriteLimitException` before writing an overflowing chunk, and `StreamWriteException` for a write failure. Iterator exceptions propagate unchanged.

## Ownership and errors

Both methods leave the stream open and do not seek, rewind, detach, flush, truncate or change blocking mode. Do not concurrently mutate or close a stream during the operation. Partial positive writes are retried; a zero result is an error, not a readiness signal. A blocking stream may block indefinitely. Failures may leave an already-written prefix; no rollback, durability or time/memory bound is promised.

Exceptions are in `Componenta\Stdlib\Exception`. The limit exception exposes `maxBytes`; a PSR-7 write exception is preserved as the previous cause. Unexpected programming errors and exceptions from other stream methods are not indiscriminately converted.

Use [ResourceStreamWriter](https://github.com/componenta/resource-stream-writer) for native PHP resources.

Both expected write and limit exceptions implement `StreamWriteExceptionInterface` for consumers that handle them together. Invalid arguments and iterator errors remain separate.
