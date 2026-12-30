<?php
// core/CurrencyRates.php
//
// Ad platforms report spend in the *ad account's* currency, which is frequently not
// the tracker's currency. Writing that number straight into clicks.cost silently
// mixes EUR spend with USD revenue and makes ROI wrong by whatever the pair happens
// to be that week. Everything that lands in cost_records goes through here first.
//
// Rates are fetched twice a day and cached in `settings`: open.er-api.com
// (ExchangeRate-API, 160+ currencies) and, for what it lacks (USDT) or when it
// does not answer, currency-api on the jsDelivr CDN. Neither needs a key.
// A manual override is honoured first so an operator can pin rates on an air-gapped
// install or when the upstream is unreachable:
//
//     settings['fx_rates_manual_json'] = {"EUR": 0.92, "RUB": 92.5}   // per 1 USD
//
// If no rate is known for a pair the amount is returned unchanged rather than
// zeroed — an unconverted number is wrong by a few percent, a zeroed one destroys
// the report.

class CurrencyRates
{
    private const ENDPOINT = 'https://open.er-api.com/v6/latest/USD';
    private const TTL_SECONDS = 43200; // 12h — FX moves slower than ad spend syncs
    private const FALLBACK_ENDPOINT = 'https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/usd.json';
    private const HTTP_TIMEOUT = 5;
    // After a failure wait before asking again: a postback must not hang on a
    // dead rate source every time.
    private const RETRY_SECONDS = 600;
    /** Crypto codes that look like ISO ones or that people count in. */
    public const CRYPTO = ['USDT', 'USDC', 'BTC', 'ETH', 'TON', 'TRX', 'BNB', 'SOL', 'LTC', 'XNO'];

    /** A postback takes stored rates up to this old before it goes to the network itself. */
    public const HOT_PATH_AGE = 7 * 86400;
    /**
     * The tracker keeps money to a cent (and reports to a millionth), so it
     * cannot count in a unit worth more than ten dollars: in bitcoin a $100
     * payout would be stored as 0.00.
     */
    public const MIN_TRACKER_RATE = 0.1;
    /** ISO 4217 codes ad platforms may accept. */
    private const ISO = 'AED AFN ALL AMD ANG AOA ARS AUD AWG AZN BAM BBD BDT BGN BHD BIF BMD BND BOB BRL BSD BTN BWP BYN BZD CAD CDF CHF CLP CNY COP CRC CUP CVE CZK DJF DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS GIP GMD GNF GTQ GYD HKD HNL HTG HUF IDR ILS INR IQD IRR ISK JMD JOD JPY KES KGS KHR KMF KRW KWD KYD KZT LAK LBP LKR LRD LSL LYD MAD MDL MGA MKD MMK MNT MOP MRU MUR MVR MWK MXN MYR MZN NAD NGN NIO NOK NPR NZD OMR PAB PEN PGK PHP PKR PLN PYG QAR RON RSD RUB RWF SAR SBD SCR SDG SEK SGD SHP SLE SOS SRD SSP STN SYP SZL THB TJS TMT TND TOP TRY TTD TWD TZS UAH UGX USD UYU UZS VES VND VUV WST XAF XCD XOF XPF YER ZAR ZMW ZWG';

    /** @var array<string,float>|null in-process memo, keyed by currency, per 1 USD */
    private static $memo = null;

    /**
     * Convert an amount between two ISO-4217 codes.
     * Unknown pair or unreachable rate source => amount is returned unchanged.
     */
    public static function convert(PDO $pdo, float $amount, string $from, string $to): float
    {
        $from = strtoupper(trim($from));
        $to   = strtoupper(trim($to));

        if ($amount == 0.0 || $from === '' || $to === '' || $from === $to) {
            return $amount;
        }

        $rates = self::table($pdo);
        $fromRate = $rates[$from] ?? null; // units of $from per 1 USD
        $toRate   = $rates[$to] ?? null;

        if ($fromRate === null || $toRate === null || $fromRate <= 0) {
            return $amount;
        }

        return round(($amount / $fromRate) * $toRate, 6);
    }

    /** The tracker's own reporting currency (settings.currency), defaulting to USD. */
    public static function trackerCurrency(PDO $pdo): string
    {
        try {
            $value = $pdo->query("SELECT value FROM settings WHERE key = 'currency' LIMIT 1")->fetchColumn();
            if (is_string($value) && trim($value) !== '') {
                return strtoupper(trim($value));
            }
        } catch (\Throwable $e) {
            // Fall through to the default.
        }
        return 'USD';
    }

    /**
     * The sign printed in front of an amount in this currency — the table
     * frontend/src/utils/currency.js draws from, for the messages PHP builds
     * (Telegram bot, digests). tests/currency_symbol_parity_test.php keeps the
     * two equal. A code the table does not know keeps its own letters, so the
     * message says "CHF12.00" rather than showing a dollar sign that would be
     * wrong. Nothing in the table is a Markdown character.
     */
    public static function symbol(string $code): string
    {
        $code = strtoupper(trim($code));
        static $symbols = [
            'USD' => '$', 'CAD' => 'C$', 'GBP' => '£', 'EUR' => '€',
            'PLN' => 'zł', 'CZK' => 'Kč', 'HUF' => 'Ft', 'RON' => 'lei', 'RSD' => 'дин',
            'UAH' => '₴', 'TRY' => '₺', 'RUB' => '₽', 'KZT' => '₸', 'UZS' => 'сум',
            'AZN' => '₼', 'AMD' => '֏', 'GEL' => '₾', 'ILS' => '₪', 'AED' => 'د.إ',
            'SAR' => 'ر.س', 'QAR' => 'ر.ق', 'KWD' => 'د.ك', 'EGP' => 'ج.م', 'MAD' => 'د.م.',
            'DZD' => 'د.ج', 'TND' => 'د.ت', 'ZAR' => 'R', 'NGN' => '₦', 'KES' => 'KSh',
            'GHS' => '₵', 'BRL' => 'R$', 'MXN' => 'MX$', 'ARS' => 'AR$', 'CLP' => 'CL$',
            'COP' => 'COL$', 'PEN' => 'S/', 'VES' => 'Bs', 'AUD' => 'A$', 'NZD' => 'NZ$',
            'JPY' => '¥', 'KRW' => '₩', 'CNY' => '¥', 'HKD' => 'HK$', 'TWD' => 'NT$',
            'SGD' => 'S$', 'MYR' => 'RM', 'THB' => '฿', 'VND' => '₫', 'IDR' => 'Rp',
            'PHP' => '₱', 'INR' => '₹', 'PKR' => 'Rs', 'BDT' => '৳', 'LKR' => 'Rs',
            'NPR' => 'रू', 'MMK' => 'K', 'KHR' => '៛', 'LAK' => '₭', 'MNT' => '₮',
            'SEK' => 'kr', 'NOK' => 'kr', 'DKK' => 'kr', 'ISK' => 'kr', 'CHF' => 'CHF',
        ];
        return $symbols[$code] ?? $code;
    }

    /** symbol() for the tracker's own reporting currency. */
    public static function trackerSymbol(PDO $pdo): string
    {
        $code = self::trackerCurrency($pdo);
        $sign = self::symbol($code);
        return $sign === $code ? $code . "\u{00A0}" : $sign;
    }

    /** An amount as messages print it: "1,250.50", or "250,000" for dong. */
    public static function amount(float $value, string $code): string
    {
        $whole = in_array(strtoupper(trim($code)), ['VND', 'JPY', 'KRW', 'CLP', 'ISK', 'PYG', 'UGX', 'RWF', 'XAF', 'XOF', 'XPF'], true);
        return number_format($value, $whole ? 0 : 2);
    }

    /**
     * USD-based rate table. Manual overrides win over the cached remote table so a
     * pinned rate is never silently replaced by the next refresh.
     *
     * $maxAge: how old stored rates may be before the network is asked. The
     * cron and the settings page keep them within the default; the postback
     * path passes HOT_PATH_AGE and practically never waits for anyone.
     *
     * @return array<string,float>
     */
    public static function table(PDO $pdo, int $maxAge = self::TTL_SECONDS): array
    {
        if (self::$memo !== null) {
            return self::$memo;
        }

        $rates = ['USD' => 1.0];

        $cached = self::getSetting($pdo, 'fx_rates_json');
        $updatedAt = (int) self::getSetting($pdo, 'fx_rates_updated_at');
        $isStale = (time() - $updatedAt) > $maxAge;

        if (is_string($cached) && $cached !== '' && !$isStale) {
            $decoded = json_decode($cached, true);
            if (is_array($decoded)) {
                $rates = array_merge($rates, self::sanitize($decoded));
            }
        } else {
            $wait = (int) self::getSetting($pdo, 'fx_rates_retry_at');
            $fetched = null;
            if ($wait <= time()) {
                // Marked before asking: requests arriving meanwhile use what is stored.
                self::setSetting($pdo, 'fx_rates_retry_at', (string) (time() + self::RETRY_SECONDS));
                $fetched = self::fetchRemote($maxAge === self::TTL_SECONDS);
            }
            if ($fetched !== null) {
                $rates = array_merge($rates, $fetched);
                self::setSetting($pdo, 'fx_rates_json', json_encode($rates));
                self::setSetting($pdo, 'fx_rates_updated_at', (string) time());
            } elseif (is_string($cached) && $cached !== '') {
                // Upstream is down — a stale table still beats no conversion at all.
                $decoded = json_decode($cached, true);
                if (is_array($decoded)) {
                    $rates = array_merge($rates, self::sanitize($decoded));
                }
            }
        }

        $manual = self::getSetting($pdo, 'fx_rates_manual_json');
        if (is_string($manual) && trim($manual) !== '') {
            $decoded = json_decode($manual, true);
            if (is_array($decoded)) {
                $rates = array_merge($rates, self::sanitize($decoded));
            }
        }

        self::$memo = $rates;
        return $rates;
    }

    /** Drop the in-process memo (tests, long-running CLI loops). */
    public static function flush(): void
    {
        self::$memo = null;
    }

    /**
     * Both sources; the main one wins where both know a currency. With
     * $complete = false the spare is asked only when the main one is silent.
     *
     * @return array<string,float>|null null when neither answers
     */
    private static function fetchRemote(bool $complete): ?array
    {
        $main = self::fetchTable(self::ENDPOINT, 'rates');
        $spare = $complete || $main === null ? self::fetchTable(self::FALLBACK_ENDPOINT, 'usd') : null;
        return $main === null && $spare === null ? null : array_merge($spare ?? [], $main ?? []);
    }

    /**
     * Rate of a code from what is already stored — never goes to the network.
     * Units per 1 USD, null when nothing is stored for it.
     */
    public static function storedRate(PDO $pdo, string $code): ?float
    {
        $code = strtoupper(trim($code));
        if ($code === 'USD') {
            return 1.0;
        }
        foreach (['fx_rates_manual_json', 'fx_rates_json'] as $key) {
            $table = json_decode((string) self::getSetting($pdo, $key), true);
            $table = is_array($table) ? self::sanitize($table) : [];
            if (isset($table[$code])) {
                return $table[$code];
            }
        }
        return null;
    }

    /** A code the tracker can count in: ISO (UAH) or one's own (USDT). */
    public static function isCode(string $code): bool
    {
        return preg_match('/^[A-Z][A-Z0-9]{2,5}$/', $code) === 1;
    }

    /**
     * Amount and currency as ad platforms accept them: Meta, TikTok and Google
     * reject a code outside ISO 4217, so crypto and own codes go as dollars.
     *
     * @return array{0: float, 1: string}
     */
    public static function forAdPlatform(PDO $pdo, float $amount, string $code): array
    {
        $code = strtoupper(trim($code));
        if (in_array($code, explode(' ', self::ISO), true)) {
            return [$amount, $code];
        }
        // Stored rates only: the caller holds the database's write lock.
        $rate = self::storedRate($pdo, $code);
        return $rate === null ? [$amount, $code] : [round($amount / $rate, 2), 'USD'];
    }

    /** @return array<string,float>|null */
    private static function fetchTable(string $url, string $field): ?array
    {
        if (!function_exists('curl_init')) {
            return null;
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::HTTP_TIMEOUT);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
        curl_setopt($ch, CURLOPT_MAXFILESIZE, 1048576);
        // A host with a broken IPv6 route burns the whole timeout budget on a
        // stalled AAAA connect before IPv4 is ever reached.
        curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($body) || $code < 200 || $code >= 300) {
            return null;
        }

        $decoded = json_decode($body, true);
        $rates = $decoded[$field] ?? null;
        if (!is_array($rates) || empty($rates)) {
            return null;
        }

        return self::sanitize($rates);
    }

    /**
     * Rates fit to use, whoever sent them: known shape of code, a finite
     * positive number, and never the dollar itself, which everything is
     * counted against.
     *
     * @return array<string,float>
     */
    public static function sanitize(array $raw): array
    {
        $clean = [];
        foreach ($raw as $code => $rate) {
            $code = strtoupper(trim((string) $code));
            if ($code === 'USD' || !self::isCode($code) || is_bool($rate) || !is_numeric($rate)) {
                continue;
            }
            $rate = (float) $rate;
            if (is_finite($rate) && $rate > 1e-12 && $rate < 1e12) {
                $clean[$code] = $rate;
            }
        }
        return $clean;
    }

    /**
     * Checks a change of the currency and/or own rates before it is saved.
     * Both are looked at as they will be together, whichever of them is sent.
     *
     * @param array $settings keys to save; 'currency' and 'fx_rates_manual_json' come back normalised
     * @return array{code: string, message: string}|null the refusal, null when fine
     */
    public static function checkSettings(PDO $pdo, array &$settings): ?array
    {
        if (!array_key_exists('currency', $settings) && !array_key_exists('fx_rates_manual_json', $settings)) {
            return null;
        }
        $was = self::trackerCurrency($pdo);
        $own = $settings['fx_rates_manual_json'] ?? self::getSetting($pdo, 'fx_rates_manual_json');
        $own = self::sanitize(is_array($own) ? $own : (json_decode((string) $own, true) ?: []));
        if (array_key_exists('fx_rates_manual_json', $settings)) {
            $settings['fx_rates_manual_json'] = $own ? json_encode($own) : '';
        }
        $code = $was;
        if (array_key_exists('currency', $settings)) {
            $code = strtoupper(trim((string) $settings['currency'])) ?: 'USD';
            if (!self::isCode($code)) {
                return ['code' => 'invalid_currency', 'message' => 'Currency code: 3 to 6 Latin letters or digits, e.g. UAH or USDT'];
            }
            $settings['currency'] = $code;
        }
        if ($code === 'USD') {
            return null;
        }
        $rate = $own[$code] ?? self::automatic($pdo)[$code] ?? null;
        if ($rate === null) {
            // A real currency is accepted while the rate sources are silent.
            return in_array($code, explode(' ', self::ISO), true) ? null
                : ['code' => 'currency_rate_required', 'message' => "No rate for $code: enter how many $code are in 1 USD"];
        }
        return $rate >= self::MIN_TRACKER_RATE ? null
            : ['code' => 'currency_unit_too_large', 'message' => "One $code is worth over 10 USD: small payouts would be stored as zero. Choose a smaller unit"];
    }

    /** Rates from the sources alone, without own ones on top. @return array<string,float> */
    public static function automatic(PDO $pdo): array
    {
        self::table($pdo); // refreshes the stored copy when it is due
        $stored = json_decode((string) self::getSetting($pdo, 'fx_rates_json'), true);
        return ['USD' => 1.0] + (is_array($stored) ? self::sanitize($stored) : []);
    }

    private static function getSetting(PDO $pdo, string $key)
    {
        try {
            $stmt = $pdo->prepare("SELECT value FROM settings WHERE key = ? LIMIT 1");
            $stmt->execute([$key]);
            return $stmt->fetchColumn();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function setSetting(PDO $pdo, string $key, string $value): void
    {
        try {
            $stmt = $pdo->prepare("INSERT INTO settings (key, value) VALUES (?, ?)
                                   ON CONFLICT(key) DO UPDATE SET value = excluded.value");
            $stmt->execute([$key, $value]);
        } catch (\Throwable $e) {
            // Caching is an optimisation; a failure here must not break a sync.
        }
    }
}
