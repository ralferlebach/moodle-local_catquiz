# #179 – Cache-Einträge und gleichzeitige Leser (Stand 02.12.2026)

Gilt für beide Linien.

## 1. Die Klasse des Fehlers

Der Datei-Cache von Moodle (`cachestore_file::get()`) prüft erst, ob die Datei eines Schlüssels existiert, und öffnet
sie dann. Löscht ein anderer Request den Schlüssel dazwischen:
- **Moodle 4.5 (Linie 1.2):** `fopen()` ohne `@` – eine PHP-Warnung. In der CI wurde sie zur Ausnahme, Lauf
  46070366143 (Job 140746035211, `runtime_pool_test` 9/10). Die Wiederholung auf demselben Stand war grün.
- **Moodle 5.x (Linie 1.3):** `@fopen()` – ein Fehltreffer; der Request baut den Eintrag neu.

Betroffen sind nur Anwendungs-Caches (`MODE_APPLICATION`) mit gleichzeitigen Lesern. Sitzungs- und Request-Caches
(`adaptivequizattempt`, `progresscurrent`) liest nur der eigene Request; Moodle sperrt die Sitzung.

## 2. Stellen und Stand

| Stelle | Cache | Stand |
|---|---|---|
| `dataapi::get_all_catscales()`: Index der Hierarchie | `catscales` | behoben am 28.11. (2026112801/2026112800): keine Löschung mehr; der Index trägt den Fingerabdruck seiner Liste (`catscale::hierarchy()`) |
| `catscale::get_testitems()`: Pools ersetzter Revisionen (#146) | `runtimepool` | Seit 30.11. abends (2026120101/2026120100) ein Lebensdauer-Vertrag statt „zwei Revisionen“ (`catscale::keep_revisions()`, unter der Sperre des Pool-Scopes): Ein ersetzter Pool bleibt `$revisiongrace` = 60 s nach seiner Ersetzung, egal wie viele Änderungen folgen. Ein Leser, der seinen Schlüssel vor einer Änderung bestimmt hat, findet ihn in dieser Zeit, auch zwischen `file_exists()` und `fopen()`. Speicherbudget: höchstens `$maxoldrevisions` = 8 ersetzte Pools je Pool (darüber die ältesten zuerst), dazu die TTL von 600 s. Leser nehmen keine Sperre, es gibt keine globale Sperre und keine verlängerte fachliche Veraltung: Gelesen wird immer der Pool der aktuellen Revision, der alte nur von dem, der seinen Schlüssel schon hatte. Ein Leser, der länger als 60 s oder als 8 Änderungen zwischen Schlüssel und Lesen braucht, verfehlt ihn und liest unter der Sperre den Pool von jetzt; auf 4.5 kann es dann noch die Warnung des Kerns geben. |
| `pool_revision::of()`: fehlende Token | `runtimepoolrevision` | behoben am 30.11.: einmal für alle unter der Sperre `runtimepoolrevision`; vorher schrieb jeder Request eigene Token, und gleichzeitige Requests bauten je einen Pool unter verschiedenen Schlüsseln. Keine Static-Acceleration mehr (sie verdeckte Änderungen anderer Prozesse innerhalb eines Requests). |
| `catscale::renew_user_question_stats()` | `adaptivequizattempt` (Sitzung) | kein Fall von §1 |
| `attemptfeedback::save_to_cache()` | `adaptivequizattempt` (Sitzung) | kein Fall von §1 |
| `progress`: Schlüssel eines Versuchs | `adaptivequizattempt`, `progresscurrent` | kein Fall von §1 |
| `cache_helper::purge_by_event()` (Ereignisse des Plugins) | alle Anwendungs-Caches des Ereignisses | **offen, Kern von Moodle:** das Leeren eines Datei-Caches während eines Lesers ist auf 4.5 dieselbe Warnung. Moodle hat sie in 5.x mit `@fopen()` entschärft. Nicht im Plugin lösbar, ohne die Invalidierung aufzugeben. |

## 3. Tests (Pflichtliste der CI)

| Test | prüft |
|---|---|
| `runtime_pool_test::test_a_reader_of_the_pool_before_a_change_still_reads_it` | das Verschränken von Leser und Schreiber, Schritt für Schritt auf dem Datei-Cache: Der Leser findet die Datei seines Pools, der Schreiber baut den Pool der neuen Revision, der Leser öffnet die Datei. Rot gegen den alten Stand: Die Datei war gelöscht. Nach einer weiteren Änderung ist der Pool zwei Revisionen zurück weg. |
| `pool_revision_test::test_the_store_keeps_the_current_pool_only` | Schranke: nach zehn Revisionen nur der aktuelle Pool und der davor |
| `catscale_hierarchy_index_test` | Index der Hierarchie ohne Löschung |
| `pool_single_flight_test::test_a_reader_of_an_old_revision_while_a_writer_changes_the_pool` (30.11. abends) | Zwei echte Prozesse, Reihenfolge durch Barrieren: Der Leser bestimmt den Schlüssel, der Schreiber ändert ein- bzw. dreimal und baut, der Leser liest seinen Pool ohne Fehltreffer. |
| `runtime_pool_test::test_a_reader_of_the_pool_before_a_change_still_reads_it` (30.11. abends) | **Modelltest des Moments** in `cachestore_file::get()`: Datei gefunden, drei Änderungen mit Neubau, dann `fopen()` – die Datei ist da. Nach der Schonfrist ist sie bei der nächsten Änderung weg. Ein Modell, kein reproduzierter Fehler des Kerns. |
| `pool_revision_test::test_the_store_keeps_replaced_pools_by_lifetime_and_budget` (30.11. abends) | Budget (9 ersetzte in der Schonfrist → der älteste geht) und Ablauf der Schonfrist (Uhr als Test-Haken `catscale::$now`) |
| `pool_single_flight_test::test_the_shared_pool_holds_nothing_of_a_person` und `runtime_pool_test::test_concurrent_attempts_of_several_persons` (30.11.) | Isolation des geteilten Pools, jetzt immer geprüft statt nur bei einem Treffer (vorher 81 oder 87 Assertions) |

Zahntests: je Linie 2 (alte Löschung zurück; Schranke entfernt), alle rot.

**Was die Tests nicht zeigen:**
- Den Wettlauf innerhalb von `cachestore_file::get()` selbst – zwischen `file_exists()` und `fopen()` – in zwei
  Prozessen. Den Zeitpunkt zwischen zwei Systemaufrufen des Kerns kann kein Test setzen. Er wird als Modell nachgespielt
  (Test oben). Seit 30.11. abends gilt die Schonfrist: Wer seinen Schlüssel höchstens 60 s und höchstens 8 Änderungen
  vor dem Lesen hatte, findet die Datei.
- Der Purge durch Ereignisse im Kern (§2) bleibt offen.
- Andere geteilte Stores als den Datei-Cache (Redis, Memcached) gibt es in dieser Umgebung nicht.
- DoD3: Budget für Abfragen, Cache und Speicher unter Last; braucht den A/B-Lauf von #180.

## 4. Nachtrag 02.12.2026 (Re-Audit 01.12. abends)

### 4.1 Unterstützte Stores und ihr Verhalten

Statisch gelesen im Kern von 4.5.16 und 5.1. Gilt für die Anwendungs-Caches `runtimepool` und `runtimepoolrevision`.

| Store | get() bei gleichzeitigem Löschen | purge() | Bewertung |
|---|---|---|---|
| Datei (`cachestore_file`), Standard | 4.5: `file_exists()` → `fopen()` ohne `@` → mögliche Warnung; 5.x: `@fopen()` → Fehltreffer | löscht die Dateien der Definition; mit `asyncpurge` legt er ein neues Verzeichnis an, die alten Dateien entfernt später ein Adhoc-Task | einziger Store mit Restrisiko; Mitigation unten |
| Redis (`cachestore_redis`) | atomar: Treffer oder Fehltreffer | löscht den Hash der Definition | kein Fall von §1 |
| APCu (`cachestore_apcu`) | atomar; aber nur je Server | je Server | Mehrere Webserver sehen getrennte Pools; die Sperren laufen über den Lock-Factory der Site. Für geteilte Pools nicht empfohlen. |
| Static (`cachestore_static`) | nur der eigene Request | – | kein geteilter Store |
| Memcached | in 4.5/5.x nicht mehr im Kern | – | nicht unterstützt |

**Betreiber-Mitigation für 4.5 mit Datei-Store:** die Store-Instanz mit `asyncpurge` betreiben. Ein Purge löscht dann
keine Datei unter einem laufenden Leser. Das ist Konfiguration, kein Eingriff in den Kern.

### 4.2 Vertrag des Lesers und der Aufbewahrung

- Ein Leser nimmt keine Sperre. Er liest den Pool der Revision, deren Schlüssel er bestimmt hat. Fehlt dieser, baut er
  unter der Sperre des Scopes den Pool von jetzt; höchstens 3 Ladungen, dann ein technischer Fehler (#180).
- Ein ersetzter Pool bleibt 60 s (`$revisiongrace`).
- Je Scope bleiben höchstens `$maxoldrevisions` = 8 ersetzte Pools, die ältesten gehen zuerst.
- Jeder Pool geht spätestens mit der TTL von 600 s.
- **Budget je Scope in Bytes:** (1 + `$maxoldrevisions`) × größter Pool des Scopes + Datensatz der Revisionen.
  - Gemessen am 02.12. auf der 5.1-Site: Pool mit 420 Items = 368.045 Bytes serialisiert. Das Budget je Scope liegt
    damit bei rund 3,3 MB.
  - Linear hochgerechnet, nicht gemessen: 2.500 Items ≈ 2,2 MB je Pool, ≈ 20 MB je Scope.
- **Test:** `pool_revision_test::test_a_scope_keeps_its_budget_in_bytes`. 20 Änderungen im Abstand von 5 s,
  Budget erreicht und gehalten (9 Pools), Bytes je Schritt in `issue179-budget.json`.

### 4.3 Fehler der Metadaten

Der Datensatz der Revisionen (`last_<scope>`) ist Datenbestand des Stores. Ihm wird nicht vertraut. Seit 02.12.:
- Es zählen nur Schlüssel von Pools dieses Scopes. Ein Schlüssel eines anderen Scopes wird von hier nie gelöscht.
- Zeiten müssen Zahlen sein.
- Was verworfen wird, wird nicht gelöscht; es geht mit seiner TTL.

**Befund (behoben):** Eine Zeit, die keine Zahl war, beendete die Aufbewahrung mit einem `TypeError`. Damit scheiterte
das Laden des Pools. Ein fremder Schlüssel mit alter Zeit hätte den Pool eines anderen Scopes gelöscht.

Test: `pool_revision_test::test_a_faulty_record_of_the_revisions_breaks_nothing`, sechs Formen:
- Zeit ohne Zahl;
- Schlüssel eines anderen Scopes;
- Zahl statt Datensatz;
- Liste;
- `current` ohne Schlüssel;
- Paar mit fremdem Scope.

Ein Fehlschlag von `set()` oder `delete()` des Stores wird nicht gemeldet. Folge: Der alte Pool bleibt bis zu seiner TTL
liegen, das Budget gilt dann bis zu 600 s lang nicht. Fachlich ist das harmlos, weil nur der Schlüssel der aktuellen
Revision gelesen wird.

### 4.4 Realer Pfad: Leser gegen Purge des Kerns und gegen Änderungen

`cli/measure_cache_purge_race.php`, je Zelle drei Leser und ein Purger bzw. Changer als eigene Prozesse mit
gemeinsamem Start:
- Purger: `cache_helper::purge_by_event('changesinitemparams')`, der Pfad des Kerns;
- Changer: `pool_revision::params_changed()`, der Pfad des Plugins.

Gemessen am 01./02.12. auf den Entwicklungssites 4.5.16 und 5.1 (PostgreSQL, Datei-Store, Pool 420 Items), je 30 s:

| Zelle | Leser-Lesungen | falsche / leere Pools | sichtbare Warnungen | vom Kern stumm geschaltet | technischer Fehler „pool changed several times“ |
|---|---|---|---|---|---|
| 4.5, Purge ohne Pause (≈ 2.000/s) | 25–32 je Leser | 0 / 0 | 0 | 0–10 | 0–160 |
| 4.5, Change ohne Pause | 4–6 | 0 / 0 | 0 | 0 | 17–100 |
| 4.5, Purge 10/s | 4.318–6.000 | 0 / 0 | 0 | 1–2 | 0 |
| 4.5, Change 10/s | 4.760–5.783 | 0 / 0 | 0 | 0 | 0 |
| 5.1, Purge ohne Pause | 23–25 | 0 / 0 | 0 | 1–9 | 14–104 |
| 5.1, Change ohne Pause | 4–7 | 0 / 0 | 0 | 0 | 0–175 |
| 5.1, Purge 10/s | 4.267–6.047 | 0 / 0 | 0 | 1–4 | 0–1 |
| 5.1, Change 10/s | 3.717–6.555 | 0 / 0 | 0 | 0 | 0 |

**Lesart:**
- In keiner Zelle gab es einen falschen oder leeren Pool.
- Unter Dauerfeuer (eine Änderung je halbe Millisekunde) wird kaum noch ein Pool fertig. Die Leser bekommen den
  technischen Fehler von #180, wie entworfen, statt veralteter Daten.
- Bei 10 Änderungen je Sekunde, immer noch weit über dem Betrieb, lesen alle Leser fast immer.
- Die vom Kern mit `@` stumm geschalteten Meldungen (`fopen`, `chmod` beim Schreiben) sieht niemand. Gezählt wurden sie
  über `error_reporting()`.
- Die Warnung aus `get()` auf 4.5 trat in diesen Läufen nicht auf. Ausgeschlossen ist sie damit nicht; sie liegt im
  Kern, Mitigation §4.1.

**Messfehler, verworfen:** Der erste Lauf auf 4.5 lief auf einer nicht aktualisierten Site (DB 2026112700). Die
gespeicherte Definition hielt dort noch die Static-Acceleration der Revisionen. Die Leser sahen deshalb keine Änderung.
Nach `admin/cli/upgrade.php` wurde neu gemessen.

**Für den Betrieb heißt das:** Nach dem Einspielen von #180 muss das Upgrade laufen. Erst dann gilt die Definition ohne
Static-Acceleration. Ein reiner Code-Austausch reicht nicht.


## 5. Nachtrag 02.12.2026 abends: Markieren statt Löschen (Re-Audit 02.12.)

### 5.1 Vertrag

Das Plugin löscht keinen Schlüssel eines Pools mehr, den ein Leser halten könnte:
- `catscale::keep_revisions()` schreibt einen ersetzten Pool, der aus Schonfrist oder Budget fällt, mit der Marke
  `catscale::REPLACED` über. Es löscht ihn nicht.
- Der Datei-Store schreibt dabei wie immer: temporäre Datei, dann `rename()` über die alte. Die Datei verschwindet nie.
- Ein Leser, der die Datei gefunden hat (`file_exists()`), öffnet eine Datei. Das gilt auch, wenn er seinen Schlüssel
  länger als 60 s oder mehr als 8 Änderungen vorher bestimmt hat. Er liest die Marke; das ist ein Fehltreffer, kein
  Pool einer anderen Revision. Dann baut er unter der Sperre den Pool von jetzt (#180).
- Das Byte-Budget bleibt: Eine Marke hat wenige Bytes. Sie geht mit der TTL von 600 s.

### 5.2 Fehler des Stores sind explizit

- Nimmt der Store die Marke nicht (`set()` false oder Ausnahme), bleibt der Schlüssel im Datensatz. Beim nächsten
  Wechsel wird er erneut versucht.
  - Meldung über `debugging()`, Zähler `catscale::$revisionstats['markfailed']`.
  - Bis dahin bleibt der Pool liegen, längstens bis zur TTL.
- Nimmt der Store den Datensatz der Revisionen nicht, gibt es eine Meldung und den Zähler `recordfailed`. Die mit
  diesem Schritt ersetzten Pools bleiben dann bis zu ihrer TTL.
- Fachlich ist beides ohne Folge: Gelesen wird nur der Schlüssel der aktuellen Revision.

### 5.3 Purge des Kerns

`runtimepool` hat keine Invalidierungsereignisse. Kein `purge_by_event()` leert ihn, und das Plugin leert ihn nie
(`pool_revision::purge_others()` lässt ihn aus).

Ganz geleert wird er nur durch:
- „Alle Caches leeren“ einer Administratorin;
- das Upgrade (`db/upgrade.php`).

`runtimepoolrevision` wird von den Ereignissen geleert. Seine Einträge sind wenige Byte groß. Bleibt nur der Purge des
Kerns unter einem Leser auf 4.5 (`fopen()` ohne `@`).

Unterstützte Konfiguration für 4.5 mit Datei-Store: eine Instanz mit `asyncpurge` für `runtimepool` und
`runtimepoolrevision`. Der Purge legt dann ein neues Verzeichnis an, die alten Dateien entfernt später ein Adhoc-Task.
Auf 5.x ist der Fall durch `@fopen()` ein Fehltreffer.

### 5.4 Tests

- `runtime_pool_test::test_a_reader_after_the_grace_and_the_budget_gets_the_pool_of_now`:
  - Ein Leser bestimmt seinen Schlüssel; danach kommen 10 Änderungen mit Neubau und das Ende der Schonfrist.
  - Die Datei ist noch da und enthält die Marke.
  - Der Leser bekommt den Pool von jetzt, es gibt keine Meldung.
  - Gegenprobe mit `delete()` statt Marke: rot, die Datei fehlt.
- `runtime_pool_test::test_a_reader_of_the_pool_before_a_change_still_reads_it`: Auch nach der Schonfrist bleibt die
  Datei (mit Marke). Mit Löschen: rot.
- `pool_revision_test::test_a_store_that_does_not_take_a_mark_says_so_and_tries_again`:
  - Der Store nimmt die Marke nicht: Meldung, der Schlüssel bleibt im Datensatz, beim nächsten Wechsel wird markiert.
  - Überschrieben wird nur der fallende Pool.
  - Der Store nimmt den Datensatz nicht: Meldung.
- `pool_revision_test::test_the_store_keeps_replaced_pools_by_lifetime_and_budget`: prüft jetzt die Marke statt
  „nicht vorhanden“.

### 5.5 Messung auf der isolierten 4.5-Site

Site `pw45`: Moodle 4.5.16, PHP 8.3, PostgreSQL 16, Datei-Store, Pool mit 420 Items. Drei Leser und ein Störer laufen je
30 s, mit `cli/measure_cache_purge_race.php`. Neu sind die Rolle `definitionpurger` und die Optionen
`--grace`/`--budget`.

| Code | Store | Störer | Leser-Lesungen | falsch / leer | sichtbare Warnungen | Marken geschrieben / gescheitert |
|---|---|---|---|---|---|---|
| neu | Standard | Änderung 10/s, Schonfrist 0, Budget 0 | 4.234–4.488 | 0 / 0 | 0 | 292 / 0 |
| alt (löscht) | Standard | Änderung 10/s, Schonfrist 0, Budget 0 | 2.562–5.676 | 0 / 0 | 0 | – |
| neu | Standard | Änderung 10/s | 4.193–4.850 | 0 / 0 | 0 | 268 / 0 |
| neu | asyncpurge | Änderung 10/s | 3.282–4.476 | 0 / 0 | 0 | 266 / 0 |
| neu | Standard | Definitions-Purge 10/s | 4.085–4.704 | 0 / 0 | 0 | 142 / 0 |
| neu | asyncpurge | Definitions-Purge 10/s | 21.484–22.206 | 0 / 0 | 0 | 0 / 0 |
| alt | Standard | Definitions-Purge 10/s | 3.343–4.633 | 0 / 0 | 0 | – |

Rohdaten: `race45`, `race45-drop`, `race45-10s`.

**Lesart:**
- Die Warnung des Kerns trat in echten Prozessen auch mit dem alten Code nicht auf. Das Fenster zwischen zwei
  Systemaufrufen ist zu schmal, um es so zu treffen. Der Nachweis des Vertrags sind deshalb die deterministischen
  Modelltests oben. Die Messung zeigt das Verhalten unter Last:
  - keine falschen und keine leeren Pools;
  - die Marken werden geschrieben, keine scheitert.
- Mit `asyncpurge` sind Purges innerhalb derselben Sekunde ohne Wirkung. In 4.5 ist der Name des neuen Verzeichnisses
  die Sekunde. Die Leser werden davon kaum berührt.
- Unter Dauerfeuer (Änderung bzw. Purge alle 2 ms, Lauf `race45`) wird kaum noch ein Pool fertig. Die Leser bekommen
  den technischen Fehler von #180, wie entworfen: alter wie neuer Code, ohne falsche Daten.

**Nicht geprüft:** Redis und APCu stehen in dieser Umgebung nicht zur Verfügung. §4.1 ist für sie eine statische
Bewertung, keine geprüfte Kompatibilität.

## 6. Nachtrag 03.12.2026: AK1 und DoD3 (Nacharbeitsauftrag 03.12., CI-Nachtrag)

### 6.1 AK1 – Konsistenz, Fehltreffer, Warnungen: alle Anwendungs-Caches

Geprüft: alle 15 Definitionen aus `db/caches.php` und jede Stelle, die in ihnen löscht oder leert, beide Linien
(Stand 03.12.).

| Definition | Modus | geleert durch | Löschen durch das Plugin | Leser bei Fehltreffer |
|---|---|---|---|---|
| `runtimepool` | Anwendung, TTL 600 | nur „Alle Caches leeren“, Upgrade | nie; ersetzte Pools werden markiert (§5) | baut unter der Sperre den Pool von jetzt (#180) |
| `runtimepoolrevision` | Anwendung | Ereignisse Skalen/Items/Parameter | nie | legt fehlende Token einmal unter der Sperre an (#180) |
| `catscales` | Anwendung | Ereignis `changesincatscales` | nie (28.11.) | `dataapi::get_all_catscales()`: `!$x` → DB; `catscale::return_catscale_object()`: `if ($x = get())` sonst DB; Hierarchie nur mit passendem Fingerabdruck |
| `catcontexts` | Anwendung | `changesincatcontexts` | nie | `if ($x)` sonst DB |
| `catquiz_item_params` | Anwendung | Skalen/Items/Parameter | nie | `if ($x = get())` sonst DB, leere Liste ohne Treffer |
| `teststrategies` | Anwendung | `changesinteststrategies` | nie | `if ($x = get())` sonst neu bestimmt |
| `cattest_active_scales`, `catscales_num_items` | Anwendung | Skalen/Einstellungen/Items | nie | `if ($x = get())` sonst neu berechnet |
| `testitemstable`, `studentstatstable`, `testenvironments`, `eventlogtable`, `quizattempts` | Anwendung | jeweiliges Ereignis | nie | Tabellen-Cache von `local_wunderbyte_table`: Fehltreffer → Abfrage |
| `adaptivequizattempt` | Sitzung | `changesinadaptivequizattempt`; Einzellöschungen | ja (Progress, Feedback, Statistik) | nur der eigene Request liest (§1) |
| `progresscurrent` | Request | – | ja | nur der eigene Request |

Ergebnis:

- **Kein Leser nimmt `false` als Daten.** Jeder Fehltreffer führt zur Datenbank oder zum Neubau unter der Sperre.
  Falsche Kontext- oder Pooldaten durch einen Fehltreffer gibt es nicht.
- **Das Plugin löscht in keinem Anwendungs-Cache mehr einen Schlüssel, den ein anderer Prozess liest.**
  - Hierarchie: seit 28.11.
  - Pools: seit 02.12. markiert statt gelöscht.
  - Revisionen: seit 30.11. nur noch angelegt oder überschrieben.
- **Übrig ist allein der Purge des Kerns** (`purge_by_event`, „Alle Caches leeren“) unter einem gleichzeitigen Leser:
  - Auf 5.x ein Fehltreffer (`@fopen()`).
  - Auf 4.5 mit Datei-Store eine mögliche PHP-Warnung aus `cachestore_file::get()`.
  - Im Plugin nicht zu beheben, ohne die Invalidierung aufzugeben. Eine Änderung am Kern ist nicht beauftragt.
- **Unterstützte Konfiguration für 4.5 mit Datei-Store:** die Store-Instanz der Anwendungs-Caches von `local_catquiz`
  mit `asyncpurge`. Das sind alle Definitionen der Tabelle mit Modus „Anwendung“, nicht nur die beiden Pool-Caches aus
  §5.3. Ein Purge legt dann ein neues Verzeichnis an und löscht keine Datei unter einem Leser.
- Gemessener Nachweis dieser Konfiguration: §5.5 (`asyncpurge`, Definitions-Purge 10/s, 0 falsche/leere Pools,
  0 Warnungen).
- **Grenze von `asyncpurge` unter 4.5** (Abschlussauftrag 04.12.2026, Kern `cachestore_file::purge()`): Das neue
  Verzeichnis heißt nach der Sekunde. Ein zweiter Purge derselben Definition in derselben Sekunde landet im selben
  Verzeichnis und löscht nichts; erst die Ad-hoc-Aufgabe `cachestore_file\task\asyncpurge` entfernt es beim
  nächsten Cron. Für die ereignisinvalidierten Definitionen (`catscales`, `catcontexts`, `catquiz_item_params`,
  `teststrategies`, `cattest_active_scales`, `catscales_num_items`, Tabellen-Caches) heißt das: Zwei Änderungen
  in derselben Sekunde können bis zum nächsten Cron-Lauf den Stand nach der ersten liefern. Die Pools
  (`runtimepool`, `runtimepoolrevision`) sind nicht betroffen; sie hängen an Revisions-Tokens, nicht am Purge.
  Ohne `asyncpurge` gibt es dieses Fenster nicht, dafür die mögliche Warnung des Kerns unter einem Leser.
- Redis ist atomar (§4.1) und seit 04.12.2026 ausgeführt: CI-Zelle `cache: redis`, `pool_single_flight_test` und
  `pool_revision_test` auf Redis (siehe `issue-180-single-flight.md`). Andere Stores sind nicht im vereinbarten
  Supportumfang geprüft.

### 6.1a Offener 4.5-Dateicache-Vertrag – Stand 07.12.2026, Vorlage zur Betreiberentscheidung

Der Betreiber hat am 05.12. entschieden: Redis bleibt optional. `asyncpurge` wird nicht automatisch Supportpflicht.
Veraltete wissenschaftlich relevante Cachewerte werden nicht akzeptiert. AK1 bleibt offen bis zum gezielten Nachweis
oder einer ausdrücklich freigegebenen Einschränkung.

**Was genau offen ist.** Es betrifft nur 4.5 mit dem Datei-Store, unter 5.x und Redis nicht. Ursache ist der
Kernpfad `cachestore_file::purge()` in 4.5, Zeilen 643–678:

| Konfiguration | Was passieren kann | Betroffene Definitionen | wissenschaftlich relevant? |
|---|---|---|---|
| ohne `asyncpurge` | Ein Purge löscht Dateien, während ein anderer Prozess liest. `cachestore_file::get()` kann eine PHP-Warnung ausgeben. Das Ergebnis ist ein Fehltreffer, nie ein falscher Wert. In der Messung (§5.5) trat es nie auf. | alle Anwendungs-Caches | nein, keine falschen Daten |
| mit `asyncpurge` | Zwei Purges derselben Definition in derselben Sekunde landen im selben Revisionsverzeichnis. Was ein Leser zwischen beiden Änderungen geschrieben hat, bleibt bis zum nächsten Cron gültig. | ereignisinvalidierte Definitionen | **ja** für `catquiz_item_params` (Parameter der Schätzung), `cattest_active_scales`, `catscales_num_items`, `catcontexts`; Pools nicht (Revisions-Token) |

Ein realistischer Auslöser für das zweite Fenster: Die Kalibrierung oder eine Sammeländerung schreibt in einer
Sekunde mehrere Änderungen, und gleichzeitig liest ein Versuch.

**Im Plugin ohne Core-Patch erreichbar** ist eine gezielte Absicherung nur der wissenschaftlich relevanten Einträge
(Vorschlag, nicht umgesetzt):

- Jeder Eintrag trägt das Revisions-Token, unter dem er gelesen wurde. Ein Leser verwirft ihn, wenn das Token nicht
  mehr gilt. Das ist dasselbe Muster wie die Pools (#180): Token vor und nach dem Laden lesen und nur bei Gleichheit
  speichern.
- Für `catquiz_item_params` reichen die vorhandenen Token. Jede Parameteränderung erhöht sie heute schon.
- Für `cattest_active_scales`, `catscales_num_items` und `catcontexts` sind die Token nicht vollständig. Diese hängen
  auch an Einstellungsänderungen, die heute kein Token erhöhen. Sie bräuchten einen eigenen Revisionsschlüssel.
- Kosten: ein Cache-Lesezugriff je Request (Token im Request gemerkt), der Purge bleibt als Aufräumen.
- Die mögliche Warnung **ohne** `asyncpurge` beseitigt das nicht. Sie entsteht im Kern beim Löschen unter einem Leser.

**Zur Entscheidung (B2-Rest):**

- **A, Betriebsrestriktion:** Für 4.5 mit Datei-Store gilt `asyncpurge` für die Anwendungs-Caches von
  `local_catquiz`. Das Fenster „zwei Änderungen in einer Sekunde bis zum nächsten Cron“ wird für die genannten
  Definitionen akzeptiert. Empfehlung dazu: Cron mindestens minütlich.
- **B, Betriebsrestriktion:** 4.5 mit Datei-Store **ohne** `asyncpurge`. Akzeptiert wird die seltene Warnung des Kerns
  bei einem gleichzeitigen Purge. Es gibt keine falschen Daten.
- **C, Code-Absicherung** wie oben beschrieben. Sie schließt das Fenster von A für die wissenschaftlich relevanten
  Definitionen. Das ist eine gezielte, aber nicht kleine Änderung an vier Cache-Pfaden, mit eigenen Tests im Muster
  von #180. Zusammen mit A ergibt sie 4.5 mit Datei-Store ohne veraltete relevante Werte und ohne Warnung.
- Redis und 5.x sind von beidem nicht betroffen und bleiben optional.

### 6.1b Option C umgesetzt – Revisionen der wissenschaftlich relevanten Caches (Betreiberentscheidung 07.12.2026, 21:20)

**Korrektur zu §6.1a.** Dort stand, 5.x sei nicht betroffen. Für den Datei-Store **mit** `asyncpurge` stimmt das nicht:
`cachestore_file::purge()` ist in 5.1 derselbe Code wie in 4.5 (Verzeichnis nach der Sekunde). Der RED-Lauf unten ist auf
5.1 genauso rot wie auf 4.5. Nicht betroffen sind Redis und der Datei-Store ohne `asyncpurge`. Außerdem gibt es
unabhängig vom Store einen zweiten Weg zu veralteten Einträgen: Ein Leser lädt vor dem Commit einer Änderung und
schreibt seinen Eintrag nach deren Purge. Auch das ist unten rot belegt.

**Writer-Zuordnung (vor der Umsetzung, beide Linien):**

| Definition | Daten | Writer (Pfad) | Revision |
|---|---|---|---|
| `catquiz_item_params` | `local_catquiz_itemparams`, `local_catquiz_items` | Parameter speichern/Status (`model_item_param::save`, `model_item_param_list::save_to_db`, `update_in_scale`-Pfad, Override-Formular), Kalibrierung (`catmodel_info`, in Transaktion), Items zu Skala hinzu/entfernt (`catscale::add_or_update_testitem_to_scale`, `remove_testitem_from_scale`), Fragebank-Ereignisse (`observer::question_deleted`, `question_bank_changed`), Import (`observer::testitem_imported`), Kontextkopie (`catquiz::create_items_in_new_context`, in Transaktion), Skala anlegen/ändern/löschen (`dataapi::invalidate_catscale_caches`), Privacy-Löschung | `dip` |
| `cattest_active_scales`, `catscales_num_items` | `local_catquiz_tests.json`, Skalen, Items je Kontext | Testeinstellungen (`testenvironment::save_or_update`), Skalen und Items wie oben | `dts` |
| `catcontexts` | `local_catquiz_catcontext` | `catcontext::save_or_update`, Kontextformular, Kontexttabelle (Löschen) | `dcc` |

- **Alle Writer im Plugin enden** in `pool_revision::purge_others(<Ereignis>)` oder in `data_revision::purge_by_event(<Ereignis>)`.
  Beide setzen die Revisionen des Ereignisses: `changesinitemparams` → `dip`; `changesintestitems` und
  `changesincatscales` → `dip`, `dts`; `changesinquizsettings` → `dts`; `changesincatcontexts` → `dcc`.
- **Upgrade:** Einträge im alten Format (ohne Revision) gelten als Fehltreffer; Moodle leert die Caches beim Upgrade
  ohnehin. Neue Upgrade-Schritte, die diese Daten ändern, rufen `data_revision::changed()` auf.
- **Nicht im Plugin:** Ein Fremd-Plugin, das nur das Ereignis auslöst, leert die Definitionen wie bisher. Gegen das
  Same-Second-Fenster ist es nicht abgesichert. Die drei Ereignisse der Items, Parameter und Skalen leeren zusätzlich
  den Cache der Revisionen (wie für die Pools, #146).
- **Hierarchie:** Nicht revisioniert. Einziger Datenpfad der vier Definitionen über den Skalen-Cache war der Kontext in
  `get_num_items_for_test()`. Er wird jetzt beim Laden aus der Datenbank bestimmt.
- **Tabellen- und Sitzungs-Caches:** Nicht revisioniert. Das betrifft `catcontext_table`, das `define_cache` auf
  `catcontexts` nutzt, sowie `adaptivequizattempt`. Pools: siehe §5; sie sind unverändert.

**Vertrag (`classes/local/data_revision.php`), Stand 07.12. – ersetzt durch §6.1c:**

- **Token:** Jede der drei Revisionen ist ein zufälliges Token im Cache der Revisionen (`runtimepoolrevision`, ohne
  statische Beschleunigung). Der Eintrag trägt das Token, unter dem er geladen wurde.
- **Leser:** Er nimmt einen Eintrag nur unter dem Token von jetzt. Der Lader liest das Token vor dem Laden und
  vergleicht es danach. Ist es gleich, speichert er den Eintrag. Hat es sich geändert, lädt er erneut, höchstens
  3-mal; danach gibt er die letzte Ladung zurück, aus der Datenbank gelesen und nicht gespeichert. Hält der Store kein
  Token (nicht angenommen, gerade geleert), gibt er die Ladung ungespeichert zurück.
- **Fehlendes Token:** Der Leser legt es ohne Sperre an. Jedes geschriebene Token ist neu, und gespeichert wird nur unter
  einem Token, das vor und nach dem Laden galt. Wer immer schreibt, macht Einträge also höchstens unlesbar, nie einen
  alten wieder lesbar.
- **Writer:** Er setzt nach der Änderung neue Token. In einer Transaktion setzt er sie sofort und noch einmal nach dem
  Commit. Dafür sorgt das Ereignis `data_revisions_committed` mit einem nicht-internen Observer. Moodle stellt es nach
  dem Commit zu und verwirft es beim Rollback. Es wird pro Änderung in einer Transaktion geloggt.
- **Store nimmt das Token nicht:** Die Revision wird von der Aufgabe `pool_revision_rebump` (#180) nachgeschrieben, bis
  sie hält. Gezählt wird das in `data_revision::$stats['deferred']`; es gibt eine Debug-Meldung.
- **Unverändert:** Die Purges bleiben, als Aufräumen; die Wahrheit hängt nicht an ihnen. Keine Sperre, keine Abfrage je
  Item, kein Core-Patch, keine Warnungsunterdrückung, keine TTL.

**Nachweis C179** (Einmalnachweis, Entwicklung; `tests/local/data_revision_test.php`, dauerhaft in der CI):

| Fall | alter Code | neuer Code |
|---|---|---|
| Datei-Store mit `asyncpurge`, Änderung → Lesen → zweite Änderung in derselben Sekunde (beide Purges im selben Verzeichnis, vom Test geprüft); je Definition | 4/4 rot (4.5 PG, 4.5 MariaDB, 5.1 PG) | 4/4 grün |
| Laden vor dem Commit in einem zweiten Prozess (Barrieren) | rot | grün; ohne das Nachschreiben nach dem Commit rot (Zahn) |
| Rollback | grün (kein RED behauptet) | grün |
| Laden über einen Revisionswechsel; nie stabile Ladung; Store nimmt Token nicht; fehlendes Token; Scope; Writer | – | grün |
| Redis-Zelle (Anwendungs-Caches in Redis, echte Prozesse) | – | grün |

Store-Identität und `asyncpurge` prüft der Test am Store der Definition: Klasse `cachestore_file`, `asyncpurge` gesetzt
und das Verzeichnis. Eine ROT-Behauptung über den Kern gibt es nicht. Rot ist das Plugin, das dem Purge vertraute.

**Ohne `asyncpurge`** bleibt das Restrisiko des Kerns: Ein Purge, der Dateien unter einem gleichzeitigen Leser löscht,
kann in `cachestore_file::get()` eine PHP-Warnung auslösen. Falsche Werte entstehen nicht; es ist ein Fehltreffer.
Dieses Risiko wird nicht stillschweigend akzeptiert, es ist hier dokumentiert. Die unterstützte Konfiguration für 4.5
mit Datei-Store ist deshalb **`asyncpurge` mit Option C**: kein Fenster und keine Warnung. Redis bleibt optional.

**Kosten:** je revisioniertem Lesezugriff ein Cache-Get des Tokens. Im Golden-Versuch sind das Median 71 und max 82 je
Request, alle `catquiz_item_params`; die Zahl wächst nicht mit der Länge des Versuchs. Lokal kostet ein Get über MUC
auf dem Datei-Store 3,2 µs, also etwa 0,2–0,3 ms je Request (unter 1 % von 48 ms). Redis-Get roh: 38 µs, also etwa
3 ms je Request (6 %). `get_num_items_for_test()` braucht bei einem Treffer keine Datenbankabfrage mehr. Die
fachliche Gleichheit ist gezeigt: Golden-Versuch, Schätzer-Aufrufe aller Strategien, Auswahl- und Kontext-Tests sind
unverändert grün.

### 6.1c Re-Audit 08.12.2026: C179a–c – die Revision ist committed Datenbankzustand (ersetzt den Vertrag in §6.1b)

**Befund des Re-Audits.** Die Revision aus §6.1b lag im Cache selbst, außerhalb der Transaktion der Änderung. Daraus
ergaben sich drei Wege zu einem alten oder nicht committeten Wert. Alle drei sind auf dem gepushten Stand `3307d4f`
(5.1 PG) als RED ausgeführt:

| Fall | Weg zum falschen Wert auf dem alten Stand |
|---|---|
| C179a | Eine Änderung und der Verlust des Tokens (Purge des Revisions-Caches) während des Ladens: Der Lader gab die Ladung von vor der Änderung zurück. Nach drei instabilen Ladungen gab er die letzte Ladung zurück. |
| C179b | Ein Writer las in seiner Transaktion den eigenen, nicht committeten Stand und legte ihn unter einem Token in den geteilten Cache, das den Rollback überlebte. |
| C179c | Datei-Store mit `asyncpurge`, zweite Änderung in derselben Sekunde, das Token konnte nicht geschrieben werden: Der alte Eintrag blieb bis zur Nachschreib-Aufgabe lesbar. |

**Vertrag ab `2026120802` (1.3) bzw. `2026120801` (1.2)** (`classes/local/data_revision.php`):

- **Wahrheit:** Die Tabelle `local_catquiz_datarevision` hat eine Zeile mit je einem zufälligen Token für `dip`, `dts`
  und `dcc`. Writer schreiben das neue Token **in der Transaktion ihrer Änderung**. Beides wird zusammen committet oder
  zusammen zurückgerollt. Kann das Token nicht geschrieben werden, scheitert die Änderung (`datarevisionnotwritten` bzw.
  die DML-Ausnahme). Kein Token liegt mehr im MUC, es gibt keine Nachschreib-Aufgabe und kein Ereignis nach dem Commit.
- **Writer ohne eigene Transaktion** laufen jetzt in `data_revision::atomic()`. Innerhalb einer Transaktion des
  Aufrufers starten sie keine geschachtelte. Umgestellt sind 17 Funktionen:
  - `model_item_param::save`
  - `model_item_param_list::save_to_db`, `save_or_update_testitem_in_db`
  - `catscale::add_or_update_testitem_to_scale`, `remove_testitem_from_scale`
  - `dataapi::create_catscale`, `update_catscale`, `delete_catscale`
  - `testenvironment::save_or_update`, `catcontext::save_or_update`
  - die Formulare `edit_catcontext` und `item_model_override_selector`, `catcontext_table::action_deleteitem`
  - `observer::question_deleted`
  - die drei Löschfunktionen des Privacy-Providers

  `catquiz::create_items_in_new_context` war schon transaktional. Dort stehen die Revisionen jetzt **vor**
  `allow_commit()`.
- **Gefundene Writer-Lücke:** `item_model_override_selector::update_item_activeparam` wechselte das aktive Modell eines
  Items, ohne irgendetwas zu invalidieren. Jetzt setzt es die Revisionen des Items (`changesintestitems`, Pools des
  Items).
- **Lesegrenze (vertraglich):** Ein Leser nimmt einen Cache-Eintrag nur unter dem Token seiner Lesegrenze. Die
  Lesegrenze ist die committete Zeile. Sie wird einmal je logischem Request gelesen und neu gelesen:
  - bei einem Web-Request,
  - bei jedem Engine-Schritt (`catquiz_handler::fetch_question_id()` → `begin_request()`),
  - in jeder Rechenaufgabe des Plugins,
  - nach einer eigenen Änderung, nach dem Ende einer eigenen Transaktion,
  - in langen Prozessen (Cron, CLI, Lab) spätestens nach `BOUNDARYSECONDS` = 10 s.
- **Lader (C179a):** Er liest die committete Zeile direkt vor und direkt nach dem Laden. Nur bei unverändertem Token
  ist die Ladung nachweislich ein konsistenter Stand dieser Revision. Sie wird darunter gespeichert, und die Lesegrenze
  rückt auf sie vor, nie zurück. Ändert sich das Token, lädt er erneut, höchstens `loadattempts` = 3-mal. Danach
  scheitert der Lesezugriff technisch (`datarevisionunstable`): **keine** Rückgabe einer nicht belegbar konsistenten
  Ladung, keine Speicherung.
- **Eigene Transaktion (C179b):** Der Prozess liest seine eigene, nicht committete Änderung aus der Datenbank. Den
  geteilten Cache lässt er dabei in Ruhe: kein Treffer, kein Eintrag. Nichts Uncommittetes oder Zurückgerolltes
  erreicht einen anderen Leser. Die Transaktion des PHPUnit-Läufers auf PostgreSQL ist keine eigene Transaktion des
  Plugins; sie wird über ihren Aufrufer erkannt (`runBare` in 4.5, `setup_test_environment` in 5.x).
- **Fehlgeschlagenes Token (C179c):** Die Änderung scheitert mit ihm. Kein alter Eintrag bleibt neben einer committeten
  Änderung lesbar, gleich ob der Purge etwas entfernt hat.
- **Writer außerhalb des Plugins** (Fragebank-Ereignisse des Kerns, Import-Ereignis): Das Plugin setzt das Token im
  Observer nach deren Commit. Ab dann lesen alle Leser die Änderung; vorher lesen sie den Stand, den sie vor der
  Änderung hatten.
- **Ohne Zeile** (Site vor dem Upgrade-Schritt): Jeder Lesezugriff lädt aus der Datenbank, nichts wird gespeichert. Die
  nächste Änderung legt die Zeile an.
- **Unverändert:** Die Purges bleiben, als Aufräumen. Keine globale Sperre, keine Abfrage je Item, kein Core-Patch.
  Redis bleibt optional.

**Kosten:** Je logischem Request fällt eine Abfrage der Revisionszeile an (Primärschlüssel, eine Zeile). Je
Fehltreffer kommen zwei weitere hinzu, vor und nach dem Laden. Das Cache-Get des Tokens je Lesezugriff aus §6.1b
entfällt. Writer schreiben die Zeile in ihrer Transaktion; das ist ein `UPDATE` auf einer Zeile, und gleichzeitige
Writer serialisieren sich an ihr bis zum Commit. Für die Writer des Plugins ist das hinnehmbar: Es sind
Verwaltungsvorgänge und Kalibrierungen, kein Pfad eines Versuchs. Die Messwerte stehen in §6.1d.

**Nachweis C179a–c** (Einmalnachweis; die Tests bleiben in der CI; Rohdaten im Nachweis-ZIP `n1208b/c179`):

| Test | `3307d4f` (5.1 PG) | neu: 5.1 PG, 4.5 PG, 4.5 MariaDB, Redis |
|---|---|---|
| `test_c179a_a_change_and_a_lost_revision_during_the_load_return_the_committed_state` | rot | grün |
| `test_c179a_a_load_that_never_settles_is_a_technical_error` | rot | grün |
| `test_c179b_an_uncommitted_read_of_the_writer_never_reaches_another_reader` (zwei Prozesse, Barrieren) | rot | grün |
| `test_c179c_a_revision_that_cannot_be_written_leaves_no_old_entry_readable` (Datei-Store `asyncpurge`, dieselbe Sekunde) | rot | grün |

Die bestehenden Tests sind dem neuen Vertrag angepasst:

- „Store nimmt das Token nicht, die Aufgabe schreibt nach" wird zu `test_a_revision_that_cannot_be_written_fails_the_change`.
- „Fehlendes Token" wird zu `test_without_a_row_of_revisions_nothing_is_cached`.
- Neu sind `test_a_caller_changing_its_list_does_not_change_the_next_read` (P179) und
  `test_the_read_boundary_is_a_request_and_at_most_its_seconds`.

**Zahn** (5.1 PG, `c179-zahn-51pg.log`): Jede Sicherung wird einzeln zurückgenommen, und mindestens ein Test wird rot.

| Zurückgenommen | rot |
|---|---|
| Token-Vergleich nach dem Laden | C179a (beide), Laden über eine Änderung |
| technischer Fehler nach `loadattempts` | C179a nie stabil |
| Umgehung des Caches in eigener Transaktion | C179b |
| `atomic()` (Writer ohne Transaktion) | C179c, Token nicht schreibbar |
| Kopie je Aufrufer (P179) | Aufrufer ändert seine Liste |
| `BOUNDARYSECONDS` | Lesegrenze |

### 6.1d P179 – wiederholte Lesungen der Item-Parameterlisten (#161 AK10, #177 AK13; Einmalnachweis 08.12.2026)

**Befund vorher (R4):** Ein warmer Engine-Request liest dieselben 25 Schlüssel der Item-Parameterlisten 3- bis 5-mal.
Jede Lesung war ein eigenes Cache-Get mit eigener Deserialisierung: Median 71–80 Lesungen und 3,5–3,9 MB je Request.

**Aufrufvertrag** (alle Aufrufer von `model_item_param_list::get()`/`get_by_questionid()` geprüft):

- `check_item_params` liest nur `count()`.
- `get_items_for_scale` filtert über `filter_by_componentids` auf einem Klon.
- `updatepersonability::get_item_param_list` filtert vor Ort (`filter_for_responses` entfernt Einträge aus der Liste).
- `convert_hashes_to_ids` ändert Parameterobjekte, läuft aber nicht auf Listen aus `get()`.

Ein Aufrufer darf seine Liste und deren Parameter also ändern. Eine geteilte Liste würde den nächsten Aufrufer
verfälschen.

**Umsetzung:**

- `data_revision::read(..., $copy)` hält je Revision und Schlüssel eine Basis des Requests, unter dem Token der
  Lesegrenze.
- Jeder Aufrufer bekommt `$copy(Basis)`, also `model_item_param_list::copy()`: eine neue Liste mit geklonten
  Parametern, so wie vorher jede Lesung eine eigene deserialisierte Kopie war. Die Basis selbst wird nie herausgegeben.
- Grenzen der Basen:
  - Sie gelten nur innerhalb der Lesegrenze. Mit `begin_request()`, einer eigenen Änderung, dem Vorrücken der Grenze
    oder nach `BOUNDARYSECONDS` verfallen sie.
  - Es gibt höchstens 64 Basen, älteste zuerst verdrängt. Es gibt keine prozessglobale, unbegrenzte Map.
  - In einer eigenen Transaktion wird keine Basis gebildet.
- Zahn: Ohne die Kopie wird `test_a_caller_changing_its_list_does_not_change_the_next_read` rot.

**A/B auf der Golden-Fixture** (alle 12 Fälle des `attempt_trace_golden_test`, 302 Engine-Requests je Lauf, je 3
Läufe vorher/nachher). Die Sonde lag nur im Spiegel; Rohdaten: Nachweis-ZIP `n1208b/p179/`.

| je warmem Request, Median (Max) | 1.3, 5.1 PG: vorher → nachher | 1.2, 4.5 MariaDB: vorher → nachher |
|---|---|---|
| logische Lesungen der Listen | 80 (100) → 80 (100) | 80 (100) → 80 (100) |
| verschiedene Schlüssel | 25 → 25 | 25 → 25 |
| Cache-Lesungen (Deserialisierungen) | 80 (100) → 25 (25), **−69 %** | 80 (100) → 25 (25), **−69 %** |
| gelesene Bytes (serialisiert) | 3,93 MB (4,99) → 1,52 MB (1,76), **−61 %** | 3,93 MB (4,99) → 1,52 MB (1,76), **−61 %** |
| DB-Abfragen | 33 (59) → 34 (60), +1 (Lesegrenze) | 37 (60) → 38 (61), +1 (Lesegrenze) |
| Wandzeit | 69,8 ms (213) → 60,5 ms (186), **−13 %** | 77,8 ms (477) → 59,4 ms (227), **−24 %** |
| PHP-Peak über dem Stand vor dem Request | 4.225 KB (5.247) → 3.530 KB (7.260), **−16 %**; Max +2,0 MB | 4.224 KB (5.247) → 3.527 KB (7.259), **−17 %**; Max +2,0 MB |
| RSS des Prozesses | 1,395 GB → 1,396 GB | 1,330 GB → 1,331 GB |
| Summe je Lauf: Cache-Bytes / Wandzeit | 1.103 → 447 MB / 24,7 → 21,3 s | 1.103 → 447 MB / 26,5 → 20,7 s |

**Ergebnis:**

- Fachlich gleich: Alle 12 Golden-Fälle sind vorher und nachher grün (111.962 Assertions). Geprüft sind Aufruf-Trace,
  Schätzer-Ein- und -Ausgaben aller Strategien, der polytome Versuch, Auswahl, Pilot und Eviction.
- Der Nutzen ist sicher und belegt. Die Kopie je Aufrufer bleibt, die Deserialisierung je Lesung entfällt.
- Grenzen:
  - Der Max-Peak steigt um etwa 2 MB, weil der Request die 25 Basen hält; der Median sinkt.
  - Die zusätzliche Abfrage der Lesegrenze ist der Preis von C179.
  - Die Wandzeiten wurden auf einem 2-Kern-Container mit Parallellast gemessen; sie sind Orientierung, kein SLO.
  - Der RSS ist der des ganzen PHPUnit-Prozesses und je Request nicht verwertbar.

### 6.2 AK2 von #180 berührt #179: Fehler des Stores beim Schreiben der Revisionen

Seit 03.12. gilt ein Store, der beim Schreiben der Revisions-Token mit einer Ausnahme scheitert, als „nicht genommen“
(`pool_revision::write()`):

- Eine Änderung wird vom Task nachgeschrieben.
- Ein Anlegen baut unter eigenen Token weiter.
- Der Task scheitert und läuft erneut.

Vorher erreichte die Ausnahme den Aufrufer der Datenänderung, und die Änderung wurde nicht nachgeschrieben. Test:
`pool_revision_test::test_a_store_failing_with_an_error_loses_no_change`.

### 6.3 DoD3 – Budget für Abfragen, Cache und Speicher; Kontext- und IRT-Invarianten, vorher/nachher

Zugeordnet aus vorhandenen Messungen, nicht neu erhoben (Nacharbeitsauftrag: Messdaten von #180 und Goldens
wiederverwenden).

| Größe | vorher | nachher | Quelle |
|---|---|---|---|
| Pool-Ladungen je Welle, 30 Prozesse, Pool 2.500 (kalt, TTL 1, TTL 2) | 30 / 30 / 30 | 1 / 1 / 1 | Matrix 6.1 B (MariaDB), PG-Wellen 02.12. |
| Latenz der Welle p50 / p95 ms (kalt) | 1.357 / 1.456 | 361 / 650 | Matrix 6.1 B |
| Abfragen / DML je warmem Schritt (Pool 2.500) | – | 46 / 8, konstant bis 2.500 Antworten | Matrix 6.1 C1 |
| Schritt p50 / p95 ms, 1 Worker warm bzw. 12 Worker (A/B gegen das Tripel vor Single-Flight) | 282–314 / 375–436 bzw. 2.211–2.239 / 3.034–3.221 | 293–300 / 362–387 bzw. 2.153–2.161 / 2.880–3.020 | Matrix 6.1 A/B |
| Pool-SQL, Pool 5.000, mit Historie (136.889 `question_attempts`) | 197–252 ms, 5.000 Zeilen, 4,35 MB | unverändert (SQL nicht geändert) | Matrix 6.1 D |
| Cache-Budget je Scope | unbegrenzt viele ersetzte Pools bis TTL (vor 30.11.) | (1 + 8) × größter Pool + Datensatz; 420 Items ≈ 3,3 MB; Marke statt Pool wenige Byte | §4.2, `test_a_scope_keeps_its_budget_in_bytes` |
| Peak-Speicher je Schritt (1 Worker) | – | 75 MB (25) … 195 MB (2.500 Antworten), wächst mit dem Progress (#177), nicht mit dem Pool | Matrix 6.1 C1 |
| Warm / kalt / Invalidierung | – | Leser gegen Purge und Änderung, 4.5 und 5.1: 0 falsche/leere Pools | §4.4, §5.5 |
| Kontext-Isolation | – | `context_item_pool_test` 20/20, `pool_single_flight_test` (kein Personenbezug im geteilten Pool) | CI beider Linien |
| IRT/Auswahl | – | Auswahl-Goldens 60/60, `population_effect` 14/14, Strategie-Goldens; numerischer Kern unverändert | CI beider Linien |

Produktivdaten wurden nicht verändert: Alle Messungen liefen auf isolierten Sites (`pw45`, Entwicklungssites).

Nicht belegt bleiben:

- getrennte Abfragezahlen „vorher“ je Schritt auf MariaDB, denn A/B misst Zeiten, nicht Abfragen;
- Shared Stores außer Datei und Redis (statisch).
