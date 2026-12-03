# #181 und #182 – Mindestpopulation und Zeitpönale als Einstellungen (Stand 01.12.2026)

Gilt für beide Linien ab 2026120101 (1.3.2) bzw. 2026120100 (1.2.2); Nachträge des Re-Audits vom 01.12.2026 ab
2026120103 bzw. 2026120102. Die Einstellungen stehen unter
Website-Administration > Plugins > Lokale Plugins > CAT Quiz.

## #181 – `local_catquiz/population_minimum`

| Wert | Wirkung |
|---|---|
| nicht gesetzt (Upgrade) | 50, wie bisher im Code (`population_policy::DEFAULT_MINIMUM`) |
| 0 | aus: Startwert und Prior kommen nie aus der Population (Startwert 0, Streuung 1); die Population wird nicht gelesen. Es heißt nicht „ab null Personen“. |
| positive ganze Zahl n | Ab n Personen mit endlicher Fähigkeit im Test und in der Skala: deren Mittelwert ist der Startwert, deren Streuung der Prior. Sonst 0 und 1. |
| alles andere | 50; `effective()` meldet `default-invalid`; das Formular nimmt es nicht an |

**Grenzen (01.12.2026):** höchstens 6 Ziffern (`population_policy::PATTERN = /^\d{1,6}$/`, also bis 999999). Längere Werte
gelten als ungültig, auch wenn PHP sie noch als Zahl lesen könnte; das Formular nutzt dasselbe Muster. Ein Wert, der
in `int` überliefe, kann so nicht entstehen.

**Endlich-Regel (01.12.2026):** Gezählt und gemittelt werden nur Fähigkeiten, die gesetzt, numerisch und endlich sind
(`population_policy::finite_abilities()`). Das gilt im Auswahlpfad der ersten Frage (`firstquestionselector`) und in der
Neuschätzung (`updatepersonability`) gleich: NaN und ±INF zählen weder für die Mindestgröße noch für den Mittelwert.
Eine Population ohne Streuung (alle gleich) ergibt ihren Wert als Startwert.

Unverändert:
- eigene frühere Werte, Fortsetzen und Übernahme (`firstquestion_use_existing_data`, `ability_was_calculated`);
- die reguläre Neuschätzung;
- der Schutz vor nicht endlichen Werten (#116) und das Anheben einer zu kleinen Streuung (`sanitize_trusted_region_sd`);
- alle übrigen Statistiken.

**API:**
- `\local_catquiz\local\population_policy::effective()` liefert `['enabled' => bool, 'threshold' => int,
  'source' => config|default|default-invalid]`.
- **Anfrage, nicht Versuch (Wortlaut korrigiert 02.12.2026):** Jede Anfrage eines Versuchs (eine Frage, eine Antwort)
  liest die Policies einmal in ihren Kontext (`population_policy`, `catquiz_handler`) und entscheidet danach, auch wenn
  die Einstellung währenddessen geändert wird. Ein Versuch kann deshalb über mehrere Policies laufen; die Provenienz
  hält fest, ab welcher Antwort welche galt.
- **Provenienz je Versuch (01.12.2026):** Der Kopf des Fortschritts (`progress`) speichert unter `policies` die
  Policies, nach denen der Versuch lief: `[{fromanswer, since, policy: {population: {enabled, threshold, source},
  timepenalty: {enabled, days, source}}}]`. Ein neuer Eintrag entsteht nur, wenn sich eine Policy gegenüber dem letzten
  ändert; `fromanswer` ist die Zahl der Antworten bis dahin.
- **Dauerhaft (02.12.2026):** Beim Abschluss übernimmt der Finalizer die Einträge in das Ergebnis des CAT-Versuchs
  (`local_catquiz_attempts.json`, Schlüssel `policies`: `entries`, `dropped`). Es bleibt, wenn die Retention den
  Arbeitsstand löscht (#177), und steht im Datenschutz-Export (`result`) und im CSV-Export eines Versuchs (Spalte
  `policies`, z. B. `0:population=50(default),timepenalty=10d(config)|2:population=off(config),…`).
  API: `\local_catquiz\local\attempt\attempt_policies::of($catattemptid)` liefert `status` (`recorded`/`unknown`),
  `source` (`attempt`/`progress`), `entries`, `dropped`.
- **Unbekannt:** Ein Versuch ohne Einträge (vor 1.3.2/2026120103 bzw. 1.2.2/2026120102, oder Arbeitsstand ohne Kopie
  gelöscht) ist `unknown`. „Unbekannt“ wird nie als Policy gelesen, weder als „aus“ noch als Standard.
- **Budget (#177):** höchstens `progress::POLICY_ENTRIES` = 16 Einträge im Arbeitsstand: der erste und die letzten.
  Was dazwischen wegfällt, zählt `policiesdropped` (im Export `+n dropped`).
- Für das Lab: Fehlt die Klasse, ist die Engine älter. Dann gilt 50; „unbekannt“ bedeutet nicht „aus“.

**Nicht in diesem Plugin:**
- Der Guard des Labs (#181 AK05) liegt im Lab-Repository (`population_guard::policy`, liest enabled/disabled/unknown).
  Er ist nicht Teil dieses Plugins und wird hier nicht geprüft. (Korrektur vom 02.12.2026: Bisher stand hier, er sei
  nicht umgesetzt.)

**Wirkung im ganzen Lauf (#181 DoD01/02, 02.12.2026):** `tests/teststrategy/population_effect_test.php`.

Ein flacher Pool: die Items der Simulation, alle in der Wurzelskala, für die die Population gelesen wird. In der
Simulations-Fixture liegen sie in Teilskalen; dort unterscheidet kein Golden die Population.

Je Fall laufen 5 Antworten mit FASTEST. Festgehalten wird, was der Lauf tatsächlich benutzt hat, aus der Spur
(`timeline`):
- erste Frage: `population_n`, `start_source`, `start_mean`/`start_se` bzw. `start_ability`;
- jede Schätzung: `prior_source`, `prior_mean`, `prior_sd`, `population_n`. Bei einem eigenen Wert der Person wird nur
  die Quelle notiert, nicht der Wert.

Dazu kommen Fragen und Schätzungen nach jeder Antwort (`tests/fixtures/population_effect_goldens.json`).

Die Fälle: aus/60, 1 mit 0/1 (Streuung 0), 25 mit 24/25/26, nicht gesetzt (50) mit 49/50/51, 400 mit 399/400/401, eigener
früherer Wert.

Mittelwert und Streuung werden im Test unabhängig aus der Population berechnet und gegen die benutzten Werte geprüft.
`test_the_goldens_tell_the_population_apart` zeigt:
- n−1 und n starten und schätzen verschieden und wählen ab der zweiten Frage verschieden. Die erste Frage ist in diesem
  Pool bei 0 und 1,5 dieselbe.
- Eine nicht erreichte Mindestgröße läuft wie „aus“.

NaN/INF: Die Unit-Fälle oben gelten. MariaDB speichert keine NaN/INF in `DOUBLE`, deshalb gibt es dafür keinen
DB-Lauf.

Beobachtet, nicht geändert (fachliche Entscheidung):
- Bei einem eigenen früheren Wert bestimmt dieser die erste Frage. Die erste Schätzung im Versuch nimmt Mittelwert und
  Streuung aber aus der Population (einschließlich des eigenen Werts), nicht den eigenen Wert als Prior. Grund:
  `get_initial_ability()` nimmt nur eine im Versuch berechnete Fähigkeit.
- Im Populationszweig setzt `firstquestionselector` den Startwert in den Kontext, nicht in den Progress (der Zweig ohne
  Population tut beides). Die Auswahl liest den Kontext; der Progress zeigt bis zur ersten Antwort 0.
- E2E CLASSIC/adaptiv.
- Kein Versprechen zur Kapazität.

**Tests:** `tests/local/population_policy_test.php`:
- gespeicherte Werte: unset, leer, 0, 1, 25, 50, 400, Leerzeichen, -1, abc, 1.5;
- n-1/n/n+1 je Mindestgröße (1, 25, 49, 50, 51, 400);
- Startwert nach Policy: Standard 49/50/51, 25, 1, 400, aus, ungültig;
- „aus“ liest die Population nicht (Zähler und DB-Lesezugriffe 0), Streuung 1;
- Streuung bei 25 aus 25;
- NaN/INF zählen nicht – auch im echten Auswahlpfad der ersten Frage (Unterklasse mit NaN und INF in der Population);
- der echte `firstquestionselector` auf Zeilen der Datenbank: Standard 49/50/51, 1 mit 0/1, 25 mit 24/25/26, aus;
- eine Population ohne Streuung;
- eigene frühere Werte unabhängig von der Policy (0, 1, 50, 400);
- Grenzen: 999999 gültig, 1234567 und 20 Ziffern ungültig, auch beim Speichern;
- Speichern und Neuladen der Einstellung über `admin_write_settings`;
- Provenienz: `progress_events_test::test_the_policies_of_the_attempt_are_kept_and_a_change_is_a_new_entry` (Kopf des
  Fortschritts) und `context_pool_attempt_test::test_the_attempt_keeps_the_policies_it_ran_with` (echter Pfad über
  `fetch_question_id`, Änderung der Einstellung während des Versuchs).

## #182 – `local_catquiz/time_penalty_threshold` (Tage)

| Wert | Wirkung |
|---|---|
| nicht gesetzt | 10 Tage, der Standard der Einstellung. Vorher gab `intval(false)` 0 Sekunden und damit eine Division durch null. |
| 0 | aus: Der Faktor ist genau 1,0 für jede Frage; die Historie der Person wird dafür nicht gelesen. Vorher lehnte das Formular 0 ab. |
| positive ganze Zahl | wie bisher |
| alles andere | 10; `effective()` meldet `default-invalid`. Eine 0 wird nie zum Standard. |

**Grenzen (01.12.2026):** höchstens 5 Ziffern (`time_penalty_policy::PATTERN = /^\d{1,5}$/`, bis 99999 Tage). Das
Formular nutzt dasselbe Muster.

**Verbraucher des Faktors (01.12.2026):** `lasttimeplayedpenaltyfactor` setzt der Task `lasttimeplayedpenalty`; jede
Runde schreibt ihn neu, ein Faktor einer früheren Runde bleibt nie stehen. Er wird genau einmal multipliziert in
`strategyfastestscore`, `strategystrengthscore`, `inferallsubscalesscore`, `strategydeficitscore`,
`strategyrelevantscore` und im Pilotpfad von `strategybalancedscore`.

Andere Pönalen, Exposure, Pilot, „schon gespielt“, Timeout und IRT bleiben unberührt.
- API: `\local_catquiz\local\time_penalty_policy::effective()`.
- Tests in `tests/local/time_penalty_policy_test.php`: gespeicherte Werte; „aus“ ergibt genau 1,0 auch ohne
  `userlastattempttime`; positiv wie bisher (0,5 nach genau einer Spanne); Speichern und Neuladen von 0, 1 und 10,
  Ablehnen von -1, 100000 und 20 Ziffern.
- Formel bitgenau wie vorher (`assertSame`) bei 1, 10 und 30 Tagen, für 0; 0,5; 1; 2 und 10 Spannen sowie „nie
  gespielt“.
- Ein Faktor einer früheren Runde wird neu geschrieben.
- Genau einmal angewandt: `strategyfastestscore` und der Pilotpfad von `strategybalancedscore`
  (`time_penalty_policy_test`), die vier gewichteten Strategien HIGHESTSUB, LOWESTSUB, ALLSUBS, RELSUBS
  (`strategyscore_scale_state_test::test_the_time_penalty_factor_is_applied_once`: Faktor 0,25 gegen 1,0 ergibt genau
  das Verhältnis 0,25).

**Goldens (02.12.2026):** `cold_warm_selection_test::test_policy_goldens`.
- Zwei Versuche einer Person nacheinander, der zweite mit dem ersten als Historie.
- Strategien: FASTEST, BALANCED, ALLSUBS, LOWESTSUB, HIGHESTSUB, RELSUBS und CLASSIC.
- Varianten:
  - `default`: Population nicht gesetzt = 50, Zeitpönale 10 Tage;
  - `penalty0`, `population0`;
  - `crowd`, `crowd400`, `crowd0`, `crowd1`: eine Person ohne eigene Fähigkeit in einer Skala mit 60 anderen
    (Mittel 1,5); Mindestgröße nicht gesetzt, 400, aus, 1 mit einer einzigen anderen Person.
- Fixture `tests/fixtures/policy_goldens.json`, auf beiden Linien inhaltsgleich.
- Vorversion: `default` und die `crowd`-Varianten wurden auch mit der Engine vor #181/#182 aufgenommen
  (1.3: a4daff7 / 2026113001 auf 5.2, 1.2: a687404 / 2026113000 auf 4.5). Sie sind mit dieser Version gleich (#181
  DoD01).
- `penalty0` scheiterte dort mit DivisionByZeroError (RED #182), außer bei BALANCED ohne Pilotfragen und bei CLASSIC.
- Bei neutraler Zeitpönale weichen die Folgen ab, außer bei BALANCED ohne Pilotfragen und bei CLASSIC. Das ist der
  beabsichtigte Wegfall des Faktors.
- **Befund:** Die Population der Fixture ändert in keiner Strategie die Auswahlfolge, vor und nach #181 gleich
  (`crowd400` = `crowd0` = `crowd`). Die Ursache ist nicht geklärt.

## English summary

- Two settings with an effective policy each, `population_policy::effective()` and `time_penalty_policy::effective()`.
- Minimum population: unset is 50; 0 switches off start values and priors from the population (mean 0, SD 1) and
  reads no population.
- Time penalty: unset is 10 days; 0 switches the penalty off with a factor of exactly 1.0 and no read of the history.
- Invalid values fall back to the default and say so. Limits: 6 digits (population), 5 digits (days).
- Only finite abilities count, in the first-question selector and in the re-estimation alike.
- Each attempt keeps the policies it ran with in its progress head (`policies`); a change adds an entry.
- The time penalty factor is applied exactly once by each of the six strategies' scores.
- Goldens of seven strategies x seven variants, the same on both lines; `default` equals the engine before.
