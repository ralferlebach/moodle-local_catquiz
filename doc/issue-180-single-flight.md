# #180 – Ein Loader je Pool (Single-flight), Stand 30.11.2026 abends

Gilt für beide Linien: 1.3.2 ab 2026113001, 1.2.2 ab 2026113000; Nacharbeit aus dem Re-Audit vom Abend ab 2026120101 bzw. 2026120100. Zusammen mit #179 (`issue-179-cache-wettlauf.md`).

## 1. Befund

Bis 2026112803/2026112802 lief `catscale::get_testitems()` bei einem Fehltreffer sofort `load_pool()` und schrieb den
Pool danach in den Cache. Es gab keine Sperre, keinen zweiten Blick in den Cache und keine Prüfung der Revision.

Laufen viele Requests gleichzeitig ins Ende der TTL (600 s), lädt jeder denselben Pool selbst. CLARA vom 30.11.
zeigte das: 60 `pool:query` in zwei Wellen zu je 30 Versuchen, p50 10,2 s.

Dazu kam ein zweiter Wettlauf. Fehlten nach einem Purge die Revisions-Token (`pool_revision::of()`), schrieb jeder
Request eigene Token. Gleichzeitig startende Requests rechneten dann verschiedene Schlüssel und bauten je einen Pool.
Das war die Ursache der 3 von 10 Läufen auf 4.5, in denen der Konkurrenztest den geteilten Pool nicht im Cache fand.

## 2. Vertrag

| Punkt | Regel |
|---|---|
| Sperre | Eine je Pool-Scope: Basisschlüssel ohne Revision, `runtimepool_<sha1>`. Lock-Factory der Site (PostgreSQL und MariaDB: Advisory-Locks). Keine globale Sperre: verschiedene Pools laden nebeneinander. |
| Zweiter Blick | Unter der Sperre werden Schlüssel (Revision) und Cache neu gelesen. Wer gewartet hat, liest den Pool des Ersten und lädt nichts. |
| Revision | Sie wird vor und nach dem Laden verglichen. Ändert sie sich während des Ladens, wird der Pool weder veröffentlicht noch zurückgegeben (Re-Audit 30.11. abends; vorher bekam der Request ihn): Er kann Zeilen von vor und nach der Änderung haben. Er wird unter dem Schlüssel von jetzt neu geladen, höchstens `catscale::$poolloadattempts` (3) Mal; danach gibt es die Ausnahme `poolunstable` – ein technischer Fehler, kein regulärer Stopp, kein Pool gemischter Revisionen. |
| Schreiben in den Store | Der Rückgabewert von `set()` zählt. Bei `false` oder einer Ausnahme des Stores bekommt der Request seinen Pool, denn er ist von einer Revision. Als veröffentlicht zählt nichts, der Eintrag der Revisionen bleibt unberührt, und der nächste Request lädt erneut. |
| Fehler beim Laden | Nichts wird veröffentlicht, die Sperre wird freigegeben, und der Nächste in der Reihe lädt. Der Request bekommt die Ausnahme, nie einen leeren Pool. |
| Sperr-Timeout (`catscale::$poollocktimeout`, 60 s) | Der Schlüssel wird neu berechnet (die Revision kann sich während des Wartens geändert haben), dann wird der Cache noch einmal gelesen. Fehlt der Pool weiter, gibt es die Ausnahme `locktimeout`. Ohne Sperre wird nicht geladen, denn das wäre wieder der Stampede. Ein Fehler der Lock-Factory selbst steht als `lock failed` in den Zählern. |
| Revisions-Token | Fehlende Token werden unter der Sperre `runtimepoolrevision` einmal für alle geschrieben (`pool_revision::create_missing()`). Ohne die Sperre in `pool_revision::$locktimeout` (10 s) wird noch einmal gelesen; fehlt weiter ein Token, gibt es `locktimeout`, geschrieben wird nichts (Re-Audit 30.11. abends; vorher wurde ohne Sperre geschrieben). Schreiber (`bump()`) nehmen dieselbe Sperre, daher überschreibt `create_missing()` nie ein neues Token. Ohne Sperre in der Zeit schreibt ein Schreiber trotzdem: Eine Änderung darf nie verloren gehen, und ein Token zu viel kostet ein Laden, nie einen falschen Pool. Der Cache `runtimepoolrevision` hat keine Static-Acceleration mehr. |
| Aufbewahrung (#179) | `keep_revisions()` unter der Sperre des Scopes, nach Lebensdauer: Ein ersetzter Pool bleibt `catscale::$revisiongrace` (60 s) nach seiner Ersetzung, egal wie viele Änderungen folgen. Höchstens `catscale::$maxoldrevisions` (8) ersetzte Pools je Pool sind erlaubt; darüber gehen die ältesten zuerst. Siehe `issue-179-cache-wettlauf.md`. |
| Sperr-Reihenfolge | Itemadministration (Host), dann Einstellungen eines Tests (`testsettings_<id>`, #178), dann Pool (`runtimepool_<scope>`), dann Revisions-Token (`runtimepoolrevision`). Unter einer Sperre wird nur eine spätere genommen. |
| Fachliche Semantik | Unverändert: dieselbe SQL, `one_row_per_question()`, Reihenfolge, Pilot, Exposure, Kontext, Fragenbank; TTL weiter 600 s. Der numerische Kern ist nicht berührt. |
| Personendaten | Der Pool im Cache ist für alle gleich. Die Statistik einer Person kommt nach dem Lesen dazu, auf Kopien, denn der Cache serialisiert. Der Test prüft das immer, nicht nur bei einem Treffer. |

## 3. Messpunkte (AK4)

`catscale::$poolstats` hält je Request bis zu 100 Einträge. Bei eingeschaltetem Trace (`attempttrace`) gibt es den Span
`pool:single_flight` mit diesen Metadaten:
- `pool_scope` und `pool_revision`: je 12 Zeichen eines SHA-1;
- `pool_miss_reason`: `cold_or_expired` / `revision` / `evicted_or_expired` (02.12.2026: `cold_or_expired` statt `cold` - ohne
  Revisionsdatensatz sind erster Bau und echter TTL-Ablauf nicht zu unterscheiden, der Datensatz läuft mit dem Pool ab);
- `pool_lockwait_ms`;
- `pool_recheck`: `hit` / `miss`;
- `pool_loads`, `pool_published`, `pool_rows`;
- `pool_bytes`, nur bei eingeschaltetem Trace.

`pool:query` hat zwei Kinder:
- `pool:query_execute`: Ausführung samt Übertragung;
- `pool:query_hydrate`: eine Zeile je Frage.

Personendaten sind nicht darunter.

Nicht gemacht:
- Query-Plan des Pool-SQL auf MariaDB und PostgreSQL;
- A/B-Lauf mit 30 Workern und 2500er-Pool (DoD3).

Beides braucht Staging bzw. CLARA nach Freigabe.

## 4. Tests

`tests/local/pool_single_flight_test.php` steht in der Pflichtliste der CI:
- echte Prozesse über `pcntl`, jeder mit eigener DB-Verbindung, gegen den gemeinsamen Datei-Cache der Site;
- die Reihenfolge setzen Barrieren (Dateien), keine Sleeps;
- mit `CATQUIZ_TEST_ARTIFACTS` schreibt jeder Test die Zähler aller Prozesse als JSON; die CI legt sie in das
  Evidenz-Artefakt der Zelle.

| Test | Nachweis |
|---|---|
| `test_a_cold_miss_of_many_processes_loads_once` (2 und 30 Prozesse) | Genau ein Laden, einmal veröffentlicht. Jeder andere Prozess hat den Pool unter der Sperre gelesen. |
| `test_a_real_expiry_is_not_reported_as_cold` | Pool und Revisionsdatensatz laufen gemeinsam ab: Grund `cold_or_expired`; nur der Pool weg: `evicted_or_expired` (02.12.2026). |
| `test_two_expiry_waves_load_once_each` | Zwei Wellen zu 30 Prozessen, dazwischen echter TTL-Ablauf: auf 4.5 über den `ttl_wrapper`, auf 5.x über die Zeit der Datei. Je Welle ein Laden; Grund `evicted_or_expired` (nur der Pool ist abgelaufen). |
| `test_several_pools_load_once_each_and_side_by_side` | 3 Scopes, 30 Prozesse: je Scope ein Laden. Die drei Loader warten unter ihren Sperren aufeinander; bei einer globalen Sperre liefe die Barriere ab. |
| `test_a_failed_load_publishes_nothing_and_the_next_one_loads` | Ein Request bekommt den Fehler, die anderen den ganzen Pool. Genau ein weiteres Laden, einmal veröffentlicht. |
| `test_a_change_of_the_items_during_the_load_is_loaded_again` | Echte Änderung nach der Abfrage und vor dem Vergleich: ein neuer Parameter (Schwierigkeit 1,75) und ein Item auf inaktiv, wie es die Schreiber des Plugins tun. Der Loader lädt erneut (2 Ladevorgänge) und veröffentlicht den Pool danach. Beide Requests bekommen ihn; der zweite liest ihn unter der Sperre. |
| `test_a_pool_whose_revision_keeps_changing_fails_after_bounded_loads` | Jedes Laden wird durch eine Änderung überholt: Nach 3 Ladevorgängen kommt `poolunstable`, nichts wird veröffentlicht. |
| `test_a_store_that_fails_to_take_the_pool_publishes_nothing` (false, Ausnahme) | Der Request hat seinen Pool; als veröffentlicht zählt nichts, kein Eintrag der Revision; der nächste lädt und veröffentlicht. |
| `test_after_a_lock_timeout_the_pool_of_now_is_read` | Zwei Prozesse: Während des Wartens ändert sich die Revision, und der neue Pool liegt im Store. Nach dem Timeout liest der Request ihn mit dem Schlüssel von jetzt. |
| `test_missing_tokens_are_not_written_without_their_lock` | Zwei Prozesse: Die Token-Sperre ist gehalten; der Request schreibt nichts und bekommt `locktimeout`. Das Token, das der Halter danach schreibt, bleibt erhalten. |
| `test_a_request_without_the_lock_in_time_fails_and_loads_nothing` | Der Timeout ergibt die Ausnahme `locktimeout`, kein Laden. |
| `test_a_reader_of_an_old_revision_while_a_writer_changes_the_pool` (1 und 3 Änderungen) | #179: Der Leser liest den Pool seiner Revision auch nach drei Änderungen, ohne Fehltreffer. |
| `test_the_shared_pool_holds_nothing_of_a_person` | 10 Personen gleichzeitig: Jede sieht nur ihre Statistik, der Pool im Cache keine. Die Prüfung läuft immer. |
| `test_missing_revision_tokens_are_created_once_for_all` | Zwei Prozesse finden die Token nach einem Purge fehlend und treffen sich vor dem Schreiben: Beide bekommen dieselben Token, die im Cache. |
| `pool_revision_test::test_a_deployment_invalidates_the_pools_named_and_nothing_else` | `cli/invalidate_runtime_pools.php`: Genau die genannten Pools bekommen eine neue Revision (Kontext, Wurzelskala in einem Kontext, Wurzelskala überall, alle). Sitzung und Fortschritt bleiben. |

**Rot gegen den Push-Stand** (7edac40 bzw. 9a40a8a): alle Tests der Datei. Dort fehlen allerdings auch die Messpunkte
und Haken; das verhaltensbezogene Rot zeigen die Zahntests. Je Linie wurden 6 Schutzmaßnahmen einzeln zurückgenommen,
alle rot, siehe Nachweise. Der Zahntest der Revisions-Token wird über `pool_revision::$beforecreate` deterministisch
rot. Ohne diesen Haken traf ihn der Wettlauf nur manchmal (rot auf 5.1, grün auf 4.5 im ersten Durchgang).

**Was die Tests nicht zeigen:**
- Memcached (nicht im Kern) und APCu (je Server, für geteilte Pools nicht empfohlen). **Redis** läuft seit
  04.12.2026 (Abschlussauftrag, #180 DoD1): eigene CI-Zelle `cache: redis` je Linie; Moodles Test-Schalter legen
  alle Anwendungs-Caches der Test-Site in Redis, `pool_single_flight_test` und `pool_revision_test` laufen dort mit
  eigener Pflichtliste. `test_the_processes_meet_the_store_of_the_site` macht eine Zelle rot, die still auf den
  Datei-Store fiele. Dafür bauen die geforkten Prozesse jetzt auch die Cache-Fabrik neu auf (eine geerbte
  Redis-Verbindung vermischte die Antworten).
- Last mit 2500er-Pool und Laufzeiten wie auf CLARA (DoD3).
- Die Goldens aller sechs Strategien (DoD2). Die Auswahl ist unverändert, weil die SQL und der Pool gleich sind; die
  vorhandenen Golden-Tests (`cold_warm_selection_test`) laufen als Regression.

## English summary

A missing runtime pool is built once per pool and revision, whatever the number of requests that miss it at the same
time. The mechanism:
- a lock per pool scope;
- a second read of the store and a fresh key under the lock;
- the revision is compared before and after the load; when it changed, the pool is not published;
- a failure or a lock timeout publishes nothing and never yields an empty pool;
- missing revision tokens are created once, under a lock.

Counters per request are kept in `catscale::$poolstats` and in the span `pool:single_flight`.

The tests use real processes and barriers: 2 and 30 processes, two expiry waves, several scopes side by side, a
failing loader, a revision change during the load, a lock timeout, readers of old revisions, and isolation from
personal data.
