<?php

namespace RRZE\MsmNetwork\Pairing;

defined('ABSPATH') || exit;

// base64 encodes keys for the comparison; nothing is obfuscated.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

/**
 * Back-check of a knock: the multisite at the claimed URL confirms that it
 * has an open request with this ID and key for this multisite
 * (GET pair/outgoing/<id>).
 */
final class BackCheck {
    public const INVALID_ANSWER = 'invalid_answer';

    private Messenger $messenger;
    private string $ownUrl;

    public function __construct(Messenger $messenger, string $ownUrl) {
        $this->messenger = $messenger;
        $this->ownUrl = $ownUrl;
    }

    /**
     * "" if confirmed, otherwise the reason: transport error
     * (HttpResult::getErrorDetail(), with refused addresses), error code of
     * the answer (BackCheck::refusal()), HTTP status, or INVALID_ANSWER.
     */
    public function check(string $url, string $requestId, string $publicKey): string {
        $result = $this->messenger->fetch($url, Protocol::ROUTE_OUTGOING . $requestId);
        $data = $result->getJson();

        if ($result->getError() !== '') {
            return $result->getErrorDetail();
        }

        if ($result->getStatus() !== 200) {
            return is_array($data) && isset($data['error']) ? self::refusal($data) : (string)$result->getStatus();
        }

        $valid = is_array($data)
            && Protocol::hasVersion($data)
            && ($data['request_id'] ?? '') === $requestId
            && ($data['url'] ?? '') === $url
            && ($data['target'] ?? '') === $this->ownUrl
            && hash_equals(base64_encode($publicKey), base64_encode(Protocol::decodePublicKey($data['public_key'] ?? null)));

        return $valid ? '' : self::INVALID_ANSWER;
    }

    /**
     * Error code of the sender; for "forbidden" with the address of this
     * multisite as seen by the sender after "@".
     */
    public static function refusal(array $data): string {
        $code = Protocol::cleanCode($data['error'] ?? null);
        $address = $code === 'forbidden' ? Protocol::cleanAddress($data['address'] ?? null) : '';

        return $address !== '' ? $code . '@' . $address : $code;
    }
}
