<?php

/**
 * Super Duper Tracking Control
 *
 * Zentrale Oberfläche für alle Tracking-Ausschlüsse (IP, User-Agent,
 * URL-Parameter), ein Dev/Live-Modus pro Website, wiederverwendbare Vorlagen
 * und die rückwirkende Bereinigung bereits erfasster Besuche.
 *
 * Teil der Super Duper Marketing Suite, läuft aber EIGENSTÄNDIG (keine
 * Abhängigkeit von SudumaCore, keine Lizenz nötig).
 *
 * @link    https://superduperplugins.ch
 * @author  Super Duper Plugins
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Piwik\Plugins\SudumaTrackingControl;

use Piwik\Common;
use Piwik\Db;
use Piwik\DbHelper;
use Piwik\Plugin;

class SudumaTrackingControl extends Plugin
{
    /** Muss das Plugin im Tracker laden (für den Dev-Modus-Ausschluss). */
    public function isTrackerPlugin(): bool
    {
        return true;
    }

    public function registerEvents(): array
    {
        return [
            'AssetManager.getStylesheetFiles' => 'getStylesheetFiles',
            'AssetManager.getJavaScriptFiles' => 'getJavaScriptFiles',
            'Tracker.isExcludedVisit'         => 'onIsExcludedVisit',
        ];
    }

    /**
     * Dev-Modus: Tracking-Anfragen für Websites im Modus „Entwicklung" werden
     * server-seitig ausgeschlossen. Komplett defensiv — ein Fehler hier darf
     * NIE das Tracking abbrechen.
     *
     * @param bool $excluded by-ref
     */
    public function onIsExcludedVisit(&$excluded, $request): void
    {
        // Tracking-Test: läuft ein (vom Superuser gestarteter, max. 5 Min gültiger)
        // Test, wird GAR NICHTS ausgeschlossen. Bewusst ohne IP-/Token-Bedingung —
        // bei Dual-Stack (IPv4 + IPv6), Proxy oder Consent-nach-Navigieren passt
        // weder die gespeicherte IP noch der URL-Marker zuverlässig. So wird der
        // Treffer des Kunden im Testfenster garantiert erfasst (IP-/Dev-Ausschluss
        // umgangen); danach läuft der Bypass automatisch ab.
        try {
            if (Storage::getTestBypass() !== null) {
                $excluded = false;
                return;
            }
        } catch (\Throwable $e) {
            // ignorieren
        }

        if ($excluded) {
            return;
        }
        try {
            $idSite = (int) $request->getIdSite();
            if ($idSite > 0 && Storage::isSiteInDevMode($idSite)) {
                $excluded = true;
            }
        } catch (\Throwable $e) {
            // Tracking niemals wegen uns abbrechen.
        }
    }

    /**
     * @param array<int, string> $stylesheets
     */
    public function getStylesheetFiles(array &$stylesheets): void
    {
        $stylesheets[] = 'plugins/SudumaTrackingControl/stylesheets/trackingcontrol.less';
    }

    /**
     * @param array<int, string> $jsFiles
     */
    public function getJavaScriptFiles(array &$jsFiles): void
    {
        $jsFiles[] = 'plugins/SudumaTrackingControl/javascripts/trackingcontrol.js';
    }

    public function install(): void
    {
        DbHelper::createTable('suduma_tracking_profile', '
            `idprofile` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(190) NOT NULL,
            `rules` TEXT NOT NULL,
            `created` DATETIME NOT NULL,
            `updated` DATETIME NULL,
            PRIMARY KEY (`idprofile`)
        ');

        DbHelper::createTable('suduma_tracking_site_mode', '
            `idsite` INT UNSIGNED NOT NULL,
            `mode` VARCHAR(10) NOT NULL DEFAULT \'live\',
            `updated` DATETIME NULL,
            PRIMARY KEY (`idsite`)
        ');

        DbHelper::createTable('suduma_tracking_audit', '
            `idaudit` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `login` VARCHAR(100) NOT NULL,
            `action` VARCHAR(40) NOT NULL,
            `details` TEXT NULL,
            `created` DATETIME NOT NULL,
            PRIMARY KEY (`idaudit`)
        ');
    }

    public function uninstall(): void
    {
        foreach (['suduma_tracking_profile', 'suduma_tracking_site_mode', 'suduma_tracking_audit'] as $table) {
            Db::exec('DROP TABLE IF EXISTS ' . Common::prefixTable($table));
        }
    }
}
