<?php

/**
 * Super Duper Tracking Control
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Piwik\Plugins\SudumaTrackingControl;

use Piwik\Common;
use Piwik\Date;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Option;

/**
 * Datenzugriff für Site-Modi (Dev/Live), Vorlagen/Profile und das Audit-Log.
 * `ensureTables()` heilt fehlende Tabellen selbst (OPcache-/Upgrade-robust).
 */
class Storage
{
    private static bool $ensured = false;

    /** Per-Request-Cache der Dev-Modus-Websites (Tracker-Performance). */
    private static ?array $devSites = null;

    /** Option-Schlüssel des kurzlebigen Tracking-Test-Tokens. */
    private const TEST_OPTION = 'SudumaTrackingControl_testBypass';

    /** Option-Schlüssel der gespeicherten Tracking-Auswahl (Baukasten). */
    private const TRACK_OPTION = 'SudumaTrackingControl_trackingOptions';

    /**
     * Speichert die gewählte Tracking-Konfiguration (Baukasten): cookies (=cookielos),
     * dnt, consent. Dient als Grundlage für die Consent-Mode-Texte.
     *
     * @param array<string, mixed> $opts
     */
    public static function setTrackingOptions(array $opts): void
    {
        try {
            Option::set(self::TRACK_OPTION, (string) json_encode([
                'cookies' => !empty($opts['cookies']),
                'dnt'     => !empty($opts['dnt']),
                'consent' => !empty($opts['consent']),
            ]));
        } catch (\Throwable $e) {
            // ignorieren
        }
    }

    /**
     * Gespeicherte Tracking-Auswahl (mit sicheren Defaults).
     *
     * @return array{cookies: bool, dnt: bool, consent: bool}
     */
    public static function getTrackingOptions(): array
    {
        try {
            $raw = Option::get(self::TRACK_OPTION);
            if ($raw) {
                $d = json_decode((string) $raw, true);
                if (is_array($d)) {
                    return [
                        'cookies' => !empty($d['cookies']),
                        'dnt'     => !empty($d['dnt']),
                        'consent' => !empty($d['consent']),
                    ];
                }
            }
        } catch (\Throwable $e) {
            // Defaults unten
        }

        return ['cookies' => false, 'dnt' => false, 'consent' => false];
    }

    /**
     * Setzt den Test-Bypass: Treffer mit diesem Token in der URL ODER von dieser
     * IP werden für die Testdauer nicht ausgeschlossen. `start` merkt den Beginn
     * des Tests, damit die Prüfung „neuer Treffer seit Teststart" erkennt.
     * Autoload, damit der Tracker es ohne Extra-Query aus dem Options-Bundle liest.
     */
    public static function setTestBypass(string $token, string $ip, int $expiresTs, int $startTs = 0, int $baselineId = 0, int $baselineCount = 0): void
    {
        try {
            Option::set(
                self::TEST_OPTION,
                json_encode([
                    'token'    => $token,
                    'ip'       => $ip,
                    'exp'      => $expiresTs,
                    'start'    => $startTs ?: time(),
                    'baseline' => $baselineId,
                    'bcount'   => $baselineCount,
                ]),
                1
            );
        } catch (\Throwable $e) {
            // ignorieren
        }
    }

    /**
     * Aktiver Test-Bypass {token, ip, start, baseline, bcount} oder null (auch null
     * wenn abgelaufen). `baseline` = höchste idVisit, `bcount` = Anzahl Besuche
     * heute — beide beim Teststart, für die Erkennung „neuer Treffer seit Start".
     *
     * @return array{token: string, ip: string, start: int, baseline: int, bcount: int}|null
     */
    public static function getTestBypass(): ?array
    {
        try {
            $raw = Option::get(self::TEST_OPTION);
            if (!$raw) {
                return null;
            }
            $d = json_decode((string) $raw, true);
            if (!is_array($d) || (int) ($d['exp'] ?? 0) < time()) {
                return null;
            }
            return [
                'token'    => (string) ($d['token'] ?? ''),
                'ip'       => (string) ($d['ip'] ?? ''),
                'start'    => (int) ($d['start'] ?? 0),
                'baseline' => (int) ($d['baseline'] ?? 0),
                'bcount'   => (int) ($d['bcount'] ?? 0),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function clearTestBypass(): void
    {
        try {
            Option::delete(self::TEST_OPTION);
        } catch (\Throwable $e) {
            // ignorieren
        }
    }

    /**
     * Tracker-Pfad: ist diese Website im Modus „Entwicklung"? Bewusst OHNE
     * ensureTables (Performance + Tracker-Kontext) — wirft die Abfrage (Tabelle
     * fehlt), behandelt der Aufrufer das als „nicht ausgeschlossen".
     */
    public static function isSiteInDevMode(int $idSite): bool
    {
        if (self::$devSites === null) {
            self::$devSites = [];
            $rows = Db::fetchAll('SELECT idsite FROM ' . self::table('site_mode') . " WHERE mode = 'dev'");
            foreach ($rows as $row) {
                self::$devSites[(int) $row['idsite']] = true;
            }
        }

        return isset(self::$devSites[$idSite]);
    }

    /** @return array<int, string> idsite => mode */
    public static function getAllSiteModes(): array
    {
        self::ensureTables();
        $out  = [];
        $rows = Db::fetchAll('SELECT idsite, mode FROM ' . self::table('site_mode'));
        foreach ($rows as $row) {
            $out[(int) $row['idsite']] = (string) $row['mode'];
        }

        return $out;
    }

    public static function setSiteMode(int $idSite, string $mode): void
    {
        self::ensureTables();
        $mode = $mode === 'dev' ? 'dev' : 'live';
        Db::query(
            'INSERT INTO ' . self::table('site_mode') . ' (idsite, mode, updated) VALUES (?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE mode = ?, updated = ?',
            [$idSite, $mode, self::now(), $mode, self::now()]
        );
        self::$devSites = null;
    }

    /** @return array<int, array<string, mixed>> */
    public static function getProfiles(): array
    {
        self::ensureTables();
        $rows = Db::fetchAll('SELECT * FROM ' . self::table('profile') . ' ORDER BY name ASC');
        foreach ($rows as &$row) {
            $row['rules'] = self::decodeRules((string) $row['rules']);
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public static function getProfile(int $idProfile): ?array
    {
        self::ensureTables();
        $row = Db::fetchRow('SELECT * FROM ' . self::table('profile') . ' WHERE idprofile = ?', [$idProfile]);
        if (!$row) {
            return null;
        }
        $row['rules'] = self::decodeRules((string) $row['rules']);

        return $row;
    }

    /**
     * @param array<string, mixed> $rules
     */
    public static function saveProfile(string $name, array $rules, int $idProfile = 0): int
    {
        self::ensureTables();
        $json = (string) json_encode($rules);

        if ($idProfile > 0) {
            Db::query(
                'UPDATE ' . self::table('profile') . ' SET name = ?, rules = ?, updated = ? WHERE idprofile = ?',
                [$name, $json, self::now(), $idProfile]
            );

            return $idProfile;
        }

        Db::query(
            'INSERT INTO ' . self::table('profile') . ' (name, rules, created) VALUES (?, ?, ?)',
            [$name, $json, self::now()]
        );

        return (int) Db::get()->lastInsertId();
    }

    public static function deleteProfile(int $idProfile): void
    {
        self::ensureTables();
        Db::query('DELETE FROM ' . self::table('profile') . ' WHERE idprofile = ?', [$idProfile]);
    }

    public static function addAudit(string $login, string $action, string $details): void
    {
        self::ensureTables();
        Db::query(
            'INSERT INTO ' . self::table('audit') . ' (login, action, details, created) VALUES (?, ?, ?, ?)',
            [$login, $action, $details, self::now()]
        );
    }

    /** @return array<int, array<string, mixed>> */
    public static function getAudit(int $limit = 50): array
    {
        self::ensureTables();

        return Db::fetchAll(
            'SELECT * FROM ' . self::table('audit') . ' ORDER BY idaudit DESC LIMIT ' . (int) $limit
        );
    }

    // -- intern ------------------------------------------------------------

    /** @return array<string, mixed> */
    private static function decodeRules(string $json): array
    {
        $rules = json_decode($json, true);

        return is_array($rules) ? $rules : [];
    }

    private static function table(string $short): string
    {
        return Common::prefixTable('suduma_tracking_' . $short);
    }

    private static function now(): string
    {
        return Date::now()->getDatetime();
    }

    /**
     * Legt fehlende Tabellen idempotent nach (information_schema-Check), damit
     * die UI auch nach einem Upgrade/OPcache-Hänger nie an einer fehlenden
     * Tabelle scheitert. Läuft höchstens einmal pro Request.
     */
    private static function ensureTables(): void
    {
        if (self::$ensured) {
            return;
        }
        self::$ensured = true;

        $defs = [
            'suduma_tracking_profile' => '
                `idprofile` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `name` VARCHAR(190) NOT NULL,
                `rules` TEXT NOT NULL,
                `created` DATETIME NOT NULL,
                `updated` DATETIME NULL,
                PRIMARY KEY (`idprofile`)',
            'suduma_tracking_site_mode' => '
                `idsite` INT UNSIGNED NOT NULL,
                `mode` VARCHAR(10) NOT NULL DEFAULT \'live\',
                `updated` DATETIME NULL,
                PRIMARY KEY (`idsite`)',
            'suduma_tracking_audit' => '
                `idaudit` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `login` VARCHAR(100) NOT NULL,
                `action` VARCHAR(40) NOT NULL,
                `details` TEXT NULL,
                `created` DATETIME NOT NULL,
                PRIMARY KEY (`idaudit`)',
        ];

        foreach ($defs as $name => $ddl) {
            $exists = Db::fetchOne(
                'SELECT COUNT(*) FROM information_schema.tables'
                . ' WHERE table_schema = DATABASE() AND table_name = ?',
                [Common::prefixTable($name)]
            );
            if (!$exists) {
                DbHelper::createTable($name, $ddl);
            }
        }
    }
}
