<?php

namespace Plugins\Payments;

use Closure;

/**
 * What Core checks in a create-intent request before the provider is called.
 *
 * The developer owns the price: Core does not decide what anything costs. It refuses, with
 * 422 and no provider call, a request the provider could never accept, so a malformed or
 * hostile request costs nothing at the provider and gets a clear answer.
 *
 * Provider constraints applied here are Stripe's documented PaymentIntent rules (Stripe's
 * API reference for `amount`, and its "Supported currencies" and "Metadata" guides; Core
 * does not query Stripe for them):
 *  - `amount` is a positive integer in the currency's smallest unit: 500 is $5.00 in usd,
 *    and ¥500 in jpy, a zero-decimal currency (bif, clp, djf, gnf, jpy, kmf, krw, mga,
 *    pyg, rwf, ugx, vnd, vuv, xaf, xof, xpf), where the smallest unit is the whole yen;
 *  - at most eight digits: 99999999 ($999,999.99 in usd);
 *  - in the three-decimal currencies (bhd, jod, kwd, omr, tnd) the last digit must be 0;
 *  - metadata: at most 50 keys, names up to 40 characters without square brackets,
 *    values up to 500 characters, no nesting.
 *
 * Left to the provider, which answers them with the existing 400 "Payment provider
 * rejected the request.": whether the account can charge in a given currency, and the
 * per-currency minimum charge above Core's floor of 50 (for example HKD 4.00). Both depend
 * on the provider account and change over time.
 */
final class PaymentIntentRules
{
    /**
     * Core's floor since 1.0: 50 of the smallest unit ($0.50, ¥50), Stripe's minimum for
     * usd, eur and jpy. A higher per-currency minimum is the provider's to refuse.
     */
    public const MIN_AMOUNT = 50;

    /** Eight digits: Stripe's maximum `amount`. */
    public const MAX_AMOUNT = 99_999_999;

    public const DEFAULT_CURRENCY = 'usd';

    /** Currencies whose amount must end in 0 at Stripe. */
    public const THREE_DECIMAL_CURRENCIES = ['bhd', 'jod', 'kwd', 'omr', 'tnd'];

    public const MAX_METADATA_KEYS = 50;

    public const MAX_METADATA_KEY_LENGTH = 40;

    public const MAX_METADATA_VALUE_LENGTH = 500;

    /**
     * ISO 4217 codes of circulating currencies, lowercase, plus ANG and SLL, which are
     * being replaced (by XCG and SLE) and may still be charged in. Funds, precious metals,
     * test and special-drawing codes are not here. A code in this list can still be
     * refused by the provider for a given account.
     */
    public const CURRENCIES = [
        'aed', 'afn', 'all', 'amd', 'ang', 'aoa', 'ars', 'aud', 'awg', 'azn',
        'bam', 'bbd', 'bdt', 'bgn', 'bhd', 'bif', 'bmd', 'bnd', 'bob', 'brl',
        'bsd', 'btn', 'bwp', 'byn', 'bzd', 'cad', 'cdf', 'chf', 'clp', 'cny',
        'cop', 'crc', 'cup', 'cve', 'czk', 'djf', 'dkk', 'dop', 'dzd', 'egp',
        'ern', 'etb', 'eur', 'fjd', 'fkp', 'gbp', 'gel', 'ghs', 'gip', 'gmd',
        'gnf', 'gtq', 'gyd', 'hkd', 'hnl', 'htg', 'huf', 'idr', 'ils', 'inr',
        'iqd', 'irr', 'isk', 'jmd', 'jod', 'jpy', 'kes', 'kgs', 'khr', 'kmf',
        'kpw', 'krw', 'kwd', 'kyd', 'kzt', 'lak', 'lbp', 'lkr', 'lrd', 'lsl',
        'lyd', 'mad', 'mdl', 'mga', 'mkd', 'mmk', 'mnt', 'mop', 'mru', 'mur',
        'mvr', 'mwk', 'mxn', 'myr', 'mzn', 'nad', 'ngn', 'nio', 'nok', 'npr',
        'nzd', 'omr', 'pab', 'pen', 'pgk', 'php', 'pkr', 'pln', 'pyg', 'qar',
        'ron', 'rsd', 'rub', 'rwf', 'sar', 'sbd', 'scr', 'sdg', 'sek', 'sgd',
        'shp', 'sle', 'sll', 'sos', 'srd', 'ssp', 'stn', 'svc', 'syp', 'szl',
        'thb', 'tjs', 'tmt', 'tnd', 'top', 'try', 'ttd', 'twd', 'tzs', 'uah',
        'ugx', 'usd', 'uyu', 'uzs', 'ved', 'ves', 'vnd', 'vuv', 'wst', 'xaf',
        'xcd', 'xcg', 'xof', 'xpf', 'yer', 'zar', 'zmw', 'zwg',
    ];

    /**
     * Validation rules for a create-intent body.
     *
     * @param  mixed  $currency  the request's `currency`, as sent
     * @return array<string, array<int, mixed>>
     */
    public static function rules(mixed $currency): array
    {
        $currency = self::currency($currency);

        return [
            'amount' => [
                'bail',
                'required',
                function (string $attribute, mixed $value, Closure $fail) use ($currency): void {
                    $amount = self::amount($value);

                    if ($amount === null) {
                        $fail('The amount must be a whole number in the smallest unit of the currency, for example 500 for $5.00 (usd) or 500 for ¥500 (jpy).');

                        return;
                    }

                    if ($amount < self::MIN_AMOUNT) {
                        $fail('The amount must be at least '.self::MIN_AMOUNT.' in the smallest unit of the currency.');

                        return;
                    }

                    if ($amount > self::MAX_AMOUNT) {
                        $fail('The amount may be at most '.self::MAX_AMOUNT.' in the smallest unit of the currency (eight digits).');

                        return;
                    }

                    if (in_array($currency, self::THREE_DECIMAL_CURRENCIES, true) && $amount % 10 !== 0) {
                        $fail("Amounts in {$currency}, a three-decimal currency, must end in 0.");
                    }
                },
            ],
            'currency' => [
                'bail',
                'sometimes',
                'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! in_array(self::currency($value), self::CURRENCIES, true)) {
                        $fail('The currency must be a three-letter ISO 4217 code, for example usd, eur or jpy.');
                    }
                },
            ],
            'metadata' => [
                'bail',
                'sometimes',
                'array',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_array($value)) {
                        return;
                    }

                    // Core adds `app_id`, replacing any sent under that name.
                    $keys = array_unique([...array_map('strval', array_keys($value)), 'app_id']);

                    if (count($keys) > self::MAX_METADATA_KEYS) {
                        $fail('The metadata may have at most '.(self::MAX_METADATA_KEYS - 1).' keys besides app_id.');

                        return;
                    }

                    foreach ($value as $key => $item) {
                        $key = (string) $key;

                        if ($key === '' || mb_strlen($key) > self::MAX_METADATA_KEY_LENGTH || strpbrk($key, '[]') !== false) {
                            $fail('Metadata keys must be 1 to '.self::MAX_METADATA_KEY_LENGTH.' characters, without square brackets.');

                            return;
                        }

                        if (! is_string($item) && ! is_int($item) && ! is_float($item)) {
                            $fail('Metadata values must be strings or numbers.');

                            return;
                        }

                        if (mb_strlen((string) $item) > self::MAX_METADATA_VALUE_LENGTH) {
                            $fail('Metadata values may be at most '.self::MAX_METADATA_VALUE_LENGTH.' characters.');

                            return;
                        }
                    }
                },
            ],
        ];
    }

    /**
     * The amount as an integer, or null when it is not a whole number: a JSON integer, or
     * a string of digits (form-encoded bodies). Fractions, floats (500.0 included),
     * booleans, exponents and signs are refused; an integer too large for PHP arrives as a
     * float and is refused too.
     */
    public static function amount(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^[0-9]{1,18}\z/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * The currency code as sent to the provider: lowercase, `usd` when absent.
     */
    public static function currency(mixed $value): string
    {
        return is_string($value) && $value !== '' ? strtolower($value) : self::DEFAULT_CURRENCY;
    }
}
