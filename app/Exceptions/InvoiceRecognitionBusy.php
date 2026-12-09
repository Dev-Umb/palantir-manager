<?php

namespace App\Exceptions;

use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use RuntimeException;
use Throwable;

class InvoiceRecognitionBusy extends RuntimeException
{
    public function __construct(Throwable $cause, public readonly array $completed = [], public readonly int $retryAfter = 0)
    {
        parent::__construct('Invoice provider capacity is temporarily exhausted.', previous: $cause);
    }

    public static function fromFailure(Throwable $error, array $completed = []): ?self
    {
        if ($error instanceof self) {
            return $error;
        }
        $busy = false;
        for ($cause = $error; $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof RequestException) {
                $response = $cause->response;
                $code = $response->json('error.code');
                if (in_array($code, ['insufficient_quota', 'insufficient_credits'], true)) {
                    return null;
                }
                if ($response->status() === 429 || ($response->status() === 503 && ($busy || in_array($code, ['no_available_upstream_account', 'server_overloaded', 'overloaded'], true)))) {
                    $header = (string) $response->header('Retry-After');
                    $seconds = ctype_digit($header) ? (int) $header : max(0, (strtotime($header) ?: 0) - time());

                    return new self($error, $completed, $seconds);
                }
            }
            $busy = $busy || $cause instanceof RateLimitedException || $cause instanceof ProviderOverloadedException;
        }

        return $busy ? new self($error, $completed) : null;
    }

    public function delaySeconds(int $deferrals): int
    {
        return max($this->retryAfter, min(300, 20 * (2 ** min(4, $deferrals))) + random_int(0, 15));
    }
}
