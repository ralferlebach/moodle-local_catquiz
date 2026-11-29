# #179 – Cache-Einträge und gleichzeitige Leser (Stand 28.11.2026)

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
| `catscale::get_testitems()`: Pool der vorigen Revision (#146) | `runtimepool` | behoben: der Pool der Revision davor bleibt; gelöscht wird erst der Pool zwei Revisionen zurück (`catscale::keep_two_revisions()`). Je Pool-Schlüssel höchstens zwei Pools plus TTL 600 s. |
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

Zahntests: je Linie 2 (alte Löschung zurück; Schranke entfernt), alle rot.

**Was die Tests nicht zeigen:**
- zwei echte Prozesse im selben Augenblick. Der Test spielt die beiden Schritte von `get()` mit dem Schreiber
  dazwischen nach, im selben Prozess.
- Ein Leser, der seinen Schlüssel vor **zwei** Änderungen bestimmt hat und erst danach öffnet, trifft weiter auf den
  Fehltreffer (5.x) bzw. die Warnung (4.5). Dafür müsste die Revision zweimal zwischen zwei Systemaufrufen eines
  Requests wechseln.
