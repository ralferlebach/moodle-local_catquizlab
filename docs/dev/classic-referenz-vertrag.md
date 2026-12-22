# CLASSIC-Referenz über Kampagnen: wissenschaftlicher Vergleichsvertrag (#198)

Stand: Re-Audit 2026122200. Code: `classes/local/classic_reference.php`, `classes/local/mode_detection.php`,
`research/R/detection.R`.

## Wann eine Quell-Sitzung Referenz einer Ziel-Sitzung ist

1. **Zelle:** gleiche Bedingungen außer Strategie und Budget (Tier, Modell, Poolvariante, Störstärke, Stratum,
   Schweregrad, Replikation), genau ein CLASSIC-Lauf der Quelle je Bedingung.
2. **Zufall:** beide Läufe RNG-Schema 2, gleicher Master-Seed, gleiche Antwort-Seeds (CRN).
3. **Pool:** Item für Item gleich (kanonischer Schlüssel, Inhalts- und Realisierungs-Fingerprint). Ein Schlüssel,
   der doppelt vorkommt, oder ein Item ohne Fingerprint macht den Pool unvergleichbar.
4. **Skalen:** eins zu eins in beide Richtungen. Ein kanonischer Schlüssel darf nicht zweimal vorkommen, und eine
   Engine-Skala darf nicht hinter zwei Schlüsseln stehen.
5. **Provenienz (fail-closed):**
   - Engine: gleicher Git-Commit, sofern beide Läufe einen aufgezeichnet haben. Haben beide keinen (ZIP-Installation),
     ersetzen die aufgezeichneten Versionen jeder Engine-Komponente (`local_catquiz`, `mod_adaptivequiz`) den Commit.
     Zwei fehlende Werte gelten nie als gleich. Hat nur eine Seite einen Commit, ist Gleichheit nicht belegt.
   - Engine-Komponenten: auf beiden Seiten aufgezeichnet und gleich.
   - Lab (`local_catquizlab`): auf beiden Seiten aufgezeichnet. Eine andere Lab-Version ist für sich **kein**
     Ablehnungsgrund. Was sie an einer Sitzung ändern könnte, wird an der Sitzung selbst geprüft:
     - jede gespeicherte Antwort der Referenz ist die Orakel-Ziehung dieses Builds für Zwilling und Item;
     - der Pool ist Item für Item gleich, die Skalenstruktur eins zu eins;
     - Seeds und RNG-Schema sind gleich.

     Die Differenz steht als `lab-version-differs:QUELLE->ZIEL` in der Zelle und geht in den Hash der Zuordnung ein.
6. **Zwilling:** dieselbe Twin-ID und dasselbe gespeicherte Ground-Truth-Profil, dasselbe Stratum und derselbe
   Schweregrad. Das gilt **je Ziellauf**: Ein Zwilling, der in Lauf A passt und in Lauf B ein anderes Profil hat, ist
   nur für A Referenz.
   - Profile werden exakt verglichen: kanonisch sortierte Schlüssel, Zahlen so, wie sie gespeichert sind, **ohne
     Rundung**. Bis 2026122200 wurde auf 9 Nachkommastellen gerundet; zwei Profile, die sich in irgendeiner
     gespeicherten Stelle unterscheiden, sind jetzt zwei Ground Truths.
7. **Quell-Sitzung:**
   - einzige Sitzung des Zwillings im Quelllauf und nach der Ergebnisregel gültig;
   - beantwortet den **ganzen Pool**, jedes Item genau einmal;
   - jede Antwort ist die Orakel-Ziehung.
8. **Ziel-Sitzung:**
   - jede Antwort unter ihrem Item-Schlüssel und kein Schlüssel zweimal;
   - die gemeinsamen Items tragen dieselben Scores wie die Referenz.
   - Zwei Ziel-Sitzungen desselben Zwillings in einem Kontrast werden **beide** ausgeschlossen (kein First-wins).

## Eine Regel für alle Konsumenten

`classic_reference::pair_problem()` und `classic_reference::PAIR_REASONS` gelten für Dashboard
(`mode_detection::sittings()`), Paarliste (`pair_rows()`), Export (`baseline_classic`, `baseline_classic_reason`)
und Forschungspaket. `detection.R` liest dieselben Gründe (`pair_reasons`). Paarliste und Forschungspaket werden
für **genau die Auswahl** erstellt, die das Dashboard zeigt: Filter, Gültigkeitsregel, Schwelle. Referenzsitzungen
erscheinen nur für Zwillinge, von denen die Auswahl eine Zielsitzung hat.

## Zuordnung

- Höchstens eine aktive Zuordnung je Ziel, durch die Datenbank gehalten: `activetarget` mit eindeutigem Index,
  gesetzt solange aktiv, beim Entzug `NULL`.
- `assign()` prüft und schreibt unter einer Sperre je Ziel.
- Eine Zuordnung, deren Identitäten sich seit dem Zuordnen geändert haben, paart nichts (`changed-since-assignment`).
  Weil der Vergleich jetzt strenger ist (Läufe einzeln, Lab-Notiz, ungerundete Profile), kann eine vor 2026122201
  angelegte Zuordnung nach dem Upgrade ausgesetzt sein. Sie muss dann geprüft und neu zugeordnet werden. Daten
  werden dabei nicht verändert.
