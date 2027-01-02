# Supportvertrag: welche Versionen geprüft sind (#204)

[English](supportvertrag.en.md)

Unterstützt ist, was die CI für jedes Release spielt, jede Kombination mit allen Unit-Tests auf beiden Datenbanken:

| Moodle | PHP | MariaDB | PostgreSQL |
|---|---|---|---|
| 4.5 | 8.2, 8.3 | 10.11 | 16 |
| 5.2 | 8.3 | 10.11 | 16 |
| 5.3 | 8.3, 8.4 | 11.4 | 17 |

Behat, das Upgrade ab 0.7.60, die Oberfläche und der echte Worker laufen auf allen drei Moodle-Versionen.

| Unbestätigt | Grund | Was dort geschieht |
|---|---|---|
| Moodle 5.0 | wird von Moodle nicht mehr unterstützt; aus der CI genommen | lässt sich ohne Warnung installieren |
| Moodle 5.1 | nicht Teil der CI | lässt sich ohne Warnung installieren |
| PHP 8.1 | seit 31.12.2025 ohne Support; Moodle 4.5 nimmt es noch an | lässt sich ohne Warnung installieren |
| Andere Datenbanken (MySQL, Aurora, SQL Server) | nicht Teil der CI | lässt sich installieren, soweit Moodle es zulässt |

„Unbestätigt“ heißt: nicht unterstützt, denn niemand hat es geprüft. Es ist kein Fehler bekannt, und es ist nichts zugesagt. Moodle lässt sich das nicht
mitteilen: `supported` in `version.php` nennt einen Bereich von einer Version bis zu einer anderen (`[405, 503]`), und keine
Version dazwischen lässt sich herausnehmen. Für Forschungsdaten gehört eine Kombination der ersten Tabelle auf den Server.

Auch die Übung zu Sicherung und Wiederherstellung (`tools/artifact_drill.sh`) und die
[Anleitung dazu](sicherung-wiederherstellung.md) gelten für die erste Tabelle.

`test_docs_contract.py` vergleicht diese Seite, die englische, die README, `version.php` und die Matrizen beider CI-Workflows. Wer
eine Version in die CI aufnimmt oder herausnimmt, muss alle ändern, sonst ist die CI rot.
