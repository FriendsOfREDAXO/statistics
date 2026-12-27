<?php

namespace AndiLeni\Statistics;

use DateTime;
use DateTimeImmutable;
use DeviceDetector\Cache\StaticCache;
use DeviceDetector\ClientHints;
use DeviceDetector\DeviceDetector;
use DeviceDetector\Yaml\Symfony as DeviceDetectorSymfonyYamlParser;
use rex;
use rex_addon;
use rex_addon_interface;
use rex_sql;
use InvalidArgumentException;
use rex_sql_exception;
use Exception;
use GeoIp2\Database\Reader;
use rex_logger;
use Matomo\Network\IP;

/**
 * Main class to handle saving of page visitors.
 * Performs checks to decide if visit should be ignored
 *
 */
class Visit
{

    public static function anonymizeIpAddress(string $ipAddress): string
    {
        if (filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ipAddress);
            if (4 === count($parts)) {
                $parts[3] = '0';
                return implode('.', $parts);
            }

            return '0.0.0.0';
        }

        if (filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = inet_pton($ipAddress);
            if (false !== $packed) {
                $masked = substr($packed, 0, 8) . str_repeat("\0", 8);
                $expanded = inet_ntop($masked);
                if (false !== $expanded) {
                    return strtolower($expanded);
                }
            }

            return '::';
        }

        return '0.0.0.0';
    }

    const IGNORE_WHEN_STARTS = [
        '/robots.txt',
        '/sitemap.xml',
    ];

    const IGNORE_WHEN_CONTAINS = [
        'rex_version=1',
        'search_it_build_index',
        'rex-api-call',
        'apple-touch',
        '/.env',
        '/.htaccess',
        '/dump.sql',
        '/db.sql',
        '/backup.sql',
        '/database.sql',
    ];

    const IGNORE_PATH_CONTAINS = [
        '/wp-login.php',
        '/wp-json',
        '/wp-config',
        '/wp-admin',
        '/wp-includes/',
        '/wp-content/',
        '/xmlrpc.php',
        '/wlwmanifest.xml',
        '/wordpress',
        '/drupal',
        '/joomla',
        '/magento',
        '/prestashop',
        '/typo3',
        '/shopware',
        '/administrator',
        '/admin/login',
        '/adminer',
        '/adminer.php',
        '/phpmyadmin',
        '/phpmyadmin2',
        '/pma',
        '/dbadmin',
        '/myadmin',
        '/webadmin',
        '/mysql',
        '/phpinfo.php',
        '/server-status',
        '/server-info',
        '/cgi-bin/',
        '/webmail',
        '/roundcube',
        '/vendor/phpunit',
        '/.git/',
    ];

    const IGNORE_PATH_STARTS = [
        '/wp-',
        '/wordpress',
        '/administrator',
        '/admin/',
        '//',
    ];

    const IGNORE_WHEN_ENDS = [
        '.css',
        '.js',
        '.php',
        '.json',
        '.xml',
        '.yml',
        '.save',
        '.env',
        '.sql',
        '.htaccess',
        '.ini',
        '.log',
        '.bak',
        '.old',
        '.zip',
        '.tar.gz',
        '.7z',
        'favicon.ico',
        'apple-touch-icon.png',
        'apple-touch-icon-precomposed.png',
        '.well-known/security.txt',
        '.css.map',
        '.js.map',
    ];

    const IGNORE_UA = [
        'REDAXO',
    ];

    const BOTIPS = [
        // Live/Bing/MSN
        '64.4.0.0/18',
        '65.52.0.0/14',
        '157.54.0.0/15',
        '157.56.0.0/14',
        '157.60.0.0/16',
        '207.46.0.0/16',
        '207.68.128.0/18',
        '207.68.192.0/20',
        '131.253.26.0/20',
        '131.253.24.0/20',
        // Yahoo
        '72.30.198.0/20',
        '72.30.196.0/20',
        '98.137.207.0/20',
        // Chinese bot hammering websites
        '1.202.218.8',
        // google
        '216.239.32.0/19',
        '64.233.160.0/19',
        '66.249.80.0/20',
        '72.14.192.0/18',
        '209.85.128.0/17',
        '66.102.0.0/20',
        '74.125.0.0/16',
        '64.18.0.0/20',
        '207.126.144.0/20',
        '173.194.0.0/16',
    ];


    private DateTimeImmutable $datetime_now;

    private rex_addon_interface $addon;

    private string $clientIPAddress;

    private string $url;

    private string $userAgent;

    public DeviceDetector $DeviceDetector;

    private string $browser = 'Undefiniert';

    private string $os = 'Undefiniert';

    private string $osVer = 'Undefiniert';

    private string $device_type = 'Undefiniert';

    private string $brand = 'Undefiniert';

    private string $model = 'Undefiniert';

    private string $domain = '';

    private string $token = '';

    private string $httpStatus = '';

    private string $country = '';


    /**
     * 
     * 
     * @param string $clientIPAddress 
     * @param string $url 
     * @param string $userAgent 
     * @param string $domain 
     * @param string $token
     * @return void 
     * @throws InvalidArgumentException 
     */
    public function __construct(string $clientIPAddress, string $url, string $userAgent, string $domain, string $token, string $httpStatus)
    {
        $this->addon = rex_addon::get('statistics');
        $this->clientIPAddress = $clientIPAddress;
        $this->url = $url;
        $this->datetime_now = new DateTimeImmutable();
        $this->userAgent = $userAgent;
        $this->domain = $domain;
        $this->token = $token;
        $this->httpStatus = $httpStatus;
    }



    /**
     * 
     * 
     * @return bool 
     * @throws InvalidArgumentException 
     */
    public function shouldIgnore(): bool
    {
        // check if visit should be ignored
        $ignored_paths = $this->addon->getConfig('statistics_ignored_paths');
        $ignored_ips = $this->addon->getConfig('statistics_ignored_ips');
        $ignored_regex = $this->addon->getConfig('pagestats_ignored_regex');
        $ignored_path_contains = $this->addon->getConfig('statistics_ignored_path_contains');
        $ignored_path_ends = $this->addon->getConfig('statistics_ignored_path_ends');
        $normalizedUrl = strtolower(trim($this->url));
        $normalizedPath = $this->normalizePathFromUrl($this->url);

        foreach (self::IGNORE_PATH_STARTS as $prefix) {
            if (str_starts_with($normalizedPath, $prefix)) {
                return true;
            }
        }

        foreach (self::IGNORE_PATH_CONTAINS as $needle) {
            if (str_contains($normalizedPath, $needle)) {
                return true;
            }
        }

        /**
         * check bot ips
         * adapted from: https://github.com/matomo-org/matomo/blob/5.x-dev/core/Tracker/VisitExcluded.php
         */
        $ip = IP::fromStringIP($this->clientIPAddress);

        if ($this->isChromeDataSaverUsed($ip)) {
            $isInRanges = false;
        } else {
            $isInRanges = $ip->isInRanges(self::BOTIPS);
        }

        if ($isInRanges) {
            return true;
        }

        // check own ignored ips
        if (trim((string) $ignored_ips) !== '') {
            $ignored_ips = explode("\n", str_replace("\r", "", $ignored_ips));

            foreach ($ignored_ips as $ip) {
                if (str_starts_with($this->clientIPAddress, $ip)) {
                    return true;
                }
            }
        }

        if (trim((string) $ignored_paths) !== '') {
            $ignored_paths = explode("\n", str_replace("\r", "", $ignored_paths));

            foreach ($ignored_paths as $path) {
                $path = strtolower(trim((string) $path));
                if ('' !== $path && (str_starts_with($normalizedUrl, $path) || str_starts_with($normalizedPath, $path))) {
                    return true;
                }
            }
        }

        if (trim((string) $ignored_path_contains) !== '') {
            $ignored_path_contains = explode("\n", str_replace("\r", "", $ignored_path_contains));

            foreach ($ignored_path_contains as $rule) {
                $rule = strtolower(trim((string) $rule));
                if ('' !== $rule && (str_contains($normalizedUrl, $rule) || str_contains($normalizedPath, $rule))) {
                    return true;
                }
            }
        }

        if (trim((string) $ignored_path_ends) !== '') {
            $ignored_path_ends = explode("\n", str_replace("\r", "", $ignored_path_ends));

            foreach ($ignored_path_ends as $rule) {
                $rule = strtolower(trim((string) $rule));
                if ('' !== $rule && (str_ends_with($normalizedUrl, $rule) || str_ends_with($normalizedPath, $rule))) {
                    return true;
                }
            }
        }

        foreach (self::IGNORE_WHEN_ENDS as $el) {
            $el = strtolower($el);
            if (str_ends_with($normalizedUrl, $el) || str_ends_with($normalizedPath, $el)) {
                return true;
            }
        }

        foreach (self::IGNORE_WHEN_STARTS as $el) {
            $el = strtolower($el);
            if (str_starts_with($normalizedUrl, $el) || str_starts_with($normalizedPath, $el)) {
                return true;
            }
        }

        foreach (self::IGNORE_WHEN_CONTAINS as $el) {
            $el = strtolower($el);
            if (str_contains($normalizedUrl, $el) || str_contains($normalizedPath, $el)) {
                return true;
            }
        }

        if (trim((string) $ignored_regex) !== '') {
            $ignored_regex = explode("\n", str_replace("\r", "", $ignored_regex));

            foreach ($ignored_regex as $regex) {
                $regex = trim((string) $regex);
                if ('' === $regex) {
                    continue;
                }

                if ($this->matchesIgnoredRegex($regex, $this->url)) {
                    return true;
                }
            }
        }

        // check special user agents which should be ignored
        foreach (self::IGNORE_UA as $el) {
            if (str_starts_with($this->userAgent, $el)) {
                return true;
            }
        }


        return false;
    }

    private function matchesIgnoredRegex(string $regex, string $subject): bool
    {
        $result = $this->safePregMatch($regex, $subject);
        if (1 === $result) {
            return true;
        }

        // Fallback: Treat invalid regex rules as literal snippets to avoid log spam.
        if (false === $result) {
            $literalPattern = '~' . preg_quote($regex, '~') . '~';

            return 1 === $this->safePregMatch($literalPattern, $subject);
        }

        return false;
    }

    private function safePregMatch(string $pattern, string $subject): int|false
    {
        $hadWarning = false;

        set_error_handler(static function () use (&$hadWarning): bool {
            $hadWarning = true;

            return true;
        });

        try {
            $result = preg_match($pattern, $subject);
        } finally {
            restore_error_handler();
        }

        if ($hadWarning || false === $result) {
            return false;
        }

        return $result;
    }

    private function normalizePathFromUrl(string $rawUrl): string
    {
        $rawUrl = trim($rawUrl);
        if ('' === $rawUrl) {
            return '/';
        }

        $path = '';
        if (str_contains($rawUrl, '://')) {
            $path = (string) parse_url($rawUrl, PHP_URL_PATH);
        } else {
            $firstSlashPosition = strpos($rawUrl, '/');
            if (false !== $firstSlashPosition) {
                $path = substr($rawUrl, $firstSlashPosition);
            }
        }

        if ('' === $path) {
            $path = '/';
        }

        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }

        return strtolower($path);
    }

    public function isChromeDataSaverUsed(IP $ip): bool
    {
        // see https://github.com/piwik/piwik/issues/7733
        $httpVia = rex_server('HTTP_VIA', 'string', '');

        return '' !== $httpVia
            && false !== strpos(strtolower($httpVia), 'chrome-compression-proxy')
            && $ip->isInRanges(self::BOTIPS);
    }


    /**
     * 
     * 
     * @return void 
     * @throws InvalidArgumentException 
     * @throws rex_sql_exception 
     */
    public function persist(): void
    {
        $this->getCountry();

        $clientInfo = $this->DeviceDetector->getClient();
        $osInfo = $this->DeviceDetector->getOs();
        $deviceInfo = $this->DeviceDetector->getDeviceName();
        $brandInfo = $this->DeviceDetector->getBrandName();
        $modelInfo = $this->DeviceDetector->getModel();

        $this->browser = $clientInfo['name'] ?? 'Undefiniert';
        $this->os = $osInfo['name'] ?? 'Undefiniert';
        $this->osVer = $osInfo['version'] ?? 'Undefiniert';
        $this->device_type = trim($deviceInfo) != '' ? ucfirst($deviceInfo) : 'Undefiniert';
        $this->brand = trim($brandInfo) != '' ? ucfirst($brandInfo) : 'Undefiniert';
        $this->model = trim($modelInfo) != '' ? ucfirst($modelInfo) : 'Undefiniert';

        $counterRows = [
            ['type' => 'browser', 'name' => $this->browser],
            ['type' => 'os', 'name' => $this->os . ' ' . $this->osVer],
            ['type' => 'browsertype', 'name' => $this->device_type],
            ['type' => 'brand', 'name' => $this->brand],
            ['type' => 'model', 'name' => $this->brand . ' - ' . $this->model],
            ['type' => 'hour', 'name' => $this->datetime_now->format('H')],
            ['type' => 'weekday', 'name' => $this->datetime_now->format('N')],
            ['type' => 'country', 'name' => $this->country],
        ];

        $this->incrementCounterRows(rex::getTable('pagestats_data'), $counterRows);

        $this->incrementCounterRow(
            rex::getTable('pagestats_visits_per_day'),
            [
                'date' => $this->datetime_now->format('Y-m-d'),
                'domain' => $this->domain,
            ]
        );
    }


    /**
     * 
     * 
     * @return void 
     * @throws InvalidArgumentException 
     * @throws rex_sql_exception 
     */
    public function updateVisitsPerUrl(): void
    {
        $this->incrementCounterRow(
            rex::getTable('pagestats_visits_per_url'),
            [
                'hash' => md5($this->datetime_now->format('Y-m-d') . $this->url),
                'date' => $this->datetime_now->format('Y-m-d'),
                'url' => $this->url,
                'url_hash' => md5($this->url),
            ]
        );


        // save url http status
        $hash = md5($this->url);

        $this->executeWriteWithRetry(
            'insert into ' . rex::getTable('pagestats_urlstatus') . ' (hash, url, status) values (:hash, :url, :status) on duplicate key update status = values(status);',
            [
                ':hash' => $hash,
                ':url' => $this->url,
                ':status' => $this->httpStatus,
            ]
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function executeWriteWithRetry(string $query, array $params = []): void
    {
        $maxAttempts = 3;

        for ($attempt = 1; $attempt <= $maxAttempts; ++$attempt) {
            try {
                $sql = rex_sql::factory();
                $sql->setQuery($query, $params);

                return;
            } catch (rex_sql_exception $e) {
                // A lost database connection (e.g. "MySQL server has gone away")
                // can occur at RESPONSE_SHUTDOWN when the connection timed out
                // (wait_timeout) while the page was being delivered. The deferred
                // statistics write is non-critical and must never surface as a
                // fatal request error. Retrying cannot recover a dead connection,
                // so we log it and stop instead of re-throwing.
                if ($this->isLostConnectionException($e)) {
                    rex_logger::logException($e);

                    return;
                }

                $isLockConflict = $this->isRetryableLockException($e);

                if (!$isLockConflict) {
                    throw $e;
                }

                if ($attempt === $maxAttempts) {
                    // Statistik-Tracking darf bei kurzfristigen Lock-Konflikten den Request nicht abbrechen.
                    return;
                }

                usleep(50_000 * $attempt);
            }
        }
    }

    private function isRetryableLockException(rex_sql_exception $exception): bool
    {
        $errorCode = $exception->getErrorCode();

        return 1205 === $errorCode || 1213 === $errorCode;
    }

    /**
     * Detects a lost database connection: MySQL error 2006 ("server has gone
     * away") or 2013 ("Lost connection to MySQL server during query").
     *
     * These happen when the connection was closed (e.g. wait_timeout) before the
     * deferred statistics write in RESPONSE_SHUTDOWN runs. The same dead
     * connection cannot be reused, so callers treat it as non-fatal to avoid
     * aborting an already delivered request.
     */
    private function isLostConnectionException(rex_sql_exception $exception): bool
    {
        return in_array($exception->getErrorCode(), [2006, 2013], true);
    }


    public function getCountry(): void
    {
        $this->country = "Unbekannt";

        $databasePath = $this->addon->getDataPath("ip2geo.mmdb");

        // The geo database is optional: it is downloaded on demand and can be
        // missing entirely. Without this guard the Reader constructor throws an
        // uncaught InvalidArgumentException, which aborts persist() before any
        // counter is written, so visits and device data are lost silently.
        if (!is_readable($databasePath)) {
            return;
        }

        try {
            $cityDbReader = new Reader($databasePath);
            $record = $cityDbReader->country($this->clientIPAddress);
            $this->country = (string) ($record->country->name ?? 'Unbekannt');
        } catch (\GeoIp2\Exception\AddressNotFoundException $e) {
            $this->country = "Unbekannt";
        } catch (\MaxMind\Db\Reader\InvalidDatabaseException $e) {
            rex_logger::logException($e);
        } catch (\Throwable $e) {
            // A broken or truncated database must not cost us the whole visit.
            rex_logger::logException($e);
        }
    }


    /**
     * 
     * 
     * @return void 
     * @throws InvalidArgumentException 
     * @throws rex_sql_exception 
     */
    public function persistVisitor(): void
    {
        $this->incrementCounterRow(
            rex::getTable('pagestats_visitors_per_day'),
            [
                'date' => $this->datetime_now->format('Y-m-d'),
                'domain' => $this->domain,
            ]
        );
    }

    /**
     * Tracks unique visitor sessions per URL and day.
     * A token can contribute at most once per URL and day.
     */
    public function persistVisitorPerUrl(): void
    {
        if ('' === $this->token) {
            return;
        }

        $hash = hash('sha1', $this->datetime_now->format('Y-m-d') . '|' . $this->url . '|' . $this->token);
        $sql = rex_sql::factory();

        $sqlInsert = 'INSERT INTO ' . rex::getTable('pagestats_visitors_per_url') . ' (hash,date,url,url_hash,count) VALUES '
            . '(:hash,:date,:url,:url_hash,1) '
            . 'ON DUPLICATE KEY UPDATE count = count;';

        $sql->setQuery($sqlInsert, [
            ':hash' => $hash,
            ':date' => $this->datetime_now->format('Y-m-d'),
            ':url' => $this->url,
            ':url_hash' => md5($this->url),
        ]);
    }


    /**
     *
     *
     * @return bool
     * @throws InvalidArgumentException
     * @throws rex_sql_exception
     */
    public function shouldSaveVisit(): bool
    {
        $save_visit = true;

        $hash_string = $this->token . $this->url;
        $hash = hash('sha1', $hash_string);

        $sql = rex_sql::factory();
        $sql->setTable(rex::getTable('pagestats_hash'));
        $sql->setWhere("hash = :hash LIMIT 1", ['hash' => $hash]);
        $sql->select();

        if ($sql->getRows() == 1) {
            $origin = new DateTime((string) $sql->getValue('datetime'));
            $target = new DateTime();
            $interval = $origin->diff($target);
            $minute_diff = $interval->i + ($interval->h * 60) + ($interval->d * 3600) + ($interval->m * 43800) + ($interval->y * 525599);

            // hash was found, if last visit < 'statistics_visit_duration' min save visit
            $max_visit_length = intval($this->addon->getConfig('statistics_visit_duration'));

            // if visit is not older than 'statistics_visit_duration' do not save visit
            if ($minute_diff <= $max_visit_length) {
                $save_visit = false;
            }
        }

        if ($save_visit) {
            // insert hash with current datetime if not found or update if found in database
            $sql = rex_sql::factory();
            $sql->setTable(rex::getTable('pagestats_hash'));
            $sql->setValue('hash', $hash);
            $sql->setValue('datetime', $this->datetime_now->format('Y-m-d H:i:s'));
            $sql->insertOrUpdate();
        }


        return $save_visit;
    }


    /**
     *
     *
     * @return bool
     * @throws InvalidArgumentException
     * @throws rex_sql_exception
     */
    public function shouldSaveVisitor(): bool
    {
        $save_visitor = true;

        $anonymizedClientIp = self::anonymizeIpAddress($this->clientIPAddress);
        $hash_string = $anonymizedClientIp . $this->userAgent;
        $hash = hash('sha1', $hash_string);

        $sql = rex_sql::factory();
        $sql->setTable(rex::getTable('pagestats_hash'));
        $sql->setWhere("hash = :hash LIMIT 1", ['hash' => $hash]);
        $sql->select();

        if ($sql->getRows() == 1) {
            $origin = new DateTime((string) $sql->getValue('datetime'));
            $today = new DateTime('today midnight');

            // hash was found and last visit was today, do not save visitor
            if ($origin->format('d.m.Y') == $today->format('d.m.Y')) {
                $save_visitor = false;
            }
        }

        if ($save_visitor) {
            // insert hash with current datetime if not found or update if found in database
            $today = new DateTime('today midnight');
            $sql = rex_sql::factory();
            $sql->setTable(rex::getTable('pagestats_hash'));
            $sql->setValue('hash', $hash);
            $sql->setValue('datetime', $today->format('Y-m-d H:i:s'));
            $sql->insertOrUpdate();
        }

        return $save_visitor;
    }


    /**
     *
     *
     * @return void
     * @throws Exception
     */
    public function parseUA(): void
    {
        $cache = new StaticCache();
        $clientHints = ClientHints::factory(self::buildClientHintsServerBag());
        $this->DeviceDetector = new DeviceDetector($this->userAgent, $clientHints);
        // $this->DeviceDetector = new DeviceDetector($this->userAgent);
        $this->DeviceDetector->setYamlParser(new DeviceDetectorSymfonyYamlParser());
        $this->DeviceDetector->setCache($cache);
        $this->DeviceDetector->parse();
    }

    /**
     * @return array<string, string>
     */
    private static function buildClientHintsServerBag(): array
    {
        $keys = [
            'HTTP_USER_AGENT',
            'HTTP_SEC_CH_UA',
            'HTTP_SEC_CH_UA_MOBILE',
            'HTTP_SEC_CH_UA_PLATFORM',
            'HTTP_SEC_CH_UA_PLATFORM_VERSION',
            'HTTP_SEC_CH_UA_MODEL',
            'HTTP_SEC_CH_UA_FULL_VERSION',
            'HTTP_SEC_CH_UA_FULL_VERSION_LIST',
            'HTTP_SEC_CH_UA_ARCH',
            'HTTP_SEC_CH_UA_BITNESS',
        ];

        $server = [];

        foreach ($keys as $key) {
            $value = rex_server($key, 'string', '');
            if ('' !== $value) {
                $server[$key] = $value;
            }
        }

        return $server;
    }


    /**
     *
     *
     * @return void
     * @throws InvalidArgumentException
     * @throws rex_sql_exception
     */
    public function saveBot(): void
    {
        $botInfo = $this->DeviceDetector->getBot();

        $botname = $botInfo['name'] ?? '-';
        $botcategory = $botInfo['category'] ?? '-';
        $botproducer = $botInfo['producer']['name'] ?? '-';

        $this->incrementCounterRow(
            rex::getTable('pagestats_bot'),
            [
                'name' => $botname,
                'category' => $botcategory,
                'producer' => $botproducer,
            ]
        );
    }


    /**
     *
     *
     * @return void
     * @throws InvalidArgumentException
     * @throws rex_sql_exception
     */
    public function saveCrawlerDetect(string $name): void
    {
        $this->incrementCounterRow(
            rex::getTable('pagestats_bot'),
            [
                'name' => $name,
                'category' => 'Crawler',
                'producer' => '-',
            ]
        );
    }


    /**
     *
     *
     * @param string $referer
     * @return void
     * @throws InvalidArgumentException
     * @throws rex_sql_exception
     */
    public function saveReferer(string $referer): void
    {
        $this->incrementCounterRow(
            rex::getTable('pagestats_referer'),
            [
                'hash' => md5($this->datetime_now->format('Y-m-d') . $referer),
                'referer' => $referer,
                'referer_hash' => md5($referer),
                'date' => $this->datetime_now->format('Y-m-d'),
            ]
        );
    }

    /**
     * @param array<string, scalar|null> $keyValues
     */
    private function incrementCounterRow(string $table, array $keyValues): void
    {
        $this->incrementCounterRows($table, [$keyValues]);
    }

    /**
     * @param list<array<string, scalar|null>> $rows
     */
    private function incrementCounterRows(string $table, array $rows): void
    {
        if ([] === $rows) {
            return;
        }

        $columns = array_keys($rows[0]);
        $params = [];
        $valueGroups = [];

        foreach ($rows as $index => $row) {
            $rowPlaceholders = [];
            foreach ($columns as $column) {
                $placeholder = ':' . $column . '_' . $index;
                $rowPlaceholders[] = $placeholder;
                $params[$placeholder] = $row[$column] ?? null;
            }
            $valueGroups[] = '(' . implode(',', $rowPlaceholders) . ',1)';
        }

        $query = 'INSERT INTO ' . $table
            . ' (' . implode(',', $columns) . ',count) VALUES '
            . implode(',', $valueGroups)
            . ' ON DUPLICATE KEY UPDATE count = count + 1;';

        $this->executeWriteWithRetry($query, $params);
    }


    /**
     * 
     * 
     * @return bool 
     */
    public function isBot(): bool
    {
        return $this->DeviceDetector->isBot();
    }

    public function setUrl(string $url): void
    {
        $this->url = $url;
    }

    public function getUrl(): string
    {
        return $this->url;
    }


    /**
     * 
     * 
     * @param string $url 
     * @return string 
     */
    public static function removeUrlParameters(string $url): string
    {
        $url = strtok($url, '?');

        if ($url === false) {
            return '/';
        }

        return $url;
    }
}
