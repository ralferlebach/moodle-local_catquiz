# #179 – Cache-Einträge und gleichzeitige Leser (Stand 30.11.2026 abends)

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
