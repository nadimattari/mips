<?php

declare(strict_types=1);

namespace nadimattari\mips;

use RuntimeException;
use Throwable;

class MipsException extends RuntimeException
{
    private ?int $httpStatusCode;
    private ?string $responseBody;

    public function __construct(
        string $message       = '',
        int $code             = 0,
        ?Throwable $previous  = null,
        ?int $httpStatusCode  = null,
        ?string $responseBody = null
    ) {
        parent::__construct($message, $code, $previous);
        $this->httpStatusCode = $httpStatusCode;
        $this->responseBody   = $responseBody;
    }

    public function getHttpStatusCode(): ?int
    {
        return $this->httpStatusCode;
    }

    public function getResponseBody(): ?string
    {
        return $this->responseBody;
    }
}
