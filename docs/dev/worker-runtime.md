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
- Ein Zielverzeichnis derselben Generation, das ein registrierter lebender Worker (STARTING/RUNNING) nutzt, wird nicht
  unter ihm ersetzt: die Vorbereitung endet `busy` und wird mit Backoff wiederholt, bis der Worker beendet ist. Alte
  Generationen entfernt `remove_unused()` erst, wenn kein registrierter Worker sie mehr nutzt.
- Tests: `tests/runtime_installer_test.php` (beschädigte Laufzeit, kein Match während des Wechsels, keine Ersetzung
  unter lebendem Worker, parallele Anforderung, Rechte), `tests/worker_registry_test.php` (Generation in Reaper und
  Spawn, #184).

## Sandbox: Sicherheitsentscheidung

Chrome läuft standardmäßig mit `--no-sandbox`. Der Worker läuft unter dem unprivilegierten Konto des Webservers; dort
kann Chromes eigene Sandbox in der Regel nicht starten (keine User-Namespaces, kein setuid-Helfer), und ein Worker, der
nicht startet, bringt keine Sicherheit, sondern einen Stillstand. **Restrisiko:** Eine Lücke im Renderer wäre nicht
durch Chromes Sandbox, sondern nur durch die Rechte des Webserver-Kontos begrenzt. Gemindert wird es dadurch, dass der
Browser ausschließlich die eigene Moodle-Instanz unter `worker_base_url` aufruft (keine fremden Inhalte), mit eigenem
Profil und eigenem Cache (0700). Wo das Konto die Sandbox ausführen kann, schaltet `CATQUIZLAB_CHROME_SANDBOX=1` im
Prozessumfeld des Workers sie ein; der Selbsttest meldet `sandbox=on|off`.

## Prüfung in jeder Iteration

`tools/qs.sh` Schritt `worker-runtime`: Node ≥ 22.12.0, Pin und `engines` = `runtime_generation`, Lockfile vollständig
und mit `npm ci` installierbar, `npm audit --omit=dev --audit-level=high` (ein unerreichbares Registry ist ein Fehler,
kein „sauber“). Dazu `worker/test/runtime_pin.test.js`, `tests/runtime_installer_test.php`,
`tests/runtime_preflight_test.php`.
