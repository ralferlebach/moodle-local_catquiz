# #161 – Abschlussvermerk: Ursachen der Laufzeit (DoD5, Stand 08.12.2026)

Dieser Vermerk fasst die belegten Ursachen zusammen. Jede Ursache ist durch einen Eingriff mit Vorher/Nachher und einen
Test belegt, nicht nur durch eine Korrelation der Zeiten. Offene Infrastruktur- und SLO-Fragen stehen am Ende, getrennt
von den Ursachen.

## 1. Bestätigte Ursachen im Code (behoben)

| Ursache | Beleg | Wirkung | Fundstelle |
|---|---|---|---|
| `strategyscore::run()` rechnete Fähigkeit, Standardfehler und Testinformation **je Kandidat × Skala** neu, obwohl die Werte nur von der Skala abhängen. Der Aufwand stieg etwa quadratisch im Pool. | Excimer-Profil: 88 % von `next_item`. Verhaltensgleicher Umbau mit `strategyscore_scale_state_test` (Punktzahlen `===`, gleiche Auswahl). | 420 Items: p50 978 → 112 ms. 2.420 Items: ≈ 60 s → 431 ms. | `doc/issue-161-27-162.md` §1–2; 2026111500 |
| Host: `finish_all_questions()` schrieb jeden Slot erneut (QUBA-Write-N+1); dazu kam die doppelte Hydrierung der Usage. | Statementzählung: 103 Statements bei 100 Slots, 628 bei 625. Nachher wird nur der offene Slot geschrieben. | Schreiblast je Antwort konstant | mod_adaptivequiz #29, `cat_session::process_response`, 2026120101 |
| Kalte Pool-Ladungen liefen parallel mehrfach (Thundering Herd). Der Cache war ohne Revision. | Single-Flight und Revisionstoken, `pool_single_flight_test` und `pool_revision_test`. File-Store und, seit 2026120500, Redis. | eine Ladung je Scope und Revision | #180, #179; `doc/issue-180-single-flight.md` |
| `check_item_params()` lud für jede Skala den ganzen Teilbaum, nur um zu prüfen, ob er leer ist. | `check_item_params_test` mit Gegenprobe | 48 ms warm, 145 ms kalt je Schritt bei 2.500 Items entfallen | 1.3: 2026120301, 1.2: 2026120300 |
| Feedback: Der Sitzungs-Cache-Eintrag enthielt eine serialisierte Kopie des Progress, +2,6 KB und +1 Objekt je Antwort. | Unterspans je Generator. Die Generatoren sind längenunabhängig; `feedback_snapshot_retention_test` ist ohne die Korrektur rot. | `update_attemptfeedback` bei 451–625 Antworten 179,6 → 28,9 ms; Steigung 325 → 46 ms je 1.000 | #168 AK08, 2026120500 |
| Progress: Persistenz mit Kopf fester Größe und Ereignissen statt des wachsenden JSON | #177 AK1/AK2: logische Bytes linear, R² ≥ 0,999 | O(1) je Antwort | `doc/issue-177-datenmodell.md` |
| Item-Parameterlisten: Derselbe Schlüssel wurde je Request 3- bis 5-mal aus dem Cache gelesen und deserialisiert (R4: Median 71–80 Lesungen, 25 Schlüssel, 3,5–3,9 MB). | P179 A/B auf der Golden-Fixture, je 3×302 Requests, 5.1 PG und 4.5 MariaDB; alle Goldens unverändert; Zahn `test_a_caller_changing_its_list_does_not_change_the_next_read` | Cache-Lesungen −69 %, Bytes −61 %, Wandzeit −13 % / −24 %, PHP-Peak im Median −16 %, Max +2 MB, Abfragen +1 | P179, `doc/issue-179-cache-wettlauf.md` §6.1d; 1.3: 2026120802, 1.2: 2026120801 |

## 2. Belegte Nicht-Ursachen und getrennte Themen

- **Physisches Redo-Wachstum der C1-Messung (#177 AK2/DoD6):** Rund 90 % stammen aus dem **Antwortpfad des
  Benchmarks**, der noch `finish_all_questions()` nutzte. Das sind k + 4 Schreibvorgänge im Schritt k, lokal gemessen.
  Weder das Plugin noch der Host seit 2026120101 tun das. Der Benchmark ist korrigiert; Nachweis `177-redo/` vom
  05.12.2026.
- **PostgreSQL-Hänger der CI** (`link_functions_calibrated_test`, Restore-Plan 537 → 27 s): ein Planproblem der
  Test-Datenbank beim Wiederherstellen. Er ist nicht mit Pool- oder Produktionsproblemen gleichzusetzen.
- **Warteschlange gegen `next_item` (AK7):** Mit 12 aktiven Prozessen auf 2 vCPU bleibt die CPU-Zeit je `next_item`
  gleich (p95 305 → 314 ms). Die Wandzeit wächst durch Scheduling. Die Wartezeit eines Versuchs auf einen Worker
  (15–48 s) erscheint nicht in `next_item`. Nachweis `161-ak7/` vom 05.12.2026.

## 3. Verbleibender notwendiger Aufwand

Nach den Korrekturen bleibt je `next_item` die notwendige Rechenarbeit: Kandidatenbewertung, Schätzung, Laden des
Progress. Bei 2.500 Items sind das warm rund 0,2–0,3 s CPU auf der Testhardware. Weitere Eingriffe in die Numerik sind
nicht beauftragt; Betreiberentscheidung vom 30.11.

## 4. Offen beim Betreiber

- **B1, SLO – Betreiberentscheidung vom 07.12.2026, 21:20:** Der technische Abschluss ist vom hardwareabhängigen SLO
  entkoppelt, sofern kein weiterer vermeidbarer Engpass belegt ist. Das ursprüngliche SLO bleibt unverändert als
  **offenes Betriebsziel**: `next_item` p95 ≤ 500 ms und p99 ≤ 1.000 ms bei 12 effektiv aktiven Workern bis 150 Fragen.
  - **Stand:** 12 VUs auf 2 vCPU mit 4.5/MariaDB, warm p95 2.068 ± 42 ms und p99 2.352 ± 79 ms; auf dieser Hardware
    nicht erreicht. AK7 trennt Warteschlange und `next_item`. Wand − CPU − SQL umfasst Scheduling, Locks und I/O; eine
    exakte CPU-Kausalzerlegung ist das nicht.
  - Die CLARA-Betriebsdaten vom 05.12. sind als Teilnachweis angerechnet (§6). Das SLO ist **nicht nachgewiesen**, und
    durch die Entscheidung wird kein Häkchen gesetzt.
  - R8 ist abbestellt. R6 läuft nur bei einer konkreten technischen Vergleichslücke. Diese Runde hat keine gefunden
    (§7), also entfällt R6 begründet und zählt nicht als PASS.
  - Für AK5, DoD4 und DoD6 entfällt allein die SLO-Nachweisbedingung. Technisch bleibt: kein belegter vermeidbarer
    Engpass (§1–3, §7) und korrekte Versuche.
- **B3 und B4:** Metrikgleichwertigkeit und die historischen Restzellen (siehe Abschlussbericht vom 05.12.2026).

## 5. Messgrenze der Timeline (§4b, 07.12.2026)

**Hypothese aus CLARA:** Sechs First-Item-Traces hatten 79–466 s und 172.000–348.000 Abfragen. Die sechs größten Spans
erklären das nicht. Vermutet wurde, dass `requestms` und `dbqueries` kumulative Prozesswerte sind.

**Im Code bestätigt und reproduziert, beide Linien:**

- `flush()` schrieb `dbqueries = perf_get_queries()` absolut.
- `requestms` und alle Offsets zählten ab `$_SERVER['REQUEST_TIME_FLOAT']`.
- Ein Prozess, der mehrere logische Requests nacheinander bedient und je Request `flush()`/`reset()` ruft, schrieb
  deshalb je Trace die Summen des Prozesses. Das tun `cli/measure_attempt.php` und CLI- oder Lab-Worker.
- Reproduktion (`timeline_test`, zwei logische Requests im selben Prozess): Der zweite Trace trug **564 statt 5**
  Abfragen und die Zeit des ersten Requests.

**Korrektur:**

- **Logische Requestgrenze:** `reset()` (das ruft auch `flush()` am Ende). Danach zählen Zeit (`microtime`) und
  Abfragen ab diesem Punkt.
- Das Schreiben des Traces selbst zählt nicht zum nächsten Request.
- Die Spans des Hosts (Zeitbasis `REQUEST_TIME_FLOAT`) werden auf denselben Bezug verschoben.
- Span-Dauern messen weiter monoton mit `hrtime()`.
- **HTTP-Semantik unverändert:** Ein Request, der sein eigener Prozess ist, misst ab `REQUEST_TIME_FLOAT` mit allen
  Abfragen einschließlich Bootstrap (eigener Test). Korrelation, offene und fatale Spans, Trace-OFF: unverändert,
  alle 21 Tests von `timeline_test` grün.

**Im echten Werkzeug:** `cli/measure_attempt.php`, 8 Fragen, Pool 2.500, Trace an. Ab dem zweiten Request trägt jeder
Trace seine eigenen Werte: `requestms` 165–931 ms, `dbqueries` 59–72. Der erste Trace eines Prozesses enthält wie ein
HTTP-Request dessen Start (3.253 ms, 89 Abfragen). Nachweis: `161-4b/measure_attempt-traces.txt`.

**Grenze der Aussage:** Die Korrektur zeigt, dass kumulative Werte bei mehreren logischen Requests im selben Prozess
entstehen. Ob die sechs CLARA-Traces aus solchen Prozessen stammen, ist damit **nicht** nachgewiesen. Ihre Herkunft
ist nicht belegt; nicht instrumentierter Aufwand bleibt eine Alternative. Die Ausreißer bleiben in den
SLO-Statistiken. Für einen HTTP-Request ändert sich nichts.

## 6. CLARA-Betriebsnachweis (05.12.2026), angerechnet

Die Daten wurden beobachtet, nicht unter kontrollierter Last erhoben:

- `next_item` nach dem Upgrade auf 2026120500: p95 12,2 s, p99 14,5 s.
- Gegenüber vorher: p95 −10,9 %, p99 −11,6 %, Median unverändert.
- Kein `next_item` ≥ 85 s.

Kein kontrollierter A/B: Last, Strategie, Pool, Länge und Versionssatz sind nicht identisch nachgewiesen. Die Daten
zeigen nicht genau zwölf gleichzeitige Requests und nicht die Positionen 100/150. **SLO-Rest:** 12 effektiv aktive
Requests bis 150 Antworten mit kompatiblen Pins, offen. Eine isolierte Gegenprobe nur nach gesonderter
Betreiberentscheidung (B1).

24h-Spans (gemischte Versionen, nur zur Orientierung):

- `check_item_params` p50 1.784 ms, `context:questions` 618 ms.
- `check_item_params` ist seit 2026120301 (1.3) bzw. 2026120300 (1.2) korrigiert. Die CLARA-Engine stand vor dem
  05.12. auf 2026120102; die 24h-Werte stammen überwiegend aus der Zeit davor.
- Lokal mit dem aktuellen Code (derselbe Lauf, Pool 2.500, warm):
  - `strategy:check_item_params` 7–12 ms mit **0 Abfragen**;
  - `context:questions` 12–27 ms mit **0 Abfragen** (Pool aus dem Cache).
  - Kalt, im ersten Request: `check_item_params` 52 ms mit 21 Abfragen.
- Eine nachweislich redundante Datenbeschaffung oder Hydrierung ist in beiden Pfaden nicht zu erkennen. Ohne neuen
  Befund gibt es keinen Umbau. Die CLARA-Werte lassen sich ohne versionsreine Daten nicht weiter zuordnen.

## 7. AK09 und Host #29 AK01 – Zuordnung der Phasen (R4, 08.12.2026)

Gefordert ist die Zuordnung des historischen längenabhängigen SQL-Zuwachses (+1,009 Abfragen je Fragenposition,
CLARA, alter Stand). Er soll nach Phase getrennt werden (GET, POST, Render, Finish) sowie nach Host/QUBA und Engine. Die
vorhandenen Quellen sind zusammengeführt; neu gemessen wird nur, wo danach eine entscheidungsrelevante Lücke bleibt.

| Phase | Codepfad | Abfragen je Schritt, abhängig von der Länge? | Quelle |
|---|---|---|---|
| POST, Antwort (Host) | `cat_session::process_response`: QUBA `process_action`, Speichern nur des offenen Slots (seit 2026120101) | v-3.0 19, Legacy 23 Anweisungen; konstant 1–10.000 Slots | Host #29 Slot-Profil (`slot_scaling_test`), 04.12. |
| GET, nächste Frage (Host) | `cat_session` → Engine `catquiz_handler::fetch_question_id` | Host v-3.0 15, Legacy 27; konstant | dasselbe |
| Engine, Schritt | Progress laden, Auswahl, Schätzung, Speichern (Kopf + Ereignisse) | warm 46 Abfragen / 8 DML, konstant 25–2.500 Antworten; Golden-Versuch 46 (5.1 PG) | Matrix 6.1 C1; `c179-kosten.txt` (08.12.) |
| Render (Host/Kern) | Laden der Usage und Rendern der Frage | Zeilen wachsen nur im `FETCH` der Usage im Kern (≈ 4 je Slot), DB-Zeit 120 ms bei 10.000 Slots | Host #29, `pg_stat_statements` je Fingerprint, 04.12. |
| Finish (Host + Engine) | `adaptivequiz_complete_attempt_record` → Finalisierung | einmal je Versuch: 99 Engine-Aufrufe, 76 Host/Note/Abschluss (4.5 MariaDB, 11 Requests) | R7 `r7-45mariadb/` (akzeptiert) |
| Leser einer langen Historie | Progress kalt laden, Export, historischer Progress | konstant in der Abfragezahl; Zeilen und Bytes linear in N (Schritte) | R3/R4-Profil, `doc/issue-177-r3-r4-profil.md` |

**Ergebnis:**

- **Kein Zuwachs auf dem heutigen Stand:** Weder Host noch Engine zeigen einen längenabhängigen Zuwachs der
  Abfragezahl. Der historische Befund (+1,009 je Position) gehört zu den behobenen Ursachen in §1: das QUBA-Write-N+1
  des Hosts und der Kopie-Pfad von Feedback und Progress.
- **Länge wirkt nur noch hier:** in den gelesenen Zeilen der Usage (Kernfunktion) und in der PHP-Arbeit, die #168 AK08
  der Länge zuordnet. Beides ist fachlich nötig, kein N+1.
- **Grenzen:**
  - Eine Trennung echter HTTP-Requests (Webserver-Zeit für GET und POST, Render-Zeit des Themes) liegt nicht vor; die
    Phasen sind PHP-seitig gemessen.
  - Der historische Wert ist auf dem alten Stand nicht kausal vollständig nachgerechnet.
  - Testseitige Reads in R7 sind enthalten und als Obergrenze zu lesen.
- **Keine neue Zelle:** Eine entscheidungsrelevante Lücke bleibt nicht. Deshalb gibt es keine neue Phasen- oder
  Längenzelle, und R6 entfällt (§4).

## 8. Abschluss AK5, AK10 und DoD4, DoD6, DoD7 (Abschlussauftrag 08.12.2026)

**AK10 – Speicher, Objekte, Cache und redundante Arbeit:**

- Erhoben sind getrennt: PHP used/allocated/peak, Objektzahl, Lebensdauer, Cache-Bytes und RSS-Zuwachs, für 25 bis
  10.000 Antworten in beiden Zellen (R4, `doc/issue-177-r3-r4-profil.md`).
- Der einzige belegte redundante Pfad sind die wiederholten Lesungen der Item-Parameterlisten. P179 beseitigt sie
  (§1, `issue-179-cache-wettlauf.md` §6.1d).
- Moodle-APIs, Besitz- und Sperrverträge bleiben unverletzt:
  - Jeder Aufrufer bekommt seine eigene tiefe Kopie.
  - Kein geteiltes veränderliches Modellobjekt.
  - Keine unbegrenzte prozessglobale Map; höchstens 64 Basen, an die Lesegrenze gebunden.
  - Kein Core-Patch.
- Eine weitere redundante Kopie im Progress ist nicht belegt; die Fragen sind geteilt referenziert (R4).

**AK5 – technische Abnahme, B1 unverändert:**

- Die Ursachen der Regression sind im Code belegt und behoben (§1), jetzt einschließlich P179.
- `next_item` hat keinen längenabhängigen Abfragezuwachs (§7).
- AK7 trennt Warteschlange und `next_item` (§2).
- Die Timeline-Messgrenze ist behoben (§5). Die Herkunft der sechs CLARA-Ausreißer (79–466 s) ist damit **nicht**
  nachgewiesen: Sie bleiben ungeklärt und in den SLO-Statistiken.
- Ein weiterer vermeidbarer Engpass ist nicht belegt.
- Das hardwareabhängige SLO (p95 ≤ 500 ms, p99 ≤ 1.000 ms bei 12 Workern) bleibt **nicht nachgewiesen** und offenes
  Betriebsziel (§4, B1). Die technische Abnahme ersetzt keinen SLO-Nachweis.

**DoD4 – isolierter CLARA-naher Nachweis:**

- Zugeordnet sind die Entwicklungsbelege auf 4.5/MariaDB: k6 mit 45 Läufen, R3/R4, R7 sowie P179 auf 4.5 MariaDB.
- Historische CAT-Ergebnisse bleiben unverändert: Golden-Versuch, Schätzer-Goldens und der polytome Golden sind
  vorher wie nachher grün.
- Ein Live-Deployment ist keine Abschlussbedingung.
- Die SLO-Bedingung bleibt unter B1 offen.

**DoD6 – A/B-Matrix:**

- Die Matrix besteht aus dem Bestand (Abfrage-, Schreib-, Zeit- und Speicherbudgets 25 … 10.000, R3/R4, Matrix 6.1)
  und P179.
- P179 ist die letzte entscheidungsrelevante A/B-Probe: 4.5 MariaDB und 5.1 PG, Rohdaten `n1208b/p179/`.
- Die SLO-Zellen bleiben unter B1 abbestellt; der Entfall ist kein PASS.

**DoD7 – Goldens und Kern-Diff:**

- Aufrufsequenz, Inputs und Outputs der Schätzung sind als Goldens festgehalten: FASTEST-Versuch mit Pilot,
  wiederholtem Slot und Eviction; Schätzer-Aufrufe aller Strategien; polytomer Versuch (R2).
- Der numerische Kern ist unverändert; die Goldens sind auf beiden Linien unverändert grün, auch über P179 hinweg.
- Die Pflicht-CI auf dem gepushten Stand belegt die Ausführung (Läufe im Abschlussbericht).
- Weiterhin nicht abgedeckt, benannt: die Kreuzmatrix polytom × Strategie × Pilot.
