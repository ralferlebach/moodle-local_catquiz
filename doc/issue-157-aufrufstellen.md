# #157 – Aufrufstellen-Audit: Itempool und Parameter nach Kontext (Stand 02.12.2026, 1.3.2/1.2.2)

Nur lesend erstellt, aus dem Code beider Linien. Seit dem Fix von #157 unverändert bis auf den Zähler unbrauchbarer
Items (28.11.2026, §2) und den Rückfall des Verlaufs auf die Fragennutzung (`history_completion::items()`, 30.11.2026,
§2).

**Vertrag:**
- Ein Item gehört dem Kontext, nach dem gefragt wird (`lci.contextid`).
- Sein aktiver Parameter muss auflösen: `lci.activeparamid = lcip.id`, gleiche Item-ID, gleicher Kontext, gleiche
  Frage oder keine.
- Ein Item mit Verweis, der nicht auflöst, ist weder Pilot noch wird es ausgegeben. Es wird gemeldet.
- Piloten sind Items ohne aktiven Parameter.

## 1. Laufzeitpool und alles, was ihn liest

| Stelle | Filter | Verbraucher |
|---|---|---|
| `catquiz::return_sql_for_catscalequestions()` | `lci.contextid = :itemcontextid`; Parameter über `lci.activeparamid = lcip.id AND lcip.contextid = lci.contextid AND (lcip.componentid = lci.componentid OR 0)`; `invalidparamref` kennzeichnet nicht auflösende Verweise | `catscale::load_pool()` (Laufzeitpool); Fragenliste, Datenkarte und Detailansicht des Managers; `statistics_diagnosis` (Pool); `measure_runtime_pool`, `compare_versions`, `explain_hotqueries` (CLI) |
| `catquiz::return_sql_for_catscalequestions_count()` | derselbe Join | Zähler der Skalenverwaltung |
| `catscale::get_testitems()` → `load_pool()` | über die erste Zeile; Cache `runtimepool` je Kontext und Pool-Revision (#146) | `strategy::get_testitems` (Auswahl); `questions_loader` (Kontext `questions`); `personabilities` und `feedback_helper` (Feedback); `settings_validator` (Prüfung der Testeinstellungen); `measure_pool_invalidation`, `measure_screens` (CLI) |

## 2. Weitere Leser von Itemparametern

| Stelle | Filter | Zweck, Einordnung |
|---|---|---|
| `catquiz::get_unusable_item_counts_per_scale()` | optional `lci.contextid`; Parameter über denselben Join wie der Pool (`activeparamid`, gleiche Item-ID, gleicher Kontext, gleiche Frage oder keine), seit 28.11.2026 | Zähler unbrauchbarer Items, Verwaltung. Vorher nur über `activeparamid`: ein Parameter eines anderen Items, Kontexts oder einer anderen Frage zählte mit. Test `context_item_pool_test::test_the_count_of_unusable_items_reads_the_reference_of_the_pool` (3 Fälle rot gegen den alten Stand, 4 Zahntests). |
| `catquiz::get_sql_for_item_params()`, `get_sql_for_max_status_for_item()` | `componentid` und `contextid` | Detailansicht eines Items in einem Kontext |
| `catscale::duplicate_testitemparams_for_scale_with_new_contextid()` | `lci.contextid = lcip.contextid = alter Kontext` | Verwaltungsaktion „Kontext kopieren“, schreibt in den neuen Kontext |
| `statistics_diagnosis` (Pool, Zeile ~311) | Item- und Parameterkontext | Diagnose der Statistik |
| `statistics_diagnosis` (Zeile ~454, „oldrows“) | absichtlich alle Kontexte | zeigt Items früherer Kontexte zur Erklärung; nur lesend, nicht im Pool |
| `history_completion::items()` | `i.contextid`; seit 30.11.2026 Parameter über denselben Join wie der Pool (`activeparamid`, gleiche Item-ID, gleicher Kontext, gleiche Frage oder keine), direkt und beim Rückfall auf eine andere Version der Frage; von zwei Items einer Frage im Kontext gewinnt das mit auflösendem Parameter, dann die kleinere ID (wie `one_row_per_question()`) | QUBA-Rückfall des Verlaufs. Vorher nur über `activeparamid` und das erste Item nach ID: ein älterer Pilot verdrängte das neuere Item mit Parametern, ein kaputter Verweis zeigte fremde Parameter. Test `history_completion_test::test_the_parameters_of_an_answer_follow_the_reference_of_the_pool` (8 Fälle, 5 rot gegen den Push-Stand, 4 Zahntests). Seit 30.11. abends: Ein Verweis, der nicht auflöst, heißt `paramstate = unknown`, `pilot = null` und nicht mehr Pilot. Das Diagramm nimmt dann die gespielten Pilotfragen des Fortschritts (`graphicalsummary::pilot_flags()`). Echter Pilot heißt `pilot`, eigene produktive Parameter `productive`, kein Item `noitem`. Nichts wird neu berechnet, keine gespeicherte Zeile geändert. **Bekannte Grenze (#159, Entscheidung 12):** heutige statt damals aktiver Parameter. |
| `item_param_integrity` (CLI `check_item_integrity.php`) | Item-Kontext; Parameter absichtlich ungefiltert | findet nicht auflösende Verweise (fehlend, anderes Item, anderer Kontext, andere Frage) |
| `attempt_pool_audit` (CLI `audit_context_pool_attempts.php`) | `activeparamid` und Item-ID | nur lesende Prüfung abgeschlossener Versuche, aggregiert |
| `category_fraction_check`, `operator_checks` (BP-04) | je nach Prüfung | nur lesend |

## 3. Tests (`tests/local/pool/context_item_pool_test.php`, Pflichtliste der CI)

| Test | prüft |
|---|---|
| `test_the_item_of_the_context_with_its_parameters` (älteres zuerst, jüngeres zuerst) | dieselbe Frage als Item in zwei Kontexten: das Item des gefragten Kontexts mit seinen Parametern, unabhängig von der ID-Reihenfolge |
| `test_each_context_keeps_its_own_calibration` | Kalibrierung je Kontext, kein Rückgriff auf den anderen |
| `test_the_standard_error_reads_the_context_asked_for`, `…_the_active_parameters_only` | SE aus dem gefragten Kontext und nur aus aktiven Parametern |
| `test_a_broken_reference_is_reported_not_piloted` (Fälle) | nicht auflösender Verweis: gemeldet, kein Pilot |
| `test_a_question_in_two_sibling_scales` | Dublette in zwei Geschwisterskalen |
| `test_pilots_and_exclusions_without_stand_ins` | echte Piloten bleiben, keine Ersatz-Items |
| `test_two_contexts_have_disjoint_pools`, `test_other_contexts_do_not_change_the_pool` | Pools je Kontext getrennt; fremde Kontexte ändern nichts |
| `test_the_size_of_the_production_context` | synthetisch in Produktionsgröße: 766 Zeilen, 528 aktiv und auflösend, 238 Piloten |

**Offen, nicht im Code zu erbringen:**
- Vor/Nach-Zählung auf Staging bzw. einer Produktionskopie (Root 22, Kontext 1605):
  - `check_item_integrity.php --contextid=1605 --scaleid=22 --json`;
  - `audit_context_pool_attempts.php --contextid=1605 --scaleid=22 --json`;
  - SQL-01 bis SQL-04 aus `doc/issues-2026-11-17.md`.
- Die selektive Invalidierung beim Deployment.
- Die Entscheidung zu abgeschlossenen Versuchen.
- Die End-to-End-Abnahme.

## 4. Vollständiger statischer Audit (02.12.2026)

Re-Audit 01.12.2026 abends: „vollständiger statischer Aufrufstellen-Audit aller Pool-/Parameter-/Skalenhelfer und
konkrete Tests oder begründete Ausschlüsse“.

**Verfahren:** `tests/local/pool/call_site_audit_test.php` zerlegt jede PHP-Datei unter `classes/` und `cli/` sowie
`lib.php`, `db/upgrade.php` und `db/upgradelib.php` in Tokens. Gesucht wird außerhalb von Kommentaren nach
`local_catquiz_items`, `local_catquiz_itemparams` und `activeparamid`. Jede Funktion mit Treffer ist eine Aufrufstelle.
Re-Audit 02.12.2026: dazu die indirekten Leser des Laufzeitpools - jede Funktion, die `return_sql_for_catscalequestions`,
`get_testitems`, `load_pool` oder `load_pool_once` aufruft (Schlüssel `reader:<Datei>::<Klasse>::<Funktion>`).
`tests/fixtures/issue157_call_sites.json` ordnet jede Stelle einer Klasse zu, mit Test oder Begründung.

Der Test prüft:
- Jede gefundene Stelle steht im Manifest und umgekehrt. Eine neue Stelle macht ihn rot, bis sie eingeordnet ist.
- Die Klassen `pool` und `fixed` nennen einen Test.
- Jeder genannte Test existiert als Methode.

Stand 02.12.2026: 98 Stellen (1.3), 97 (1.2, ohne `is_ready_for_attempt()`); davon 21 indirekte Leser.

| Klasse | Stellen | Bedeutung |
|---|---|---|
| `pool` | 8 + 8 Leser | Laufzeitpool und Leser des Pools, Kontextfilter und auflösender Verweis; je ein Test. Leser: Strategie (`questions_loader`, `strategy`), Feedback/TI (`feedback_helper`, `personabilities`), Bereitschaft (`settings_validator`), Laden (`catscale`) - alle reichen den Kontext des Tests weiter |
| `fixed` | 3 | in diesem Audit behoben, je ein Test (unten) |
| `context` | 8 | liest oder schreibt in einem vom Aufrufer genannten Kontext |
| `calibration` | 2 | Kalibriereingabe - nicht Gegenstand von #157 (Laufzeitpool), unverändert |
| `context-copy` | 4 | Verwaltungsaktion „Kontext kopieren“, schreibt nur in den neuen Kontext |
| `by-id` | 15 | Lesen/Schreiben eines Items oder Parameters über seine ID; keine Wahl des Pools |
| `progress` | 6 | Parameter-ID, die der Versuch bei der Ausgabe festgehalten hat |
| `integrity` | 6 | lesende Diagnose, absichtlich ungefiltert |
| `assignment` | 2 | Zuordnungsregel Skala/Vorfahre/Teilskala über alle Kontexte (Entscheidung offen, unten) |
| `admin` | 5 + 4 Leser | Übersichtszählungen der Verwaltung über alle Kontexte, ohne Parameter. Leser: Verwaltungsansichten der Skala (`datacard`, `questiondetailview`, `questionsdisplay`) mit dem CAT-Kontext der Ansicht, Diagnose der Statistik |
| `event` | 5 | nennt nur die Tabelle des Ereignisobjekts |
| `cli` | 10 + 9 Leser | Mess-, Seed- und Reproduktionsskripte der Entwicklung |
| `upgrade` | 3 | einmalige Upgrade-Schritte |

**Befunde, behoben (beide Linien, wo vorhanden):**

| Stelle | Befund | Fix | Test |
|---|---|---|---|
| `catquiz_handler::is_ready_for_attempt()` (nur 1.3, in 1.2 nicht vorhanden) | Bereitschaft der Aktivität ohne Kontextfilter. Ein Item der Skala in einem anderen Kontext machte den Test „bereit“, obwohl der Versuch im Kontext der Skala keine Frage fand. | Items im Kontext der Skala (`catscale::get_context_id()`), wie beim Start in `fetch_question_id()` | `catquiz_ready_for_attempt_test::test_an_item_in_another_context_is_not_enough` |
| `testenvironment::get_num_items_for_test()` | Die Itemzahl der Testumgebungen zählte die Items aller Kontexte der aktiven Skalen. | Kontext der Wurzelskala; Cache-Schlüssel mit Kontext (seit 2026120801 bzw. 2026120800: Schlüssel je Test unter der Revision `dts`, Kontext beim Laden aus der Datenbank, #179 AK1; die Abfrage steht in `load_num_items_for_test()`) | `testenvironment_num_items_test` |
| `catquiz::get_sql_for_new_responses()` | `COUNT(*)` über den Join mit den Items zählte einen Antwortschritt je Item seiner Frage. Doppelt zählten eine Frage in zwei Geschwisterskalen und ein Item derselben Skala in einem kopierten Kontext. Die Neuberechnung (`catmodel_info::needs_update()`) startete dadurch zu früh. | `COUNT(DISTINCT qas.id)` | `resultset_keying_test::test_new_responses_count_each_step_once` |

Zahntests: je Fix einer, dazu einer für die Manifestprüfung (neue Stelle ohne Einordnung). Alle rot (Nachweise).

**Nicht Gegenstand von #157, unverändert:**

- `catquiz::get_sql_for_model_input()` und `get_sql_for_questions_answered_per_person()` (Klasse `calibration`): die
  Eingabe der Kalibrierung. #157 betrifft den Laufzeitpool; die Kalibrierung ist ein eigener Pfad und bleibt, wie sie
  ist (02.12.2026).
- `catscale::is_assigned_to_parent_scale()` und `is_assigned_to_subscale()` (Klasse `assignment`): die Regel beim
  Zuordnen einer Frage zu einer Skala, nicht der Laufzeitpool; unverändert.
