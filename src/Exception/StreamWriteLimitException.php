<?php

declare(strict_types=1);

namespace Componenta\Stdlib\Exception;

final class StreamWriteLimitException extends \RuntimeException implements StreamWriteExceptionInterface
{
    public function __construct(public readonly int $maxBytes)
    {
        parent::__construct(sprintf('Write exceeds the limit of %d bytes.', $maxBytes));
    }
}
