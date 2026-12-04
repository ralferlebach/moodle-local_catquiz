# Nacharbeitsauftrag 03.12.2026 (CI-Nachtrag) – Messungen und Befunde

Gilt für beide Linien. Isolierte Site `pw45`: Moodle 4.5.16, PHP 8.3, MariaDB 10.11, 2 vCPU, keine Produktivdaten.
Treiber: `cli/benchmark_attempts.php` des heutigen Stands, für alle Zellen als Kopie mit zwei Verträglichkeitsabfragen
(`$everyanswer`, `set_byte_probe` nur, wenn vorhanden) – `161/driver161.php` im Nachweis-ZIP. Pool: 2.500 Items, Strategie 4. Rohdaten liegen im Nachweis-ZIP unter `161/`.

## 1. #161 AK4 – Build 2026102406 gegen 2026102408

Builds und Bedingungen:

- Engine 8506f9c (2026102406) und 64f1ece (2026102408).
- Beide mit demselben Host (8bba3de, 2026102800) und Adapter (a7ba075, 2026101801). Nur die Engine unterscheidet sich.
- Daten, Seed, Strategie und Einstellungen sind gleich: Standardwerte des alten Codes.
- Je eigene Installation (Präfix `o6_`, `o8_`).

Zellen: 1 Worker × 15 Antworten, 3 × warm und 1 × kalt. Längere Zellen waren nicht machbar: ein Schritt dauert in
diesen Builds 35–70 s. Dieselben Zellen liefen auf dem heutigen Stand (Legacy 2026120301).

| Build | Schritt p50 (Läufe) | `select_question` p50 | Anteil `select_question` | Abfragen je Schritt p50 |
|---|---|---|---|---|
| 2026102406 | 36,7 / 45,4 / 49,0 s, kalt 35,1 s | 34,5–48,8 s | ≈ 99 % | 95–97 (kalt 314) |
| 2026102408 | 47,2 / 47,7 / 57,9 s, kalt 67,6 s | 46,9–67,2 s | ≈ 99 % | 96–100 (kalt 141) |
| heute | 0,41 / 0,45 / 0,35 s, kalt 0,62 s | 62–72 ms | ≈ 15 % | 50–52 (kalt 95) |

Lesart:

- Beide Builds tragen denselben Hotpath. Der Abstand zwischen ihnen liegt in der Größenordnung der Drift zwischen den
  Wiederholungen.
- Die Drift entsteht so: Jeder Lauf erweitert die Historie und die Population der Site, und mit ihnen wächst die
  Arbeit je Kandidat.
- Die Fragefolgen sind deshalb je Lauf verschieden, auch bei gleichem Code. Mit Zeitpönale und Population hängt jede
  Folge von den vorigen Versuchen ab.
- Ursache, kausal belegt: `strategyscore::run()` berechnete Fähigkeit und Testinformation einer Skala für jede
  Kandidatenfrage neu. Behoben in 2026111500 (#161/#27, Test gegen den bisherigen Code: gleiche Punktzahlen, gleiche
  Auswahl).
- Der Produktionsstand von CLARA (2026102406, bis 85 s bei 65.000 Items) ist damit vom heutigen Stand getrennt.

## 2. #168 DoD1 – Vorher/Nachher bei 25/100/250/625 Antworten

Gleiche Site und gleicher Treiber, je ein Versuch mit 625 Antworten:

- **vorher:** `--everyanswer` – jeder Feedback-Generator je Antwort, wie vor #168 AK2;
- **jetzt:** der heutige Pfad.

Mittel über die 10 Antworten bis zur Position:

| Position | Lauf | wall ms | CPU ms | SQL ms | update_attemptfeedback ms | Abfragen | Writes | Peak MB | Feedback-Payload B |
|---|---|---|---|---|---|---|---|---|---|
| 25 | vorher (--everyanswer) | 440 | 418 | 21.5 | 20.6 | 72.4 | 9.2 | 104 | 14.722 |
| 25 | jetzt | 519 | 502 | 16.8 | 7.0 | 46.0 | 8.0 | 101 | 4.912 |
| 100 | vorher (--everyanswer) | 668 | 629 | 38.3 | 67.2 | 70.0 | 8.0 | 106 | 31.335 |
| 100 | jetzt | 505 | 487 | 16.9 | 13.1 | 46.0 | 8.0 | 104 | 4.914 |
| 250 | vorher (--everyanswer) | 724 | 679 | 43.8 | 126 | 70.0 | 8.0 | 108 | 65.085 |
| 250 | jetzt | 533 | 513 | 19.5 | 25.3 | 46.0 | 8.0 | 108 | 4.096 |
| 625 | vorher (--everyanswer) | 1.195 | 1.104 | 90.6 | 386 | 70.0 | 8.0 | 118 | 149.734 |
| 625 | jetzt | 662 | 632 | 31.0 | 60.5 | 46.0 | 8.0 | 118 | 6.555 |

Lesart:

- `update_attemptfeedback` bei 625 Antworten: 386 → 60 ms.
- Gespeicherte Feedback-Nutzlast je Antwort: 150 KB → 6,6 KB.
- Abfragen je Schritt: 70 → 46.
- Der Peak ist gleich.
- Bei Position 25 liegt der Schritt „jetzt“ höher (519 gegen 440 ms). Die Feedback-Spanne ist dort aber kleiner
  (7 gegen 21 ms); der Unterschied ist Streuung der CPU-Zeit in den ersten Schritten, nicht Feedback.

## 3. #177 AK2/DoD6 – logische Schreibmenge auf MariaDB

Aus den Rohdaten der Messmatrix 6.1 C1 (2.500 echte Antworten, Legacy/MariaDB), nicht neu gemessen. Skript
`logical_bytes_r2.py`.

| Teil | Bytes je Antwort (Anpassung) | R² kumuliert | ±10 % bei 25/100/250/625/2.500 |
|---|---|---|---|
| Kopf (2 Speicherungen je Antwort) | 28.363 | 0,999999 | 25 nein (Kopf wächst bis zur festen Größe), sonst ja |
| laufendes Feedback | 6.440 | 0,99983 | schwankt mit dem Inhalt, nicht mit N |
| Ereignistexte | 789 | 0,99999 | 25 nein, sonst ja |
| Debug | 0 (aus) | – | – |
| **gesamt** | **35.592** | **0,999996** | **ja, in allen Fenstern** |

Das Kriterium R² ≥ 0,99 ist für die logische Schreibmenge auch auf MariaDB erfüllt. Das gemessene Redo
(R² 0,976) ist eine andere Größe.

## 4. Befunde und Fixes dieser Etappe

- **#180 AK2:** Ein Store, der beim Schreiben der Revisionen wirft, verliert keine Änderung mehr (§6.2 in
  `issue-179-cache-wettlauf.md`).
- **#177 AK5/DoD5:** Zwei Requests desselben Altversuchs während der Konversion. Der zweite überschrieb den
  konvertierten Stand und verlor eine Antwort; jetzt wird er abgewiesen.
- **#177 AK10/DoD4:** Der Vergleich mit dem Testdurchschnitt nannte nach einer Umbenennung den alten Skalennamen;
  behoben.
- **Frage-Modal:** Es las `catquiz_showquestion` und die Gruppe der Rückmeldeoptionen ohne Prüfung (PHP-Warnungen);
  behoben.
