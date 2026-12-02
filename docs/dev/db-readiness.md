# Datenbank-Bereitschaft (#182, seit 0.7.93)

`local_catquizlab\local\db_readiness` liest nur. Es setzt nichts, macht kein DDL, liest kein fremdes Schema und braucht
keine Rechte über die Moodle-Verbindung hinaus.

## Quellen

| Backend | Werte | Abfrage |
|---|---|---|
| MariaDB/MySQL | innodb_buffer_pool_size, …_max, …_auto_min, innodb_log_file_size, max_connections, innodb_lock_wait_timeout, innodb_flush_log_at_trx_commit, performance_schema, thread_handling, version | `information_schema.GLOBAL_VARIABLES` |
| MariaDB/MySQL | Threads_connected, Max_used_connections, Innodb_buffer_pool_reads/_read_requests, Innodb_log_waits, Innodb_row_lock_waits, Aborted_connects (ein Messpunkt, keine Rate) | `information_schema.GLOBAL_STATUS` |
| MariaDB/MySQL | Daten + Indizes und Zeilenschätzung der eigenen Tabellen (Präfix der Website) | `information_schema.TABLES` des aktuellen Schemas |
| PostgreSQL | shared_buffers, max_connections, effective_cache_size, server_version | `pg_settings` (Einheiten in Byte umgerechnet) |
| PostgreSQL | Verbindungen der eigenen Datenbank | `pg_stat_activity` |
| PostgreSQL | `pg_total_relation_size` und `reltuples` der eigenen Tabellen | `pg_class` im aktuellen Schema |

Jede Abfrage ist eine einzelne, nach der Zahl der Tabellen begrenzte Abfrage; keine Tabelle wird gescannt. Eine
Abfrage, die scheitert, macht nur ihre Werte unbekannt. Die Fakten werden 300 s in der Plugin-Konfiguration gehalten.
„Neu lesen“ liest sofort.

## Befunde und Formeln

| Schlüssel | Regel | Status |
|---|---|---|
| coverage | Pool bzw. shared_buffers / (Daten + Indizes der Website) < 0,25 | Warnung, sonst OK. Deckung, keine Trefferquote |
| poolrelation | aktuell > Maximum; auto_min ≥ Maximum (keine Verkleinerung bei Druck); auto_min > aktuell | Warnung |
| poolrelation | auto_min = 0 | unbekannt: versionsabhängig, nicht bewertet |
| poolrelation | weder Maximum noch auto_min vorhanden (MySQL, ältere MariaDB) | nicht anwendbar |
| durability | innodb_flush_log_at_trx_commit ≠ 1 | Warnung, 1 empfohlen, nichts geändert |
| redo | Innodb_log_waits > 0 | Warnung, als Zählung seit Serverstart |
| connections | Worker-Plätze + 20 Reserve > max_connections (`short`) oder Max_used_connections ≥ max_connections (`reached`) | Warnung |
| connections | (Annahme) | höchstens eine laufende Anfrage je Worker |
| lockwait, perfschema, threads | berichtet | nie ein Fehlerkriterium |
| noninnodb | Tabellen der Website ohne InnoDB | Warnung |
| growth | geplante Antworten × Byte je Antwort der Question Engine (1 × question_attempts + 2 × steps + 2 × step_data, je Größe/Zeilen) + Bearbeitungen × Trace-Byte je Bearbeitung | Schätzung, Platte, nicht RAM |
| growth | keine Zeilen zum Messen | unbekannt |

Das CLARA-Profil vom 29.11.2026 (8 GiB Pool, 16 GiB Maximum, 4 GiB auto_min) ist ein Referenzprofil der Tests, kein
Mindestwert.

## Wo sichtbar

- Moodle-Leistungsprüfungen: `local_catquizlab_performance_checks()`, Check `local_catquizlab\check\db_readiness`.
- Bestätigungsseite „Fortsetzen“, mit „Neu lesen“.
- Meldung nach dem Start eines Runs, nur bei Warnungen.

Ein Befund ist nie eine Sperre. Für Lock-Contention bleibt #177 zuständig: Der Check ersetzt weder Lock-Graph noch
Benchmark.

## Grenzen

- Die Bedeutung von auto_min = 0 ist nicht belegt und wird als unbekannt ausgegeben.
- RAM, cgroup und Swap des DB-Hosts werden nicht gelesen; eine entfernte Datenbank ist nicht der PHP-Host.
- Eine Rate braucht zwei Messpunkte und wird nicht behauptet.
- Ein Lauf unter eingeschränkten Rechten ist nicht getestet: Die lokalen Konten haben alle Rechte. `information_schema`
  ist auch ohne PROCESS lesbar.
- Die Behat-/UI-Abdeckung der Hinweise fehlt noch (#182 DoD03).
