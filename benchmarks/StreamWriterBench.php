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

    public function sizes(): iterable
    {
        yield 'small' => ['size' => 128];
        yield 'large' => ['size' => 1048576];
    }
}
