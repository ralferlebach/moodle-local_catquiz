# Nacharbeitsauftrag 04.12.2026 – Kennzahlen aus vorhandenen Rohdaten und eine gezielte Ergänzung

Dieses Dokument enthält nur, was im Auftrag vom 04.12. als Lücke benannt war:

- **§1 und §3:** aus vorhandenen Rohdaten abgeleitet, ohne neue Messung;
- **§2:** der eine Messwert, der aus den Rohdaten nicht ableitbar war (CPU je Welle), gezielt ergänzt.

Abbestellte Einmalnachweise sind nicht wiederholt.

Die Rohdaten der Matrix 6.1 (02./03.12.2026) stammen von einer isolierten Site: Moodle 4.5.16, PHP 8.3.6,
MariaDB 10.11.14, 2 vCPU, 8 GB RAM, Legacy-Linie. Sie liegen in `nachweise/matrix61/` der Auslieferung vom 03.12.

## 1. #179 DoD3 – Abfragen je Schritt vorher/nachher (aus A/B abgeleitet)

**Quelle:** `matrix61/AB/{old,new}-w{1,12}-150-*.json`. Der Treiber `cli/benchmark_attempts.php` schreibt in beiden
Ständen je Schritt `queries`, `writes`, `sqlms` und `peakkb`. Damit ist die Abfragezahl „vorher“ im Rohsatz enthalten
und musste nicht neu gemessen werden.

| | |
|---|---|
| vorher | Engine `9a40a8a0` (2026112802), vor Single-Flight |
| nachher | Engine 2026120200 |
| Ausgewertet | nur Folgeschritte (n ≥ 2); der erste Schritt (Start) zählt nicht mit |

| Zelle | Stand | Schritte | Abfragen p50 / p95 / max | DML p50 | SQL ms p50 / p95 | Peak MB max |
|---|---|---|---|---|---|---|
| 1 Worker, kalt | vorher | 150 | 87 / 90 / 108 | 8 | 93,9 / 121,6 | 77 |
| 1 Worker, kalt | nachher | 150 | 91 / 99 / 112 | 8 | 124,7 / 160,2 | 80 |
| 1 Worker, warm r1 | vorher | 150 | 46 / 55 / 67 | 8 | 22,0 / 33,5 | 81 |
| 1 Worker, warm r1 | nachher | 150 | 46 / 55 / 67 | 8 | 24,6 / 31,0 | 82 |
| 1 Worker, warm r2 | vorher | 150 | 46 / 54 / 67 | 8 | 23,1 / 31,4 | 79 |
| 1 Worker, warm r2 | nachher | 150 | 50 / 54 / 67 | 9 | 23,1 / 28,5 | 82 |
| 1 Worker, warm r3 | vorher | 150 | 46 / 53 / 67 | 8 | 22,8 / 26,2 | 81 |
| 1 Worker, warm r3 | nachher | 150 | 46 / 55 / 67 | 8 | 23,3 / 31,2 | 82 |
| 12 Worker r1 | vorher | 1.800 | 48 / 58 / 69 | 9 | 183,4 / 369,7 | 81 |
| 12 Worker r1 | nachher | 1.800 | 46 / 56 / 73 | 8 | 177,9 / 270,9 | 82 |
| 12 Worker r2 | vorher | 1.800 | 46 / 56 / 67 | 8 | 177,2 / 270,5 | 81 |
| 12 Worker r2 | nachher | 1.800 | 48 / 58 / 71 | 9 | 180,9 / 278,9 | 82 |
| 12 Worker r3 | vorher | 1.800 | 48 / 58 / 71 | 9 | 182,8 / 292,6 | 81 |
| 12 Worker r3 | nachher | 1.800 | 48 / 56 / 71 | 9 | 176,2 / 270,3 | 82 |

**Bewertung:**

- **Warm:** Das Abfragebudget ist unverändert (46–50 p50, max 67–73). Ebenso Peak-Speicher (+1 MB) und SQL-Zeit;
  die Unterschiede liegen in der Streuung der Wiederholungen.
- **Kalt:** Der neue Stand braucht 4 Abfragen mehr (p50 87 → 91). Das sind die Sperre, die Prüfung unter der Sperre und
  die Revisions-Tokens des Single-Flight (#180) beim Laden des Pools. Sie fallen nur beim kalten Laden an, nicht je
  warmem Schritt.
- Das Cache-Budget je Scope und die Invalidierung stehen in `issue-179-cache-wettlauf.md` §4.4/§5.5. Kontext- und
  IRT-Invarianten stehen in §6.3 (`context_item_pool_test` 20/20, Auswahl-Goldens 60/60, `population_effect` 14/14).

Die Ableitung liegt bei: `nachweise/179/queries-before-after.md`.

## 2. #180 DoD3 – CPU je Welle (gezielt ergänzt)

**Warum neu gemessen:** Matrix 6.1 B enthält je Prozess Zeit, Abfragen, Ladungen, Ergebnis, Peak und RSS, aber keinen
CPU-Zähler. Das Monitor-Raster (10 s) ist gröber als eine Welle (≤ 1,7 s). Also war der Wert nicht rekonstruierbar, und
genau dieser eine Wert wurde ergänzt.

**Aufbau:**

- je Seite eine kalte Welle mit 30 Prozessen;
- dieselbe Site, Pool 2.500, Wurzel 1;
- gleiche CLI wie B (`cli/measure_single_flight_wave.php`).

**Messung:**

- jeder Prozess unter `/usr/bin/time` (user + sys);
- dazu die CPU des Datenbankservers (`/proc/<mariadbd>/stat`, utime + stime) im Fenster der Welle;
- die CPU des Bootstraps getrennt erhoben (`config.php` allein, 5 Mal).

**Stände:**

- vorher: Engine `9a40a8a0`, Host `f728779`, Adapter `4c08190`;
- nachher: Arbeitsstand Legacy 04.12. (Engine 2026120400).

| Seite | CPU PHP je Prozess p50 / p95 / max s | CPU PHP der Welle s | davon Bootstrap s | PHP ohne Bootstrap s | CPU MariaDB im Fenster s | Ladungen | Abfragen | Wellenzeit p50 / p95 / max ms | Fehler | RSS max MB |
|---|---|---|---|---|---|---|---|---|---|---|
| vorher | 0,23 / 0,24 / 0,25 | 6,87 | 2,40 | 4,47 | **1,46** | 30 (jeder Prozess lädt selbst) | 150 | 1.536 / 1.671 / 1.679 | 0 | 61 |
| nachher | 0,22 / 0,24 / 0,26 | 6,49 | 3,78 | 2,71 | **0,16** | 1 | 94 | 793 / 1.384 / 1.477 | 0 | 68 |

**Bewertung:**

- **Die Last sitzt im Datenbankserver.** Die 30 Ladungen des alten Codes kosten dort 1,46 s CPU je Welle, die eine
  Ladung des neuen 0,16 s. Auf PHP-Seite ist der Unterschied gering: Die wartenden Prozesse lesen den Pool aus dem
  Cache, statt ihn zu bauen.
- **Wellenzeiten:**
  - Die Messung lief nach einem Container-Neustart.
  - Der erste Durchgang mit kaltem Buffer-Pool ergab 5,3 s gegen 3,8 s je Prozess (`nachweise/180/lauf1-bufferpool-kalt/`).
  - Der gewertete Durchgang mit warmem Buffer-Pool ergab 1,5 s gegen 0,8 s.
  - Primär für die Zeit bleiben die Wellen von B (1.357–1.543 gegen 361–453 ms p50).
  - Die Site hat seit B ein Upgrade erhalten, der Kontext der Wurzel ist jetzt 3 statt 2; Pool und Wurzel sind gleich.
- **Weitere Kennzahlen aus B (vom 03.12.):** RAM, p99 (= max bei 30 Prozessen), Durchsatz und Row-Lock-Waits (0/0)
  bleiben, wie im Kommentar vom 03.12. abgeleitet.

Rohdaten: `nachweise/180/` (JSON, `.time` je Prozess, `dbcpu.txt`, `cpu-per-wave.md`) und das Skript `cpu180.sh`.

## 3. #177 AK2/DoD6 – logische Schreibmenge je Antwort, korrigierte Auswertung

**Korrektur zum 03.12.:** Die Auswertung `logical-bytes-c1-2500.json` vom 03.12. zählte 2.501 Einträge als Antworten.
C1 hat 2.501 Requests für 2.500 Antworten:

- **Request 1** startet den Versuch und liefert die erste Frage, ohne Antwort.
- **Request k** (k ≥ 2) verarbeitet Antwort k−1.
- **Request 2.501** verarbeitet Antwort 2.500 und beendet den Versuch, ohne weitere Frage (`qid` 0). Dabei schreibt er
  einmalig das Abschluss-Feedback (#168): 806.200 B über dem laufenden Feedback.

Neu ausgewertet (`nachweise/177/logical_bytes_r3.py`, Ergebnis `logical-bytes-c1-2500-r3.json`):

- Start und Abschlussschreiben getrennt;
- Antworten 1–2.500 = Requests 2–2.501;
- je Komponente, ihre logische Summe und getrennt davon das physische Redo von MariaDB.

| Größe | Mittel je Antwort B | Steigung (Fit, kumulativ) B | R² kumulativ | ±10 % in allen Fenstern 25…2.500 |
|---|---|---|---|---|
| Kopf (zweimal je Schritt geschrieben) | 28.282 | 28.363 | 0,999999 | ja ab 100; bei 25 kleiner (−12 %), der Kopf wächst am Anfang auf seine Größe |
| laufendes Feedback | 6.436 | 6.439 | 0,999842 | nein: geschrieben nur bei Änderung (1.821 von 2.500 Antworten, je 8,0–8,9 KB); kumulativ linear |
| Ereignistexte | 792 | 789 | 0,999985 | ja |
| Debug | 0 | 0 | – | – (aus) |
| **logische Summe** | **35.509** | **35.591** | **0,999997** | **ja, alle 8 Fenster** |
| Redo (physisch, MariaDB `Innodb_lsn`-Differenz) | 68.853 | 69.996 | 0,976 | nein: 20 KB bei 25 → 119 KB bei 2.500 |

Getrennt davon:

- **Start** (Request 1): Kopf 34.839 B, Feedback 7.932 B, Redo 75.131 B.
- **Abschlussschreiben:** 806.200 B einmal je Versuch.

**Bewertung:**

- Die logische Schreibmenge je Antwort ist konstant und linear (AK2: R² ≥ 0,99, ±10 %). Je Komponente gilt das für
  Kopf und Ereignisse. Das laufende Feedback ist kumulativ linear, wird aber nicht bei jeder Antwort geschrieben.
- Das **physische Redo wächst** mit der Position. Es ist die Differenz der globalen LSN von InnoDB um den Schritt: Darin
  sind Hintergrundarbeit (Purge, Flush) und Seiten-Splits der wachsenden Tabellen enthalten, die keiner Anweisung des
  Plugins zugeordnet sind. Die Ursache des Anstiegs ist aus den Rohdaten nicht bestimmbar.
- Laut Auftrag gilt das Redo nicht als die logische Größe. Es ist hier als offener Befund ausgewiesen, nicht als erfüllt.

Rohdaten: `matrix61/A/c1-2500.json` (vollständig, alle 2.501 Requests mit jedem Feld). Die Datei
`logical-bytes-c1-2500.json` vom 03.12. ist durch die Auswertung r3 ersetzt.

## 4. #180 AK2 – Teilschreiben

Neuer Grenztest `pool_revision_test::test_a_change_the_store_takes_only_in_part_is_written_again`, siehe CHANGELOG.

Beide Grenzen sind schon durch Tests belegt:

- **doppelter Timeout:** `test_a_change_that_may_not_have_stuck_is_written_again`;
- **Timeout beim Anlegen:** `pool_single_flight_test`, Ergebnis `locktimeout`, nichts geschrieben.
