<?php

/**
 * Shared helpers for the provider database files kept by Orbitra.
 *
 * Provider files are intentionally stored separately. IP2Location DB11 is a
 * geolocation database, while IP2Proxy PX12 has a different binary layout. A
 * previous generic uploader treated every .BIN as DB11, which made a valid PX12
 * file produce corrupt latitude/longitude values when read by the wrong parser.
 */

// The IP2Location / IP2Proxy readers are Composer packages. The web entry
// points (index.php, click.php, api.php) load the autoloader themselves, but
// cli/geo_update.php — the monthly cron and the installer's first download —
// did not, so every IP2 file it fetched failed validation with "no official
// PHP library installed" and was thrown away. Load it here so this module
// works from any entry point; require_once makes the second load a no-op.
if (is_file(dirname(__DIR__) . '/vendor/autoload.php')) {
    require_once dirname(__DIR__) . '/vendor/autoload.php';
}

require_once __DIR__ . '/KeitaroDb.php';

function orbitraGeoDatabasePaths(?string $root = null): array
{
    $root = $root ?: dirname(__DIR__);

    return [
        'sypex_city' => $root . '/var/geoip/SxGeoCity/SxGeoCity.dat',
        'ip2location_geo' => $root . '/geo/IP2LOCATION-LITE-DB11.BIN',
        'ip2location_asn' => $root . '/geo/IP2LOCATION-LITE-ASN.BIN',
        'ip2proxy' => $root . '/geo/IP2PROXY-LITE-PX12.BIN',
        'maxmind_city' => $root . '/geo/GeoLite2-City.mmdb',
        'maxmind_asn' => $root . '/geo/GeoLite2-ASN.mmdb',
        // Files in Keitaro's own formats that the operator uploaded himself
        // (core/KeitaroDb.php). Orbitra neither ships nor downloads them.
        'keitaro_geo' => $root . '/geo/keitaro-geo.dat',
        'keitaro_carriers' => $root . '/geo/keitaro-carriers.dat',
        'keitaro_bots' => $root . '/geo/keitaro-bots.dat',
    ];
}

/**
 * Where the panel's *Install from link* button looks when the administrator
 * has not given a URL of their own — the project's own site. A hint, not a
 * silent default baked into the cron: the button press is a human's choice,
 * and a custom URL in the settings overrides the hint entirely. The files
 * themselves are hosted there by the project's owner; the tracker only
 * downloads what an administrator explicitly asks it to.
 */
function orbitraKeitaroSourceHints(?string $kind = null)
{
    $hints = [
        'keitaro_geo' => 'https://orbitra.link/geo/Orbitra-GEO-DB.zip',
        'keitaro_carriers' => 'https://orbitra.link/geo/Orbitra-carriers.gz',
        'keitaro_bots' => 'https://orbitra.link/geo/Orbitra-bots.gz',
    ];
    return $kind === null ? $hints : ($hints[$kind] ?? '');
}

function orbitraGeoBinHeader(string $path): ?array
{
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        return null;
    }
    $header = fread($handle, 64);
    fclose($handle);

    if (!is_string($header) || strlen($header) < 32) {
        return null;
    }

    return [
        'package' => ord($header[0]),
        'product_code' => ord($header[29]),
    ];
}

function orbitraGeoClassifyFile(string $path, string $originalName): array
{
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $name = strtoupper(basename($originalName));

    // Keitaro's containers are recognised by their first four bytes, whatever
    // the file is called: the geo file arrives as "output" with no extension,
    // the lists as *.dat — which would otherwise be taken for Sypex.
    $keitaroContainer = KeitaroDb::detect($path);
    if ($keitaroContainer === 'geo') {
        return ['kind' => 'keitaro_geo', 'label' => 'Orbitra Geo'];
    }
    if ($keitaroContainer === 'list') {
        $listKind = KeitaroDb::listKind($path);
        if ($listKind === 'bots') {
            return ['kind' => 'keitaro_bots', 'label' => 'Orbitra BotDB'];
        }
        if ($listKind === 'carriers') {
            return ['kind' => 'keitaro_carriers', 'label' => 'Orbitra Mobile Operator'];
        }
        throw new RuntimeException('Файл базы повреждён или загружен не полностью.');
    }

    if ($extension === 'dat') {
        return ['kind' => 'sypex_city', 'label' => 'Sypex Geo City'];
    }

    if ($extension === 'bin') {
        $header = orbitraGeoBinHeader($path);
        if ($header === null || $header['package'] < 1) {
            throw new RuntimeException('Файл BIN повреждён или имеет неизвестный формат.');
        }

        // Product code 2 is IP2Proxy. This header check is authoritative even
        // when a user renamed the file before uploading it.
        if ($header['product_code'] === 2) {
            return [
                'kind' => 'ip2proxy',
                'label' => 'IP2Proxy PX' . $header['package'],
                'package' => $header['package'],
            ];
        }

        // ASN LITE is distributed as IP2LOCATION-LITE-ASN.BIN. Keep it apart
        // from the geolocation BIN because it has no latitude/longitude fields.
        if (strpos($name, 'ASN') !== false) {
            return ['kind' => 'ip2location_asn', 'label' => 'IP2Location ASN LITE'];
        }

        return [
            'kind' => 'ip2location_geo',
            'label' => 'IP2Location DB' . $header['package'],
            'package' => $header['package'],
        ];
    }

    if ($extension === 'mmdb') {
        if (!class_exists('\\MaxMind\\Db\\Reader')) {
            throw new RuntimeException('Для проверки MMDB не установлена библиотека MaxMind.');
        }
        $reader = new \MaxMind\Db\Reader($path);
        $databaseType = (string) $reader->metadata()->databaseType;
        $reader->close();

        if (stripos($databaseType, 'ASN') !== false) {
            return ['kind' => 'maxmind_asn', 'label' => $databaseType];
        }
        if (stripos($databaseType, 'City') !== false || stripos($databaseType, 'Country') !== false) {
            return ['kind' => 'maxmind_city', 'label' => $databaseType];
        }
        throw new RuntimeException('MMDB имеет неподдерживаемый тип: ' . $databaseType);
    }

    throw new RuntimeException('Поддерживаются только .dat, .bin, .mmdb, .gz и архивы .zip.');
}

function orbitraGeoValidateFile(string $path, array $classification): void
{
    $kind = $classification['kind'] ?? '';
    // Keitaro lists can be legitimately small; their own checks below read
    // the structure itself, so the generic size floor is only for the rest.
    $minimumSize = strpos($kind, 'keitaro_') === 0 ? 64 : 1024;
    if (!is_file($path) || filesize($path) < $minimumSize) {
        throw new RuntimeException('Файл базы пустой или загружен не полностью.');
    }

    if ($kind === 'keitaro_geo') {
        // A real geo file knows at least one of the big public resolvers.
        foreach (['8.8.8.8', '1.1.1.1', '9.9.9.9', '208.67.222.222'] as $probeIp) {
            $probe = KeitaroDb::geoLookup($path, $probeIp);
            if ($probe !== null && $probe['country_code'] !== '') {
                return;
            }
        }
        throw new RuntimeException('Гео-база не читается: файл повреждён или загружен не полностью.');
    }
    if ($kind === 'keitaro_carriers' || $kind === 'keitaro_bots') {
        if (KeitaroDb::listKind($path) !== ($kind === 'keitaro_bots' ? 'bots' : 'carriers')) {
            throw new RuntimeException('Файл базы повреждён или загружен не полностью.');
        }
        return;
    }
    if ($kind === 'ip2proxy') {
        if (!class_exists('\\IP2Proxy\\Database')) {
            throw new RuntimeException('Для IP2Proxy не установлена официальная PHP-библиотека.');
        }
        $db = new \IP2Proxy\Database($path, \IP2Proxy\Database::FILE_IO);
        $package = (int) $db->getPackageVersion();
        if ($package < 1 || $package > 12) {
            throw new RuntimeException('Неизвестная версия базы IP2Proxy.');
        }
        $db->close();
        return;
    }

    if ($kind === 'ip2location_geo' || $kind === 'ip2location_asn') {
        if (!class_exists('\\IP2Location\\Database')) {
            throw new RuntimeException('Для IP2Location не установлена официальная PHP-библиотека.');
        }
        $db = new \IP2Location\Database($path, \IP2Location\Database::FILE_IO);
        $fields = $db->getFields(true);
        if ($kind === 'ip2location_geo' && !in_array('countryCode', $fields, true)) {
            throw new RuntimeException('В IP2Location BIN отсутствует поле страны.');
        }
        if ($kind === 'ip2location_asn' && !in_array('asn', $fields, true)) {
            throw new RuntimeException('В ASN BIN отсутствует поле ASN.');
        }
        unset($db);
    }
}

function orbitraGeoFileStatus(string $path, string $expectedKind, string $displayName): string
{
    if (!is_file($path)) {
        return 'missing';
    }
    try {
        $classification = orbitraGeoClassifyFile($path, $displayName);
        if (($classification['kind'] ?? '') !== $expectedKind) {
            return 'invalid database type';
        }
        orbitraGeoValidateFile($path, $classification);
        return 'OK';
    } catch (Throwable $e) {
        return 'invalid database';
    }
}

/**
 * Verify the Sypex reader actually works: the OrbitraSxGeo class must load from
 * core/SxGeo.php and resolve a known IP (8.8.8.8 → US) against the .dat.
 * A present .dat alone proved not enough: v1.5.15 shipped a 0-byte
 * core/SxGeo.php, so every Sypex lookup was silently skipped while the
 * database looked "installed". Memoised per .dat version — the click path
 * runs this probe on every readiness check.
 */
function orbitraSypexReaderReady(string $datPath, ?string $root = null): bool
{
    static $memo = [];
    $root = $root ?: dirname(__DIR__);
    $parserPath = $root . '/core/SxGeo.php';

    if (!is_file($datPath) || !is_file($parserPath)) {
        return false;
    }

    // Key on the .dat's identity so a freshly replaced database is probed
    // again instead of inheriting the previous version's verdict.
    $key = $datPath . '|' . (filemtime($datPath) ?: 0) . '|' . (filesize($datPath) ?: 0);
    if (isset($memo[$key])) {
        return $memo[$key];
    }

    $ready = false;
    try {
        require_once $parserPath;
        if (class_exists('\\OrbitraSxGeo')) {
            // Silence warnings from a corrupt file: the probe only answers
            // yes/no and must not leak diagnostics into the click path.
            $reader = @new \OrbitraSxGeo($datPath);
            $country = @$reader->getCountry('8.8.8.8');
            $ready = is_string($country) && $country !== '';
            if (method_exists($reader, 'close')) {
                $reader->close();
            }
        }
    } catch (Throwable $e) {
        $ready = false;
    }

    $memo[$key] = $ready;
    return $ready;
}

/**
 * What Sypex knows about an IP, shaped for fillGeoData().
 *
 * Sypex is the last source in line, so it only fills gaps. Its region and city
 * are left out when an earlier source named a different country: a row must not
 * say "DE" next to "Moscow".
 *
 * @param object $reader an OrbitraSxGeo instance
 * @param string $knownCountry country already resolved, '' or 'Unknown' if none
 */
function orbitraSypexFields(object $reader, string $ip, string $knownCountry = ''): array
{
    $record = method_exists($reader, 'getCityFull') ? $reader->getCityFull($ip) : false;
    $country = (string) ($record['country']['iso'] ?? '');
    if ($country === '') {
        // A Country-only .dat has no city records.
        return ['country_code' => (string) $reader->getCountry($ip)];
    }

    $fields = ['country_code' => $country];
    if (!in_array($knownCountry, ['', 'Unknown', $country], true)) {
        return $fields;
    }
    $fields['region'] = (string) ($record['region']['name_en'] ?? '');
    $fields['city'] = (string) ($record['city']['name_en'] ?? '');
    // Without a city the coordinates are the middle of the country.
    if ($fields['city'] !== '') {
        $fields['latitude'] = $record['city']['lat'] ?? null;
        $fields['longitude'] = $record['city']['lon'] ?? null;
    }
    return $fields;
}

/**
 * Validate a provider file and replace only its own destination atomically.
 */
function orbitraGeoInstallFile(string $sourcePath, string $originalName, ?string $root = null, bool $moveSource = false): array
{
    $root = $root ?: dirname(__DIR__);
    $classification = orbitraGeoClassifyFile($sourcePath, $originalName);
    orbitraGeoValidateFile($sourcePath, $classification);

    $paths = orbitraGeoDatabasePaths($root);
    $destination = $paths[$classification['kind']] ?? null;
    if ($destination === null) {
        throw new RuntimeException('Неизвестное назначение базы данных.');
    }

    $destinationDir = dirname($destination);
    if (!is_dir($destinationDir) && !mkdir($destinationDir, 0755, true) && !is_dir($destinationDir)) {
        throw new RuntimeException('Не удалось создать каталог для базы данных.');
    }

    $staged = $destination . '.upload-' . bin2hex(random_bytes(5));
    $stagedOk = false;
    if ($moveSource) {
        $stagedOk = @rename($sourcePath, $staged);
    }
    if (!$stagedOk) {
        $stagedOk = copy($sourcePath, $staged);
    }
    if (!$stagedOk) {
        throw new RuntimeException('Не удалось сохранить файл базы данных.');
    }

    try {
        orbitraGeoValidateFile($staged, $classification);
        chmod($staged, 0644);
        if (!rename($staged, $destination)) {
            throw new RuntimeException('Не удалось активировать новую базу данных.');
        }
    } catch (Throwable $e) {
        if (is_file($staged)) {
            @unlink($staged);
        }
        throw $e;
    }

    return $classification + [
        'path' => $destination,
        'size' => filesize($destination) ?: 0,
    ];
}

/**
 * Install a database that may itself sit in a container: a gzip of one file
 * (carriers.dat.gz) or a zip holding it (the Keitaro geo zip holds a single
 * extensionless "output"). The upload button and the install-from-link button
 * both end here, so neither has to know the packing. Unpacked straight
 * through, so a ~545 MB geo base never needs more than disk, never memory.
 *
 * @return array the first installed classification (same shape as
 *               orbitraGeoInstallFile); a container with no database inside
 *               throws the classifier's own error.
 */
function orbitraGeoInstallAnyFile(string $sourcePath, string $originalName, ?string $root = null, bool $moveSource = false): array
{
    $magic = '';
    if (is_file($sourcePath) && ($fp = @fopen($sourcePath, 'rb')) !== false) {
        $magic = (string) fread($fp, 4);
        fclose($fp);
    }
    $root = $root ?: dirname(__DIR__);

    // Single gzip: unpack to a temp file and install that under the inner name.
    if (substr($magic, 0, 2) === "\x1f\x8b") {
        $gzIn = @gzopen($sourcePath, 'rb');
        $inner = tempnam(sys_get_temp_dir(), 'orbitra-geo-gz-');
        $out = $gzIn !== false && $inner !== false ? fopen($inner, 'wb') : false;
        if ($out === false) {
            if ($gzIn !== false) {
                gzclose($gzIn);
            }
            if ($inner !== false) {
                @unlink($inner);
            }
            throw new RuntimeException('Не удалось распаковать GZ архив');
        }
        try {
            $written = 0;
            while (!gzeof($gzIn)) {
                $chunk = gzread($gzIn, 1048576);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $written += strlen($chunk);
                if ($written > 3 * 1024 * 1024 * 1024) {
                    throw new RuntimeException('Файл внутри архива слишком большой.');
                }
                fwrite($out, $chunk);
            }
        } finally {
            gzclose($gzIn);
            fclose($out);
        }
        if ($moveSource) {
            @unlink($sourcePath);
        }
        try {
            return orbitraGeoInstallFile($inner, preg_replace('/\.gz$/i', '', $originalName), $root, true);
        } catch (Throwable $e) {
            @unlink($inner);
            throw $e;
        }
    }

    // Zip: try every entry that could be a database (an extensionless entry
    // may be a Keitaro container — recognised by content); install the first
    // one that classifies, and keep going like the upload path does.
    if (substr($magic, 0, 4) === "PK\x03\x04") {
        $zip = new ZipArchive;
        if ($zip->open($sourcePath) !== true) {
            throw new RuntimeException('Не удалось открыть ZIP архив');
        }
        $firstResult = null;
        $lastError = 'В архиве нет файла базы данных.';
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $entryName = (string) ($entry['name'] ?? '');
                $entryExt = strtolower(pathinfo($entryName, PATHINFO_EXTENSION));
                $maybeKeitaro = $entryExt === '' && substr($entryName, -1) !== '/';
                if (!$maybeKeitaro && !in_array($entryExt, ['dat', 'bin', 'mmdb'], true)) {
                    continue;
                }
                if ((int) ($entry['size'] ?? 0) > 3 * 1024 * 1024 * 1024) {
                    continue;
                }
                $tempPath = tempnam(sys_get_temp_dir(), 'orbitra-geo-zip-');
                $input = $zip->getStream($entryName);
                $output = $tempPath !== false ? fopen($tempPath, 'wb') : false;
                if ($input === false || $output === false) {
                    if ($input !== false) {
                        fclose($input);
                    }
                    if ($output !== false) {
                        fclose($output);
                    }
                    if ($tempPath !== false) {
                        @unlink($tempPath);
                    }
                    continue;
                }
                stream_copy_to_stream($input, $output);
                fclose($input);
                fclose($output);
                if ($maybeKeitaro && KeitaroDb::detect($tempPath) === null) {
                    @unlink($tempPath);
                    continue; // a README or licence file, not a database
                }
                try {
                    $result = orbitraGeoInstallFile($tempPath, basename($entryName), $root, true);
                    if ($firstResult === null) {
                        $firstResult = $result;
                    }
                } catch (Throwable $e) {
                    $lastError = $e->getMessage();
                    @unlink($tempPath);
                }
            }
        } finally {
            $zip->close();
            if ($moveSource) {
                @unlink($sourcePath);
            }
        }
        if ($firstResult === null) {
            throw new RuntimeException($lastError);
        }
        return $firstResult;
    }

    return orbitraGeoInstallFile($sourcePath, $originalName, $root, $moveSource);
}

/**
 * Repair the legacy uploader mistake without losing the already uploaded PX file.
 */
function orbitraGeoMigrateMisplacedProxy(?string $root = null): bool
{
    $root = $root ?: dirname(__DIR__);
    $paths = orbitraGeoDatabasePaths($root);
    $wrongPath = $paths['ip2location_geo'];
    $proxyPath = $paths['ip2proxy'];

    if (!is_file($wrongPath) || is_file($proxyPath)) {
        return false;
    }
    $header = orbitraGeoBinHeader($wrongPath);
    if (($header['product_code'] ?? null) !== 2) {
        return false;
    }

    if (!is_dir(dirname($proxyPath))) {
        mkdir(dirname($proxyPath), 0755, true);
    }
    return rename($wrongPath, $proxyPath);
}

function orbitraGeoCoordinate($value, float $minimum, float $maximum): ?float
{
    if (!is_numeric($value)) {
        return null;
    }
    $coordinate = (float) $value;
    if (!is_finite($coordinate) || $coordinate < $minimum || $coordinate > $maximum) {
        return null;
    }
    return $coordinate;
}

function orbitraLookupIp2Proxy(string $ip, ?string $root = null): array
{
    $paths = orbitraGeoDatabasePaths($root);
    $path = $paths['ip2proxy'];
    if (!is_file($path) || !class_exists('\\IP2Proxy\\Database')) {
        return [];
    }

    try {
        $db = new \IP2Proxy\Database($path, \IP2Proxy\Database::FILE_IO);
        $record = $db->lookup($ip, \IP2Proxy\Database::ALL);
        $db->close();
        return is_array($record) ? $record : [];
    } catch (Throwable $e) {
        return [];
    }
}

function orbitraLookupIp2LocationAsn(string $ip, ?string $root = null): array
{
    $paths = orbitraGeoDatabasePaths($root);
    $path = $paths['ip2location_asn'];
    if (!is_file($path) || !class_exists('\\IP2Location\\Database')) {
        return [];
    }

    try {
        $db = new \IP2Location\Database($path, \IP2Location\Database::FILE_IO);
        $record = $db->lookup($ip, \IP2Location\Database::ALL);
        unset($db);
        return is_array($record) ? $record : [];
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Country / region / city / ISP from an operator-uploaded Keitaro geo file.
 * Empty array when no such file is installed or the address is not in it.
 */
function orbitraLookupKeitaroGeo(string $ip, ?string $root = null): array
{
    $path = orbitraGeoDatabasePaths($root)['keitaro_geo'];
    if (!is_file($path)) {
        return [];
    }
    try {
        return KeitaroDb::geoLookup($path, $ip) ?? [];
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * The label of an operator-uploaded Keitaro bot list for this address
 * ("<category>,<source>"), or null. Used by CloakDetector as a blocklist hit.
 */
function orbitraLookupKeitaroBot(string $ip, ?string $root = null): ?string
{
    $path = orbitraGeoDatabasePaths($root)['keitaro_bots'];
    if (!is_file($path)) {
        return null;
    }
    try {
        $label = KeitaroDb::listLookup($path, $ip);
        return $label !== null && $label !== '' ? $label : null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Which sources can tell a mobile operator / a connection type.
 *
 *  - an IP2Location BIN that carries the fields (commercial DB with
 *    mobile carrier / usage type / net speed — the free LITE DB11 has none);
 *  - an operator-uploaded Keitaro mobile-operator list.
 *
 * Memoised: the stream filters ask this to decide between "no match" and
 * "cannot tell" (abstain), and opening the BIN to read its field list on every
 * filter would be wasted work.
 *
 * @return array{carrier:bool,connection:bool,ip2_fields:string[],keitaro:bool}
 */
function orbitraNetworkSources(?string $root = null): array
{
    static $memo = [];
    $root = $root ?: dirname(__DIR__);
    if (isset($memo[$root])) {
        return $memo[$root];
    }
    $paths = orbitraGeoDatabasePaths($root);
    $ip2Fields = [];
    $ip2Path = null;
    foreach ([$paths['ip2location_geo'], $root . '/geo/IP2LOCATION-LITE.BIN'] as $candidate) {
        if (is_file($candidate)) {
            $ip2Path = $candidate;
            break;
        }
    }
    if ($ip2Path !== null && class_exists('\\IP2Location\\Database')
        && (orbitraGeoBinHeader($ip2Path)['product_code'] ?? null) !== 2) {
        try {
            $db = new \IP2Location\Database($ip2Path, \IP2Location\Database::FILE_IO);
            $ip2Fields = array_values(array_intersect(
                ['mobileCarrierName', 'usageType', 'netSpeed'],
                (array) $db->getFields(true)
            ));
            unset($db);
        } catch (Throwable $e) {
            $ip2Fields = [];
        }
    }
    $keitaro = is_file($paths['keitaro_carriers']);

    return $memo[$root] = [
        'carrier' => $keitaro || in_array('mobileCarrierName', $ip2Fields, true),
        'connection' => $keitaro || $ip2Fields !== [],
        'ip2_fields' => $ip2Fields,
        'keitaro' => $keitaro,
    ];
}

/**
 * Mobile operator and connection type of an address.
 *
 * connection_type is one of: 'mobile' (cellular), 'wifi' (fixed broadband —
 * cable/DSL/fibre), 'dialup', 'corporate', or '' when no source can tell.
 * carrier is the operator as the source names it ("megafon_ru" from a Keitaro
 * list, "MegaFon" from IP2Location) or ''.
 *
 * @param array|null $ip2Record the IP2Location record the caller already
 *                              fetched for this address, to avoid a second lookup
 * @return array{carrier:string,connection_type:string}
 */
function orbitraLookupNetwork(string $ip, ?string $root = null, ?array $ip2Record = null): array
{
    $out = ['carrier' => '', 'connection_type' => ''];
    $sources = orbitraNetworkSources($root);
    if (!$sources['connection']) {
        return $out;
    }
    $clean = static function ($value): string {
        $value = is_string($value) ? trim($value) : '';
        $lower = strtolower($value);
        // IP2Location answers a field its file lacks with a sentence, and an
        // address it has no data for with "-".
        if ($value === '' || $value === '-' || $lower === 'n/a' || $lower === 'unknown'
            || str_contains($lower, 'unavailable') || str_contains($lower, 'not supported')
            || str_contains($lower, 'invalid ip') || str_contains($lower, 'demo version')) {
            return '';
        }
        return $value;
    };

    if ($sources['ip2_fields'] !== [] && is_array($ip2Record)) {
        $carrier = $clean($ip2Record['mobileCarrierName'] ?? '');
        $usage = strtoupper($clean($ip2Record['usageType'] ?? ''));
        $speed = strtoupper($clean($ip2Record['netSpeed'] ?? ''));
        if ($carrier !== '') {
            $out['carrier'] = $carrier;
        }
        if ($carrier !== '' || in_array('MOB', preg_split('~[/,\s]+~', $usage) ?: [], true)) {
            $out['connection_type'] = 'mobile';
        } elseif ($speed === 'DIAL') {
            $out['connection_type'] = 'dialup';
        } elseif ($speed === 'COMP' || $speed === 'T1') {
            $out['connection_type'] = 'corporate';
        } elseif ($speed === 'DSL') {
            $out['connection_type'] = 'wifi';
        }
    }

    if ($sources['keitaro'] && $out['carrier'] === '') {
        try {
            $label = KeitaroDb::listLookup(orbitraGeoDatabasePaths($root)['keitaro_carriers'], $ip);
        } catch (Throwable $e) {
            $label = null;
        }
        if ($label !== null && $label !== '') {
            $out['carrier'] = $label;
            $out['connection_type'] = 'mobile';
        } elseif ($out['connection_type'] === '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            // The list covers IPv4 only: an IPv4 address outside every
            // operator range is fixed-line; an IPv6 one stays undetermined.
            $out['connection_type'] = 'wifi';
        }
    }

    return $out;
}

/**
 * Check which geo targeting capabilities are available.
 * Memoised per root directory to avoid multiple file checks.
 *
 * @param string|null $root Base directory, defaults to parent of core/.
 * @return array ['country' => bool, 'asn' => bool, 'proxy' => bool, 'files' => string[]]
 */
function orbitraGeoTargetingReady(?string $root = null): array
{
    static $memo = [];
    $root = $root ?: dirname(__DIR__);

    if (isset($memo[$root])) {
        return $memo[$root];
    }

    $paths = orbitraGeoDatabasePaths($root);

    $files = [];

    // Country targeting: at least one of IP2Location DB11 or MaxMind City
    $countryReady = false;
    $ip2locPath = $paths['ip2location_geo'];
    $maxmindPath = $paths['maxmind_city'];
    $sypexPath = $paths['sypex_city'];

    foreach ([
        [$ip2locPath, 'ip2location_geo', 'IP2LOCATION-LITE-DB11.BIN'],
        [$maxmindPath, 'maxmind_city', 'GeoLite2-City.mmdb'],
        [$sypexPath, 'sypex_city', 'SxGeoCity.dat']
    ] as $check) {
        [$path, $kind, $name] = $check;
        if (orbitraGeoFileStatus($path, $kind, $name) !== 'OK') {
            continue;
        }
        // A valid-looking Sypex .dat is not enough: the tracker reads it
        // through core/SxGeo.php, so the reader class must load and resolve
        // a lookup. With an empty parser the database sat there unused.
        if ($kind === 'sypex_city' && !orbitraSypexReaderReady($path, $root)) {
            continue;
        }
        $countryReady = true;
        $files[] = $path;
        break;
    }

    // ASN targeting: either IP2Location ASN or MaxMind ASN
    $asnReady = false;
    $asnPath = $paths['ip2location_asn'];
    $maxmindAsnPath = $paths['maxmind_asn'];

    foreach ([
        [$asnPath, 'ip2location_asn', 'IP2LOCATION-LITE-ASN.BIN'],
        [$maxmindAsnPath, 'maxmind_asn', 'GeoLite2-ASN.mmdb']
    ] as $check) {
        [$path, $kind, $name] = $check;
        if (orbitraGeoFileStatus($path, $kind, $name) === 'OK') {
            $asnReady = true;
            $files[] = $path;
            break;
        }
    }

    // Proxy detection: IP2Proxy PX12
    $proxyPath = $paths['ip2proxy'];
    $proxyReady = orbitraGeoFileStatus($proxyPath, 'ip2proxy', 'IP2PROXY-LITE-PX12.BIN') === 'OK';
    if ($proxyReady) {
        $files[] = $proxyPath;
    }

    $memo[$root] = [
        'country' => $countryReady,
        'asn' => $asnReady,
        'proxy' => $proxyReady,
        'files' => $files
    ];

    return $memo[$root];
}

// ═══════════════════════════════════════════════════════════════════════════
// Updaters. The same code serves the panel's update buttons (api.php), the
// installer, the monthly cron and the post-git-pull self-heal — one place to
// get the timeouts and the non-fatal error handling right.
//
// sypexgeo.net is sometimes slow or unreachable from hosting networks, so a
// failed download returns a result array instead of throwing: installing the
// tracker must never fail because of a geo database (TZ_LOGS_GEO_STREAMS §2).

require_once __DIR__ . '/shell.php';

const ORBITRA_SYPEX_ZIP_URL = 'https://sypexgeo.net/files/SxGeoCity_utf8.zip';

/** Is any provider database installed and non-empty? */
function orbitraGeoDatabasesInstalled(?string $root = null): bool
{
    foreach (orbitraGeoDatabasePaths($root) as $path) {
        if (is_file($path) && (filesize($path) ?: 0) > 1024) {
            return true;
        }
    }
    return false;
}

/**
 * GET a URL into memory with a bounded timeout; null on any failure.
 */
function orbitraGeoFetch(string $url, int $timeout = 60): ?string
{
    if (!function_exists('curl_init')) {
        return null;
    }
    // TLS is verified unconditionally. This runs in the installer and the
    // monthly cron (both CLI) and from the panel; skipping peer verification
    // on CLI would let a man-in-the-middle serve a tampered geo database.
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'Orbitra-Tracker',
    ]);
    $data = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return (is_string($data) && $httpCode === 200) ? $data : null;
}

/**
 * GET a URL straight into a temporary file — for databases far too large to
 * hold in memory (a Keitaro geo archive is ~200 MB against a 128M default
 * memory_limit). Same TLS stance as orbitraGeoFetch().
 *
 * @return array{path:string,bytes:int,error:?string} error set when nothing
 *         was downloaded; on error the temporary file (if any) is removed.
 */
function orbitraGeoDownloadFile(string $url, int $timeout = 900, int $maxBytes = 3 * 1024 * 1024 * 1024): array
{
    $out = ['path' => '', 'bytes' => 0, 'error' => null];
    if (!function_exists('curl_init')) {
        $out['error'] = 'curl is not available';
        return $out;
    }
    if (!filter_var($url, FILTER_VALIDATE_URL)
        || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
        $out['error'] = 'not an http(s) URL';
        return $out;
    }
    $temp = tempnam(sys_get_temp_dir(), 'orbitra-geo-download-');
    $fp = $temp === false ? false : fopen($temp, 'wb');
    if ($fp === false) {
        if ($temp !== false) {
            @unlink($temp);
        }
        $out['error'] = 'could not create a temporary file';
        return $out;
    }
    // Count as we stream so a huge or endless response cannot fill the disk.
    $written = 0;
    $tooBig = false;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'Orbitra-Tracker',
        CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($fp, &$written, &$tooBig, $maxBytes): int {
            if ($tooBig) {
                return 0; // stop the transfer
            }
            $written += strlen($chunk);
            if ($written > $maxBytes) {
                $tooBig = true;
                return 0;
            }
            return fwrite($fp, $chunk);
        },
    ]);
    curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    fclose($fp);
    if ($tooBig) {
        @unlink($temp);
        $out['error'] = 'the file is larger than the limit';
        return $out;
    }
    if ($httpCode !== 200 || $written < 1) {
        @unlink($temp);
        $out['error'] = $curlError !== '' ? $curlError : 'HTTP ' . $httpCode;
        return $out;
    }
    $out['path'] = $temp;
    $out['bytes'] = $written;
    return $out;
}

/**
 * Install/update the free Sypex Geo City database (country / region / city).
 * No account or key: download the zip, extract SxGeoCity.dat, then verify the
 * whole chain — the reader class must load from core/SxGeo.php (shipped in
 * the repository, patched for PHP 8) and a probe lookup must actually
 * resolve. The install only counts when the probe passes.
 *
 * $fetch is injectable so tests run against a fixture zip without network.
 *
 * @param callable|null $fetch fn(string $url): ?string
 * @return array{ok: bool, message: string, path?: string}
 */
function orbitraUpdateSypex(?string $root = null, ?callable $fetch = null, int $timeout = 60): array
{
    $root = $root ?: dirname(__DIR__);
    $fetch = $fetch ?: static fn (string $url): ?string => orbitraGeoFetch($url, $timeout);
    $geoDir = $root . '/var/geoip/SxGeoCity';
    $tempDir = null;

    try {
        if (!is_dir($geoDir) && !mkdir($geoDir, 0777, true) && !is_dir($geoDir)) {
            throw new RuntimeException('Не удалось создать каталог ' . $geoDir);
        }

        $zipData = $fetch(ORBITRA_SYPEX_ZIP_URL);
        if (!is_string($zipData) || $zipData === '') {
            throw new RuntimeException('Не удалось скачать архив базы от Sypex (sypexgeo.net недоступен или медленный). Повторите позже или загрузите базу вручную в настройках.');
        }
        $zipFile = $geoDir . '/SxGeoCity_utf8.zip';
        if (file_put_contents($zipFile, $zipData) === false) {
            throw new RuntimeException('Не удалось сохранить архив базы: ' . $zipFile);
        }

        $zip = new ZipArchive;
        if ($zip->open($zipFile) !== true) {
            throw new RuntimeException('Не удалось открыть скачанный архив Sypex.');
        }
        $tempDir = sys_get_temp_dir() . '/orbitra_sypex_' . bin2hex(random_bytes(6));
        if (!mkdir($tempDir, 0755, true)) {
            $zip->close();
            throw new RuntimeException('Не удалось создать временный каталог для распаковки.');
        }
        $zip->extractTo($tempDir);
        $zip->close();
        @unlink($zipFile);

        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tempDir, FilesystemIterator::SKIP_DOTS)
        );
        $datPath = null;
        foreach ($iter as $file) {
            if ($file->isFile() && $file->getFilename() === 'SxGeoCity.dat') {
                $datPath = $file->getPathname();
                break;
            }
        }
        if ($datPath === null || filesize($datPath) < 1024) {
            throw new RuntimeException('В архиве Sypex не найден SxGeoCity.dat.');
        }
        $destDat = $geoDir . '/SxGeoCity.dat';
        $staged = $destDat . '.tmp-' . bin2hex(random_bytes(4));
        if (!copy($datPath, $staged) || !rename($staged, $destDat)) {
            if (is_file($staged)) {
                @unlink($staged);
            }
            throw new RuntimeException('Не удалось сохранить SxGeoCity.dat в ' . $geoDir);
        }
        @chmod($destDat, 0644);

        // The repository ships the reader itself (core/SxGeo.php — Sypex Geo
        // API 2.2.3, BSD, patched for PHP 8): the vendor DB archive carries
        // only SxGeoCity.dat. Keep a copy-from-archive fallback in case the
        // vendor bundle ever ships a reader again. Install it whenever the
        // file is missing or empty: a 0-byte stub passes file_exists() but
        // silently kills every Sypex lookup.
        $parserPath = $root . '/core/SxGeo.php';
        if (!file_exists($parserPath) || (filesize($parserPath) ?: 0) === 0) {
            foreach ($iter as $file) {
                if ($file->isFile() && $file->getFilename() === 'SxGeo.php') {
                    // Under our own class name: PHP landings bring their own SxGeo.
                    $reader = (string) file_get_contents($file->getPathname());
                    @file_put_contents($parserPath, preg_replace('/^class SxGeo\b/m', 'class OrbitraSxGeo', $reader));
                    break;
                }
            }
        }

        // Sanity check before declaring victory: the reader must load and
        // resolve a known IP (8.8.8.8 is expected to be US). A corrupt .dat
        // or a broken parser would otherwise leave geo "installed" while
        // every lookup still fails.
        $classUsable = false;
        $sanityOk = false;
        if (is_file($parserPath)) {
            try {
                require_once $parserPath;
                if (class_exists('\\OrbitraSxGeo')) {
                    $classUsable = true;
                    $probe = new \OrbitraSxGeo($destDat);
                    $country = @$probe->getCountry('8.8.8.8');
                    $sanityOk = is_string($country) && $country !== '';
                    if (method_exists($probe, 'close')) {
                        $probe->close();
                    }
                }
            } catch (Throwable $e) {
                $sanityOk = false;
            }
        }
        if (!$sanityOk) {
            // Drop the freshly installed .dat so the installer's
            // `test -s SxGeoCity.dat` and the readiness probe report
            // "not installed" honestly instead of a silent no-op geo.
            @unlink($destDat);
            if (!$classUsable) {
                // A parser that fails to load would break the click path too
                // (require_once of a broken file is fatal there). The reader
                // is version-controlled, so removing a broken copy is safe:
                // git brings it back on the next pull.
                @unlink($parserPath);
            }
            throw new RuntimeException('База Sypex скачана, но не прошла проверку чтения (класс OrbitraSxGeo не загрузился или getCountry(8.8.8.8) не вернул страну). Загруженные файлы удалены — повторите обновление позже.');
        }

        return ['ok' => true, 'message' => 'База Sypex успешно обновлена', 'path' => $destDat];
    } catch (Throwable $e) {
        return ['ok' => false, 'message' => $e->getMessage()];
    } finally {
        if (is_string($tempDir) && is_dir($tempDir)) {
            orbitraRemoveDirectory($tempDir);
        }
    }
}

/**
 * Download and activate a MaxMind GeoLite2 edition (Basic-auth permalink that
 * redirects to Cloudflare R2 — FOLLOWLOCATION is mandatory since 2024).
 *
 * @return array{ok: bool, message: string}
 */
function orbitraUpdateMaxMind(string $editionId, string $accountId, string $licenseKey, ?string $root = null, int $timeout = 300): array
{
    $root = $root ?: dirname(__DIR__);
    $tmpArchive = sys_get_temp_dir() . '/orbitra-' . strtolower($editionId) . '-' . bin2hex(random_bytes(6)) . '.tar.gz';
    try {
        $url = "https://download.maxmind.com/geoip/databases/{$editionId}/download?suffix=tar.gz";
        $ch = curl_init($url);
        $fp = @fopen($tmpArchive, 'wb');
        if ($fp === false) {
            throw new RuntimeException('Не удалось создать временный файл для загрузки MaxMind.');
        }
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fp,
            CURLOPT_HEADER => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERPWD => $accountId . ':' . $licenseKey,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'Orbitra-Tracker',
        ]);
        $downloadOk = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        fclose($fp);

        if ($downloadOk === false || $httpCode !== 200 || !is_file($tmpArchive) || filesize($tmpArchive) <= 1024) {
            $details = $curlError !== '' ? " cURL: {$curlError}" : '';
            throw new RuntimeException("Failed to download {$editionId}. HTTP Code: {$httpCode}. Check your Account ID, License Key and outbound HTTPS access.{$details}");
        }

        $dbFileName = $editionId . '.mmdb';
        $destPath = $root . '/geo/' . $dbFileName;
        if (!is_dir($root . '/geo') && !mkdir($root . '/geo', 0755, true) && !is_dir($root . '/geo')) {
            throw new RuntimeException('Не удалось создать каталог geo.');
        }

        $ref = new ReflectionClass('\PharData');
        $p = $ref->newInstance($tmpArchive);
        $extracted = false;
        foreach (new RecursiveIteratorIterator($p) as $file) {
            if ($file->getFilename() === $dbFileName) {
                $tmpDestPath = $destPath . '.tmp-' . bin2hex(random_bytes(4));
                if (copy($file->getPathname(), $tmpDestPath) && filesize($tmpDestPath) > 1024) {
                    chmod($tmpDestPath, 0644);
                    $extracted = rename($tmpDestPath, $destPath);
                }
                if (is_file($tmpDestPath)) {
                    @unlink($tmpDestPath);
                }
                break;
            }
        }
        if (!$extracted) {
            throw new RuntimeException("Failed to find {$dbFileName} in downloaded archive");
        }
        return ['ok' => true, 'message' => "База MaxMind {$editionId} успешно обновлена", 'path' => $destPath];
    } catch (Throwable $e) {
        return ['ok' => false, 'message' => $e->getMessage()];
    } finally {
        if (is_file($tmpArchive)) {
            @unlink($tmpArchive);
        }
    }
}

/**
 * Download and activate an IP2Location / IP2Proxy package. The endpoint
 * answers with a small HTML error page (not a ZIP) on a bad token or an
 * exhausted quota — hence the explicit ZIP check.
 *
 * @return array{ok: bool, message: string}
 */
function orbitraUpdateIp2(string $variant, string $kind, string $token, ?string $root = null, int $timeout = 600): array
{
    $root = $root ?: dirname(__DIR__);
    $tmpArchive = sys_get_temp_dir() . '/orbitra-ip2-' . bin2hex(random_bytes(6)) . '.zip';
    try {
        $url = 'https://www.ip2location.com/download?' . http_build_query(['token' => $token, 'file' => $variant]);
        $ch = curl_init($url);
        $fp = @fopen($tmpArchive, 'wb');
        if ($fp === false) {
            throw new RuntimeException('Не удалось создать временный файл для загрузки. Проверьте права на запись в ' . sys_get_temp_dir());
        }
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fp,
            CURLOPT_HEADER => 0,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'Orbitra-Tracker',
        ]);
        $downloadOk = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        fclose($fp);

        if ($downloadOk === false || $httpCode !== 200 || !is_file($tmpArchive) || filesize($tmpArchive) <= 1024) {
            $details = $curlError !== '' ? ' cURL: ' . $curlError : '';
            throw new RuntimeException("Не удалось скачать {$variant}. Проверьте токен и квоту IP2Location.{$details}");
        }

        $zip = new ZipArchive;
        if ($zip->open($tmpArchive) !== true) {
            throw new RuntimeException('Архив IP2Location не является корректным ZIP. Возможно, исчерпана квота скачиваний.');
        }
        $installed = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = (string) $zip->getNameIndex($i);
            if (strtolower(pathinfo($entryName, PATHINFO_EXTENSION)) !== 'bin') {
                continue;
            }
            $input = $zip->getStream($entryName);
            $tempPath = tempnam(sys_get_temp_dir(), 'orbitra-ip2-bin-');
            $output = $tempPath !== false ? fopen($tempPath, 'wb') : false;
            if ($input === false || $output === false) {
                if (is_resource($input)) {
                    fclose($input);
                }
                throw new RuntimeException('Не удалось распаковать BIN из архива.');
            }
            stream_copy_to_stream($input, $output);
            fclose($input);
            fclose($output);

            try {
                $classification = orbitraGeoClassifyFile($tempPath, basename($entryName));
                if ($classification['kind'] !== $kind) {
                    throw new RuntimeException('Полученный BIN имеет неожиданный тип: ' . $classification['kind']);
                }
                $installed = orbitraGeoInstallFile($tempPath, basename($entryName), $root, true);
            } finally {
                if (is_file($tempPath)) {
                    @unlink($tempPath);
                }
            }
            break;
        }
        $zip->close();

        if ($installed === null) {
            throw new RuntimeException('В скачанном архиве не найден BIN.');
        }
        return ['ok' => true, 'message' => "База {$installed['label']} успешно обновлена ({$variant})", 'path' => $installed['path']];
    } catch (Throwable $e) {
        return ['ok' => false, 'message' => 'Ошибка установки: ' . $e->getMessage()];
    } finally {
        if (is_file($tmpArchive)) {
            @unlink($tmpArchive);
        }
    }
}
