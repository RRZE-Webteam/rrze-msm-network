<?php

namespace RRZE\MsmNetwork\Network;

use RRZE\MsmNetwork\Config;

defined('ABSPATH') || exit;

/** Result of an outgoing request: an error code or HTTP status and body. */
final class HttpResult {
    public const ERROR_DISABLED = 'disabled';
    public const ERROR_INVALID_URL = 'invalid_url';
    public const ERROR_DNS = 'dns_failed';
    public const ERROR_ADDRESS_NOT_ALLOWED = 'address_not_allowed';
    public const ERROR_NO_CURL = 'no_curl';
    public const ERROR_PIN_FAILED = 'pin_failed';
    public const ERROR_CONNECTION = 'connection_failed';

    private string $error;
    private int $status;
    private string $body;
    private string $address = '';
    /** @var list<string> */
    private array $refusedAddresses = [];

    public function __construct(string $error, int $status = 0, string $body = '') {
        $this->error = $error;
        $this->status = $status;
        $this->body = $body;
    }

    public static function failed(string $error): self {
        return new self($error);
    }

    /**
     * Request not sent: the resolved $addresses are outside the allowed
     * ranges (all of them, so they can be allowed in one go).
     *
     * @param list<string> $addresses
     */
    public static function addressNotAllowed(array $addresses): self {
        $result = new self(self::ERROR_ADDRESS_NOT_ALLOWED);
        $result->refusedAddresses = array_slice(array_values(array_unique($addresses)), 0, Config::MAX_REFUSED_ADDRESSES);

        return $result;
    }

    public static function response(int $status, string $body): self {
        return new self('', $status, $body);
    }

    /** Copy with the checked address the request was sent to. */
    public function withAddress(string $address): self {
        $copy = clone $this;
        $copy->address = $address;

        return $copy;
    }

    /** IP address the request was sent to (pinned), "" if not sent. */
    public function getAddress(): string {
        return $this->address;
    }

    /** Error code of the transport, "" if an HTTP answer arrived. */
    public function getError(): string {
        return $this->error;
    }

    /**
     * Error code for messages and logs: for ERROR_ADDRESS_NOT_ALLOWED with
     * the refused addresses after "@", separated by "," (PartnerMessages),
     * else the error code.
     */
    public function getErrorDetail(): string {
        return $this->refusedAddresses !== [] ? $this->error . '@' . implode(',', $this->refusedAddresses) : $this->error;
    }

    public function getStatus(): int {
        return $this->status;
    }

    public function getBody(): string {
        return $this->body;
    }

    /** JSON object of the answer, null if there is none. */
    public function getJson(): ?array {
        $data = $this->error === '' ? json_decode($this->body, true) : null;

        return is_array($data) && !array_is_list($data) ? $data : null;
    }
}
