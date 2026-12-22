<?php

namespace RRZE\MsmNetwork\Admin;

use RRZE\MsmNetwork\Config;
use RRZE\MsmNetwork\Network\Transport;

defined('ABSPATH') || exit;

/**
 * The two sides named in a message: this multisite and the partner, each
 * with URL and IP addresses, so it is clear who refuses whom. Gives the
 * text in parentheses after "this multisite" or "the partner", e.g.
 * " (https://a.example, 192.0.2.10)", or "" if nothing is known.
 * Addresses of this multisite: its host name resolved like a partner does
 * (only if a transport is given, once per request, without loopback and
 * other reserved addresses); of the partner: the address last connected to.
 */
final class Parties {
    /** @var array<string, list<string>> resolved addresses per host */
    private static array $resolved = [];

    private string $ownUrl;
    private ?Transport $transport;
    private string $partnerUrl = '';
    private string $partnerAddress = '';

    public function __construct(string $ownUrl, ?Transport $transport = null) {
        $this->ownUrl = $ownUrl;
        $this->transport = $transport;
    }

    public function withPartner(string $url, string $address): self {
        $copy = clone $this;
        $copy->partnerUrl = $url;
        $copy->partnerAddress = $address;

        return $copy;
    }

    public function own(): string {
        return self::suffix($this->ownUrl, $this->ownAddresses());
    }

    public function partner(): string {
        return self::suffix($this->partnerUrl, [$this->partnerAddress]);
    }

    /** @return list<string> */
    private function ownAddresses(): array {
        $host = (string)wp_parse_url($this->ownUrl, PHP_URL_HOST);

        if ($this->transport === null || $host === '') {
            return [];
        }

        // Without loopback and other reserved addresses: on many servers the
        // own host name resolves to 127.0.1.1 through /etc/hosts, which no
        // partner uses.
        if (!isset(self::$resolved[$host])) {
            self::$resolved[$host] = array_values(array_filter($this->transport->resolve($host), [self::class, 'isUsable']));
        }

        return self::$resolved[$host];
    }

    private static function isUsable(mixed $address): bool {
        return is_string($address) && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function suffix(string $url, array $addresses): string {
        $parts = $url !== '' ? [$url] : [];
        $address = '';

        foreach (array_slice($addresses, 0, Config::MAX_REFUSED_ADDRESSES) as $address) {
            if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false) {
                $parts[] = $address;
            }
        }

        return $parts === [] ? '' : ' (' . implode(', ', $parts) . ')';
    }
}
