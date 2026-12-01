<?php

namespace App\Vito\Plugins\Francescomalatesta\ContaboProviderPlugin\Api;

use Illuminate\Http\Client\Response;
use RuntimeException;
use Throwable;

/**
 * A failed call to the Contabo API. The message is safe to show to users: it never holds
 * credentials or tokens.
 */
final class ContaboApiException extends RuntimeException
{
    private function __construct(string $message, private readonly ?int $status = null, ?Throwable $previous = null)
    {
        parent::__construct($message, $status ?? 0, $previous);
    }

    public static function fromResponse(Response $response, string $action): self
    {
        return new self(
            sprintf('Contabo could not %s: %s', $action, self::describe($response)),
            $response->status(),
        );
    }

    public static function authentication(Response $response): self
    {
        return new self(
            sprintf('Contabo rejected the API credentials (HTTP %d).', $response->status()),
            $response->status(),
        );
    }

    public static function connection(string $action, Throwable $previous): self
    {
        return new self(sprintf('Could not reach Contabo to %s.', $action), null, $previous);
    }

    public function status(): ?int
    {
        return $this->status;
    }

    public function isConnectionError(): bool
    {
        return $this->status === null;
    }

    public function isNotFound(): bool
    {
        return $this->status === 404;
    }

    private static function describe(Response $response): string
    {
        $message = $response->json('message');

        if (is_array($message)) {
            $message = implode(' ', array_filter($message, 'is_string'));
        }

        if (is_string($message) && trim($message) !== '') {
            return trim($message);
        }

        $body = trim(strip_tags($response->body()));

        return $body === ''
            ? sprintf('HTTP %d', $response->status())
            : sprintf('HTTP %d %s', $response->status(), mb_strimwidth($body, 0, 200, '…'));
    }
}
