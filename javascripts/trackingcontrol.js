/**
 * Super Duper Tracking Control — Admin-Seite.
 * Dependency-frei, document-delegiert: Tabs, Preset-Helfer, Segment-aus-IPs
 * und die Lösch-Vorschau (AJAX).
 *
 * @license GPL-3.0-or-later
 */
(function () {
    'use strict';

    // Aktuell gewählter Schnellfilter (Segment) für die Besuchsliste.
    var cleanSeg = '';

    // --- UI-Zustand über Reloads merken (localStorage, pro Browser) -------
    // Damit nach einem Speichern (Seite lädt neu) der zuletzt offene Tab und die
    // Consent-Banner-Anpassungen (Farben/Texte/Hosting) erhalten bleiben statt auf
    // Standard zu springen. Serverseitige Einstellungen (Ausschlüsse, Tracking-
    // Auswahl, IP-Anonymisierung) kommen ohnehin vorausgefüllt zurück.
    var LS_KEY = 'sudumaTcUiState';
    function lsLoad() {
        try { return JSON.parse(window.localStorage.getItem(LS_KEY) || '{}') || {}; }
        catch (e) { return {}; }
    }
    function lsSave(state) {
        try { window.localStorage.setItem(LS_KEY, JSON.stringify(state)); } catch (e) {}
    }
    function saveConsentState() {
        var s = lsLoad();
        [].slice.call(document.querySelectorAll('.suduma-tc-ct')).forEach(function (t) {
            s['ct_' + (t.getAttribute('data-ct') || t.id)] = t.value;
        });
        [].slice.call(document.querySelectorAll('.suduma-tc-cc')).forEach(function (c) {
            s['cc_' + c.getAttribute('data-cc')] = c.value;
        });
        var host = document.getElementById('suduma-tc-hosting');
        if (host) { s.hosting = host.value; }
        lsSave(s);
    }
    function restoreConsentState() {
        var s = lsLoad();
        [].slice.call(document.querySelectorAll('.suduma-tc-ct')).forEach(function (t) {
            var k = 'ct_' + (t.getAttribute('data-ct') || t.id);
            if (s[k] != null) { t.value = s[k]; }
        });
        [].slice.call(document.querySelectorAll('.suduma-tc-cc')).forEach(function (c) {
            var k = 'cc_' + c.getAttribute('data-cc');
            if (s[k] != null) {
                c.value = s[k];
                var hex = document.querySelector('.suduma-tc-cc-hex[data-cc="' + c.getAttribute('data-cc') + '"]');
                if (hex) { hex.value = s[k]; }
            }
        });
        var host = document.getElementById('suduma-tc-hosting');
        if (host && s.hosting != null) { host.value = s.hosting; }
    }

    function splitLines(v) {
        return (v || '').split(/[\r\n,]+/).map(function (l) {
            return l.trim();
        }).filter(function (l) {
            return l !== '';
        });
    }

    function initTabs() {
        // Erst beim Init abfragen — beim Skript-Laden im <head> existiert .suduma-tc noch nicht.
        var root = document.querySelector('.suduma-tc');
        if (!root) {
            return;
        }
        var btns = [].slice.call(root.querySelectorAll('.suduma-tc-tabbtn'));
        var panels = [].slice.call(root.querySelectorAll('.suduma-tc-tab'));
        if (!btns.length) {
            return;
        }
        root.classList.add('is-tabbed');

        function activate(tab) {
            btns.forEach(function (b) {
                b.classList.toggle('is-active', b.getAttribute('data-tab') === tab);
            });
            panels.forEach(function (p) {
                p.classList.toggle('is-active', p.getAttribute('data-tab') === tab);
            });
            // Code-Felder erst jetzt (sichtbar) auf volle Höhe bringen.
            autoSizeCodes();
            // Aktiven Tab merken, damit er einen Reload übersteht.
            var st = lsLoad(); st.tab = tab; lsSave(st);
        }

        btns.forEach(function (b) {
            b.addEventListener('click', function () {
                activate(b.getAttribute('data-tab'));
            });
        });
        // Zuletzt offenen Tab wiederherstellen (falls noch vorhanden), sonst erster.
        var savedTab = lsLoad().tab;
        var hasSaved = savedTab && btns.some(function (b) { return b.getAttribute('data-tab') === savedTab; });
        activate(hasSaved ? savedTab : btns[0].getAttribute('data-tab'));
    }

    function appendPreset(btn) {
        var area = document.getElementById(btn.getAttribute('data-target'));
        if (!area) {
            return;
        }
        var lines = splitLines(area.value);
        (btn.getAttribute('data-value') || '').split(',').forEach(function (v) {
            v = v.trim();
            if (v !== '' && lines.indexOf(v) === -1) {
                lines.push(v);
            }
        });
        area.value = lines.join('\n');
        autoSize(area);
    }

    function segmentFromIps() {
        var ips = document.getElementById('suduma-tc-ips');
        var seg = document.getElementById('suduma-tc-segment');
        if (!ips || !seg) {
            return;
        }
        seg.value = splitLines(ips.value).map(function (ip) {
            return 'visitIp==' + ip;
        }).join(',');
    }

    function preview(btn) {
        var site = document.getElementById('suduma-tc-cleanup-site');
        var seg = document.getElementById('suduma-tc-segment');
        var out = document.getElementById('suduma-tc-preview-result');
        if (!site || !seg || !out) {
            return;
        }
        out.textContent = '…';
        var body = 'idSite=' + encodeURIComponent(site.value) + '&segment=' + encodeURIComponent(seg.value);
        fetch(btn.getAttribute('data-url'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body,
            credentials: 'same-origin'
        }).then(function (r) {
            return r.text();
        }).then(function (t) {
            out.textContent = t;
        }).catch(function () {
            out.textContent = '—';
        });
    }

    // Textfeld auf seine volle Inhaltshöhe ausdehnen (kein Scrollen im Feld).
    // Versteckte Felder (inaktiver Tab) überspringen — sie haben Höhe 0.
    function autoSize(ta) {
        if (!ta || ta.offsetParent === null) {
            return;
        }
        ta.style.height = 'auto';
        ta.style.height = (ta.scrollHeight + 2) + 'px';
    }

    function autoSizeCodes() {
        [].slice.call(document.querySelectorAll('.suduma-tc-codebox')).forEach(autoSize);
        [].slice.call(document.querySelectorAll('.suduma-tc-grow')).forEach(autoSize);
        autoSize(document.getElementById('code-builder'));
        autoSize(document.getElementById('code-consentbanner'));
        autoSize(document.getElementById('code-consentinfo'));
    }

    // Consent-Banner aus den Farbwählern + Texten live zusammenstellen.
    // Nutzt einen <style>-Block (statt Inline-Styles), damit :hover funktioniert.
    function ccVal(name) {
        var el = document.querySelector('.suduma-tc-cc[data-cc="' + name + '"]');
        return el && el.value ? el.value : '#000000';
    }

    // Wert eines frei editierbaren Text-Felds des Consent-Banners.
    function ctVal(name) {
        var el = document.querySelector('.suduma-tc-ct[data-ct="' + name + '"]');
        return el ? el.value : '';
    }

    function buildConsentBanner() {
        var ta = document.getElementById('code-consentbanner');
        if (!ta) {
            return;
        }
        var bg = ccVal('bg'), text = ccVal('text');
        var aBg = ccVal('accBg'), aHov = ccVal('accHover'), aTx = ccVal('accText'), aTxH = ccVal('accTextH');
        var dBg = ccVal('decBg'), dHov = ccVal('decHover'), dBd = ccVal('border'), dTx = ccVal('decText'), dTxH = ccVal('decTextH');
        var tTxt = ctVal('text');
        var tAcc = ctVal('accept') || 'OK';
        var tDec = ctVal('decline') || 'No';
        var tSet = ctVal('settings') || 'Cookies';
        var iUrl = (ctVal('infoUrl') || '').trim();
        var iLbl = ctVal('infoLabel') || iUrl;

        var l = [];
        l.push('<!-- Super Duper Consent-Banner (Matomo) -->');
        l.push('<style>');
        l.push('#sd-consent{display:none;position:fixed;left:0;right:0;bottom:0;z-index:99999;background:' + bg + ';color:' + text + ';padding:16px;font:14px/1.4 sans-serif}');
        l.push('#sd-consent .sd-c-in{max-width:1100px;margin:0 auto;display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between}');
        l.push('#sd-consent .sd-c-txt{flex:1 1 320px}');
        l.push('#sd-consent .sd-c-btns{display:flex;gap:8px;flex:0 0 auto}');
        l.push('#sd-consent button{padding:8px 14px;border-radius:4px;cursor:pointer;font:inherit}');
        l.push('#sd-consent .sd-c-acc{background:' + aBg + ';color:' + aTx + ';border:0}');
        l.push('#sd-consent .sd-c-acc:hover{background:' + aHov + ';color:' + aTxH + '}');
        l.push('#sd-consent .sd-c-dec{background:' + dBg + ';color:' + dTx + ';border:1px solid ' + dBd + '}');
        l.push('#sd-consent .sd-c-dec:hover{background:' + dHov + ';color:' + dTxH + '}');
        l.push('#sd-consent .sd-c-foot{max-width:1100px;margin:8px auto 0;font-size:12px}');
        l.push('#sd-consent .sd-c-link{color:inherit;text-decoration:underline}');
        l.push('#sd-consent-reopen{display:none;position:fixed;left:12px;bottom:12px;z-index:99998;background:' + bg + ';color:' + text + ';border:1px solid ' + dBd + ';border-radius:4px;padding:6px 10px;font:12px sans-serif;cursor:pointer;opacity:.9}');
        l.push('</style>');
        l.push('<div id="sd-consent"><div class="sd-c-in">');
        l.push('  <span class="sd-c-txt">' + tTxt + '</span>');
        l.push('  <span class="sd-c-btns">');
        l.push('    <button type="button" class="sd-c-dec" id="sd-consent-no">' + tDec + '</button>');
        l.push('    <button type="button" class="sd-c-acc" id="sd-consent-yes">' + tAcc + '</button>');
        l.push('  </span>');
        l.push('</div>');
        // Info-/Datenschutz-Link nur wenn URL gesetzt — ganz am Ende, nicht zwischen Text und Buttons.
        if (iUrl) {
            l.push('  <div class="sd-c-foot"><a class="sd-c-link" href="' + esc(iUrl) + '" target="_blank" rel="noopener">' + iLbl + '</a></div>');
        }
        l.push('</div>');
        l.push('<button type="button" id="sd-consent-reopen">' + tSet + '</button>');
        l.push('<script>');
        l.push('(function(){');
        l.push('  window._paq=window._paq||[];');
        l.push('  var K="sdConsent",el=document.getElementById("sd-consent"),re=document.getElementById("sd-consent-reopen"),c=null;');
        l.push('  function show(b){if(el)el.style.display=b?"block":"none";if(re)re.style.display=b?"none":"inline-block";}');
        l.push('  try{c=localStorage.getItem(K);}catch(e){}');
        l.push('  if(c==="yes"){_paq.push(["setConsentGiven"]);show(false);}');
        l.push('  else if(c==="no"){show(false);}');
        l.push('  else{show(true);}');
        l.push('  function set(v,fn){try{localStorage.setItem(K,v);}catch(e){}_paq.push([fn]);show(false);}');
        l.push('  var y=document.getElementById("sd-consent-yes"),n=document.getElementById("sd-consent-no");');
        l.push('  if(y)y.addEventListener("click",function(){set("yes","rememberConsentGiven");});');
        l.push('  if(n)n.addEventListener("click",function(){set("no","forgetConsentGiven");});');
        l.push('  if(re)re.addEventListener("click",function(){show(true);});');
        l.push('  window.sdConsentReopen=function(){show(true);};');
        l.push('})();');
        l.push('<\/script>');
        l.push('<!-- Widerruf jederzeit auch ueber eigenen Link: onclick="sdConsentReopen();return false;" -->');
        l.push('<!-- End Consent-Banner -->');

        ta.value = l.join('\n');
        autoSize(ta);

        // Live-Vorschau (echtes Banner, mit Hover): eigener <style>-Block, auf die
        // Vorschau gescopt, damit auch Schrift-/Hintergrund-Hover sichtbar werden.
        var prev = document.getElementById('sd-bannerprev');
        if (prev) {
            var p = [];
            p.push('<style>');
            p.push('.suduma-tc-bannerprev .sdprev{background:' + bg + ';color:' + text + ';padding:14px;border-radius:6px;font:14px/1.4 sans-serif}');
            p.push('.suduma-tc-bannerprev .sdprev-top{display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between}');
            p.push('.suduma-tc-bannerprev .sdprev-b{display:flex;gap:8px;flex:0 0 auto}');
            p.push('.suduma-tc-bannerprev .sdprev button{padding:8px 14px;border-radius:4px;cursor:pointer;font:inherit}');
            p.push('.suduma-tc-bannerprev .sdprev-acc{background:' + aBg + ';color:' + aTx + ';border:0}');
            p.push('.suduma-tc-bannerprev .sdprev-acc:hover{background:' + aHov + ';color:' + aTxH + '}');
            p.push('.suduma-tc-bannerprev .sdprev-dec{background:' + dBg + ';color:' + dTx + ';border:1px solid ' + dBd + '}');
            p.push('.suduma-tc-bannerprev .sdprev-dec:hover{background:' + dHov + ';color:' + dTxH + '}');
            p.push('.suduma-tc-bannerprev .sdprev-foot{margin-top:8px;font-size:12px}');
            p.push('.suduma-tc-bannerprev .sdprev-link{color:inherit;text-decoration:underline}');
            p.push('</style>');
            p.push('<div class="sdprev"><div class="sdprev-top"><span style="flex:1 1 240px">' + esc(tTxt) + '</span><span class="sdprev-b">');
            p.push('<button type="button" class="sdprev-dec">' + esc(tDec) + '</button>');
            p.push('<button type="button" class="sdprev-acc">' + esc(tAcc) + '</button>');
            p.push('</span></div>');
            if (iUrl) {
                p.push('<div class="sdprev-foot"><a class="sdprev-link" href="#" onclick="return false">' + esc(iLbl) + '</a></div>');
            }
            p.push('</div>');
            prev.innerHTML = p.join('');
        }
    }

    // Farbwähler ↔ Hex-Feld koppeln, Text-Felder binden + Banner neu bauen.
    function initConsentColors() {
        var valid = /^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/;
        // Editierbare Texte (Nachricht, Button-Labels, Info-Link) → Live-Rebuild.
        [].slice.call(document.querySelectorAll('.suduma-tc-ct')).forEach(function (t) {
            t.addEventListener('input', function () { saveConsentState(); buildConsentBanner(); });
        });
        [].slice.call(document.querySelectorAll('.suduma-tc-cc')).forEach(function (c) {
            c.addEventListener('input', function () {
                var hex = document.querySelector('.suduma-tc-cc-hex[data-cc="' + c.getAttribute('data-cc') + '"]');
                if (hex) { hex.value = c.value; }
                saveConsentState();
                buildConsentBanner();
            });
        });
        [].slice.call(document.querySelectorAll('.suduma-tc-cc-hex')).forEach(function (h) {
            h.addEventListener('change', function () {
                var v = h.value.trim();
                if (v.charAt(0) !== '#') { v = '#' + v; }
                if (valid.test(v)) {
                    var col = document.querySelector('.suduma-tc-cc[data-cc="' + h.getAttribute('data-cc') + '"]');
                    if (col) { col.value = v; }
                    h.value = v;
                }
                saveConsentState();
                buildConsentBanner();
            });
        });
    }

    // Baukasten: stellt den Tracking-Code aus Website + Häkchen live zusammen.
    function buildCode() {
        var out = document.getElementById('code-builder');
        if (!out) {
            return;
        }
        var url = out.getAttribute('data-matomo-url') || '/';
        var sel = document.getElementById('suduma-tc-code-site');
        var id = sel && sel.value ? sel.value : '1';
        var opt = {};
        [].slice.call(document.querySelectorAll('.suduma-tc-opt')).forEach(function (c) {
            opt[c.getAttribute('data-opt')] = c.checked;
        });

        var l = [];
        l.push('<!-- Matomo -->');
        l.push('<script>');
        l.push('  var _paq = window._paq = window._paq || [];');
        if (opt.cookies) { l.push("  _paq.push(['disableCookies']);"); }
        if (opt.dnt) { l.push("  _paq.push(['setDoNotTrack', true]);"); }
        if (opt.consent) { l.push("  _paq.push(['requireConsent']);"); }
        l.push("  _paq.push(['trackPageView']);");
        l.push("  _paq.push(['enableLinkTracking']);");
        l.push('  (function() {');
        l.push('    var u="' + url + '";');
        l.push("    _paq.push(['setTrackerUrl', u+'matomo.php']);");
        l.push("    _paq.push(['setSiteId', '" + id + "']);");
        l.push("    var d=document, g=d.createElement('script'), s=d.getElementsByTagName('script')[0];");
        l.push("    g.async=true; g.src=u+'matomo.js'; s.parentNode.insertBefore(g,s);");
        l.push('  })();');
        l.push('<\/script>');
        if (opt.consent) { l.push("<!-- Nach Zustimmung aufrufen: _paq.push(['setConsentGiven']); -->"); }
        l.push('<!-- End Matomo Code -->');

        out.value = l.join('\n');
        autoSize(out);
    }

    // Consent-Mode: Datenschutz-/Consent-Text live aus den Tracking-Optionen
    // (Baukasten-Häkchen) + IP-Anonymisierung generieren.
    function buildConsentInfo() {
        var ta = document.getElementById('code-consentinfo');
        if (!ta) {
            return;
        }
        var box = document.getElementById('suduma-tc-consentinfo');
        var anonOn = !!(box && box.getAttribute('data-anon') === '1');
        var mask = box ? parseInt(box.getAttribute('data-mask') || '2', 10) : 2;
        var opt = {};
        [].slice.call(document.querySelectorAll('.suduma-tc-opt')).forEach(function (c) {
            opt[c.getAttribute('data-opt')] = c.checked;
        });
        var ex = {
            1: '203.0.113.195 → 203.0.113.0',
            2: '203.0.113.195 → 203.0.0.0',
            3: '203.0.113.195 → 203.0.0.0',
            4: '203.0.113.195 → 0.0.0.0'
        };
        var hostSel = document.getElementById('suduma-tc-hosting');
        var host = hostSel ? hostSel.value : 'neutral';
        var p = [];
        p.push('WEB-ANALYSE MIT MATOMO');
        p.push('Diese Website nutzt Matomo, eine Open-Source-Software zur statistischen Auswertung der Besucherzugriffe (Reichweitenmessung). Zweck ist es, die Nutzung der Website zu verstehen, Inhalte und Angebot zu verbessern sowie technische Probleme zu erkennen.');
        if (host === 'self') {
            p.push('Matomo wird von uns selbst gehostet. Alle erfassten Daten verbleiben auf unserem eigenen Server und werden nicht an Dritte weitergegeben oder zu Werbezwecken verkauft.');
        } else if (host === 'cloud') {
            p.push('Matomo wird über den Dienst Matomo Cloud (Anbieter: InnoCraft Ltd.) betrieben. Die Daten werden in unserem Auftrag auf dessen Servern verarbeitet (Auftragsverarbeitung gemäss Art. 28 DSGVO) und nicht zu Werbezwecken an Dritte verkauft oder weitergegeben.');
        } else {
            p.push('Die erfassten Daten werden ausschliesslich zur Auswertung dieser Website verwendet und nicht zu Werbezwecken an Dritte verkauft oder weitergegeben.');
        }

        p.push('RECHTSGRUNDLAGE');
        if (opt.consent) {
            p.push('Die Verarbeitung erfolgt ausschliesslich auf Grundlage deiner Einwilligung gemäss Art. 6 Abs. 1 lit. a DSGVO – sowie, soweit Informationen auf deinem Endgerät gespeichert oder ausgelesen werden, § 25 Abs. 1 TTDSG. Deine Einwilligung ist freiwillig und kann jederzeit mit Wirkung für die Zukunft widerrufen werden.');
        } else {
            p.push('Die Verarbeitung erfolgt auf Grundlage unseres berechtigten Interesses an einer datensparsamen Reichweitenmessung gemäss Art. 6 Abs. 1 lit. f DSGVO.' + (opt.cookies ? ' Es werden hierbei keine Cookies bzw. keine auf deinem Endgerät gespeicherten Informationen verwendet.' : ' Bitte prüfe, ob für das Setzen von Cookies eine Einwilligung erforderlich ist.'));
        }

        p.push('WELCHE DATEN WERDEN VERARBEITET?');
        p.push('Erfasst werden insbesondere:\n- aufgerufene Seiten/URLs und Seitentitel\n- Datum, Uhrzeit und Dauer des Besuchs sowie die Abfolge der Seitenaufrufe\n- die zuvor besuchte Seite (Referrer) bzw. die Herkunft des Zugriffs\n- die (gekürzte) IP-Adresse und die daraus grob abgeleitete Region (Land/Stadt)\n- Gerätetyp, Betriebssystem, Browser samt Version und Bildschirmauflösung\n- die Spracheinstellung des Browsers\n- Aktionen wie Datei-Downloads, Klicks auf externe Links und ggf. interne Suchbegriffe');

        p.push('IP-ANONYMISIERUNG');
        if (anonOn) {
            p.push('Deine IP-Adresse wird vor jeder Speicherung gekürzt (Maskierung von ' + mask + ' Byte, z. B. ' + (ex[mask] || ex[2]) + ') und niemals vollständig gespeichert. Eine Identifizierung einzelner Personen anhand der IP-Adresse ist dadurch nicht möglich.');
        } else {
            p.push('Hinweis für den Betreiber: Die IP-Anonymisierung ist derzeit NICHT aktiviert – IP-Adressen werden vollständig verarbeitet. Für eine datenschutzkonforme Reichweitenmessung wird dringend empfohlen, die IP-Anonymisierung zu aktivieren (Tab „Ausschlüsse").');
        }

        p.push('COOKIES / WIEDERERKENNUNG');
        if (opt.cookies) {
            p.push('Es werden keine Cookies gesetzt. Wiederkehrende Besuche werden – wenn überhaupt – ausschliesslich anonym und ohne geräteübergreifende Identifizierung ausgewertet.');
        } else {
            p.push('Zur Wiedererkennung wiederkehrender Besuche setzt Matomo Cookies (kleine Textdateien) mit einer zufälligen Kennung auf deinem Endgerät. Sie dienen ausschliesslich der statistischen Auswertung. Speicherdauer: in der Regel bis zu 13 Monate (bitte an deine Konfiguration anpassen).');
        }

        if (opt.dnt) {
            p.push('DO NOT TRACK');
            p.push('Wir respektieren die „Do Not Track"-Einstellung deines Browsers: Ist sie aktiviert, findet keine Erfassung statt.');
        }

        p.push('SPEICHERDAUER');
        p.push('Die Daten werden nur so lange gespeichert, wie es für die genannten Zwecke erforderlich ist, und anschliessend gelöscht oder anonymisiert bzw. aggregiert. (Bitte deine konkrete Aufbewahrungsfrist eintragen.)');

        p.push('DEINE RECHTE');
        p.push('Dir stehen die Rechte auf Auskunft, Berichtigung, Löschung, Einschränkung der Verarbeitung, Datenübertragbarkeit und Widerspruch zu. Ausserdem hast du ein Beschwerderecht bei einer Datenschutz-Aufsichtsbehörde.' + (opt.consent ? ' Eine erteilte Einwilligung kannst du jederzeit mit Wirkung für die Zukunft widerrufen.' : ''));

        p.push('WIDERSPRUCH / OPT-OUT');
        if (opt.consent) {
            p.push('Du kannst deine Einwilligung jederzeit widerrufen – z. B. über den Cookie-/Consent-Hinweis bzw. den Link „Cookie-Einstellungen". Ab dem Widerruf findet keine weitere Erfassung statt.');
        } else {
            p.push('Du kannst der Erfassung jederzeit widersprechen. Nutze dazu den bereitgestellten Opt-out-Mechanismus (Opt-out-Link bzw. -iframe).');
        }

        p.push('— — —');
        p.push('Hinweis: Dieser Text wurde automatisch aus deinen aktuellen Matomo-Einstellungen erzeugt und ist eine Vorlage, KEINE Rechtsberatung. Bitte vor Veröffentlichung rechtlich prüfen und an deine konkreten Gegebenheiten anpassen (u. a. Verantwortlicher und Kontaktdaten, tatsächliche Aufbewahrungsfristen, anwendbares Recht wie DSGVO bzw. revDSG in der Schweiz).');

        ta.value = p.join('\n\n');
        autoSize(ta);
    }

    // Gewählte Tracking-Konfiguration (Baukasten) server-seitig speichern (AJAX).
    function saveBuilder(btn) {
        var opt = {};
        [].slice.call(document.querySelectorAll('.suduma-tc-opt')).forEach(function (c) {
            opt[c.getAttribute('data-opt')] = c.checked ? '1' : '0';
        });
        var body = 'nonce=' + encodeURIComponent(btn.getAttribute('data-nonce') || '')
            + '&cookies=' + (opt.cookies || '0')
            + '&dnt=' + (opt.dnt || '0')
            + '&consent=' + (opt.consent || '0');
        var info = document.getElementById('suduma-tc-builder-saved');
        fetch(btn.getAttribute('data-url'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body,
            credentials: 'same-origin'
        }).then(function () {
            if (info) {
                info.textContent = btn.getAttribute('data-saved') || '✓';
                setTimeout(function () { info.textContent = ''; }, 2500);
            }
        }).catch(function () {});
    }

    // Tracking-Code-Snippets: idSite je nach gewählter Website einsetzen + Baukasten.
    function initCodes() {
        var sel = document.getElementById('suduma-tc-code-site');
        var boxes = [].slice.call(document.querySelectorAll('.suduma-tc-codebox'));

        boxes.forEach(function (b) {
            if (b.getAttribute('data-tpl') === null) {
                b.setAttribute('data-tpl', b.value);
            }
        });
        function refresh() {
            var id = sel && sel.value ? sel.value : '1';
            boxes.forEach(function (b) {
                b.value = (b.getAttribute('data-tpl') || '').replace(/__IDSITE__/g, id);
            });
            buildCode();
            autoSizeCodes();
        }
        if (sel) {
            sel.addEventListener('change', refresh);
        }
        [].slice.call(document.querySelectorAll('.suduma-tc-opt')).forEach(function (c) {
            c.addEventListener('change', function () { buildCode(); buildConsentInfo(); });
        });
        if (boxes.length || document.getElementById('code-builder')) {
            refresh();
        }
        // Gemerkte Consent-Anpassungen (Farben/Texte/Hosting) ZUERST zurückspielen,
        // dann erst Banner/Text bauen — sonst überschreibt der Aufbau die Werte.
        restoreConsentState();
        initConsentColors();
        buildConsentBanner();
        buildConsentInfo();
        var hostSel = document.getElementById('suduma-tc-hosting');
        if (hostSel) { hostSel.addEventListener('change', function () { saveConsentState(); buildConsentInfo(); }); }
    }

    function copyBox(btn) {
        var ta = document.getElementById(btn.getAttribute('data-target'));
        if (!ta) {
            return;
        }
        var done = function () {
            var orig = btn.textContent;
            btn.textContent = btn.getAttribute('data-copied') || '✓';
            setTimeout(function () { btn.textContent = orig; }, 1500);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(ta.value).then(done).catch(function () {
                ta.select(); try { document.execCommand('copy'); done(); } catch (e) {}
            });
        } else {
            ta.select();
            try { document.execCommand('copy'); done(); } catch (e) {}
            if (window.getSelection) { window.getSelection().removeAllRanges(); }
        }
    }

    // -- Bereinigung: Besuche anklicken & löschen -------------------------

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
        });
    }

    function visitsLabels() {
        var box = document.getElementById('suduma-tc-visits');
        return {
            when: box ? (box.getAttribute('data-h-when') || 'When') : 'When',
            device: box ? (box.getAttribute('data-h-device') || 'Device') : 'Device',
            url: box ? (box.getAttribute('data-h-url') || 'URL') : 'URL',
            none: box ? (box.getAttribute('data-l-none') || 'No visits.') : 'No visits.',
            err: box ? (box.getAttribute('data-l-err') || 'Error.') : 'Error.',
            loaded: box ? (box.getAttribute('data-l-loaded') || '') : ''
        };
    }

    // Aktuelle Auswahl in das versteckte Feld + Zähler + Button-Status spiegeln.
    function updateSelection() {
        var box = document.getElementById('suduma-tc-visits');
        var hidden = document.getElementById('suduma-tc-delsel-ids');
        var count = document.getElementById('suduma-tc-selcount');
        var btn = document.getElementById('suduma-tc-delselbtn');
        var siteHidden = document.getElementById('suduma-tc-delsel-site');
        var siteSel = document.getElementById('suduma-tc-clean-site');
        if (siteHidden && siteSel) {
            siteHidden.value = siteSel.value;
        }
        var ids = [];
        if (box) {
            [].slice.call(box.querySelectorAll('.suduma-tc-visitcb')).forEach(function (c) {
                if (c.checked) {
                    ids.push(c.getAttribute('data-id'));
                }
            });
        }
        if (hidden) { hidden.value = ids.join(','); }
        if (count) { count.textContent = ids.length; }
        if (btn) { btn.disabled = ids.length === 0; }

        // Lösch-Vorschau: genau zeigen, welche Besuche entfernt werden.
        var prev = document.getElementById('suduma-tc-delpreview');
        if (prev && box) {
            if (!ids.length) {
                prev.innerHTML = '';
            } else {
                var rows = [];
                [].slice.call(box.querySelectorAll('.suduma-tc-visitcb')).forEach(function (c) {
                    if (!c.checked) { return; }
                    var tr = c.closest ? c.closest('tr') : null;
                    var td = tr ? tr.getElementsByTagName('td') : [];
                    rows.push({
                        when: td[1] ? td[1].textContent : '',
                        ip: td[2] ? td[2].textContent : '',
                        url: td[4] ? (td[4].getAttribute('title') || td[4].textContent) : ''
                    });
                });
                var max = 12;
                var title = (prev.getAttribute('data-title') || 'Diese %s Besuche werden gelöscht:').replace('%s', String(rows.length));
                var h = '<div class="suduma-tc-delpreview-title">' + esc(title) + '</div><ul>';
                rows.slice(0, max).forEach(function (r) {
                    h += '<li><span class="suduma-tc-dp-when">' + esc(r.when) + '</span> · '
                        + '<span class="suduma-tc-dp-ip">' + esc(r.ip) + '</span> · '
                        + '<span class="suduma-tc-dp-url">' + esc(r.url) + '</span></li>';
                });
                h += '</ul>';
                if (rows.length > max) {
                    var more = (prev.getAttribute('data-more') || '… und %s weitere').replace('%s', String(rows.length - max));
                    h += '<div class="suduma-tc-muted">' + esc(more) + '</div>';
                }
                prev.innerHTML = h;
            }
        }
    }

    function renderVisits(rows) {
        var box = document.getElementById('suduma-tc-visits');
        if (!box) {
            return;
        }
        var L = visitsLabels();
        if (!rows || !rows.length) {
            box.innerHTML = '<p class="suduma-tc-muted">' + esc(L.none) + '</p>';
            updateSelection();
            return;
        }
        var h = '<table class="suduma-tc-table suduma-tc-visitstable"><thead><tr>'
            + '<th><input type="checkbox" id="suduma-tc-selall"></th>'
            + '<th>' + esc(L.when) + '</th><th>IP</th><th>' + esc(L.device) + '</th><th>' + esc(L.url) + '</th>'
            + '</tr></thead><tbody>';
        rows.forEach(function (v) {
            h += '<tr><td><input type="checkbox" class="suduma-tc-visitcb" data-id="' + esc(v.idVisit) + '"></td>'
                + '<td>' + esc(v.when) + '</td><td>' + esc(v.ip) + '</td><td>' + esc(v.device) + '</td>'
                + '<td class="suduma-tc-url" title="' + esc(v.url) + '">' + esc(v.url) + '</td></tr>';
        });
        h += '</tbody></table>';
        box.innerHTML = h;
        updateSelection();
    }

    function loadVisits(btn) {
        var site = document.getElementById('suduma-tc-clean-site');
        var box = document.getElementById('suduma-tc-visits');
        var status = document.getElementById('suduma-tc-visits-status');
        if (!site || !box) {
            return;
        }
        var from = document.getElementById('suduma-tc-datefrom');
        var to = document.getElementById('suduma-tc-dateto');
        if (status) { status.textContent = '…'; }
        var params = 'idSite=' + encodeURIComponent(site.value)
            + '&segment=' + encodeURIComponent(cleanSeg)
            + '&dateFrom=' + encodeURIComponent(from ? from.value : '')
            + '&dateTo=' + encodeURIComponent(to ? to.value : '');
        fetch(btn.getAttribute('data-url'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: params,
            credentials: 'same-origin'
        }).then(function (r) {
            return r.text();
        }).then(function (t) {
            var data = null;
            try { data = JSON.parse(t); } catch (e) { data = null; }
            if (!data || data.error) {
                renderVisits([]);
                if (status) { status.textContent = visitsLabels().err; }
                return;
            }
            renderVisits(data);
            if (status) { status.textContent = data.length + ' ' + visitsLabels().loaded; }
        }).catch(function () {
            renderVisits([]);
            if (status) { status.textContent = visitsLabels().err; }
        });
    }

    // -- Tracking-Test: echten Live-Treffer auslösen + per AJAX prüfen --------
    // Startet einen Test-Token, öffnet die Website mit ?suduma_test=<token>
    // (der dort eingebaute Code feuert, Token befreit ihn einmalig vom Ausschluss)
    // und prüft, ob der Treffer ankam. Token wird am Ende wieder gelöscht.

    function runTest(btn) {
        var site = document.getElementById('suduma-tc-test-site');
        var out = document.getElementById('suduma-tc-test-result');
        var urlField = document.getElementById('suduma-tc-test-url');
        if (!site || !out) { return; }
        var idSite = site.value || '1';
        var startUrl = btn.getAttribute('data-start-url');
        var endUrl = btn.getAttribute('data-end-url');
        var checkUrl = btn.getAttribute('data-check-url');
        var okMsg = btn.getAttribute('data-ok') || 'OK';
        var failMsg = btn.getAttribute('data-fail') || '—';

        out.className = 'suduma-tc-testresult';
        out.textContent = btn.getAttribute('data-running') || '…';

        // WICHTIG: das Fenster SYNCHRON im Klick öffnen (sonst Popup-Blocker, weil
        // window.open nach dem AJAX nicht mehr als Nutzer-Geste gilt). Danach umleiten.
        var win = null;
        try { win = window.open('about:blank', '_blank'); } catch (e) { win = null; }

        // Bei ✗ aus den Diagnosedaten einen konkreten Grund + die Roh-Zahlen ableiten.
        function diagTail(d) {
            var t = ' [heute ' + (d.scanned | 0) + ' / Start ' + (d.bcount | 0) + ' Besuche, ID ' + (d.maxId | 0) + '/' + (d.baseline | 0) + ', seitStart ' + (d.sinceStart | 0)
                + ', ts ' + (d.nTs | 0) + ' vs start ' + (d.startTs | 0) + ', raw „' + (d.nRaw || '') + '"]';
            return t;
        }
        function diagHint(data) {
            if (!data) { return ' — keine Antwort vom Server (Prüf-Aufruf fehlgeschlagen).'; }
            if (data.reason === 'error') { return ' — Server-Fehler bei der Prüfung: ' + (data.error || 'unbekannt'); }
            if (data.ok === false) { return ' — Teststart fehlgeschlagen: ' + (data.error || 'keine Test-URL (ist die main_url der Website gesetzt?)'); }
            var d = data.diag;
            if (!d) { return ' — keine Diagnosedaten (reason=' + (data.reason || '?') + ').'; }
            var msg;
            if (d.siteDev) {
                msg = ' — Diese Website steht in DIESEM Plugin auf „Entwicklung" (Tab „Umgebung") → ich schliesse sie server-seitig vom Tracking aus. Auf „Live" stellen und erneut testen.';
            } else if (d.exclUnknown) {
                msg = ' — ABER: dein Code feuert korrekt (Matomo nimmt den Treffer mit 204 an)! Die Website-Einstellung „nur erlaubte URLs tracken" verwirft ihn aber, weil die getrackte Domain nicht in der URL-Liste der Website steht (erlaubt: ' + (d.siteUrls || d.siteMainUrl || '?') + '). Trage die Domain in den Website-Einstellungen ein ODER schalte „nur diese URLs" aus.';
            } else if (d.queued) {
                msg = ' — ABER: dein Code feuert korrekt! QueuedTracking ist aktiv → Treffer landen erst in einer Warteschlange und werden verzögert verarbeitet, daher im Echtzeit-Test nicht sichtbar. Verarbeite die Queue (Konsole: „console queuedtracking:process") oder deaktiviere QueuedTracking für den Test.';
            } else if (d.bypassActive === false) {
                msg = ' — Test-Bypass nicht aktiv. Bitte „core:clear-caches" ausführen und erneut testen.';
            } else if ((d.recentVisits | 0) === 0 && (d.scanned | 0) === 0) {
                msg = ' — diese Website hat zuletzt GAR keine Treffer. Sehr wahrscheinlich sendet dein Code eine andere Website-ID (setSiteId) oder eine andere Matomo-URL. Prüfe im Seiten-Quelltext, welche idSite/URL gesendet wird.';
            } else if ((d.scanned | 0) === 0) {
                msg = ' — heute kein Treffer (die Website wird sonst getrackt): mögliche Zeitzone/QueuedTracking — oder die Zustimmung löst kein _paq.push(["setConsentGiven"]) aus.';
            } else if (d.newestIp && d.ipExpectMatch === false && (d.sinceStart | 0) === 0) {
                msg = ' — es kommen Treffer rein, aber keiner seit Teststart: feuert der Code wirklich beim Laden? (Status der matomo.php-Anfrage im Netzwerk-Tab prüfen.)';
            } else {
                msg = ' — seit Teststart kein neuer Treffer erkannt.';
            }
            return msg + diagTail(d);
        }

        function done(ok, data) {
            // Sonderfall: Code feuert, aber auf eine ANDERE Website-ID.
            if (!ok && data && data.reason === 'wrongsite' && data.diag && data.diag.foundOnSite) {
                var fs = data.diag.foundOnSite;
                out.className = 'suduma-tc-testresult is-fail';
                out.textContent = '✗ Dein Code feuert — aber auf Website #' + fs.id + ' („' + fs.name + '"), nicht auf die getestete. Im Tracking-Code steht eine andere setSiteId. Trage dort die richtige Website-ID ein.';
                fetch(endUrl + '&idSite=' + encodeURIComponent(idSite), { method: 'POST', credentials: 'same-origin' }).catch(function () {});
                return;
            }
            out.className = 'suduma-tc-testresult ' + (ok ? 'is-ok' : 'is-fail');
            var msg = (ok ? '✓ ' : '✗ ') + (ok ? okMsg : failMsg);
            if (!ok) { msg += diagHint(data); }
            out.textContent = msg;
            fetch(endUrl + '&idSite=' + encodeURIComponent(idSite), { method: 'POST', credentials: 'same-origin' }).catch(function () {});
        }

        var token = '';
        var tries = 0;
        var lastData = null;
        function poll() {
            tries++;
            var fin = tries >= 22 ? '1' : '0';
            fetch(checkUrl + '&idSite=' + encodeURIComponent(idSite) + '&token=' + encodeURIComponent(token) + '&final=' + fin, { credentials: 'same-origin' })
                .then(function (r) { return r.text(); })
                .then(function (t) {
                    var data = null;
                    try { data = JSON.parse(t); } catch (e) { data = null; }
                    if (data) { lastData = data; }
                    if (data && data.found) { done(true, data); }
                    else if (tries < 22) { setTimeout(poll, 1800); }
                    else { done(false, lastData); }
                })
                .catch(function () {
                    if (tries < 22) { setTimeout(poll, 1800); } else { done(false, lastData); }
                });
        }

        // 1) Test starten (Token + Test-URL), 2) Website im (schon offenen) Tab laden, 3) prüfen.
        fetch(startUrl + '&idSite=' + encodeURIComponent(idSite), { method: 'POST', credentials: 'same-origin' })
            .then(function (r) { return r.text(); })
            .then(function (t) {
                var data = null;
                try { data = JSON.parse(t); } catch (e) { data = null; }
                if (!data || !data.ok || !data.testUrl) { if (win) { win.close(); } done(false, data); return; }
                token = data.token || '';
                if (urlField) { urlField.value = data.testUrl; }
                if (win && !win.closed) {
                    win.location.href = data.testUrl;
                } else {
                    // Popup wurde doch blockiert → Notfall: im selben Tab versuchen.
                    try { window.open(data.testUrl, '_blank'); } catch (e) {}
                }
                setTimeout(poll, 2000);
            })
            .catch(function () { if (win) { win.close(); } done(false); });
    }

    document.addEventListener('click', function (e) {
        if (!e.target || !e.target.closest) {
            return;
        }
        var add = e.target.closest('.suduma-tc-add');
        if (add) { e.preventDefault(); appendPreset(add); return; }
        if (e.target.closest('#suduma-tc-fromips')) { e.preventDefault(); segmentFromIps(); return; }
        var prev = e.target.closest('#suduma-tc-preview');
        if (prev) { e.preventDefault(); preview(prev); return; }
        var cp = e.target.closest('.suduma-tc-copy');
        if (cp) { e.preventDefault(); copyBox(cp); return; }
        var svb = e.target.closest('.suduma-tc-savebuilder');
        if (svb) { e.preventDefault(); saveBuilder(svb); return; }
        var load = e.target.closest('#suduma-tc-loadvisits');
        if (load) { e.preventDefault(); loadVisits(load); return; }
        var trun = e.target.closest('#suduma-tc-test-run');
        if (trun) { e.preventDefault(); runTest(trun); return; }
        var cf = e.target.closest('.suduma-tc-cleanfilter');
        if (cf) {
            e.preventDefault();
            cleanSeg = cf.getAttribute('data-seg') || '';
            [].slice.call(document.querySelectorAll('.suduma-tc-cleanfilter')).forEach(function (b) {
                b.classList.toggle('is-active', b === cf);
            });
            return;
        }
    });

    // Häkchen in der Besuchsliste: „alle" + einzelne.
    document.addEventListener('change', function (e) {
        var t = e.target;
        if (!t) {
            return;
        }
        if (t.id === 'suduma-tc-selall') {
            var box = document.getElementById('suduma-tc-visits');
            if (box) {
                [].slice.call(box.querySelectorAll('.suduma-tc-visitcb')).forEach(function (c) {
                    c.checked = t.checked;
                });
            }
            updateSelection();
            return;
        }
        if (t.classList && t.classList.contains('suduma-tc-visitcb')) {
            updateSelection();
        }
    });

    // Zweite Sicherheitsabfrage vor dem endgültigen Löschen (jedes Formular mit data-confirm).
    document.addEventListener('submit', function (e) {
        var f = e.target;
        if (f && f.getAttribute && f.getAttribute('data-confirm')) {
            var msg = f.getAttribute('data-confirm') || 'OK?';
            if (!window.confirm(msg)) {
                e.preventDefault();
            }
        }
    });

    // Mitwachsende Felder (z. B. Ausschluss-Listen) beim Tippen auf Inhaltshöhe bringen.
    document.addEventListener('input', function (e) {
        if (e.target && e.target.classList && e.target.classList.contains('suduma-tc-grow')) {
            autoSize(e.target);
        }
    });

    // Readonly-Felder (z. B. Opt-out-Link) bei Fokus markieren.
    document.addEventListener('focus', function (e) {
        if (e.target && e.target.classList && e.target.classList.contains('suduma-tc-selectable')) {
            e.target.select();
        }
    }, true);

    function init() {
        initTabs();
        initCodes();
        // Schnellfilter-Segment aus dem aktiven Chip vorbelegen, damit auch ohne
        // Klick nie mit leerem Segment (= alles) geladen wird.
        var af = document.querySelector('.suduma-tc-cleanfilter.is-active');
        if (af) { cleanSeg = af.getAttribute('data-seg') || ''; }
    }

    if (document.readyState !== 'loading') {
        init();
    } else {
        document.addEventListener('DOMContentLoaded', init);
    }
})();
