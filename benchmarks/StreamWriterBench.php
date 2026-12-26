<?php

declare(strict_types=1);

use Componenta\Stdlib\StreamWriter;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use PhpBench\Attributes as Bench;
use Psr\Http\Message\StreamInterface;

#[Bench\Revs(100)]
#[Bench\Iterations(5)]
#[Bench\BeforeMethods('verifyWrites')]
final class StreamWriterBench
{
    private const int SHORT_WRITE_BYTES = 17;

    public function verifyWrites(array $params): void
    {
        $content = str_repeat('x', $params['size']);
        foreach ([
            'write' => static fn (StreamInterface $stream) => StreamWriter::write($stream, $content),
            'chunks' => static fn (StreamInterface $stream) => StreamWriter::writeChunks($stream, self::chunks(strlen($content)), strlen($content)),
            'direct' => static fn (StreamInterface $stream) => $stream->write($content),
            'short writes' => static function (StreamInterface $stream) use ($content): void {
                StreamWriter::write(FnStream::decorate($stream, [
                    'write' => static fn (string $bytes): int => $stream->write(substr($bytes, 0, self::SHORT_WRITE_BYTES)),
                    'close' => static function (): void {}, // The outer check still owns the stream.
                ]), $content);
            },
        ] as $subject => $write) {
            $stream = Utils::streamFor();
            try {
                $write($stream);
                if ($stream->tell() !== strlen($content)) {
                    throw new RuntimeException("Unexpected cursor after $subject.");
                }
                $stream->rewind();
                if ($stream->getContents() !== $content) {
                    throw new RuntimeException("Unexpected bytes after $subject.");
                }
            } finally {
                $stream->close();
            }
        }
    }

    #[Bench\ParamProviders('sizes')]
    public function benchWrite(array $params): void
    {
        $stream = Utils::streamFor();
        try {
            StreamWriter::write($stream, str_repeat('x', $params['size']));
        } finally {
            $stream->close();
        }
    }

    #[Bench\ParamProviders('sizes')]
    public function benchChunks(array $params): void
    {
        $stream = Utils::streamFor();
        try {
            StreamWriter::writeChunks($stream, self::chunks($params['size']), $params['size']);
        } finally {
            $stream->close();
        }
    }

    #[Bench\ParamProviders('sizes')]
    public function benchDirectPsr7Write(array $params): void
    {
        $stream = Utils::streamFor();
        try {
            $content = str_repeat('x', $params['size']);
            if ($stream->write($content) !== strlen($content)) {
                throw new RuntimeException('Benchmark direct PSR-7 write was incomplete.');
            }
        } finally {
            $stream->close();
        }
    }

    #[Bench\ParamProviders('sizes')]
    public function benchShortWrites(array $params): void
    {
        $accepted = 0;
        $inner = Utils::streamFor();
        $stream = FnStream::decorate($inner, [
            'write' => static function (string $bytes) use (&$accepted): int {
                $count = min(self::SHORT_WRITE_BYTES, strlen($bytes));
                $accepted += $count;
                return $count;
            },
        ]);
        try {
            StreamWriter::write($stream, str_repeat('x', $params['size']));
            if ($accepted !== $params['size']) {
                throw new RuntimeException('Benchmark short writes were incomplete.');
            }
        } finally {
            $stream->close();
        }
    }

    public function sizes(): iterable
    {
        yield 'small' => ['size' => 128];
        yield 'large' => ['size' => 1048576];
    }

    private static function chunks(int $remaining): Generator
    {
        while ($remaining > 0) {
            $size = min($remaining, 16384);
            yield str_repeat('x', $size);
            $remaining -= $size;
        }
    }
}
