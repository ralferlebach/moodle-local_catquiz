# #163 – Standardfehler vor und nach 2026102408: Gegenüberstellung (Stand 02.12.2026)

Re-Audit 01.12.2026 abends:
- DoD5: reproduzierbare Gegenüberstellung vor/nach `64f1ece` mit gleicher kontrollierter Fixture, Abgrenzung
  CLARA-alt 2026102406.
- DoD3: gleiche Antworten im echten Stop-/Resume-/History-Pfad, nur die beabsichtigte Korrektur des Standardfehlers
  abweichend.

## 1. Aufbau

- **Fixture:** der Simulationspool `tests/fixtures/simulation.xml` und `simulation.csv`, 420 Items, 2PL, 25 Skalen.
  Die Dateien sind in allen verglichenen Revisionen identisch.
- **Antworten:** jede dritte Antwort falsch (Schritt 2, 5, 8, …), sonst richtig. Ein Versuch je Strategie (CLASSIC,
  FASTEST, RELSUBS); 8 bis 14 Fragen; Ziel-SE 0,3; SE-Maximum 1,0; keine Pilotfragen.
- **Test:** `tests/teststrategy/standard_error_trace_test.php`. Er spielt den Versuch über Host, Adapter, Engine und
  Fragennutzung bis zum Finalizer. Mit `CATQUIZ_SE_TRACE_OUT` schreibt er die Spur, statt sie mit dem Golden zu
  vergleichen.
- **Sonde (nur Messung, nicht im Plugin):** In der Kopie im Spiegel bekommt
  `addscalestandarderror::run()` hinter `$context['se'][$catscaleid] = $se;` eine Zeile. Sie schreibt je Skala
  Fähigkeit, SE und die Zahl der Items in der Informationssumme nach `CATQUIZ_SE_PROBE` (`probe.py`). Die Sonde ist in
  allen Revisionen dieselbe.
- **Revisionen und Umgebungen:**

| Kürzel | Engine | Host / Adapter | Moodle |
|---|---|---|---|
| a | `8506f9c` (2026102406, CLARA-alt) | Legacy `8bba3de` (28.10.) / `a7ba075` (25.10.) | 4.5.16 PG |
| b | `64f1ece` (2026102408) | Legacy `1c4022a` (03.11.) / `a7ba075` | 4.5.16 PG |
| c | `458cd94` = `f45de9a^` (2026111501, letzter Stand vor dem Fix) | aktuelle v-3.0 | 5.2 PG |
| d | `f45de9a` (2026111502, Fix #163) | aktuelle v-3.0 | 5.2 PG |
| HEAD | Arbeitsstand 02.12. (1.3: 2026120201) | aktuelle v-3.0 | 5.2 PG |
| HEAD 1.2 | Arbeitsstand 02.12. (1.2: 2026120200) | aktuelle Legacy | 4.5.16 PG |

  a und b unterstützen nur Moodle 4.5 (`supported` 405, `incompatible` 500). Deshalb laufen sie mit Host und Adapter
  ihrer Zeit.

**Abweichung im Ablauf, festgehalten:** a und b lesen beim ersten Speichern `questionsattempted` ohne Vorgabe. Auf
einer Site ist das eine Warnung, unter PHPUnit eine Ausnahme: Die Strategie endete mit „An error occured“. Gemessen
wurde deshalb mit `phpunit-se163.xml`, einer Kopie von `phpunit.xml`, in der Warnungen und Hinweise nicht zu Ausnahmen
werden. Das entspricht dem Verhalten auf einer Site.

## 2. Ergebnis

SE der Wurzel nach Schritt 3 / 6 / zuletzt, in Klammern die Zahl der Items in der Informationssumme:

| Strategie | a 2026102406 | b 2026102408 | c 2026111501 | d Fix | HEAD |
|---|---|---|---|---|---|
| CLASSIC (14 Fragen) | 0,2579 (3) / 0,2721 (6) / 0,2063 (14) | 0,1249 (420) / 0,1183 (420) / 0,1126 (420) | wie b | wie a | wie a |
| FASTEST (11 Fragen, Ziel erreicht) | 3,2639 (3) / 0,2508 (6) / 0,1428 (11) | 0,1347 (420) / 0,0680 (420) / 0,0645 (420) | wie b | wie a | wie a |
| RELSUBS (14 Fragen) | 3,4758 (3) / 0,3067 (6) / 0,1700 (14) | 0,1347 (420) / 0,0652 (420) / 0,0680 (420) | 0,1347 / 0,0665 / 0,0676 (420) | 3,4758 / 0,3067 / 0,1602 (14) | wie d |

**Paarvergleiche bei gleichen Antworten:**

| Paar | CLASSIC | FASTEST | RELSUBS |
|---|---|---|---|
| a → b (Einführung des Fehlers) | gleiche Fragen, θ je Schritt bitgleich, SE anders | dto. | Fragen ab Schritt 3 anders (der SE steuert RELSUBS), θ bis dahin bitgleich |
| c → d (der Fix) | gleiche Fragen, θ bitgleich, SE anders | dto. | Fragen ab Schritt 3 anders, θ bis dahin bitgleich |
| d → HEAD | Fragen, θ und SE bitgleich | dto. | dto. |
| a (4.5) → HEAD 1.3 (5.2) und HEAD 1.2 (4.5) | gleiche Fragen, SE je Schritt bitgleich | gleiche Fragen; SE in einem von 11 Schritten um 2,8·10⁻¹⁷ anders (eine Stelle der letzten Binärziffer, Reihenfolge der Summe), sonst bitgleich | Fragen ab der 10. anders (#162: Itemterm von RELSUBS), SE bis dahin bitgleich |

**Lesart:**
- **Einführung:** `64f1ece` (2026102408) hat den Fehler eingeführt. Die SE-Summe lief über alle 420 aktiven Items
  der Skala, auch nie gestellte. Der SE war dadurch je nach Schritt um das Zwei- bis Fünfzigfache zu klein.
- **CLARA-alt:** 2026102406 zählte nur die beantworteten Items und war nicht betroffen. Bei gleichen Antworten gibt
  HEAD (beide Linien) dieselben Standardfehler wie CLARA-alt, bis auf eine Rundungsstelle in FASTEST. Ausnahme ist RELSUBS ab der 10. Frage: Dort greift die gewollte Änderung
  #162.
- **Fix:** `f45de9a` (2026111502) ändert nur den Standardfehler; θ und, wo der SE nicht auswählt, die Fragen bleiben
  bitgleich.
- **Seit dem Fix:** keine weitere numerische Änderung. d und HEAD sind in allen drei Strategien bitgleich. Die
  Goldens beider Linien (`se_trace_golden.json`, 5.2 und 4.5) sind inhaltsgleich.
- **FASTEST:** stoppt mit und ohne Fehler nach 11 Fragen. Der zu kleine SE lag ab Schritt 6 unter dem Ziel, das
  Ende hängt also nicht allein am SE. Beobachtung, nicht weiter untersucht.

## 3. Stop, Resume, History (DoD3)

| Pfad | Test | prüft |
|---|---|---|
| Ende | `standard_error_contract_test::test_end_resume_and_stop` | SE im Snapshot und in der Ergebniszeile = 1/√ΣI der beantworteten Fragen, in geschlossener Form unabhängig von der Engine gerechnet |
| Resume | dto. | jede Antwort nach geleerten Caches: Fragen, θ und SE bitgleich |
| Stop | dto. | FASTEST endet erst, wenn die Wurzel das Ziel erreicht hat; `se_max` genau dann, wenn der SE darüber liegt |
| History | `standard_error_trace_test` (neu) | der SE je Schritt aus dem Verlauf (`local_catquiz_progress_steps.estimatesdelta`), dazu Snapshot und Zeilen, gegen das Golden `tests/fixtures/se_trace_golden.json` (Toleranz 1e-9) |
| History = Rechnung | Messung oben | in HEAD ist der SE des Verlaufs je Schritt bitgleich mit der Sonde. Ausnahme Schritt 0: Startwert 1,0 der ersten Frage, ohne Antwort keine Sonde |
| Browser | `cat-attempt-path.spec.ts`, Produktionslängen 13/17 | SE der Wurzel im Snapshot = Referenz in geschlossener Form (Hilfsskript, ±5·10⁻⁴); Ergebniszeile = Snapshot (±5·10⁻⁵) |

Zahntest: Die Filterung auf beantwortete Items wird zurückgenommen (`filter_by_componentids()` entfernt). Dann wird
`standard_error_trace_test` rot.

## 4. AK8 – historische Aspekte (nur lesend)

- Ergebniszeilen, die zwischen 03.11. (2026102408) und dem Einspielen des Fixes entstanden sind, tragen den zu kleinen
  Standardfehler. `cli/diagnose_standarderror.php` (`standard_error_audit`) erkennt und benennt sie, schreibt aber
  nichts.
- Es gibt keine Neubewertung, keine Umrechnung und keine erneute Inventur des gelöschten Kontexts.
- Der Zeitraum ist eingrenzbar: 2026102406 (CLARA-alt) war nicht betroffen.

## 5. Wiederholen

Werkzeuge im Nachweis-ZIP unter `once/163/`:
- `run.sh` (5.2) und `run45old.sh` (4.5, Host und Adapter ihrer Zeit);
- `probe.py`;
- `compare.py`.

Rohspuren `trace-*.json`, Sonden `probe-*.jsonl`, `compare.md` und `compare.json`.
