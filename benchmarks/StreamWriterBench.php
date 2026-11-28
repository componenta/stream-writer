<?php

declare(strict_types=1);

use Componenta\Stdlib\StreamWriter;
use GuzzleHttp\Psr7\Utils;
use PhpBench\Attributes as Bench;

#[Bench\Revs(100)]
#[Bench\Iterations(5)]
final class StreamWriterBench
{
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
            StreamWriter::writeChunks($stream, (static function () use ($params): Generator {
                for ($remaining = $params['size']; $remaining > 0;) {
                    $size = min($remaining, 16384);
                    yield str_repeat('x', $size);
                    $remaining -= $size;
                }
            })(), $params['size']);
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

    public function sizes(): iterable
    {
        yield 'small' => ['size' => 128];
        yield 'large' => ['size' => 1048576];
    }
}
