<?php

namespace App\Domain\Payment;

/**
 * What a provider answered when it refused to start a payment, made safe to keep (2026-12-04).
 *
 * A provider's error body names the field it disliked and says why. That is exactly what the team needs on the
 * day a payment method stops working - and it may also quote back what was sent. So: the field paths and the
 * provider's own short messages are kept, e-mail addresses and long numbers inside them are masked, anything under
 * the customer's billing block keeps its field name only, and the whole is cut short. Never a key, never a body.
 */
final class ProviderError
{
    private const MAX_PAIRS = 6;

    private const MAX_VALUE = 140;

    private const MAX_TOTAL = 380;

    /** Field names whose VALUES are the customer's, whatever the provider says about them. */
    private const CUSTOMER_BLOCKS = ['billing_data', 'shipping_data', 'customer', 'customeraddress'];

    public static function summary(mixed $json, string $body = ''): ?string
    {
        if (! is_array($json) || $json === []) {
            $bytes = strlen($body);

            return $bytes === 0 ? null : 'a body that is not JSON ('.$bytes.' bytes)';
        }

        $pairs = [];
        self::walk($json, '', $pairs);
        if ($pairs === []) {
            return null;
        }

        return mb_substr(implode('; ', $pairs), 0, self::MAX_TOTAL);
    }

    /** Mask what could be a person's: an e-mail address, a phone or card number. */
    public static function mask(string $text): string
    {
        $text = (string) preg_replace('/[^\s"\'<>:;,]+@[^\s"\'<>:;,]+/u', '[e-mail]', $text);
        $text = (string) preg_replace('/\+?\d[\d\s().-]{7,}\d/u', '[number]', $text);

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, self::MAX_VALUE);
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @param  list<string>  $pairs
     */
    private static function walk(array $node, string $path, array &$pairs): void
    {
        foreach ($node as $key => $value) {
            if (count($pairs) >= self::MAX_PAIRS) {
                return;
            }
            $here = $path === '' ? (string) $key : $path.'.'.$key;
            if (is_array($value)) {
                self::walk($value, $here, $pairs);

                continue;
            }
            if ($value === null || $value === '' || is_bool($value)) {
                continue;
            }
            if (! is_scalar($value)) {
                continue;
            }
            $withheld = false;
            foreach (self::CUSTOMER_BLOCKS as $block) {
                if (str_contains(strtolower($here), $block)) {
                    $withheld = true;
                }
            }
            $pairs[] = $withheld ? $here.': (refused; the text is withheld)' : $here.': '.self::mask((string) $value);
        }
    }
}
