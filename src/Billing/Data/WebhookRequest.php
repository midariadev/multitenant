<?php

namespace Midariadev\Multitenant\Billing\Data;

use Illuminate\Http\Request;

/**
 * A notification exactly as a provider sent it. The raw body is kept beside
 * the decoded payload because signatures are computed over one or the other
 * depending on the provider, and only the driver knows which.
 */
final readonly class WebhookRequest
{
    /** @var array<string, string> */
    public array $headers;

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers  Header names are stored in lower case.
     */
    public function __construct(
        public array $payload,
        array $headers = [],
        public string $rawBody = '',
    ) {
        $this->headers = array_change_key_case($headers, CASE_LOWER);
    }

    public static function fromHttpRequest(Request $request): self
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->json()->all();

        return new self(
            payload: $payload,
            headers: array_map(fn (array $values): string => (string) ($values[0] ?? ''), $request->headers->all()),
            rawBody: (string) $request->getContent(),
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * @return array{payload: array<string, mixed>, headers: array<string, string>}
     */
    public function toArray(): array
    {
        return [
            'payload' => $this->payload,
            'headers' => $this->headers,
        ];
    }
}
