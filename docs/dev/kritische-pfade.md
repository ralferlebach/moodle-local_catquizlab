# Kritische Pfade und ihre Tests (#205)

[English](kritische-pfade.en.md)

Eine Zeilenabdeckung sagt nicht, ob eine Entscheidung in beide Richtungen geprüft ist. Für die Entscheidungen, an denen Rechte,
Daten oder laufende Versuche hängen, steht das hier. Beide Ausgänge haben einen Test. Tests ohne Zusatz liegen in `tests/`,
„Site“ meint `tools/coverage/` ([testabdeckung.md](testabdeckung.md)).

| Entscheidung | Zugelassen | Abgewiesen oder Fehlerfall |
|---|---|---|
| Wer darf eine Aktion ausführen? | Site: jede Seite und Aktion mit dem nötigen Recht | Site: jede Aktion mit jedem kleineren Recht, ohne Anmeldung, ohne Sitzungsschlüssel, als Link; danach ist nichts verändert |
| Wer darf die Site einrichten? | `site_authority_test`: Verwaltung, mit Protokoll | `site_authority_test`: Operator ändert nichts |
| Wer darf einen Webservice aufrufen? | `external_test`, `hub_test`, echter Worker | `service_contract_test`: jeder Dienst ohne Recht |
| Welche Dateien reagieren über das Web? | Site: alle Seiten | `web_reach_test`, Site: alle anderen Dateien tun nichts |
| Wohin darf der Dienstschlüssel? | `site_authority_test`: eigene Adresse | `site_authority_test`: fremde Adresse, Weiterleitung; Worker: `login.test.js` |
| Ist ein simuliertes Konto offen? | `simulated_account_test`: solange die Testbearbeitung läuft | `simulated_account_test`: danach, nach Abbruch, Upgrade und Deinstallation geschlossen |
| Darf gelöscht werden? | `purger_test`, Site: mit eingetipptem Namen | `purger_test`: ohne Recht, während gespielt wird, falscher Name |
| Pause, Stopp, Fortsetzen | `global_control_test`, `experiment_resume_test`, Site: ganzer Lebenslauf | `global_control_test`: keine neue Arbeit, abgelehnte Eingriffe; `fence_race_test`: gleichzeitig |
| Wer bekommt eine Testbearbeitung? | `external_test`, Worker-E2E | `claim_order_test`, `worker_admission_test`: zu früh, falsche Reihenfolge, veraltete Generation |
| Zählt ein Ergebnis? | `host_reconciliation_test`, `golden_pairs_test` | `host_reconciliation_test`: Absturz an jeder Stelle, doppelte und späte Meldung |
| Passt ein gespeichertes Ergebnis noch? | `result_snapshots_test` | `result_snapshots_test`: jede Änderung macht es ungültig, auch während des Aufbaus |
| Nimmt die zentrale Installation einen Lauf an? | `hub_test`: vollständig, gleiche Zahlen | `hub_test`: falsche Rolle, beschädigt, widersprüchlich, unterbrochen |
| Auskunft und Löschung nach DSGVO | `privacy/provider_test` | dieselben: fremde Daten bleiben unverändert |
| Installation, Upgrade, Deinstallation | Site und `tools/artifact_drill.sh` auf PostgreSQL und MariaDB | `simulated_account_test`, `runtime_installer_test`: Fehler unterwegs |

**Gemessene Zweige:** Nur Node misst Zweige; die Zahl des Workers steht im Bericht der CI. PHPs Treiber pcov kennt keine
Zweige. Für PHP ist deshalb diese Tabelle der Nachweis, keine Prozentzahl.
