<?php

namespace RRZE\MsmNetwork\Network;

defined('ABSPATH') || exit;

/**
 * A request of another multisite as the pairing and partner code sees it,
 * independent of WP_REST_Request (Rest\RestRoutes builds it), so the
 * standalone tests can run the whole exchange without WordPress.
 */
final class IncomingRequest {
    private string $method;
    private string $route;
    /** @var array<string, string> Header names in lower case, "-" as "_". */
    private array $headers = [];
    private string $body;
    private string $clientAddress;

    /** @param array<string, string> $headers */
    public function __construct(string $method, string $route, array $headers, string $body, string $clientAddress) {
        $name = '';
        $value = '';

        $this->method = strtoupper($method);
        $this->route = $route;
        $this->body = $body;
        $this->clientAddress = $clientAddress;

        foreach ($headers as $name => $value) {
            $this->headers[self::normalizeName((string)$name)] = trim((string)$value);
        }
    }

    public function getMethod(): string {
        return $this->method;
    }

    public function getRoute(): string {
        return $this->route;
    }

    public function getHeader(string $name): string {
        return $this->headers[self::normalizeName($name)] ?? '';
    }

    public function getBody(): string {
        return $this->body;
    }

    /** Address of the sender after the trusted proxies, "" if unknown. */
    public function getClientAddress(): string {
        return $this->clientAddress;
    }

    /** JSON object of the body, null if the body is no JSON object. */
    public function getJson(): ?array {
        $data = json_decode($this->body, true);

        return is_array($data) && !array_is_list($data) ? $data : null;
    }

    private static function normalizeName(string $name): string {
        return str_replace('-', '_', strtolower(trim($name)));
    }
}
