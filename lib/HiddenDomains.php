<?php

namespace AndiLeni\Statistics;

use rex_addon;
use rex_sql;

/**
 * Domains aus der Einstellung "statistics_hidden_domains", die in den Auswertungen ausgeblendet werden.
 *
 * Erfasst wird weiterhin alles; gefiltert wird nur beim Lesen. Tabellen mit Spalte `domain`
 * werden über die Domain gefiltert, URL-Tabellen über den Präfix "host/", weil getrackte URLs
 * als Host + Request-URI gespeichert werden (siehe boot.php).
 *
 * Tabellen ohne Domain-Bezug (pagestats_data, pagestats_referer, Medien, Events) lassen sich
 * nicht filtern.
 */
final class HiddenDomains
{
    private static ?string $cachedRaw = null;

    /** @var list<string> */
    private static array $cachedDomains = [];

    /**
     * @return list<string>
     */
    public static function get(): array
    {
        $raw = (string) rex_addon::get('statistics')->getConfig('statistics_hidden_domains', '');

        if ($raw !== self::$cachedRaw) {
            self::$cachedRaw = $raw;
            self::$cachedDomains = self::parse($raw);
        }

        return self::$cachedDomains;
    }

    /**
     * Eine Domain pro Zeile (Komma geht auch). Schema, Pfad, Port und Groß-/Kleinschreibung
     * werden ignoriert, damit "https://Test.example.de/" dasselbe meint wie "test.example.de".
     *
     * @return list<string>
     */
    public static function parse(string $raw): array
    {
        $domains = [];

        foreach (preg_split('/[\r\n,]+/', $raw) ?: [] as $entry) {
            $domain = strtolower(trim($entry));
            $domain = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $domain);
            $domain = explode('/', $domain, 2)[0];
            $domain = (string) preg_replace('/:\d+$/', '', $domain);
            $domain = rtrim($domain, '.');

            if ('' !== $domain) {
                $domains[$domain] = true;
            }
        }

        return array_keys($domains);
    }

    /**
     * Ausgeblendete Domains samt Schreibweise mit Schlusspunkt ("example.de."), die
     * rex_request::getHost() bei entsprechenden Aufrufen so liefert und die so gespeichert ist.
     *
     * @return list<string>
     */
    private static function getWithVariants(): array
    {
        $variants = [];
        foreach (self::get() as $domain) {
            $variants[] = $domain;
            $variants[] = $domain . '.';
        }

        return $variants;
    }

    /**
     * Bedingung für Tabellen mit Domain-Spalte, ohne führendes WHERE/AND; leer, wenn nichts ausgeblendet ist.
     */
    public static function domainCondition(string $column = 'domain'): string
    {
        $domains = self::getWithVariants();
        if ([] === $domains) {
            return '';
        }

        return $column . ' NOT IN (' . rex_sql::factory()->in($domains) . ')';
    }

    /**
     * Bedingung für Tabellen mit getrackter URL (Host + Request-URI), ohne führendes WHERE/AND;
     * leer, wenn nichts ausgeblendet ist.
     */
    public static function urlCondition(string $column = 'url'): string
    {
        $domains = self::getWithVariants();
        if ([] === $domains) {
            return '';
        }

        $sql = rex_sql::factory();
        $conditions = [];
        foreach ($domains as $domain) {
            $conditions[] = $column . ' NOT LIKE ' . $sql->escape($sql->escapeLikeWildcards($domain) . '/%');
        }

        return implode(' AND ', $conditions);
    }

    public static function andDomain(string $column = 'domain'): string
    {
        return self::prefix(' AND ', self::domainCondition($column));
    }

    public static function whereDomain(string $column = 'domain'): string
    {
        return self::prefix(' WHERE ', self::domainCondition($column));
    }

    public static function andUrl(string $column = 'url'): string
    {
        return self::prefix(' AND ', self::urlCondition($column));
    }

    private static function prefix(string $keyword, string $condition): string
    {
        return '' === $condition ? '' : $keyword . $condition;
    }
}
