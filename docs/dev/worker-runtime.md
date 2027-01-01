# Worker-Laufzeitumgebung: Pin, Prüfung, sicherer Wechsel (#196, seit 0.8.1)

## Was festgelegt ist

- **Puppeteer exakt 26.1.0** (`worker/package.json`, kein Bereich) mit vollständigem `package-lock.json` (jedes Paket mit
  `resolved` und `integrity`). Installiert wird nur mit `npm ci`; ohne Lockfile wird nichts installiert – kein
  `npm install`, kein Update, kein „neueste“-Fallback, weder im Plugin noch in der CI.
- **Node 22.12.0 oder neuer, semantisch geprüft** (PHP `runtime_generation::node_ok()`, Worker `nodeOk()`, Setup/Health,
  CI `node-version: '^22.12.0'`). Puppeteer 26 ist ein ES-Modul, das der Worker per `require()` lädt; das kann Node ohne
  Schalter erst ab 22.12.0. 22.11 hat dieselbe Hauptversion und scheitert – deshalb kein Vergleich nach Hauptversion.
  Ein Worker auf zu altem Node beendet sich, bevor er etwas beansprucht.
- **Browser** aus dem gepinnten Puppeteer (26.1.0 → Chrome for Testing 159.0.8154.59), installiert über Puppeteers
  eigene Kommandozeile, deren Pfad aus den Paketmetadaten (`bin`) gelesen und innerhalb des Pakets aufgelöst wird; keine
  fest kodierte interne Datei. `headless: true` (der neue Headless-Modus).

## Generationen und Wechsel

Eine Version verlangt einen Fingerabdruck (`runtime_generation::required()`: Worker-Code, Manifest, Lockfile,
Node-Minimum, Worker-Vertrag). Freigegeben ist der in `runtimereleased`. Weichen sie ab, ist ein Wechsel offen:

1. **Anstoß, ereignisgetrieben und einmal:** Installation und Upgrade reihen nur den Task `runtime_upgrade` ein
   (`runtime_installer::request()`, idempotent über Moodles `reschedule_or_queue_adhoc_task`) – kein npm, kein Netz im
   Upgrade-Request oder seiner Transaktion. Eine Auslieferung ohne Versionssprung erkennt der nächste Start
   (`worker_launcher`) oder das Setup und stößt denselben Task an. Kein Watchdog, keine periodische Prüfung.
2. **Vorbereitung daneben:** unter der Sperre `local_catquizlab_runtime/upgrade` (nie zweimal gleichzeitig) in
   `worker-runtime/gen-<fp>.tmp-<pid>`: Node prüfen, Rechte und Platz im tatsächlichen Ausführungskontext, `npm ci` mit dem
   npm der gewählten Node, installierte Puppeteer-Version = Pin, Browser installieren, Selbsttest des Workers mit echtem
   Browserstart und -ende.
3. **Aktivierung:** Umbenennen nach `gen-<fp>` (atomar), dann die Freigabe unter der Claim-Sperre. Ab ihrem Commit
   bekommt ein Prozess der alten Generation keine neue Arbeit (Claim und Registrierung binden den Fingerabdruck); was er
   spielt, endet wie sonst. Betreiberpause, globale Steuerung, HOLDs und Breaker bleiben unberührt.
4. **Aufräumen:** eine alte Generation (und die Module von vor den Generationen) wird entfernt, sobald kein registrierter
   Worker sie mehr nutzt.

Solange ein Wechsel offen ist, startet `worker_launcher` keinen Worker (`runtime-switch-pending`): weder mit der alten,
zum neuen Plugin womöglich unpassenden Laufzeit noch mit einer ungeprüften.

## Fehler

| Grund | Zustand | Wiederholung |
|---|---|---|
| `node` (fehlt, zu alt, kein npm), `rights`, `disk`, `network` | `blocked` | nur auf Betreiberhandlung („Ausführungsumgebung einrichten“) |
| `npm`, `browser`, `cli`, `version`, `lockfile`, `selftest`, `busy` | `failed` | Moodle-Retry des Tasks mit Backoff, höchstens 5 Versuche, danach Betreiberhandlung |

In jedem Fall bleiben Daten, Warteschlange und die zuletzt freigegebene Laufzeit erhalten; nichts Halbfertiges bleibt
liegen. Der Zustand (Soll/Ist, Grund, gekürzte Ausgabe ohne Proxy-Zugangsdaten, Versionen von Node, Puppeteer und
Browser) steht im Setup unter „Worker-Laufzeitumgebung dieser Version“ und im Debug-Trace. Kein Root, kein apt, kein
`chown`/`chmod`/`sudo`, kein Beenden von Prozessen; die Verzeichnisse bleiben 0700 unter dem Datenverzeichnis des Plugins.

## Unverändert heißt intakt; Wechsel nur mit Drain (Re-Audit 11.12.2026, seit 0.8.0 / 2026121500)

- „Unverändert“ (nichts installiert, nichts geladen) gilt nur, wenn die freigegebene Laufzeit die geforderte ist **und**
  auf der Platte intakt: Verzeichnis, `package-lock.json`, `node_modules/puppeteer` in der gepinnten Version und ein
  Browser im Cache der Worker (`runtime_installer::intact()`, reine Dateiprüfungen, nur bei Setup und Wechsel, nie pro
  Claim). Eine beschädigte Laufzeit wird neu vorbereitet; bis dahin ist nichts freigegeben.
- Unter der Installer-Sperre wird erneut gelesen (Soll, Wechselzustand, Intaktheit): ein paralleler Auftrag, der
  dieselbe Vorbereitung inzwischen abgeschlossen hat, führt zu „unverändert“, nicht zu einer zweiten Installation.
- Während eines Wechsels (`switch_pending`) passt **keine** Laufzeit: der Claim gibt auch Workern der bisher
  freigegebenen Laufzeit nichts Neues (`runtime_generation::matches()`), bis die geforderte freigegeben ist.
- Ein Zielverzeichnis derselben Generation, das ein registrierter Worker ohne gesehenes Ende (STARTING/RUNNING oder `lost:heartbeat`) nutzt, wird nicht
  unter ihm ersetzt: die Vorbereitung endet `busy` und wird mit Backoff wiederholt, bis der Worker beendet ist. Alte
  Generationen entfernt `remove_unused()` erst, wenn kein registrierter Worker sie mehr nutzt.
- Tests: `tests/runtime_installer_test.php` (beschädigte Laufzeit, kein Match während des Wechsels, keine Ersetzung
  unter lebendem Worker, parallele Anforderung, Rechte), `tests/worker_registry_test.php` (Generation in Reaper und
  Spawn, #184).

## Sandbox: Sicherheitsentscheidung (geprüft 16.12.2026, #196 AK05)

**Geprüft, nicht angenommen.** Auf dem Entwicklungshost (Kernel 6.18, `max_user_namespaces` 32005, `unshare -U` als
`www-data` möglich) startet der gepinnte Chrome 159.0.8154.59 als unprivilegiertes Konto `www-data` **mit** seiner
Sandbox: die Renderer laufen in einem eigenen User-Namespace (`uid_map 33 33 1`, Namespace ≠ dem des Kontos) mit
seccomp-Filter (`Seccomp: 2`). Als `root` verweigert Chrome die Sandbox („Running as root without --no-sandbox is not
supported“) — so laufen Container-CI und dieser Entwicklungshost selbst. Rohprotokoll: Nachweispaket
`196/04-sandbox-probe.txt`.

**Entscheidung.** Der Standard bleibt `--no-sandbox` (Betrieb ohne Sandbox), weil (1) die Ausführbarkeit der Sandbox
vom Host abhängt — Kernel-Schalter, AppArmor-Profil für User-Namespaces (Ubuntu ≥ 23.10 sperrt sie standardmäßig), Root-
oder Container-Betrieb — und ein Worker, der dort nicht startet, keine Sicherheit, sondern einen Stillstand bringt, und
(2) das Plugin keine systemweite Einstellung ändert (kein setuid-Helfer, kein sysctl, kein AppArmor-Profil). **Wo sie
läuft, wird sie empfohlen:** der Selbsttest (Einrichtung und jede Runtime-Vorbereitung) probiert bei abgeschalteter
Sandbox einen Start mit Sandbox und meldet `sandbox available=yes|no (Grund)`; bei `yes` schaltet
`CATQUIZLAB_CHROME_SANDBOX=1` im Prozessumfeld des Workers sie ein, der Selbsttest meldet dann `sandbox=on`.

**Restrisiko** ohne Sandbox: Eine Lücke im Renderer wäre nicht durch Chromes Sandbox, sondern nur durch die Rechte des
Webserver-Kontos begrenzt. Gemindert, nicht beseitigt, dadurch, dass der Browser ausschließlich die eigene
Moodle-Instanz unter `worker_base_url` aufruft (keine fremden Inhalte), mit eigenem Profil und Cache (0700), und dass
ein Update des Pins das Risiko nicht behebt. Der Browser ist der von Puppeteer gepinnte Build aus `PUPPETEER_CACHE_DIR`;
ein geerbtes `PUPPETEER_EXECUTABLE_PATH` wird für Worker und Selbsttest entfernt (auf dem Entwicklungshost startete der
Selbsttest sonst Chrome 158 aus `/usr/bin/google-chrome`).

## Intakt heißt: Lockfile, Pakete, Baum, gepinnter Browser (Re-Audit 16.12.2026, #196 AK02/AK03)

- `runtime_installer::intact()` prüft: Manifest und Lockfile der Laufzeit byte-gleich mit denen des Release; jedes vom
  Lockfile aufgelöste Paket vorhanden und in seiner Version (fehlende optionale anderer Plattformen ausgenommen); den
  Baum `node_modules` Datei für Datei gegen den bei der Installation geschriebenen Hash (`.catquizlab-tree.sha256`);
  den von `puppeteer-core` gepinnten Chrome-Build als ausführbare Datei im Worker-Cache (ein leeres Verzeichnis oder ein
  anderer Build genügt nicht).
- `runtime_installer::verify_released()` (Start, Einrichtung, Statusprüfung — nie je Claim): eine beschädigte
  freigegebene Laufzeit wird **zurückgezogen** (`runtime_generation::revoke()`): nichts passt mehr zu ihr, ein Wechsel
  ist offen, kein Worker startet, die Vorbereitung wird einmal angefordert; Zustand „defect“ mit Befund.
- **Einmalige Folge beim Upgrade auf 2026121600:** Laufzeiten, die vor diesem Build vorbereitet wurden, haben noch keinen
  Baum-Hash; sie gelten als nicht intakt und werden einmal neu vorbereitet (npm ci, der vorhandene Browser bleibt im
  Cache). Auf dem Entwicklungshost: 3 s, danach „unchanged“ ohne Installation (`196/02-prepare-twice.txt`).
- In Gebrauch ist eine Laufzeit, solange ein registrierter Prozess auf ihr kein gesehenes Ende hat
  (`worker_registry::ended()`): auch ein vom Heartbeat-Reaper als abgestürzt markierter (`lost:heartbeat`) hält sie.

## Was läuft, ist das Gepinnte (Re-Audit rev2 16.12.2026, seit 2026121700, #196 AK02–AK04)

- **Auflösung.** Node sucht Module zuerst neben dem Skript; ein `node_modules` neben `run_attempt.js` (Checkout,
  Testinstallation, andere Version) gewann gegen `NODE_PATH`. Der Launcher und der Selbsttest des Installers setzen
  deshalb `CATQUIZLAB_RUNTIME=<Laufzeit>/node_modules`; der Worker lädt Puppeteer dann nur von dort
  (`resolvePuppeteer()/loadPuppeteer()`, realpath innerhalb der Laufzeit) und bricht sonst ab. Ohne die Variable (Checkout
  von Hand, CI mit eigenem `npm ci`) gilt Nodes eigene Suche.
- **Vergleich mit dem Pin.** Der Selbsttest meldet `info puppeteer-resolved=…`, `info browser-executable=…` und die
  Browserversion; `runtime_installer::pin_mismatch()` verlangt: Puppeteer in dieser Laufzeit, der ausführbare Browser des
  gepinnten Builds im Worker-Cache, dessen Version. Abweichung oder fehlende Meldung: Grund `version`, nichts
  freigegeben, nichts zurückgelassen (fail closed). Beleg 196/02-prepare-twice (Chrome 158 bei Pin 159, dennoch
  freigegeben) ist damit ein Negativfall; Fixtures: anderer Build, Puppeteer neben dem Skript, anderer Browser, nichts
  gemeldet (PHPUnit), dieselben real gegen eine echte Laufzeit (`196/prepare-twice-pin-*.txt`).
- **Aktivierung unter der Claim-Sperre.** Prüfen „niemand nutzt sie“, Entfernen, Umbenennen an den Platz, Freigabe und
  Entfernen ungenutzter Laufzeiten geschehen in einem kritischen Abschnitt (`activate()`); Registrierungen nehmen dieselbe
  Sperre. `verify_released()` widerruft nur unter der Sperre; ist sie belegt, wird nicht widerrufen, der Befund aber
  zurückgegeben — der Start startet nichts (fail closed), die nächste Prüfung widerruft.
- **Verlorene Generation behält ihre Identität.** Die stabile Slot-ID einer Generation, die der Heartbeat-Reaper für
  verloren hält (Ende nicht gesehen), bekommt kein neuer Prozess — weder per Launcher-Start noch per Adoption
  (`previous-generation-unconfirmed`). So bleibt ihre Zeile mit ihrer Laufzeit sichtbar, `remove_unused()` entfernt die
  Laufzeit nicht unter ihr. Erst ihr eigener Stoppbericht oder ihre PID auf ihrem Host als beendet gibt die ID frei.
  Ein als laufend registrierter Prozess derselben ID wird weiterhin durch die neue Generation abgezäunt (#184).
- **No-Sandbox bleibt ein Befund.** Die Version des Browsers ändert am Restrisiko ohne Sandbox nichts (Abschnitt oben).

## Prüfung in jeder Iteration

`tools/qs.sh` Schritt `worker-runtime`: Node ≥ 22.12.0, Pin und `engines` = `runtime_generation`, Lockfile vollständig
und mit `npm ci` installierbar, `npm audit --omit=dev --audit-level=high` (ein unerreichbares Registry ist ein Fehler,
kein „sauber“). Dazu `worker/test/runtime_pin.test.js`, `tests/runtime_installer_test.php`,
`tests/runtime_preflight_test.php`.
