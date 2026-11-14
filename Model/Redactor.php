<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\PlentyHorizon\Model;

use Byte8\PlentyHorizon\Api\RedactorInterface;

/**
 * @inheritDoc
 *
 * Two rules, applied recursively:
 *  1. Key rule: a key that names personal data or a credential has its whole
 *     value replaced, whatever the value is (string, number, nested array),
 *     except booleans and null, which carry nothing to hide.
 *  2. Value rule: inside any remaining string, e-mail addresses and bearer
 *     tokens are replaced.
 *
 * Key matching is case-insensitive and ignores `-`, ` ` and camelCase, so
 * `customerEmail`, `customer-email` and `customer_email` all match.
 * Extra keys can be added through di.xml (`additionalKeys`).
 */
class Redactor implements RedactorInterface
{
    /** @var string[] Exact normalised keys */
    private const KEYS = [
        'email', 'customer_email', 'email_address', 'telephone', 'phone', 'mobile', 'fax',
        'firstname', 'first_name', 'lastname', 'last_name', 'middlename', 'middle_name', 'full_name',
        'customer_firstname', 'customer_lastname', 'customer_middlename',
        'street', 'street_1', 'street_2', 'address', 'address1', 'address2', 'city', 'postcode', 'zip', 'zipcode',
        'dob', 'date_of_birth', 'gender', 'taxvat', 'vat_id', 'vat_number', 'tax_id_number',
        'password', 'pass', 'passwd', 'secret', 'client_secret', 'token', 'access_token', 'refresh_token',
        'api_key', 'apikey', 'authorization', 'auth', 'username', 'user_name', 'login',
        'iban', 'bic', 'account_number', 'card_number', 'cc_number', 'cc_cid', 'cc_exp_month', 'cc_exp_year',
        'remote_ip', 'ip', 'x_forwarded_for', 'customer_note', 'comment', 'customer_comment',
    ];

    /** @var string[] Normalised key suffixes */
    private const KEY_SUFFIXES = ['_email', '_telephone', '_phone', '_password', '_token', '_secret', '_api_key', '_street', '_iban'];

    private const EMAIL_PATTERN = '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i';
    private const BEARER_PATTERN = '/\b(Bearer)\s+[A-Za-z0-9\-._~+\/]+=*/';

    /** @var array<string, true> */
    private array $keys;

    /**
     * @param string[] $additionalKeys
     */
    public function __construct(array $additionalKeys = [])
    {
        $this->keys = [];
        foreach ([...self::KEYS, ...$additionalKeys] as $key) {
            $this->keys[$this->normaliseKey((string) $key)] = true;
        }
    }

    public function redact(mixed $data): mixed
    {
        if (is_array($data)) {
            $result = [];
            foreach ($data as $key => $value) {
                // A boolean or null carries no data worth hiding: `has_access_token: true`
                // must survive, the token itself never reaches the bundle.
                $result[$key] = is_string($key) && !is_bool($value) && $value !== null && $this->isSensitiveKey($key)
                    ? self::PLACEHOLDER
                    : $this->redact($value);
            }
            return $result;
        }

        if (is_object($data)) {
            return $this->redact(json_decode((string) json_encode($data), true) ?? []);
        }

        if (is_string($data)) {
            return $this->redactString($data);
        }

        return $data;
    }

    private function redactString(string $value): string
    {
        if ($value === '' || !str_contains($value, '@') && stripos($value, 'bearer') === false) {
            return $value;
        }

        $value = preg_replace(self::EMAIL_PATTERN, '[redacted-email]', $value) ?? $value;

        return preg_replace(self::BEARER_PATTERN, '$1 [redacted]', $value) ?? $value;
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalised = $this->normaliseKey($key);
        if ($normalised === '' || isset($this->keys[$normalised])) {
            return $normalised !== '';
        }

        foreach (self::KEY_SUFFIXES as $suffix) {
            if (str_ends_with($normalised, $suffix)) {
                return true;
            }
        }

        return false;
    }

    private function normaliseKey(string $key): string
    {
        $key = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $key) ?? $key;
        $key = strtolower(str_replace(['-', ' ', '.'], '_', $key));

        return trim(preg_replace('/_+/', '_', $key) ?? $key, '_');
    }
}
