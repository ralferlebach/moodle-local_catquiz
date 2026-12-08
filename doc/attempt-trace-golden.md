# Gemeinsamer Versuchs-Trace und Golden (Abschlussauftrag 04.12.2026, AP3)

**Test:** `tests/local/attempt/attempt_trace_golden_test.php`
**Golden:** `tests/fixtures/attempt_trace_golden.json`. Dieselbe Datei gilt in beiden Linien, 1.3 und 1.2.

**Abgedeckte Kriterien:**

- mod_adaptivequiz #29 DoD02
- Engine #161 AK11/DoD7
- #177 AK4/DoD3/DoD10
- #168 DoD6, über den Schlüssel `feedback, English and German` aus
  `tests/output/historical_feedback_cleanup_test.php`

## Was der Trace festhält

Ein Versuch läuft durch die Engine. Beendet wird er über den Host, wie auf einer Site, mit
`adaptivequiz_complete_attempt_record` und CAT-Modell `catquiz`. Es gibt zwei Versuche: ohne und mit Pilotfragen. Jeder
läuft ein zweites Mal, dann mit geleerten Caches des laufenden Versuchs (`adaptivequizattempt`, `progresscurrent`) vor
dem 7. Request.

| Dimension | Inhalt | Kriterium |
|---|---|---|
| `steps[].calls` | geordnete Aufrufe jedes Requests: Spans des Versuchs-Trace mit Name und Schachtelung | #29 DoD02, #161 AK11/DoD7 |
| `steps[].input` | Eingabe der Schätzung in Reihenfolge: Frage und Fraction, wie die Engine sie liest | #161 AK11/DoD7 |
| `steps[].abilities`, `question`, `pilot` | Fähigkeiten nach dem Request (Skala nach Position), gewählte Frage, Pilotstatus | #161 DoD7, #177 AK4 (Pilot) |
| `steps[].fraction`, `usage` | Fraction der Antwort; QUBA-Records je Slot: Zustand und Zahl der Schritte | #177 AK4/DoD3 |
| `steps[].repeated`, `later` | wiederholter Slot (siehe unten) | #161 DoD7, #177 DoD10 |
| `end.events` | gespeicherte Events des Arbeitsstands in Reihenfolge: Typ, Item, Slot und QUBA-Schritt, Fraction, Pilot (Provenienz), Skala, Parameterversion (Modell, Werte, Status), Schwierigkeit, Information, Schätzungen θ/SE/N je Skala | #161 AK11/DoD7, #177 AK4/DoD3 |
| `steps[].estimation` | jeder Aufruf des Schätzers im Request (seit 07.12.2026): Zweck (`scale`, `subscale`, `alternative`), Skala, die geordneten Antworten mit Item, Antwortwert, Modell, Parameterwerten und Status, Größe der Itemliste, Startwert, Prior (Mittel, SD), Grenzen, Trust-Region-Faktor, Ergebnis | #161 AK11/DoD7 |
| `end.setting` | Startwert, Anfangs-SE, Skalengrenzen, SE-Grenzen, Min./Max., Pilotanteil und -schwelle | #161 AK11 |
| `end.result`, `rows`, `snapshot`, `snapshotparts`, `graph` | Finalisierung: Ergebnis-Snapshot des Hosts, Ergebniszeilen, gespeicherter Snapshot mit Graph- und Vergleichsdaten | #177 AK4/DoD3 |
| `end.grade`, `end.completion` | Note im Gradebook und Abschlussstatus | #177 AK4/DoD3 |

Zur Normalisierung: Fragen stehen mit Namen, Skalen mit Position. Attempt-IDs fallen weg, Floats werden auf 1e-9
verglichen. Der Pilotanteil wird mit `rand()` gezogen und deshalb gesät (`mt_srand`).

**Eviction:** Der zweite Lauf muss in jeder Dimension das Golden ergeben. Die einzige Ausnahme sind die Aufrufe des
Requests direkt nach der Eviction. Sie müssen die Aufrufe des Goldens in derselben Reihenfolge enthalten, zusätzlich zu
den Neuladungen (z. B. `pool:user_stats`).

**Befund durch den Trace, behoben:** Nach der Eviction las `progress` die gespeicherten Schätzungen ohne Typen ein (JSON
schreibt `1000.0` als `1000`) und ohne deren Standardfehler. Das hatte zwei Folgen:

- Das nächste Speichern schrieb jede Skala mit ganzzahligem Wert erneut.
- Eine Pilotantwort danach speicherte die Standardfehler als unbekannt (`null`).

Fähigkeiten, Fragen und Ergebnis waren nicht betroffen, nur der Inhalt der Events, den die Historie liest. Die Korrektur
steht in `progress::populate_from_object()`. Zahn: Ohne sie sind beide Eviction-Fälle rot (`zahn-eviction-12.log`).

**Zahn-Test:** Eine verfälschte Fraction in `progress::update_cached_responses()` macht den Test rot
(`zahn-input-12.log` im Nachweis-ZIP).

## Wiederholter Slot – Entscheidung 8 (korrigiert 07.12.2026)

Der Host gibt die Frage aus Schritt 4 im nächsten Request ein zweites Mal aus, statt der Frage, die die Engine gerade
genannt hat (Reload, wieder aufgenommener Request), und die Antwort weicht ab. Entscheidung 8 von #177 ist verbindlich:
Die erste Antwort zählt; eine spätere wird als eigenes Ereignis protokolliert.

**Bis 2026120500 verletzt:** Der Request nach der späteren Antwort fand die genannte Frage unbeantwortet und gab sie
erneut aus (`strategy::check_break()`, `check_page_reload()`). Er endete vor dem Speichern der Auswahl. Die spätere
Antwort, die der Loader schon aufgenommen hatte (`progress::update_cached_responses()`), ging mit dem Request verloren.
Der nächste Request fand eine andere letzte Antwort. Die Antwort wurde also weder gezählt noch protokolliert. Das
Golden vom 05.12. hatte diesen Verstoß als Sollwert festgeschrieben (`later = []`); das war falsch.

**Seit 2026120701 / 2026120700:** Auf diesem Rückweg speichert die Strategie die aufgenommenen späteren Antworten
(`progress::save_later_responses_of_a_reload()`). Sie nutzt dasselbe `save()` mit seinen Prüfungen der Zeile und
speichert nur dann, wenn sonst nichts neu ist:

- Eine zählende Antwort wird auf diesem Weg nie gespeichert.
- Ein Reload ohne neuen Schritt der Usage protokolliert nichts.

Der Test hält den Vertrag vor dem Golden-Vergleich fest (`assert_later_answer_is_logged_once()`):

- Genau ein `later`-Event mit Slot und Fraction der späteren Antwort, ab dem Request danach und in allen folgenden.
- Die erste Antwort bleibt in der Eingabe der Schätzung, die spätere erscheint dort nie.
- Das Event trägt keine Schätzung.
- Auch mit Eviction gilt das.

`progress_events_test::test_a_later_answer_on_the_path_of_a_reload_is_logged_once` prüft dasselbe für einen
wiederholten Request und ohne Cache.

**RED → GREEN:**

| Lauf | Ergebnis |
|---|---|
| Golden-Test auf dem alten Code | rot: „The later answer, logged once (request 5)“, erwartet ein Event, gefunden `[]` |
| mit der Korrektur | grün |
| Unit-Test, ohne das Speichern | rot |

**Golden-Delta** gegen den Stand vom 05.12. (`golden_delta.py`): Hinzu kommen nur das `later`-Event und im Request 5
die drei Spans des Speicherns (`progress:events`, `progress:json_encode`, `progress:cache`). Alles andere ist gleich:

- Eingaben, Fähigkeiten, SE und N;
- Fragen, Pilot und Stopp;
- Ergebnis, Note und Abschluss;
- übrige Events.

**Nebenbefund:** Kommt der wiederholte Slot zum Maximum hinzu, hat die Usage mehr Slots als das Maximum. Das Ergebnis
ist dann ungültig (`max_questions_exceeded`, adaptivequizcatmodel_catquiz #8, so gewollt). Der Test spielt deshalb
gegen ein Maximum von 30 und endet bei der Zielpräzision.

## Zuordnung #161 AK11/DoD7 (Stand 07.12.2026)

Gefordert sind der Aufruftrace mit geordneten Responses, Parameterversionen, Modell, Startwert, Prior, Grenzen und
Nebeneffekten (AK11), außerdem das Golden der Aufruf- und Input-Sequenz und von θ/SE/N, Frageversion und -folge,
Pilot, Stopp und Note. Es soll alle Strategien und installierten Modelle abdecken, dazu Rand- und polytome Antworten,
Reload/Resume und wiederholte Slots (DoD7).

| Dimension | Beleg |
|---|---|
| Kern-Diff | Numerischer Kern seit 30.11. unverändert (Betreiberentscheidung): `classes/catcalc.php` zuletzt 2026101702, die Catmodel-Klassen zuletzt 2026101702. Die Sonde in `updatepersonability::estimate()` ruft `catcalc::estimate_person_ability()` mit denselben Argumenten in derselben Reihenfolge auf. Mit und ohne Sonde sind alle übrigen Dimensionen des Golden gleich. |
| Aufrufe des Schätzers je Request, mit allen Argumenten | `steps[].estimation`, FASTEST mit und ohne Pilot, mit Eviction |
| dasselbe für die übrigen Strategien | `test_the_estimator_calls_of_every_strategy`: CLASSIC, BALANCED, ALLSUBS, HIGHESTSUB, LOWESTSUB, RELSUBS, Golden `estimator_calls_golden.json` (Frage, Zweck, Skala, Items in Reihenfolge, Start, Prior, Grenzen, Faktor, Ergebnis) |
| Fragefolge aller Strategien, Policies | `cold_warm_selection_test` (`golden_sequences.json`, `policy_goldens.json`, kalt = warm) |
| θ/SE/N je Schritt | `end.events[].estimates`; SE-Verlauf CLASSIC/FASTEST/RELSUBS: `standard_error_trace_test` (`se_trace_golden.json`) |
| Startwert, Prior, Population | `steps[].estimation` (`start`, `prior`); `population_effect_test` (`population_effect_goldens.json`) |
| Grenzen, Sättigung, Randantworten | `steps[].estimation` (`bounds`, Zweck `alternative` bei Extremmuster); `derivative_saturation_test` (θ bis ±800) |
| installierte Modelle, polytome Antworten | Versuchs-Golden `test_the_trace_of_a_polytomous_attempt` (R2, `attempt_trace_polytomous_golden.json`); Modelltests je Catmodel (`catmodel/*/tests`), `polytomous_category_test`; `missing_model_attempt_test` |
| Wurzelskala | `global_scale_invariant_test` (`root_result_golden.json`) |
| Exposure | `time_penalty_policy_test`, Policy-Goldens |
| Reload/Resume, wiederholter Slot | Golden (Request nach dem wiederholten Slot ist ein Reload; Eviction = Resume ohne Cache); `progress_events_test` |
| Pilot, Stopp, Note, Abschluss | Golden (`pilot`, `end.status`, `end.result`, `end.grade`, `end.completion`) |

### Polytomer Versuch (R2, 08.12.2026)

`test_the_trace_of_a_polytomous_attempt` spielt denselben Versuch mit polytomen Items, als zwei Fälle:

- **Modelle:** Je Fall eine Familie. Ihre beiden Modelle wechseln über die Items des Pools, nach der Nummer im
  Fragenamen: GRM mit `grm` und `grmgeneralized`, PCM mit `pcm` und `pcmgeneralized`.
- **Kategorien:** Es gibt drei Kategorien (0, 0,5, 1) um die Schwierigkeit des Fixtures. Die Schwellen der GRM liegen
  bei ±0,6, die Intercepts der PCM bei ±1,5; die Steigung ist 1.
- **Antworten:** Die erste falsche Wahl jeder Frage gibt die halbe Punktzahl. Geantwortet wird im Wechsel richtig,
  halb, falsch, halb. Der wiederholte Slot ist enthalten.
- **SE:** Die SE-Untergrenze ist 0,4, damit der Versuch mit gültigem Ergebnis und Note endet. Bei 0,3 erreicht er das
  Maximum von 30 Fragen. Das Ergebnis ist dann nach der vorhandenen Regel ungültig (`max_questions_exceeded`).

Gegen `attempt_trace_polytomous_golden.json`, eine Zeile je Familie, prüft der Test denselben vollständigen Trace wie
bei FASTEST:

- die Aufrufe und die Schätzer-Aufrufe mit den Kategorie-Parametern;
- die Eingabe mit Fraktionen 0, 0,5 und 1;
- Fragefolge, Pilot und θ;
- die gespeicherten Ereignisse mit SE und N, darunter das `later`-Ereignis;
- Stopp, Ergebnis, Note und Abschluss.

**Warum zwei Fälle.** Die Auswahl nimmt das Item mit der größten Information. Bei gleicher Lage geben GRM und PCM
unterschiedliche Information. In einem gemischten Pool kamen deshalb nur PCM-Items zum Zug. Innerhalb einer Familie
geben beide Modelle bei Steigung 1 dieselbe Information.

**Vergleichsaufzeichnung** (einmalig, lokal): Referenzpfad `0931c96` gegen diese Lieferung, Moodle 5.1 PG, gleiche
Fixture. Beide Traces sind byte-identisch (SHA-256 im Nachweis-ZIP, `r2/`). Linie 1.2 besteht auf 4.5 PG gegen
denselben Golden.

**Nicht abgedeckt:** polytome Items im Pilotbetrieb und polytome Items zusammen mit dem Strategiewechsel. Die
Strategien sind dichotom belegt (`estimator_calls_golden.json`).

## Alt/Neu-Vergleich

Der Test schreibt mit `CATQUIZ_ATTEMPT_TRACE_OUT=<präfix>` den Trace, statt ihn zu vergleichen. So zeichnet dieselbe
Testdatei ältere Revisionen auf:

- `git archive <rev>`
- Testdatei hineinkopieren
- in den Spiegel bringen
- `init`
- Lauf

`vergleich.py` vergleicht die Aufzeichnungen dimensionsweise mit dem Golden. Aufrufe vergleicht es in der Reihenfolge
der Span-Namen, die beide Revisionen kennen.

| Linie / Moodle | Revision | Ergebnis |
|---|---|---|
| 1.3 / 5.1 PG | aktueller Stand | = Golden. Auch 5.1 MariaDB und, für 1.2, 4.5 PG sind grün. |
| 1.3 / 5.1 PG | `df00812` (GitHub-HEAD vor dieser Runde) | ohne Eviction alle Dimensionen gleich. Neu sind nur die Spans `feedback:load/generators/add_default_data/cache`. **Mit Eviction** weichen die Schätzungen in den Events ab: der Fehler, der mit dieser Lieferung behoben ist (siehe unten). |
| 1.3 / 5.1 PG | `9945caf` (vor #177, 2026112301) | Eingabe, Fähigkeiten, Fragen, Pilot, Fractions, wiederholter Slot, Usage, Stopp, Ergebnis, Zeilen, Snapshot-Werte, Note und Abschluss sind **gleich**. Die Unterschiede stehen in der Liste darunter. |
| 1.2 / 4.5 PG | `b59e40d` (GitHub-HEAD) | wie `df00812`, einschließlich der Abweichung mit Eviction |
| 1.2 / 4.5 PG | `02fc561` (vor #177) | wie `9945caf` |

Unterschiede vor #177:

- **Aufrufe:** Seit #177 kodiert das Speichern des Arbeitsstands zweimal JSON (`progress:json_encode`), für Kopf und
  Events. Vorher war es einmal. Sonst ist die Reihenfolge gleich.
- **Events:** Ein Event-Protokoll gibt es vorher nicht, die Tabelle fehlt. Diese Dimension zeichnet die alte Revision
  nicht auf.
- **Snapshot:** Seit #181/#182 gibt es zusätzliche Teile: `time_penalty_policy`, `population_policy`, `policies`,
  `comparisonparams`.
- **Graph:** Die Schwierigkeit steht vorher als Zeichenkette (`"0.0500"`), jetzt als Zahl (`0.05`). Der Wert ist
  derselbe.

Die Aufzeichnungen und Vergleiche liegen im Nachweis-ZIP unter `attempt-trace/`.
