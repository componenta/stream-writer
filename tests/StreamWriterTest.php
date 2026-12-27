<?php

declare(strict_types=1);

use Componenta\Stdlib\StreamWriter;
use Componenta\Stdlib\Exception\StreamWriteException;
use Componenta\Stdlib\Exception\StreamWriteLimitException;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

it('rejects direct construction of the static writer', function (): void {
    expect(static fn () => new StreamWriter())->toThrow(Error::class, 'Call to private');
});

it('writes at the current position and leaves the caller-owned stream open', function (): void {
    $stream = Utils::streamFor('abcdef');
    try {
        $stream->seek(2);
        StreamWriter::write($stream, "\0\xff");
        expect($stream->tell())->toBe(4);
        $stream->rewind();
        expect($stream->getContents())->toBe("ab\0\xffef");
    } finally {
        $stream->close();
    }
});

it('retries short writes without losing or duplicating bytes', function (): void {
    $actual = '';
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isWritable')->willReturn(true);
    $stream->method('write')->willReturnCallback(static function (string $bytes) use (&$actual): int {
        $accepted = min(17, strlen($bytes));
        $actual .= substr($bytes, 0, $accepted);
        return $accepted;
    });
    $stream->expects($this->never())->method('close');
    $stream->expects($this->never())->method('detach');
    $stream->expects($this->never())->method('seek');
    $stream->expects($this->never())->method('rewind');

    $content = str_repeat("abc\0", 17000);
    StreamWriter::write($stream, $content);
    expect($actual)->toBe($content);
});

it('fails on zero, negative or impossible reported byte counts', function (int $count): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isWritable')->willReturn(true);
    $stream->expects($this->once())->method('write')->with('abc')->willReturn($count);
    expect(fn () => StreamWriter::write($stream, 'abc'))->toThrow(StreamWriteException::class);
})->with([0, -1, 4]);

it('rejects over-reported progress even when it equals the entire remaining payload', function (): void {
    $payload = str_repeat("\0\xffabc", 14000);
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isWritable')->willReturn(true);
    $stream->expects($this->once())->method('write')->willReturnCallback(
        static fn (string $request): int => max(strlen($request) + 1, strlen($payload)),
    );
    $stream->expects($this->never())->method('close');
    $stream->expects($this->never())->method('detach');
    expect(fn () => StreamWriter::write($stream, $payload))->toThrow(StreamWriteException::class);
});

it('preserves the native PSR-7 write failure as previous', function (): void {
    $cause = new RuntimeException('disk full');
    $stream = $this->createStub(StreamInterface::class);
    $stream->method('isWritable')->willReturn(true);
    $stream->method('write')->willThrowException($cause);

    try {
        StreamWriter::write($stream, 'abc');
        $this->fail('Expected write failure.');
    } catch (StreamWriteException $error) {
        expect($error->getPrevious())->toBe($cause);
    }
});

it('rejects a non-writable stream even for empty input', function (): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isWritable')->willReturn(false);
    $stream->expects($this->never())->method('write');
    expect(fn () => StreamWriter::write($stream, ''))->toThrow(StreamWriteException::class);
});

it('writes chunks in order without collecting the whole iterable', function (): void {
    $stream = Utils::streamFor();
    StreamWriter::writeChunks($stream, (static function () use ($stream): Generator {
        yield 'ab';
        expect($stream->tell())->toBe(2);
        yield '';
        yield 'cd';
    })(), 4);
    $stream->rewind();
    expect($stream->getContents())->toBe('abcd');
    $stream->close();
});

it('bounds each write when one producer chunk exceeds 64 KiB', function (): void {
    $payload = str_repeat("\0\xff", 32768) . 'x';
    $accepted = '';
    $stream = $this->createStub(StreamInterface::class);
    $stream->method('isWritable')->willReturn(true);
    $stream->method('write')->willReturnCallback(static function (string $bytes) use (&$accepted): int {
        expect(strlen($bytes))->toBeLessThanOrEqual(65536);
        $accepted .= $bytes;
        return strlen($bytes);
    });

    StreamWriter::writeChunks($stream, [$payload], strlen($payload));

    expect($accepted)->toBe($payload);
});

it('reports the original limit and rejects the whole overflowing chunk', function (): void {
    $stream = Utils::streamFor();
    try {
        StreamWriter::writeChunks($stream, ['AB', "\0C"], 3);
        $this->fail('Expected the second chunk to exceed the limit.');
    } catch (StreamWriteLimitException $error) {
        expect($error->maxBytes)->toBe(3)
            ->and($error->getMessage())->toBe('Write exceeds the limit of 3 bytes.')
            ->and((string) $stream)->toBe('AB');
    } finally {
        $stream->close();
    }
});

it('rejects non-string chunks rather than coercing them', function (): void {
    $stream = Utils::streamFor();
    expect(fn () => StreamWriter::writeChunks($stream, [123]))->toThrow(InvalidArgumentException::class);
    expect($stream->tell())->toBe(0);
    $stream->close();
});

it('rejects negative limits without iterating the source', function (): void {
    $stream = Utils::streamFor();
    expect(fn () => StreamWriter::writeChunks($stream, (static function (): Generator {
        throw new LogicException('Must not iterate');
        yield '';
    })(), -1))->toThrow(InvalidArgumentException::class);
    $stream->close();
});

it('allows empty chunks at a zero-byte limit and exposes expected failures through the package contract', function (): void {
    $stream = Utils::streamFor();
    try {
        StreamWriter::writeChunks($stream, ['', ''], 0);
        try {
            StreamWriter::writeChunks($stream, ['a'], 0);
            $this->fail('Expected the zero-byte limit to reject a nonempty chunk.');
        } catch (\Componenta\Stdlib\Exception\StreamWriteExceptionInterface $error) {
            expect($error)->toBeInstanceOf(StreamWriteLimitException::class);
        }
        expect($stream->tell())->toBe(0);
    } finally {
        $stream->close();
    }
});


it('propagates a producer failure without closing the stream or undoing prior bytes', function (): void {
    $stream = Utils::streamFor();
    $failure = new LogicException('Producer failed.');
    try {
        try {
            StreamWriter::writeChunks($stream, (static function () use ($failure): Generator {
                yield 'prefix';
                throw $failure;
            })());
            $this->fail('Expected producer failure.');
        } catch (LogicException $error) {
            expect($error)->toBe($failure);
        }
        expect($stream->isWritable())->toBeTrue();
        $stream->rewind();
        expect($stream->getContents())->toBe('prefix');
    } finally {
        $stream->close();
    }
});


it('preserves accepted bytes and does not retry after a short write followed by a stall', function (): void {
    $accepted = '';
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isWritable')->willReturn(true);
    $stream->expects($this->exactly(2))->method('write')->willReturnCallback(
        static function (string $bytes) use (&$accepted): int {
            if ($accepted === '') {
                expect($bytes)->toBe('abcdef');
                $accepted = substr($bytes, 0, 3);
                return 3;
            }
            expect($bytes)->toBe('def');
            return 0;
        },
    );
    $stream->expects($this->never())->method('close');
    $stream->expects($this->never())->method('detach');

    expect(fn () => StreamWriter::write($stream, 'abcdef'))->toThrow(StreamWriteException::class);
    expect($accepted)->toBe('abc');
});

it('preserves accepted bytes and exception semantics after a partial write', function (bool $expectedFailure): void {
    $accepted = '';
    $cause = $expectedFailure ? new RuntimeException('Transport failure.') : new TypeError('Implementation defect.');
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isWritable')->willReturn(true);
    $stream->expects($this->exactly(2))->method('write')->willReturnCallback(
        static function (string $bytes) use (&$accepted, $cause): int {
            if ($accepted !== '') {
                throw $cause;
            }
            $accepted = substr($bytes, 0, 3);
            return 3;
        },
    );
    $stream->expects($this->never())->method('close');
    $stream->expects($this->never())->method('detach');
    try {
        StreamWriter::write($stream, 'abcdef');
        $this->fail('Expected the subsequent transport failure.');
    } catch (StreamWriteException|TypeError $error) {
        if ($expectedFailure) {
            expect($error)->toBeInstanceOf(StreamWriteException::class)
                ->and($error->getPrevious())->toBe($cause);
        } else {
            expect($error)->toBe($cause);
        }
    }
    expect($accepted)->toBe('abc');
})->with([true, false]);

it('rejects invalid counts after partial progress without another write', function (int $invalidCount): void {
    $accepted = '';
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isWritable')->willReturn(true);
    $stream->expects($this->exactly(2))->method('write')->willReturnCallback(
        static function (string $bytes) use (&$accepted, $invalidCount): int {
            if ($accepted !== '') {
                return $invalidCount;
            }
            $accepted = substr($bytes, 0, 3);
            return 3;
        },
    );
    $stream->expects($this->never())->method('close');
    expect(fn () => StreamWriter::write($stream, 'abcdef'))->toThrow(StreamWriteException::class);
    expect($accepted)->toBe('abc');
})->with([-1, 4]);

it('does not advance a producer after an accepted chunk fails during writing', function (?int $limit): void {
    $accepted = '';
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isWritable')->willReturn(true);
    $stream->expects($this->exactly(2))->method('write')->willReturnCallback(
        static function (string $bytes) use (&$accepted): int {
            if ($accepted !== '') {
                return 0;
            }
            $accepted = substr($bytes, 0, 3);
            return 3;
        },
    );
    $stream->expects($this->never())->method('close');
    $stream->expects($this->never())->method('detach');
    $producer = static function (): Generator {
        yield '';
        yield 'abcdef';
        throw new LogicException('Failed writes must not advance the producer.');
    };

    expect(fn () => StreamWriter::writeChunks($stream, $producer(), $limit))
        ->toThrow(StreamWriteException::class);
    expect($accepted)->toBe('abc');
})->with([[null], [6], [PHP_INT_MAX]]);

it('does not consume an iterable when the destination is not writable', function (): void {
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isWritable')->willReturn(false);
    $stream->expects($this->never())->method('write');
    expect(fn () => StreamWriter::writeChunks($stream, (static function (): Generator {
        throw new LogicException('Must not consume input.');
        yield '';
    })()))->toThrow(StreamWriteException::class);
});

it('does not convert programming errors into expected stream failures', function (): void {
    $cause = new TypeError('Broken stream implementation.');
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isWritable')->willReturn(true);
    $stream->expects($this->once())->method('write')->willThrowException($cause);
    $stream->expects($this->never())->method('close');
    try {
        StreamWriter::write($stream, 'data');
        $this->fail('Expected the original implementation error.');
    } catch (TypeError $error) {
        expect($error)->toBe($cause);
    }
});

it('does not discard caller bytes beyond a successfully written range', function (): void {
    $stream = Utils::streamFor('abcdef');
    try {
        $stream->seek(1);
        StreamWriter::writeChunks($stream, ['X', 'Y']);
        expect($stream->tell())->toBe(3);
        $stream->rewind();
        expect($stream->getContents())->toBe('aXYdef');
    } finally {
        $stream->close();
    }
});


it('preserves binary data as the amount accepted per write falls and recovers', function (): void {
    $actual = '';
    $calls = 0;
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isWritable')->willReturn(true);
    $stream->method('write')->willReturnCallback(
        static function (string $bytes) use (&$actual, &$calls): int {
            ++$calls;
            $limit = match (true) {
                $calls < 200 => 1,
                $calls < 500 => 17,
                $calls < 600 => 1024,
                default => strlen($bytes),
            };
            $accepted = min(strlen($bytes), $limit);
            $actual .= substr($bytes, 0, $accepted);
            return $accepted;
        },
    );
    $stream->expects($this->never())->method('close');
    $stream->expects($this->never())->method('detach');
    $payload = str_repeat("\0\xffabc", 50000);

    StreamWriter::write($stream, $payload);

    expect($actual)->toBe($payload);
});

it('bounds write requests and recovers request size after positive short progress', function (): void {
    // A transport may initially accept only a small prefix, then recover.
    // Check the observable offered bytes, not internal loop variables.
    $payload = str_repeat("\0\xffabc", 40000);
    $accepted = '';
    $sizes = [];
    $stream = $this->createMock(StreamInterface::class);
    $stream->method('isWritable')->willReturn(true);
    $stream->expects($this->never())->method('close');
    $stream->expects($this->never())->method('detach');
    $stream->expects($this->never())->method('seek');
    $stream->method('write')->willReturnCallback(
        static function (string $request) use ($payload, &$accepted, &$sizes): int {
            $length = strlen($request);
            expect($length)->toBeGreaterThan(0)->toBeLessThanOrEqual(65536);
            expect($request)->toBe(substr($payload, strlen($accepted), $length));
            $sizes[] = $length;
            $count = count($sizes) === 1 ? min(31, $length) : $length;
            $accepted .= substr($request, 0, $count);
            return $count;
        },
    );
    StreamWriter::write($stream, $payload);
    expect($accepted)->toBe($payload);
    expect(count($sizes))->toBeGreaterThan(2);
    expect($sizes[1])->toBeLessThanOrEqual(31);
    expect(max(array_slice($sizes, 2)))->toBe(65536);
});

it('keeps the correct destination when a transport performs nested writes during partial progress', function (): void {
    $inner = Utils::streamFor();
    $outer = $this->createMock(StreamInterface::class);
    $outer->method('isWritable')->willReturn(true);
    $outer->expects($this->never())->method('close');
    $outer->expects($this->never())->method('detach');
    $received = '';
    $calls = 0;
    $outer->method('write')->willReturnCallback(static function (string $request) use ($inner, &$received, &$calls): int {
        if (++$calls === 2) {
            StreamWriter::writeChunks($inner, ['nested', "\0", 'write']);
        }
        $count = min(3, strlen($request));
        $received .= substr($request, 0, $count);
        return $count;
    });
    try {
        $chunks = ["abc\0def", "\xffxyz"];
        StreamWriter::writeChunks($outer, $chunks, strlen(implode('', $chunks)));
        expect($received)->toBe(implode('', $chunks));
        expect($calls)->toBeGreaterThan(2);
        $inner->rewind();
        expect($inner->getContents())->toBe("nested\0write");
        expect($inner->isWritable())->toBeTrue();
    } finally {
        $inner->close();
    }
});

it('preserves identical bytes, limits, and ownership through both writer transports', function (): void {
    // Use real native and PSR streams. The same producer contract applies
    // to both transports; a rejected chunk must leave its prefix intact.
    $native = fopen('php://temp', 'w+b');
    $psr = Utils::streamFor('prefix-tail');
    try {
        fwrite($native, 'prefix-tail');
        fseek($native, 7);
        $psr->seek(7);
        $chunks = static function (): Generator {
            yield "a\0";
            yield '';
            yield "\xffb";
            yield 'rejected';
        };
        expect(fn () => \Componenta\Stdlib\ResourceStreamWriter::writeChunks($native, $chunks(), 4))
            ->toThrow(\Componenta\Stdlib\Exception\ResourceStreamWriteLimitException::class)
            ->and(fn () => StreamWriter::writeChunks($psr, $chunks(), 4))
            ->toThrow(StreamWriteLimitException::class);
        expect(ftell($native))->toBe(11)
            ->and($psr->tell())->toBe(11)
            ->and(is_resource($native))->toBeTrue()
            ->and($psr->isWritable())->toBeTrue();
        rewind($native);
        $psr->rewind();
        expect(stream_get_contents($native))->toBe("prefix-a\0\xffb")
            ->and($psr->getContents())->toBe("prefix-a\0\xffb");
    } finally {
        fclose($native);
        $psr->close();
    }
});
