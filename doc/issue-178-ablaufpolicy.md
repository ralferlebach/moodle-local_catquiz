# #178 – Effektive Ablaufpolicy offener Versuche (Stand 28.11.2026)

Gilt für beide Linien. Code:
- `classes/local/attempt/expiry_policy.php`;
- `classes/task/cancel_expired_attempts.php` (alle 5 Minuten, `db/tasks.php`);
- `catquiz_handler::time_limits()`.

## 1. Welche Grenze gilt

Die erste zutreffende Regel gilt:

| # | Einstellung | Grenze ab Versuchsstart | Quelle im Log |
|---|---|---|---|
| 1 | Policy des Tests `catquiz_expirypolicy` = `"none"` (vom Lab gesetzt, kein Formularfeld) | keine; der Task schließt nie | `test-policy-none` |
| 1 | Policy des Tests = Sekunden > 0 | genau diese Sekunden, ohne Puffer | `test-policy-seconds` |
| 2 | Zeitlimit des Tests: „Zeitlimit“ an, Wert > 0, Einheit `h`, `min` oder `sec` | Limit × 1,5 (Puffer für die letzte Antwort) | `test-timelimit` |
| 3 | sonst: keine Einstellungen, Zeitlimit aus, Wert leer oder 0, unbekannte Einheit | Standard der Site `maximum_attempt_duration_hours` in Stunden | `site-default` |
| 3 | Standard der Site = 0 (oder negativ) | keine | `site-default-none` |

**Eindeutigkeit (AK01):**
- **Explizites 0 im Formular** ist „kein eigenes Limit“ → Standard der Site, wie bisher. „Nie schließen“ ist nur die
  Policy `none`.
- **Fehlender Wert, leerer Wert, Zeitlimit aus:** Standard der Site.
- **Standard der Site nicht gesetzt** (`false`, leer): 24 Stunden. Vorher wurde daraus 0, also gar keine Grenze
  (`intval(false)`).
- **Unbekannte Einheit:** kein eigenes Limit. Vorher wurde der Wert als Sekunden gelesen.
- **Policy-Wert, der weder `none` noch eine ganze Zahl > 0 ist:** wird ignoriert und nicht umgedeutet. Das Log nennt
  es („invalid catquiz_expirypolicy ignored“).
- **Komponente:** Gelesen werden die Einstellungen aus `local_catquiz_tests` der Aktivität, in beiden Schreibweisen
  (`mod_adaptivequiz`, `adaptivequiz`). Die neueste Zeile gilt.

**Zeitbasis:**
- Gezählt wird ab `timecreated` des Versuchs (absolute Laufzeit).
- Eine Pause zählt mit; eine Antwort verlängert nichts.
- Das Log nennt zusätzlich die Zeit seit der letzten Änderung (`timemodified`).

## 2. Für das Lab (AK02)

```php
use local_catquiz\local\attempt\expiry_policy;
expiry_policy::set_for_activity($adaptivequizid, expiry_policy::NONE); // Langlauf: nie durch den Task schließen
expiry_policy::set_for_activity($adaptivequizid, 172800);              // genau 48 h
expiry_policy::set_for_activity($adaptivequizid, null);                // wieder die Regeln 2 und 3
expiry_policy::for_activity($adaptivequizid)->describe();              // ['seconds' => ?int, 'source' => …, 'note' => …]
```

**Schreiben der Policy (AK02, seit 28.11.2026):**
- `set_for_activity()` schreibt alle Einstellungszeilen der Aktivität oder keine (eine Transaktion).
- Einstellungen, die kein JSON-Objekt sind, werden nicht durch ein leeres Objekt ersetzt: Die Methode wirft
  `coding_exception` und schreibt nichts. Vorher gingen dabei alle übrigen Einstellungen des Tests verloren.
- Eine Aktivität ohne Einstellungszeile: Setzen wirft `coding_exception` („has no settings of a test“); Entfernen gibt 0
  zurück. Vorher gab beides 0 zurück.
- Das Lab und das Speichern der Aktivität schreiben unter einer Sperre (`expiry_policy::lock_settings()`, Ressource
  `testsettings_<Aktivität>`, Wartezeit `expiry_policy::$locktimeout` = 10 s; sonst `moodle_exception locktimeout`).
- Die Policy ist kein Formularfeld. Speichern der Aktivität übernimmt sie aus den gespeicherten Einstellungen
  (`carry_over()`). Vorher löschte jedes Speichern im Formular die Policy des Labs, und der Langlauf fiel auf den
  Standard der Site zurück.

- Reguläre Tests ändern sich nicht. Ohne gesetzte Policy gelten die Regeln 2 und 3 wie bisher, bis auf die beiden
  Korrekturen oben (Standard nicht gesetzt, unbekannte Einheit).
- Run 103 (CLARA, 16./17.11.2026): Das Lab schaltete das Zeitlimit aus (`test_provisioner.php`). Damit galt der
  Standard der Site, 24 h. Nach etwa 24 h wurden 50 Langläufe mit 1.362 bis 2.459 Antworten geschlossen.
- Mit der Policy `none` bleiben sie offen (Test `test_the_policy_of_the_lab_keeps_a_long_run_open`). Das Lab muss
  dafür die Policy setzen; das liegt beim Lab (#178 der catquizlab).

## 3. Abschluss durch den Task (AK03, AK04, AK05)

**Ablauf je offenem Versuch:**
- Policy bestimmen; nicht abgelaufen → bleibt.
- Abgelaufen → Sperre der Itemadministration des Hosts nehmen, ohne Warten:
  - Ressource `adaptivequiz_itemadministration_<Aktivität>_<Nutzer>`;
  - dieselbe Sperre, die die Frage-Requests und `cat_session::complete_attempt()` halten.
- Hält ein Request sie (letzte Antwort, Resume), bleibt der Versuch für den nächsten Lauf (`locked`).
- Unter der Sperre werden der Versuch und seine Policy neu gelesen (AK03, seit 28.11.2026):
  - Ist er inzwischen abgeschlossen oder gelöscht (Reset, Löschung), wird nichts geschrieben (`ended`).
  - Hat das Lab inzwischen `none` oder eine längere Grenze gesetzt, bleibt er offen (`unlimited` bzw. `kept`, mit
    „the policy/limit changed meanwhile“ im Log). Vorher galt die Policy vom Beginn des Laufs.
  - Sonst schließt ihn `adaptivequiz_complete_attempt_by_id()` mit Stoppcode `timelimit`, über denselben Abschluss wie
    jedes andere Ende: Finalisierung, Note, Abschluss, Ereignis.
- Abschluss und Engine-Status laufen in einer Transaktion (AK04, seit 28.11.2026). Ein Fehler darin lässt den Versuch
  offen und unverändert; der nächste Lauf schließt ihn. Die Caches werden erst nach dem Commit geleert.
- Seit 30.11.2026 (AK04): Das Neulesen der Policy und der Abschluss bis zum Commit laufen auch unter der Sperre der
  Einstellungen des Tests (`testsettings_<Aktivität>`, `expiry_policy::lock_settings()`). Dieselbe Sperre halten die
  Schreiber: das Lab mit `set_for_activity()` und das Speichern der Aktivität.
  - Ein Schreiber kommt damit entweder vor dem Lesen (der Versuch wird nach seiner Policy entschieden) oder nach dem
    Commit (der Versuch ist nach der Policy davor geschlossen), nie dazwischen.
  - Hält ein Schreiber die Sperre, bleibt der Versuch für den nächsten Lauf (`locked`, „the settings of the test are
    being written“).
  - `set_for_activity()` leert den Cache der Testumgebungen vor der Freigabe der Sperre, nicht danach.
  - **Sperr-Reihenfolge:** Itemadministration, dann Einstellungen, dann Pool (#180). Kein Schreiber der Einstellungen
    nimmt eine Sperre der Itemadministration, daher kein Deadlock.
  - Linearisierbar heißt hier: Für jeden Versuch gilt genau eine Policy, die zum Zeitpunkt des Commits gültige.

**Status und Gültigkeit:**
- Den Engine-Status „durch Zeitlimit geschlossen“ bekommt nur ein Versuch, den dieser Lauf geschlossen hat.
- Ein Versuch, den sein eigener Request beendet hat, behält sein Ende. Vorher wurde sein Status überschrieben.
- Technischer Zustand und fachliche Gültigkeit bleiben getrennt:
  - technisch: Stoppcode `timelimit`, Status `attemptclosedbytimelimit`;
  - fachlich: `resultvalid`, `resultstatus` aus dem Validator.
- Ob ein CLASSIC-Lauf mit Zeitablauf als „erfolgreich“ zählt, entscheidet der Leser aus Stoppcode und Status, nicht
  aus `attemptstate = complete` (Lab #179).

**Log** (AK05, ohne Nutzer und Antworten):
- je Versuch für `closed`, `locked`, `ended`, `error` und für eine unter der Sperre geänderte Policy;
- `kept` und `unlimited` je Aktivität in einer Zeile mit Grenze und Quelle, höchstens 50 Aktivitäten, der Rest als
  Summe. Seit 30.11.2026 mit den IDs der Versuche (`adaptivequiz_attempt.id`, höchstens 20 je Entscheidung, der Rest
  als Zahl). In der Zeile stehen nur die Versuche, die die Policy vom Beginn des Laufs entschieden hat. Ein Versuch,
  den unter der Sperre eine inzwischen geänderte Policy offen hält, steht in einer eigenen Zeile mit dieser Policy.
  Vorher wurde er in der Zeile der Aktivität unter der alten Policy mitgezählt, und das Log widersprach sich;
- bei `error` Klasse und Code des Fehlers, nicht seine Meldung (sie kann SQL oder Daten einer Person enthalten).

```
  attempt 123 (activity 45): closed - time over; limit 86400 s (site-default, no time limit of the test), run time 90012 s, last change 33 s ago
  attempt 124 (activity 46): error - dml_write_exception dmlwriteexception; the next run tries again; limit 3600 s (test-policy-seconds), run time 7300 s, last change 12 s ago
  attempt 125 (activity 48): unlimited - the policy changed meanwhile; limit none s (test-policy-none), run time 7300 s, last change 40 s ago
  activity 45: kept 1 [130]; limit 86400 s (site-default, no time limit of the test)
  activity 47: unlimited 50 [201 202 203 204 205 206 207 208 209 210 211 212 213 214 215 216 217 218 219 220 +30]; limit none s (test-policy-none)
Processed 53 open attempts in 1 seconds and marked 1 as completed (closed 1, error 1, kept 1, unlimited 50)
```

## 4. Tests (Pflichtliste der CI) und was offen ist

| Test | prüft |
|---|---|
| `cancel_expired_attempts_test::test_the_effective_expiry_policy` (20 Fälle) | 0, leer, aus, `none`, Sekunden, ungültig, Einheiten, 24-h-Grenze, Puffer, Langlauf, Standard gesetzt/0/nicht gesetzt |
| `…::test_the_run_time_counts_from_the_start` | Pause zählt, Antwort verlängert nicht |
| `cancel_expired_attempts_policy_test` | Policy des Labs (Run-103-Fall); beide Schreibweisen; Standard nicht gesetzt; Sperre eines Requests; inzwischen abgeschlossen; inzwischen gelöscht; Log ohne Nutzer. Seit 28.11.: Policy unter der Sperre neu gelesen (`none`, längere Grenze); Fehler im Abschluss lässt den Versuch offen, Log ohne Meldung; kaputte Einstellungen nicht überschrieben; Aktivität ohne Einstellungen gemeldet; Speichern der Aktivität behält die Policy; Sperre der Einstellungen; Log je Aktivität |
| `cancel_expired_attempts_run_test`, `…_path_test` | Abschluss über die Aktivität, Stoppcode, Finalisierung |

| `cancel_expired_attempts_policy_test::test_a_writer_cannot_change_the_policy_between_the_read_and_the_commit` (30.11.) | zwei echte Prozesse, Reihenfolge durch Barrieren: Der Task steht vor dem Commit, der Schreiber versucht die Sperre der Einstellungen – `locktimeout` –, schreibt dann nach dem Commit. Versuch geschlossen nach der alten Grenze, Policy danach `none`. |
| `…::test_the_task_leaves_an_attempt_whose_policy_is_being_written` (30.11.) | zwei Prozesse: Ein Schreiber hält die Sperre, der Task lässt den Versuch offen (`locked`). Der nächste Lauf liest die neue Policy. |
| `…::test_the_lines_of_the_kept_attempts_name_them_and_the_policy_that_decided` (30.11.) | 23 Versuche ohne Grenze: 20 IDs und „+3“; ein unter der Sperre wegen geänderter Policy offen gelassener Versuch steht nicht in der Zeile der Aktivität |

Zahntests: 7 Schranken (27.11.), 8 weitere (28.11.) und 3 am 30.11.: Task ohne Sperre der Einstellungen,
Zählung unter der alten Policy, Zeile ohne IDs. Jeder wurde einzeln zurückgenommen; alle rot, beide Linien.

**Offen (DoD02, AK04 teilweise):**
- Integration mit echter Engine-Antwort im selben Augenblick. Der Wettlauf Schreiber gegen Task läuft seit 30.11. mit
  zwei echten Prozessen. Letzte Antwort, Resume und Cleanup gegen den Task laufen weiter über die gehaltene Sperre der
  Itemadministration, nicht über einen echten Frage-Request des Hosts.
- Der Fehler im Abschluss ist über einen Haken vor dem Commit eingespeist (`cancel_expired_attempts::$beforecommit`),
  nicht in Host, Finalisierung oder Notenbuch selbst.
- Ein Lab-E2E im Stil von Run 103 (liegt beim Lab).
- CLASSIC ohne vollständigen Lauf als „nicht regulär erfolgreich“: ist Sache des Lesers (Lab #179), siehe oben.
- Der Ergebnis- und Stoppvertrag mit Adapter, Host und Lab (Adapter #13, Host #27, Lab #179).

---

## English summary

The cleanup task closes an open CAT attempt when its effective expiry policy says so.

**Order of the rules:**
1. Test policy `catquiz_expirypolicy`:
   - `"none"`: never closed;
   - seconds > 0: exactly that limit, no buffer.

   The lab sets it with `expiry_policy::set_for_activity()`; there is no form field.
2. The test's time limit (h/min/sec) × 1.5.
3. The site default `maximum_attempt_duration_hours`: 0 = none, not set = 24.

**Further rules:**
- Time counts from the start of the attempt.
- An expired attempt is closed under the item administration lock of mod_adaptivequiz. If a request holds the lock,
  the attempt waits for the next run.
- The attempt is re-read under the lock. Only an attempt this run closed gets the time-limit status.
- The policy is read again under the lock; a policy changed meanwhile ("none", a longer limit) keeps the attempt open.
- Completion and engine status run in one transaction; a failure leaves the attempt open for the next run.
- The lab writes the policy under a lock, all rows or none; broken settings are not overwritten; an activity without
  settings is reported. Saving the activity form keeps the policy of the lab.
- Closed, locked, ended and error decisions are logged per attempt; kept and unlimited per activity (at most 50
  lines). Errors are logged by class and code, not by message. Users and answers are never logged.
