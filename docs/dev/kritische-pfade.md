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
| Nimmt die zentrale Installation einen Lauf an? | `hub_test`: vollständig, gleiche Zahlen | `hub_test`: nicht angeboten, falsche Rolle, beschädigt, widersprüchlich, unterbrochen |
| Auskunft und Löschung nach DSGVO | `privacy/provider_test` | dieselben: fremde Daten bleiben unverändert |
| Darf eine Reparatur ausgeführt werden? | `repair_plan_test`, `actions_matrix.spec.js`: das Formular der Vorschau | `repair_plan_test`: veralteter Stand; `actions_matrix.spec.js`: jede der 74 Aktionen ohne Schlüssel, als Link, ohne Bestätigung und ohne Recht; danach ist nichts verändert |
| Darf ein einzelner Versuch gestoppt werden? | `sitting_control_test`: wartend und in Bearbeitung, danach erneut angestellt | `sitting_control_test`: schon beendet, inzwischen andere Ausführung, späte Meldung |
| Dürfen alle unvollständigen Versuche wieder eingereiht werden? | `incomplete_recovery_test`, `incomplete_recovery_race_test` | `incomplete_recovery_race_test`: Absturz an jeder Stelle, später Bericht, zweite Bestätigung, während die erste ausgeführt wird |
| Darf ein Kurs geändert werden, in dem gespielt wird? | `course_gate_test`: jeder Versuch geht danach weiter | `course_gate_test`, `course_race_test`: vor und nach dem Commit, zurückgerollt; zwei Läufe in einem Kurs; Anhalten, Fortsetzen, verlängerte und verlorene Lease, später Bericht |
| Darf neu gemessen werden? | `remeasure_test`, echter Worker | `remeasure_test`: jedes Hindernis einzeln; `remeasure_race_test`: vier gleichzeitige Bestätigungen, Abbruch, Stopp dazwischen |
| Darf der Kurs jetzt geändert werden? | `course_gate_test`: wenn kein Versuch eine Seite öffnet; danach geht es weiter | `course_gate_test`: ein Versuch hält nicht an, dann ändert sich nichts; abgestürzte Änderung wird zurückgenommen; verspäteter Halter ändert nichts |
| Wie viel Hintergrundarbeit gleichzeitig? | `work_budget_test`: bis zur Grenze | `work_budget_test`: keine Arbeit darüber, Anteile abgestürzter Prozesse werden frei |
| Geht Arbeit in Paketen weiter? | `mass_chain_test`, `setup_packets_test`: jedes Stück genau einmal | `mass_chain_test`: Abbruch im Paket, Stopp, abgelöste Kette |
| Welche Log-Einträge werden gelöscht? | `log_cleanup_test`: nur die der Simulation, vor dem Zeitpunkt | `log_cleanup_test`: echte Personen, spätere Einträge und fremde Komponenten bleiben |
| Löschung, während ein Worker meldet | `privacy_race_test`: erst die Meldung, dann die Löschung | `privacy_race_test`: die späte Meldung legt nichts wieder an |
| Installation, Upgrade, Deinstallation | Site und `tools/artifact_drill.sh` auf PostgreSQL und MariaDB | `simulated_account_test`, `runtime_installer_test`: Fehler unterwegs |

**Gemessene Zweige:** Nur Node misst Zweige; die Zahl des Workers steht im Bericht der CI. PHPs Treiber pcov kennt keine
Zweige. Für PHP ist deshalb diese Tabelle der Nachweis, keine Prozentzahl.
