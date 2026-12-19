<?php

/**
 * Super Duper Tracking Control
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Piwik\Plugins\SudumaTrackingControl;

use Piwik\Access;
use Piwik\Common;
use Piwik\Container\StaticContainer;
use Piwik\Date;
use Piwik\IP;
use Piwik\Nonce;
use Piwik\Piwik;
use Piwik\Plugin\ControllerAdmin;
use Piwik\Plugin\Manager;
use Piwik\Plugins\Live\API as LiveAPI;
use Piwik\Plugins\PrivacyManager\Config as PrivacyConfig;
use Piwik\Plugins\PrivacyManager\Model\DataSubjects;
use Piwik\Plugins\SitesManager\API as SitesManagerAPI;
use Piwik\Plugins\SitesManager\SitesManager;
use Piwik\Plugins\VisitsSummary\API as VisitsSummaryAPI;
use Piwik\SettingsPiwik;
use Piwik\Tracker\Cache as TrackerCache;
use Piwik\View;

/**
 * Admin-Seite „Tracking-Kontrolle": Ausschlüsse, Dev/Live-Modus, Vorlagen und
 * die rückwirkende Bereinigung an einem Ort.
 *
 * Jede schreibende Aktion ist defensiv (Superuser-Check + Nonce im try/catch
 * \Throwable) — nie eine Fehlerseite. Die Löschung zusätzlich mit Pflicht-
 * Bestätigung + Audit-Log abgesichert.
 */
class Controller extends ControllerAdmin
{
    private const NONCE_ID    = 'SudumaTrackingControl.save';
    private const MAX_BATCHES  = 50;
    private const BATCH        = 1000;

    /** URL-Marker (Query) des Test-Treffers — zum Erkennen + gezielten Bereinigen. */
    public const TEST_MARKER = 'suduma_test';

    public function index(): string
    {
        $this->checkAccess();
        $isSuper = Piwik::hasUserSuperUserAccess();

        $view = new View('@SudumaTrackingControl/index');
        $view->isSuper   = $isSuper;
        $view->optOutUrl = SettingsPiwik::getPiwikUrl() . 'index.php?module=CoreAdminHome&action=optOut&language=' . Common::getRequestVar('language', 'en', 'string');
        $view->nonce     = Nonce::getNonce(self::NONCE_ID);
        $view->saved     = Common::getRequestVar('saved', 0, 'int') === 1;
        $view->cleaned   = Common::getRequestVar('cleaned', -1, 'int');

        // Für ALLE (Superuser + Site-Admin): Tracking-Test braucht Matomo-URL + Website-Liste.
        $view->matomoUrl = rtrim(SettingsPiwik::getPiwikUrl(), '/') . '/';
        $view->testSites = $this->testSites();

        if ($isSuper) {
            // Voller Funktionsumfang (global + alle Websites + Vorlagen + Bereinigung).
            $sm = SitesManagerAPI::getInstance();
            $view->excludedIps         = (string) $sm->getExcludedIpsGlobal();
            $view->excludedUserAgents  = (string) $sm->getExcludedUserAgentsGlobal();
            $view->excludedQueryParams = (string) $sm->getExcludedQueryParametersGlobal();
            $view->myIp                = $this->detectIp();
            $view->privateRanges       = '10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,127.0.0.1,::1';
            $view->botPreset           = 'bot,spider,crawl,slurp,scanner,monitor,headless';
            $view->sites               = $this->sites();
            $view->siteModes           = Storage::getAllSiteModes();
            $view->profiles            = Storage::getProfiles();
            $view->audit               = Storage::getAudit(30);
            $view->trackingOptions     = Storage::getTrackingOptions();
            try {
                $pc = new PrivacyConfig();
                $view->anonEnabled = (bool) $pc->ipAnonymizerEnabled;
                $view->anonMask    = (int) $pc->ipAddressMaskLength;
            } catch (\Throwable $e) {
                $view->anonEnabled = false;
                $view->anonMask    = 2;
            }
        } else {
            // Site-Admin (nur bei aktivem SudumaCore): NUR die eigenen Websites,
            // pro Website Dev/Live + Ausschlüsse. Kein Global, keine Löschung.
            $view->mySites = $this->mySitesWithSettings();
        }

        $this->setBasicVariablesView($view);

        return $view->render();
    }

    /** Globale Ausschlüsse speichern (IP, User-Agent, URL-Parameter). */
    public function save(): void
    {
        Piwik::checkUserHasSuperUserAccess();
        try {
            Nonce::checkNonce(self::NONCE_ID, Common::getRequestVar('nonce', '', 'string'));
            $sm = SitesManagerAPI::getInstance();
            $sm->setGlobalExcludedIps($this->cleanList(Common::getRequestVar('excludedIps', '', 'string')));
            $sm->setGlobalExcludedUserAgents($this->cleanList(Common::getRequestVar('excludedUserAgents', '', 'string')));
            $this->setGlobalQueryParams($sm, $this->cleanList(Common::getRequestVar('excludedQueryParams', '', 'string')));
            // Tracker-Cache frischen → geänderte/gelöschte Ausschlüsse wirken sofort
            // (ohne manuelles core:clear-caches).
            TrackerCache::deleteTrackerCache();
            Storage::addAudit(Piwik::getCurrentUserLogin(), 'exclusions', 'Globale Ausschlüsse aktualisiert');
        } catch (\Throwable $e) {
            // Sicherheitsnetz.
        }
        $this->redirectToIndex('SudumaTrackingControl', 'index', null, null, null, ['saved' => 1]);
    }

    /** IP-Anonymisierung (Matomo PrivacyManager) — global, superuser-only. */
    public function saveAnonymization(): void
    {
        Piwik::checkUserHasSuperUserAccess();
        try {
            Nonce::checkNonce(self::NONCE_ID, Common::getRequestVar('nonce', '', 'string'));

            $mask = Common::getRequestVar('anonMask', 2, 'int');
            $mask = max(1, min(4, $mask));

            $pc = new PrivacyConfig();
            $pc->ipAnonymizerEnabled = Common::getRequestVar('anonEnabled', 0, 'int') === 1;
            $pc->ipAddressMaskLength = $mask;
            TrackerCache::deleteTrackerCache();

            Storage::addAudit(
                Piwik::getCurrentUserLogin(),
                'anonymize',
                sprintf('IP-Anonymisierung: %s, %d Byte(s)', $pc->ipAnonymizerEnabled ? 'an' : 'aus', $mask)
            );
        } catch (\Throwable $e) {
            // Sicherheitsnetz.
        }
        $this->redirectToIndex('SudumaTrackingControl', 'index', null, null, null, ['saved' => 1]);
    }

    /**
     * Site-Admin-Pfad (nur bei aktivem SudumaCore): speichert Modus + Ausschlüsse
     * für EINE Website. `updateSite` verlangt Admin-Recht für genau diese Site —
     * ein Kunde kann also nur seine eigene(n) Website(s) ändern. Benannte
     * Argumente, damit kein `updateSite`-Parameter verwechselt wird.
     */
    public function saveSite(): void
    {
        $idSite = Common::getRequestVar('idSite', 0, 'int');
        try {
            Piwik::checkUserHasAdminAccess($idSite);
            Nonce::checkNonce(self::NONCE_ID, Common::getRequestVar('nonce', '', 'string'));

            $mode = Common::getRequestVar('mode', 'live', 'string') === 'dev' ? 'dev' : 'live';
            Storage::setSiteMode($idSite, $mode);

            SitesManagerAPI::getInstance()->updateSite(
                $idSite,
                excludedIps: $this->cleanList(Common::getRequestVar('excludedIps', '', 'string')),
                excludedQueryParameters: $this->cleanList(Common::getRequestVar('excludedQueryParams', '', 'string')),
                excludedUserAgents: $this->cleanList(Common::getRequestVar('excludedUserAgents', '', 'string'))
            );

            TrackerCache::deleteTrackerCache();
            Storage::addAudit(Piwik::getCurrentUserLogin(), 'site', sprintf('Website %d: Modus/Ausschlüsse aktualisiert', $idSite));
        } catch (\Throwable $e) {
            // Sicherheitsnetz.
        }
        $this->redirectToIndex('SudumaTrackingControl', 'index', null, null, null, ['saved' => 1]);
    }

    /** Dev/Live-Modus je Website speichern. */
    public function saveModes(): void
    {
        Piwik::checkUserHasSuperUserAccess();
        try {
            Nonce::checkNonce(self::NONCE_ID, Common::getRequestVar('nonce', '', 'string'));
            $modes = Common::getRequestVar('mode', [], 'array');
            foreach ($this->sites() as $site) {
                $idSite = (int) $site['idsite'];
                $mode   = isset($modes[$idSite]) && (string) $modes[$idSite] === 'dev' ? 'dev' : 'live';
                Storage::setSiteMode($idSite, $mode);
            }
            Storage::addAudit(Piwik::getCurrentUserLogin(), 'mode', 'Umgebungs-Modus aktualisiert');
        } catch (\Throwable $e) {
            // Sicherheitsnetz.
        }
        $this->redirectToIndex('SudumaTrackingControl', 'index', null, null, null, ['saved' => 1]);
    }

    /** Vorlage/Profil anlegen oder aktualisieren. */
    public function saveProfile(): void
    {
        Piwik::checkUserHasSuperUserAccess();
        try {
            Nonce::checkNonce(self::NONCE_ID, Common::getRequestVar('nonce', '', 'string'));
            $name = trim(Common::unsanitizeInputValue(Common::getRequestVar('profile_name', '', 'string')));
            if ($name !== '') {
                $rules = [
                    'ips'          => $this->cleanList(Common::getRequestVar('profile_ips', '', 'string')),
                    'userAgents'   => $this->cleanList(Common::getRequestVar('profile_userAgents', '', 'string')),
                    'queryParams'  => $this->cleanList(Common::getRequestVar('profile_queryParams', '', 'string')),
                ];
                Storage::saveProfile($name, $rules, Common::getRequestVar('profile_id', 0, 'int'));
                Storage::addAudit(Piwik::getCurrentUserLogin(), 'profile', 'Vorlage gespeichert: ' . $name);
            }
        } catch (\Throwable $e) {
            // Sicherheitsnetz.
        }
        $this->redirectToIndex('SudumaTrackingControl', 'index', null, null, null, ['saved' => 1]);
    }

    /** Vorlage löschen. */
    public function deleteProfile(): void
    {
        Piwik::checkUserHasSuperUserAccess();
        try {
            Nonce::checkNonce(self::NONCE_ID, Common::getRequestVar('nonce', '', 'string'));
            $id = Common::getRequestVar('profile_id', 0, 'int');
            if ($id > 0) {
                Storage::deleteProfile($id);
            }
        } catch (\Throwable $e) {
            // Sicherheitsnetz.
        }
        $this->redirectToIndex('SudumaTrackingControl', 'index', null, null, null, ['saved' => 1]);
    }

    /** Vorlage auf die globalen Ausschlüsse anwenden (mischt hinzu). */
    public function applyProfile(): void
    {
        Piwik::checkUserHasSuperUserAccess();
        try {
            Nonce::checkNonce(self::NONCE_ID, Common::getRequestVar('nonce', '', 'string'));
            $profile = Storage::getProfile(Common::getRequestVar('profile_id', 0, 'int'));
            if ($profile !== null) {
                $rules = is_array($profile['rules']) ? $profile['rules'] : [];
                $sm    = SitesManagerAPI::getInstance();
                $sm->setGlobalExcludedIps($this->mergeList((string) $sm->getExcludedIpsGlobal(), (string) ($rules['ips'] ?? '')));
                $sm->setGlobalExcludedUserAgents($this->mergeList((string) $sm->getExcludedUserAgentsGlobal(), (string) ($rules['userAgents'] ?? '')));
                $this->setGlobalQueryParams($sm, $this->mergeList((string) $sm->getExcludedQueryParametersGlobal(), (string) ($rules['queryParams'] ?? '')));
                TrackerCache::deleteTrackerCache();
                Storage::addAudit(Piwik::getCurrentUserLogin(), 'apply', 'Vorlage angewendet: ' . (string) $profile['name']);
            }
        } catch (\Throwable $e) {
            // Sicherheitsnetz.
        }
        $this->redirectToIndex('SudumaTrackingControl', 'index', null, null, null, ['saved' => 1]);
    }

    /**
     * Vorschau der Bereinigung (AJAX): wie viele Besuche trifft das Segment?
     * Nur Lesezugriff, defensiv — gibt eine reine Zahl als Text zurück.
     */
    public function previewCleanup(): string
    {
        Piwik::checkUserHasSuperUserAccess();
        try {
            $idSite  = Common::getRequestVar('idSite', 0, 'int');
            $segment = trim(Common::unsanitizeInputValue(Common::getRequestVar('segment', '', 'string')));
            if ($idSite <= 0 || $segment === '') {
                return '0';
            }
            $table = VisitsSummaryAPI::getInstance()->get($idSite, 'range', $this->allTimeRange(), $segment, ['nb_visits']);
            $row   = $table->getFirstRow();

            return (string) (int) ($row ? $row->getColumn('nb_visits') : 0);
        } catch (\Throwable $e) {
            return '⚠ ' . $e->getMessage();
        }
    }

    /**
     * Führt die rückwirkende Bereinigung aus: löscht die vom Segment getroffenen
     * Besuche (in Stapeln, gedeckelt). Pflicht-Bestätigung + Audit. Defensiv.
     */
    public function runCleanup(): void
    {
        Piwik::checkUserHasSuperUserAccess();
        $deleted = -1;
        try {
            Nonce::checkNonce(self::NONCE_ID, Common::getRequestVar('nonce', '', 'string'));

            $idSite  = Common::getRequestVar('idSite', 0, 'int');
            $segment = trim(Common::unsanitizeInputValue(Common::getRequestVar('segment', '', 'string')));
            $confirm = Common::getRequestVar('confirm', 0, 'int');

            if ($confirm === 1 && $idSite > 0 && $segment !== '') {
                $deleted = $this->deleteVisits($idSite, $segment);
                Storage::addAudit(
                    Piwik::getCurrentUserLogin(),
                    'cleanup',
                    sprintf('Bereinigung Site %d, Segment "%s": %d Besuche gelöscht', $idSite, $segment, $deleted)
                );
            }
        } catch (\Throwable $e) {
            // Sicherheitsnetz — keine Fehlerseite, Bereinigung bricht still ab.
        }
        $this->redirectToIndex('SudumaTrackingControl', 'index', null, null, null, ['cleaned' => $deleted]);
    }

    /**
     * Besuchsliste zum Anklicken (AJAX, nur Lesezugriff): gefiltert über
     * Website + optionalen Schnellfilter (Segment) + optionalen Zeitraum.
     * Gibt eine gedeckelte JSON-Liste zurück (idVisit, Zeit, IP, Gerät, URL).
     */
    public function listVisits(): string
    {
        Piwik::checkUserHasSuperUserAccess();
        try {
            $idSite = Common::getRequestVar('idSite', 0, 'int');
            if ($idSite <= 0) {
                return '[]';
            }
            $segment = trim(Common::unsanitizeInputValue(Common::getRequestVar('segment', '', 'string')));
            // Sicherheitsnetz: ohne Filter NIE die ganze Website laden — die
            // Bereinigung ist nur fuer gezielte Ausschluesse (localhost/Datei/IP/
            // Test-Treffer) gedacht, der frühere „Alle"-Schnellfilter wurde entfernt.
            if ($segment === '') {
                return '[]';
            }
            $date = $this->rangeFromRequest();

            // MIT Aktions-URLs abfragen (doNotFetchActions=false) — sonst kommen
            // je nach Matomo-Pfad rohe Spaltennamen ohne Aktionen zurück. Zusätzlich
            // beide Varianten defensiv lesen (idVisit/idvisit, visitIp/location_ip),
            // sonst wird jede Zeile verworfen und die Liste bleibt leer.
            $details = LiveAPI::getInstance()->getLastVisitsDetails($idSite, 'range', $date, $segment, 200, false, false, false);
            $out     = [];
            foreach ($details->getRows() as $row) {
                $c       = $row->getColumns();
                $idVisit = (int) ($c['idVisit'] ?? $c['idvisit'] ?? 0);
                if ($idVisit <= 0) {
                    continue;
                }
                $url = '';
                if (!empty($c['actionDetails']) && is_array($c['actionDetails'])) {
                    foreach ($c['actionDetails'] as $a) {
                        if (!empty($a['url'])) {
                            $url = (string) $a['url'];
                            break;
                        }
                    }
                }
                $when = trim(((string) ($c['serverDatePretty'] ?? '')) . ' ' . ((string) ($c['serverTimePretty'] ?? '')));
                if ($when === '') {
                    $ts   = $this->visitTs($c);
                    $when = $ts > 0
                        ? Date::factory($ts)->toString('Y-m-d H:i')
                        : (string) ($c['lastActionDateTime'] ?? ($c['firstActionTimestamp'] ?? ''));
                }
                $device = trim(((string) ($c['browserName'] ?? ($c['browser'] ?? ''))) . ' / ' . ((string) ($c['operatingSystemName'] ?? ($c['operatingSystem'] ?? ''))), ' /');
                $out[]  = [
                    'idVisit' => $idVisit,
                    'when'    => $when,
                    'ip'      => $this->readableIp($c['visitIp'] ?? $c['location_ip'] ?? ''),
                    'device'  => $device,
                    'url'     => $url,
                ];
            }

            return json_encode($out);
        } catch (\Throwable $e) {
            return json_encode(['error' => $e->getMessage()]);
        }
    }

    /**
     * Löscht gezielt die angeklickten Besuche (per idVisit), über dieselbe
     * GDPR-Lösch-API. Superuser + Nonce + Pflicht-Bestätigung + Audit.
     */
    public function deleteSelected(): void
    {
        Piwik::checkUserHasSuperUserAccess();
        $deleted = -1;
        try {
            Nonce::checkNonce(self::NONCE_ID, Common::getRequestVar('nonce', '', 'string'));

            $idSite  = Common::getRequestVar('idSite', 0, 'int');
            $confirm = Common::getRequestVar('confirm', 0, 'int');
            $raw     = Common::getRequestVar('idVisits', '', 'string');

            if ($confirm === 1 && $idSite > 0 && $raw !== '') {
                $ids = array_values(array_unique(array_filter(
                    array_map('intval', explode(',', $raw)),
                    static fn ($v) => $v > 0
                )));
                if (!empty($ids)) {
                    $dataSubjects = StaticContainer::get(DataSubjects::class);
                    $visits       = array_map(static fn ($v) => ['idsite' => $idSite, 'idvisit' => $v], $ids);
                    $dataSubjects->deleteDataSubjects($visits);
                    $deleted = count($visits);
                    Storage::addAudit(
                        Piwik::getCurrentUserLogin(),
                        'cleanup',
                        sprintf('Bereinigung Site %d: %d ausgewählte Besuche gelöscht', $idSite, $deleted)
                    );
                }
            }
        } catch (\Throwable $e) {
            // Sicherheitsnetz.
        }
        $this->redirectToIndex('SudumaTrackingControl', 'index', null, null, null, ['cleaned' => $deleted]);
    }

    /**
     * Startet den Live-Test: legt einen kurzlebigen Test-Token (5 Min) an, der den
     * Treffer mit `?suduma_test=<token>` einmalig vom IP-/Dev-Ausschluss befreit,
     * und liefert die Test-URL (Website-Startseite + Marker) zum Öffnen zurück.
     */
    public function startTest(): string
    {
        try {
            $idSite = Common::getRequestVar('idSite', 0, 'int');
            if ($idSite <= 0) {
                return json_encode(['ok' => false]);
            }
            Piwik::checkUserHasViewAccess($idSite);

            // Basislinie merken: höchste vorhandene Besuchs-ID UND Anzahl Besuche
            // heute. Kommt im Test eine höhere ID oder eine höhere Anzahl rein, ist
            // das ein neuer Treffer (marker-/zeit-/IP-unabhängig). Die Anzahl ist
            // das verlässlichste Signal (idVisit/Zeitstempel sind je nach Matomo-
            // Build über diesen API-Pfad nicht immer lesbar).
            $baselineId = 0;
            $baselineCount = 0;
            try {
                $base = LiveAPI::getInstance()->getLastVisitsDetails($idSite, 'day', 'today', false, 100, false, false, true);
                foreach ($base->getRows() as $r) {
                    $baselineCount++;
                    $rc = $r->getColumns();
                    $iv = (int) ($rc['idvisit'] ?? $rc['idVisit'] ?? 0);
                    if ($iv > $baselineId) {
                        $baselineId = $iv;
                    }
                }
            } catch (\Throwable $e) {
                $baselineId = 0;
                $baselineCount = 0;
            }

            $token = substr(md5(uniqid('', true)), 0, 16);
            Storage::setTestBypass($token, $this->detectIp(), time() + 300, time(), $baselineId, $baselineCount);

            $site    = SitesManagerAPI::getInstance()->getSiteFromId($idSite);
            $mainUrl = rtrim((string) ($site['main_url'] ?? ''), '/');
            if ($mainUrl === '') {
                return json_encode(['ok' => false]);
            }
            $sep     = strpos($mainUrl, '?') !== false ? '&' : '?';
            $testUrl = $mainUrl . $sep . self::TEST_MARKER . '=' . $token;

            return json_encode(['ok' => true, 'token' => $token, 'testUrl' => $testUrl]);
        } catch (\Throwable $e) {
            return json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    /** Beendet den Live-Test: löscht den Test-Token (Bypass sofort aus). */
    public function endTest(): string
    {
        try {
            Storage::clearTestBypass();
        } catch (\Throwable $e) {
            // ignorieren
        }
        return json_encode(['ok' => true]);
    }

    /**
     * Speichert die gewählte Tracking-Konfiguration (Baukasten-Häkchen) als
     * Grundlage für die Consent-Mode-Texte. AJAX, Superuser + Nonce, defensiv.
     */
    public function saveBuilder(): string
    {
        try {
            Piwik::checkUserHasSuperUserAccess();
            Nonce::checkNonce(self::NONCE_ID, Common::getRequestVar('nonce', '', 'string'));
            Storage::setTrackingOptions([
                'cookies' => Common::getRequestVar('cookies', 0, 'int') === 1,
                'dnt'     => Common::getRequestVar('dnt', 0, 'int') === 1,
                'consent' => Common::getRequestVar('consent', 0, 'int') === 1,
            ]);
            return json_encode(['ok' => true]);
        } catch (\Throwable $e) {
            return json_encode(['ok' => false]);
        }
    }

    /**
     * Tracking-Test (AJAX, nur Lesezugriff): prüft, ob in den jüngsten Treffern
     * der Website ein markierter Test-Treffer (TEST_MARKER in Aktions-URL/Titel)
     * angekommen ist. Das Feuern macht fireTest() server-seitig; hier wird nur
     * verifiziert. Defensiv.
     */
    public function checkTest(): string
    {
        try {
            $idSite = Common::getRequestVar('idSite', 0, 'int');
            if ($idSite <= 0) {
                return json_encode(['found' => false, 'reason' => 'nosite']);
            }
            Piwik::checkUserHasViewAccess($idSite);

            // Markierter Treffer: URL enthält suduma_test=<token> (bzw. nur den Marker).
            $token  = preg_replace('/[^a-f0-9]/', '', Common::getRequestVar('token', '', 'string'));
            $needle = $token !== '' ? (self::TEST_MARKER . '=' . $token) : self::TEST_MARKER;

            $bypass        = Storage::getTestBypass();
            $bypassIp      = $bypass['ip'] ?? '';
            $startTs       = (int) ($bypass['start'] ?? 0);
            $baselineId    = (int) ($bypass['baseline'] ?? 0);
            $baselineCount = (int) ($bypass['bcount'] ?? 0);
            $adminIp       = $this->detectIp();

            // MIT Aktions-URLs abfragen (doNotFetchActions=false), sonst sehen wir
            // den Token nicht. Wenige, jüngste Besuche reichen — der Test-Treffer
            // ist immer ganz vorne.
            $details = LiveAPI::getInstance()->getLastVisitsDetails($idSite, 'day', 'today', false, 30, false, false, false);

            $found = false;
            $reason = 'none';
            $scanned = 0;
            $sinceStart = 0;
            $maxId = 0;
            $cols = '';
            $newestRaw = '';
            $newest = ['ip' => '', 'url' => '', 'ts' => 0];

            foreach ($details->getRows() as $row) {
                $c       = $row->getColumns();
                $idVisit = (int) ($c['idvisit'] ?? $c['idVisit'] ?? 0);
                $vip     = $this->readableIp($c['visitIp'] ?? $c['location_ip'] ?? '');
                $ts      = $this->visitTs($c);
                $url     = '';
                $markerHit = false;
                if (!empty($c['actionDetails']) && is_array($c['actionDetails'])) {
                    foreach ($c['actionDetails'] as $a) {
                        $au = (string) ($a['url'] ?? '');
                        if ($url === '' && $au !== '') {
                            $url = $au;
                        }
                        if (stripos($au, $needle) !== false) {
                            $markerHit = true;
                        }
                    }
                }
                if ($idVisit > $maxId) {
                    $maxId = $idVisit;
                }
                if ($scanned === 0) {
                    $newest = ['ip' => $vip, 'url' => $url, 'ts' => $ts];
                    // Feldnamen der Live-API einmalig festhalten (Ferndiagnose, warum
                    // idVisit/Zeitstempel evtl. 0 sind).
                    $cols = implode(',', array_slice(array_keys($c), 0, 40));
                    // Rohwert der letzten Aktionszeit (zum Sehen von Format/Zeitzone).
                    $lat = $c['visit_last_action_time'] ?? $c['lastActionTimestamp'] ?? null;
                    $newestRaw = is_scalar($lat) ? (string) $lat : ('(' . gettype($lat) . ')');
                }
                $scanned++;

                // 1) Stärkstes Signal: der markierte Treffer.
                if ($markerHit) {
                    $found = true;
                    $reason = 'marker';
                    break;
                }
                // 2) Höhere Besuchs-ID als beim Teststart = neuer Treffer.
                if (!$found && $idVisit > 0 && $idVisit > $baselineId) {
                    $found  = true;
                    $reason = 'newid';
                }
                // 3) Backup: neuer Treffer seit Teststart per Zeitstempel.
                if ($startTs > 0 && $ts >= ($startTs - 15)) {
                    $sinceStart++;
                    if (!$found) {
                        $found  = true;
                        $reason = $this->ipRoughlyMatches($adminIp, $vip) ? 'ip+new' : 'new';
                    }
                }
                // 4) Treffer aus dem eigenen IP-Bereich in den jüngsten Zeilen.
                if (!$found && $scanned <= 12 && $this->ipRoughlyMatches($adminIp, $vip)) {
                    $found  = true;
                    $reason = 'ip';
                }
            }


            // Trackt diese Website überhaupt? Nur prüfen, wenn heute 0 Treffer —
            // dann ist die häufigste Ursache eine falsche Website-ID/Matomo-URL im
            // Code (Treffer landet woanders). VisitsSummary 'week' als Lebenszeichen.
            $recentVisits = -1;
            if (!$found && $scanned === 0) {
                try {
                    $sum = VisitsSummaryAPI::getInstance()->get($idSite, 'week', 'today', false, ['nb_visits']);
                    $sr  = $sum->getFirstRow();
                    $recentVisits = (int) ($sr ? $sr->getColumn('nb_visits') : 0);
                } catch (\Throwable $e) {
                    $recentVisits = -1;
                }
            }

            // Letzter Versuch (final=1): feuert der Code evtl. auf eine ANDERE
            // Website-ID? Klassische Verwechslung setSiteId ≠ getestete Site —
            // Marker-Suche über die übrigen Websites des Nutzers, einmalig + gedeckelt.
            $foundOnSite = null;
            $final = Common::getRequestVar('final', 0, 'int') === 1;
            if (!$found && $final && $token !== '') {
                $scannedSites = 0;
                foreach ($this->testSites() as $s) {
                    $sid = (int) ($s['idsite'] ?? 0);
                    if ($sid === $idSite || $sid <= 0) {
                        continue;
                    }
                    if (++$scannedSites > 30) {
                        break;
                    }
                    try {
                        $d2 = LiveAPI::getInstance()->getLastVisitsDetails($sid, 'day', 'today', false, 30, false, false, true);
                        foreach ($d2->getRows() as $r2) {
                            $c2 = $r2->getColumns();
                            if (empty($c2['actionDetails']) || !is_array($c2['actionDetails'])) {
                                continue;
                            }
                            foreach ($c2['actionDetails'] as $a2) {
                                if (stripos((string) ($a2['url'] ?? ''), $needle) !== false) {
                                    $foundOnSite = ['id' => $sid, 'name' => (string) ($s['name'] ?? ('#' . $sid))];
                                    break 3;
                                }
                            }
                        }
                    } catch (\Throwable $e) {
                        // diese Site überspringen
                    }
                }
                if ($foundOnSite !== null) {
                    $reason = 'wrongsite';
                }
            }

            // QueuedTracking aktiv? Dann nimmt matomo.php den Treffer zwar mit 204 an,
            // schreibt ihn aber erst verzögert per Worker/Cron in die DB → im Echtzeit-
            // Test (40 s) nicht sichtbar. Das ehrlich melden statt „Code feuert nicht".
            $queued = false;
            $siteDev = false;
            $exclUnknown = false;
            $siteMainUrl = '';
            $siteUrls = '';
            if (!$found) {
                try {
                    $queued = Manager::getInstance()->isPluginActivated('QueuedTracking');
                } catch (\Throwable $e) {
                    $queued = false;
                }
                // Schliesst MEIN Plugin (Dev-Modus) die Website server-seitig aus?
                try {
                    $siteDev = Storage::isSiteInDevMode($idSite);
                } catch (\Throwable $e) {
                    $siteDev = false;
                }
                // Matomo-Einstellung „nur bekannte URLs tracken" + die erlaubten URLs:
                // verwirft Treffer von nicht gelisteten Domains (204, aber nicht gespeichert).
                try {
                    $sm   = SitesManagerAPI::getInstance();
                    $site = $sm->getSiteFromId($idSite);
                    $siteMainUrl = (string) ($site['main_url'] ?? '');
                    $exclUnknown = !empty($site['exclude_unknown_urls']);
                    $urls = $sm->getSiteUrlsFromId($idSite);
                    $siteUrls = is_array($urls) ? implode(' ', array_slice($urls, 0, 6)) : '';
                } catch (\Throwable $e) {
                    // egal
                }
            }

            // JSON_INVALID_UTF8_SUBSTITUTE + Guard: checkTest gibt NIE false zurück
            // (würde sonst den deklarierten Rückgabetyp string verletzen → Fatal).
            $json = json_encode([
                'found'  => $found,
                'reason' => $reason,
                'diag'   => [
                    'bypassActive'  => $bypass !== null,
                    'ipExpectMatch' => $bypassIp !== '' && $bypassIp === $adminIp,
                    'adminIp'       => $adminIp,
                    'bypassIp'      => $bypassIp,
                    'scanned'       => $scanned,
                    'sinceStart'    => $sinceStart,
                    'baseline'      => $baselineId,
                    'bcount'        => $baselineCount,
                    'maxId'         => $maxId,
                    'nTs'           => (int) $newest['ts'],
                    'startTs'       => $startTs,
                    'nRaw'          => $newestRaw,
                    'cols'          => $cols,
                    'recentVisits'  => $recentVisits,
                    'newestIp'      => (string) $newest['ip'],
                    'newestUrl'     => (string) $newest['url'],
                    'foundOnSite'   => $foundOnSite,
                    'queued'        => $queued,
                    'siteDev'       => $siteDev,
                    'exclUnknown'   => $exclUnknown,
                    'siteMainUrl'   => $siteMainUrl,
                    'siteUrls'      => $siteUrls,
                ],
            ], JSON_INVALID_UTF8_SUBSTITUTE);

            return is_string($json)
                ? $json
                : '{"found":' . ($found ? 'true' : 'false') . ',"reason":"' . $reason . '"}';
        } catch (\Throwable $e) {
            $err = json_encode(['found' => false, 'reason' => 'error', 'error' => $e->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
            return is_string($err) ? $err : '{"found":false,"reason":"error"}';
        }
    }

    /**
     * Grobe IP-Gleichheit für die Test-Erkennung (robust bei 2-Byte-Anonymisierung
     * und IPv6): IPv4 → erste zwei Oktette, IPv6 → erste Gruppe. Bewusst tolerant,
     * dient nur als ein Signal neben Marker + „seit Teststart".
     */
    /**
     * Letzte Aktionszeit eines Besuchs als UTC-Unix-Timestamp — egal ob die
     * Live-API enrichte Felder (lastActionTimestamp, numerisch) oder rohe
     * DB-Spalten (visit_last_action_time, „Y-m-d H:i:s" in UTC) liefert.
     *
     * @param array<string, mixed> $c
     */
    private function visitTs(array $c): int
    {
        foreach (['lastActionTimestamp', 'firstActionTimestamp'] as $k) {
            if (isset($c[$k]) && is_numeric($c[$k])) {
                return (int) $c[$k];
            }
        }
        foreach (['visit_last_action_time', 'visit_first_action_time'] as $k) {
            if (empty($c[$k])) {
                continue;
            }
            $v = $c[$k];
            // Manche Builds liefern ein Date-Objekt statt String.
            if (is_object($v)) {
                if (method_exists($v, 'getTimestamp')) {
                    try {
                        return (int) $v->getTimestamp();
                    } catch (\Throwable $e) {
                        // weiter unten versuchen
                    }
                }
                if (method_exists($v, '__toString')) {
                    $v = (string) $v;
                } else {
                    continue;
                }
            }
            if (is_numeric($v)) {
                return (int) $v;
            }
            if (is_string($v)) {
                $t = strtotime($v . ' UTC');
                if ($t === false) {
                    $t = strtotime($v);
                }
                if ($t) {
                    return (int) $t;
                }
            }
        }
        return 0;
    }

    /**
     * Macht aus einem (evtl. binär gepackten) IP-Wert eine lesbare, JSON-sichere
     * IP-Zeichenkette. Die rohe log_visit-Spalte `location_ip` ist VARBINARY
     * (gepackt) — landete sie roh im JSON, brachte ungültiges UTF-8 json_encode
     * zum Scheitern (Rückgabe false → TypeError).
     *
     * @param mixed $raw
     */
    private function readableIp($raw): string
    {
        if (!is_scalar($raw)) {
            return '';
        }
        $s = (string) $raw;
        if ($s === '') {
            return '';
        }
        // Bereits lesbar (IPv4/IPv6 als Text).
        if (preg_match('/^[0-9A-Fa-f:.]+$/', $s)) {
            return $s;
        }
        // Gepacktes Binär-IP (4 = IPv4, 16 = IPv6) → Text.
        $len = strlen($s);
        if (($len === 4 || $len === 16) && function_exists('inet_ntop')) {
            $ip = @inet_ntop($s);
            if (is_string($ip)) {
                return $ip;
            }
        }
        return '';
    }

    private function ipRoughlyMatches(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b) {
            return true;
        }
        if (strpos($a, '.') !== false && strpos($b, '.') !== false) {
            $pa = explode('.', $a);
            $pb = explode('.', $b);
            return isset($pa[0], $pa[1], $pb[0], $pb[1]) && $pa[0] === $pb[0] && $pa[1] === $pb[1];
        }
        if (strpos($a, ':') !== false && strpos($b, ':') !== false) {
            $ga = preg_split('/:+/', trim($a, ':')) ?: [];
            $gb = preg_split('/:+/', trim($b, ':')) ?: [];
            return isset($ga[0], $gb[0]) && strtolower((string) $ga[0]) === strtolower((string) $gb[0]);
        }
        return false;
    }

    // -- intern ------------------------------------------------------------

    /**
     * Holt die getroffenen Besuche segment-basiert über Matomos eigene Engine
     * (kein hand-gestricktes SQL) und löscht sie über die GDPR-Lösch-API.
     * In Stapeln, hart gedeckelt gegen Endlosläufe.
     */
    private function deleteVisits(int $idSite, string $segment): int
    {
        $dataSubjects = StaticContainer::get(DataSubjects::class);
        $live         = LiveAPI::getInstance();
        $date         = $this->allTimeRange();
        $deleted      = 0;

        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $details = $live->getLastVisitsDetails($idSite, 'range', $date, $segment, self::BATCH, false, false, true);
            $visits  = [];
            foreach ($details->getRows() as $row) {
                $idVisit = (int) $row->getColumn('idVisit');
                if ($idVisit > 0) {
                    $visits[] = ['idsite' => $idSite, 'idvisit' => $idVisit];
                }
            }
            if (empty($visits)) {
                break;
            }
            $dataSubjects->deleteDataSubjects($visits);
            $deleted += count($visits);

            if (count($visits) < self::BATCH) {
                break;
            }
        }

        return $deleted;
    }

    /**
     * Zugriff: Superuser immer. Sonst NUR wenn SudumaCore aktiv ist UND der
     * Benutzer irgendwo Admin-Recht hat (Suite-Modus, Site-Admins). Ohne Core
     * (Standalone/Marketplace) = superuser-only. Wirft sonst Access-Denied.
     */
    private function checkAccess(): void
    {
        if (Piwik::hasUserSuperUserAccess()) {
            return;
        }
        if (self::coreActive()) {
            Piwik::checkUserHasSomeAdminAccess();
            return;
        }
        Piwik::checkUserHasSuperUserAccess();
    }

    private static function coreActive(): bool
    {
        try {
            return Manager::getInstance()->isPluginActivated('SudumaCore');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Websites mit Admin-Recht des aktuellen Benutzers inkl. ihrer aktuellen
     * Pro-Site-Ausschlüsse + Dev/Live-Modus (für den Site-Admin-Pfad).
     *
     * @return array<int, array<string, mixed>>
     */
    private function mySitesWithSettings(): array
    {
        $modes = Storage::getAllSiteModes();
        $out   = [];
        try {
            $ids = Access::getInstance()->getSitesIdWithAdminAccess();
            $sm  = SitesManagerAPI::getInstance();
            foreach ($ids as $idSite) {
                $idSite = (int) $idSite;
                $site   = $sm->getSiteFromId($idSite);
                $out[]  = [
                    'idsite'      => $idSite,
                    'name'        => (string) ($site['name'] ?? ('#' . $idSite)),
                    'mode'        => $modes[$idSite] ?? 'live',
                    'ips'         => (string) ($site['excluded_ips'] ?? ''),
                    'userAgents'  => (string) ($site['excluded_user_agents'] ?? ''),
                    'queryParams' => (string) ($site['excluded_parameters'] ?? ''),
                ];
            }
        } catch (\Throwable $e) {
            return $out;
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function sites(): array
    {
        try {
            return SitesManagerAPI::getInstance()->getAllSites();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Websites für den Tracking-Test: Superuser = alle; Site-Admin = nur eigene.
     *
     * @return array<int, array{idsite: int, name: string}>
     */
    private function testSites(): array
    {
        $out = [];
        try {
            if (Piwik::hasUserSuperUserAccess()) {
                foreach ($this->sites() as $s) {
                    $id    = (int) ($s['idsite'] ?? 0);
                    $out[] = ['idsite' => $id, 'name' => (string) ($s['name'] ?? ('#' . $id))];
                }
                return $out;
            }
            foreach ($this->mySitesWithSettings() as $s) {
                $out[] = ['idsite' => (int) $s['idsite'], 'name' => (string) $s['name']];
            }
        } catch (\Throwable $e) {
            return $out;
        }
        return $out;
    }

    private function allTimeRange(): string
    {
        return '2008-01-01,' . Date::today()->toString('Y-m-d');
    }

    /** Datumsbereich aus der Anfrage (von/bis) oder „alles", für die Besuchsliste. */
    private function rangeFromRequest(): string
    {
        $from = preg_replace('/[^0-9\-]/', '', Common::getRequestVar('dateFrom', '', 'string'));
        $to   = preg_replace('/[^0-9\-]/', '', Common::getRequestVar('dateTo', '', 'string'));
        if ($from !== '' && $to !== '') {
            return $from . ',' . $to;
        }
        if ($from !== '') {
            return $from . ',' . Date::today()->toString('Y-m-d');
        }

        return $this->allTimeRange();
    }

    /** Normalisiert zeilen-/kommagetrennte Eingabe zu sauberer kommagetrennter Liste. */
    private function cleanList(string $raw): string
    {
        $raw   = Common::unsanitizeInputValue($raw);
        $parts = preg_split('/[\r\n,]+/', $raw) ?: [];
        $parts = array_filter(array_map('trim', $parts), static fn ($v) => $v !== '');

        return implode(',', array_values(array_unique($parts)));
    }

    /**
     * Globale URL-Parameter-Ausschlüsse setzen (Matomo 6).
     *
     * Matomo 6 hat `setGlobalExcludedQueryParameters()` entfernt; Ersatz ist
     * `setGlobalQueryParamExclusion($typ, $liste)` mit Ausschlusstyp. Regeln:
     * - Liste unverändert gegenüber dem aktuellen Stand -> nichts anfassen
     *   (sonst würde z. B. der Typ „Matomo-Empfehlung PII" ungewollt zu „custom").
     * - Liste leer  -> Typ `common_session_parameters` (Matomo-Standard).
     * - sonst       -> Typ `custom` mit genau dieser Liste.
     */
    private function setGlobalQueryParams(SitesManagerAPI $sm, string $list): void
    {
        $current = $this->cleanList((string) $sm->getExcludedQueryParametersGlobal());
        if ($list === $current) {
            return;
        }

        if ($list === '') {
            $sm->setGlobalQueryParamExclusion(SitesManager::URL_PARAM_EXCLUSION_TYPE_NAME_COMMON_SESSION_PARAMETERS);
            return;
        }

        $sm->setGlobalQueryParamExclusion(SitesManager::URL_PARAM_EXCLUSION_TYPE_NAME_CUSTOM, $list);
    }

    /** Führt zwei kommagetrennte Listen ohne Dubletten zusammen. */
    private function mergeList(string $existing, string $add): string
    {
        return $this->cleanList($existing . ',' . $add);
    }

    private function detectIp(): string
    {
        try {
            return (string) IP::getIpFromHeader();
        } catch (\Throwable $e) {
            return '';
        }
    }
}
