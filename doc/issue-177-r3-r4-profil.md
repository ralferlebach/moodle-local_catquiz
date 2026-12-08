# R3 und R4 – Leser einer langen Historie, gemeinsames Profil (Nacharbeitsauftrag 07.12.2026)

Bezug:

- R3: #168 DoD6; #177 DoD3, DoD10.
- R4: #161 AK10, DoD6; #177 AK9, AK13, DoD6; mod_adaptivequiz #29 AK01, DoD01, DoD03.
- Zuordnung der Phasen (AK09): `doc/issue-161-abschluss.md` §7.

Werkzeug: `tests/local/attempt/long_history_reader_test.php`. In der regulären CI läuft er mit 250 Antworten. Einmalig
lokal lief er mit 25, 100, 625, 2.500 und 10.000 Antworten:

| Zelle | Moodle | Datenbank | PHP | Engine |
|---|---|---|---|---|
| repräsentativ 5.x | 5.1.9 | PostgreSQL 16.15 | 8.3.6 | Linie 1.3 (2026120701 + diese Lieferung) |
| repräsentativ 4.5 | 4.5.16 | MariaDB 10.11.14 | 8.3.6 | Linie 1.2 (2026120700 + diese Lieferung) |

Rohdaten: Nachweis-ZIP `r3r4/profil-13-51pg.json`, `r3r4/profil-12-45mariadb.json`.

## Methode

Ein Versuch mit N Antworten wird so geschrieben wie in `cli/simulate_progress_writes.php`, mit den Methoden, die die
Strategie ruft:

- Frage ausgeben;
- Antwort aufnehmen;
- Fähigkeiten und Standardfehler setzen;
- Zustand nach der Antwort festhalten;
- nach jeder Antwort speichern.

Gespielt wird keine Frage. Die Historie ist synthetisch, wie R3 es verlangt; es gibt keinen echten Versuch mit 10.000
Fragen. Die Schreibmessung (WAL/Redo, logische Bytes) wird **nicht** wiederholt, sie ist abgenommen (#177 AK2) und
abbestellt. Gemessen werden die **Leser**:

1. Progress kalt laden (`progress::load`, alle Caches geleert), dann warm (Sitzungs-Cache).
2. Export der Person (Privacy-Provider): Arbeitsstand mit allen Antworten, dazu das Ergebnis.
3. Retention-Task im datensparsamen Modus. Er hält die Historie in den gespeicherten Daten fest
   (`progress_retention::preserve_for_display`) und entfernt Kopf und Schritte.
4. Historischer Progress nach der Bereinigung (`progress::load_historical`). Ihn liest die Ergebnisseite danach.
5. Export nach der Bereinigung.

**Je Leser gemessen:**

- Zeit und Abfragen samt ihrer Zeit;
- PHP-Speicher used, allocated und peak, jeweils als Zuwachs während des Lesers;
- RSS des Prozesses als Zuwachs;
- die Objekte des Zustands nach Klasse und die mehrfach erreichten Objekte;
- die Bytes von Sitzungs-Cache-Eintrag, gespeicherten Schritten, Export und gespeichertem Ergebnis.

## R3 – Leser gegen die erwarteten Daten (Korrektheit)

In jeder Länge und in beiden Zellen gilt: **alle Assertions grün**, 92.870 je Zelle.

- Kalt und warm geladen sind Antworten, Reihenfolge, Fraktionen, gespielte Fragen, Fähigkeiten und der Zustand nach
  jeder Antwort (Historie der Ergebnisseite, #168) gleich dem Geschriebenen.
- Der Export enthält jede Antwort in Reihenfolge.
- Nach der Bereinigung sind Kopf und Schritte entfernt (0 Zeilen). Die gespeicherten Daten tragen eine Zeile je Antwort,
  in Reihenfolge, mit Frage, Fraktion, Skala, Pilot und Slot.
- Der historische Progress ist schreibgeschützt. Er hat N gespielte Fragen in Reihenfolge, dieselben Fraktionen und die
  Fähigkeiten des Ergebnisses.
- Der Export nach der Bereinigung hat keinen Arbeitsstand mehr, die Historie liegt im Ergebnis.

**Zuordnung statt Neuerhebung:**

- Die gerenderte Ergebnisseite vor und nach der Bereinigung ist gleich, einschließlich EN/DE, Rechte und umbenannter
  Skala (`historical_feedback_cleanup_test`, #177 DoD4, abgenommen). Diese Seite braucht echte Fragen; sie ist bei
  15/50 Antworten belegt, nicht bei 10.000.
- Bei 10.000 sind die Daten belegt, aus denen sie rendert: historischer Progress und Verlaufszeilen.
- Retention und Privacy sind nicht neu erhoben (abbestellt).

## R4 – Profil der fehlenden Dimensionen

**Abfragen konstant, unabhängig von N** (beide Zellen):

| Leser | Abfragen | DB-Zeit bei 25 / 10.000 (PG) | DB-Zeit bei 25 / 10.000 (MariaDB) |
|---|---|---|---|
| Progress kalt | 10 | 3,5 / 60,1 ms | 2,1 / 36,2 ms |
| Progress warm (Sitzungs-Cache) | 5 | – | – |
| historischer Progress | 7 | 1,5 / 10,5 ms | 0,7 / 6,4 ms |

Es gibt kein N+1. Die DB-Zeit wächst mit den gelesenen Zeilen: zwei Ereignisse je Antwort, also 20.000 Zeilen bei
10.000.

**Je Antwort, lineare Anpassung über 25…10.000** (R² ≥ 0,999 in beiden Zellen, Werte gleich in beiden):

| Größe | je Antwort | bei 625 | bei 2.500 | bei 10.000 |
|---|---|---|---|---|
| gespeicherte Schritte (Bytes aller Spalten) | 588 B | 353 KB | 1.425 KB | 5.737 KB |
| Kopf | konstant ≈ 1,2 KB | | | |
| Sitzungs-Cache-Eintrag (serialisierter Progress) | 698 B | 426 KB | 1.703 KB | 6.822 KB |
| PHP peak beim kalten Laden | 7,9 KB | 4,9 MB | 19,3 MB | 76,8 MB |
| PHP used nach dem kalten Laden | 6,3 KB | 3,9 MB | 15,4 MB | 61,5 MB |
| Export (JSON) | 497 B | 303 KB | 1.213 KB | 4.852 KB |
| gespeichertes Ergebnis mit Verlaufszeilen nach der Bereinigung | 129 B | 78 KB | 314 KB | 1.260 KB |
| PHP peak, historischer Progress | 6,2 KB | 3,8 MB | 15,1 MB | 60,3 MB |

**Zeit** (PG / MariaDB):

- kalt laden: 11 / 15 ms bei 625; 550 / 348 ms bei 10.000;
- warm: 3 / 4 ms bei 625; 138 / 101 ms bei 10.000;
- historisch: 7 / 8 ms bei 625; 159 / 156 ms bei 10.000.

**RSS:** Der Zuwachs beim kalten Laden mit 10.000 Antworten beträgt 6,2 MB (PG) bzw. 5,1 MB (MariaDB). PHP hält
Speicher auch nach seiner Freigabe, daher ist der RSS-Zuwachs kleiner als der Peak. Den Spitzenwert (`VmHWM`) kann der
Container nicht zurücksetzen (`clear_refs` nicht erlaubt). Er ist nur als absoluter Wert des Testprozesses in den
Rohdaten und **nicht verwertbar** je Leser.

**DB-Peak:** nicht verfügbar (B3).

**Objekte des Zustands bei 10.000** (kalt):

- 1 Progress, 10.001 `stdClass` (eine je gespielter Frage, dazu eine), 40.027 Arrays;
- 20.001 Mehrfach-Erreichungen: Jede Frage ist aus dem Index nach Skala und der letzten Frage **referenziert**, nicht
  kopiert.

Der historische Progress hat dieselben Objekte, aber 20.024 Arrays. **Lebensdauer:** Das Objektgerüst lebt einen
Request. Über den Request hinaus bleibt es als serialisierte Kopie im Sitzungs-Cache; autoritativ sind Kopf und
Schritte.

**Erforderlich gegen redundant:**

- **History, Responses:** Je Antwort hält der Zustand einen Response-Eintrag, eine gespielte Frage und einen
  Historieneintrag. Alle drei liest die Schätzung bzw. die Ergebnisseite. Der Sitzungs-Cache ist eine Kopie zur
  Beschleunigung: Warm ist bei 10.000 etwa 4-mal schneller als kalt. Seit #168 trägt er keine zweite Kopie im
  Feedback-Eintrag mehr (2026120500). **Keine redundante Kopie belegt.**
- **Parameter** (gemessen im Golden-Versuch, 5.1 PG, warme Requests):
  - Je Request liest die Engine im Median 71 Item-Parameterlisten aus dem Cache (max 82). Verschieden sind davon 25
    Schlüssel; jeder wird höchstens 3–5-mal gelesen.
  - Das sind im Median 3,5 MB unserialisierte Listen je Request; der PHP-Peak des Requests liegt bei 4,1 MB.
  - Jede Lesung ist absichtlich eine eigene Kopie, weil Aufrufer die Liste vor Ort filtern (`item_param_cache_test`).
  - Belegt ist damit wiederholte Arbeit, etwa 46 Lesungen je Request. Ob sie entbehrlich ist, entscheidet das
    Filtervertragsmodell der Aufrufer. Eine Vermeidung bräuchte einen Request-Speicher mit tiefer Kopie je Aufrufer.
  - Das ist ein Umbau im Cache- und Parameterpfad. Er ist nicht ohne Auftrag vorgenommen; der Kandidat ist benannt.
  - **Nachtrag 08.12.2026 (P179, Abschlussauftrag):** Der Umbau ist beauftragt und umgesetzt. Je Request und
    Schlüssel gibt es eine Basis mit tiefer Kopie je Aufrufer. A/B auf der Golden-Fixture: Cache-Lesungen 80 → 25 je
    Request, Bytes 3,9 → 1,5 MB, Goldens unverändert. Details: `doc/issue-179-cache-wettlauf.md` §6.1d.
- **Finaler numerischer Snapshot** (vergleichbare Definition, `local_catquiz_attempts.json` nach dem Abschluss):
  - Echte Läufe: 625 Antworten → 188–211 KB (abgenommen, #177 §2). Gegen die Baseline von 311 KB aus dem Issue sind
    das −35 %.
  - Synthetisch nach der Bereinigung (nur Ergebnis und Verlaufszeilen): 129 B je Antwort, also 78 KB bei 625, 314 KB
    bei 2.500 und 1.260 KB bei 10.000.
  - Die Zahl ist nicht gleich definiert wie die echte: Der echte Snapshot trägt dazu Feedbackdaten. Eine Zusage von
    60 B je Antwort gibt es nicht; gemessen sind 129 B je Verlaufszeile.

**Schreiben:**

- Nicht neu gemessen; die Zeiten des Aufbaus stehen nur zur Orientierung in den Rohdaten.
- Jedes Speichern schreibt den Sitzungs-Cache-Eintrag ganz: 698 B je bisheriger Antwort, also 6,8 MB beim 10.000.
  Speichern. Die Cache-Schreibmenge je Speichern wächst damit linear in N.
- Bei realen Längen bis 150 Fragen sind das ≤ 105 KB je Speichern. Das ist die bekannte Größe „Sitzung bei N“ aus #177
  §3; kein neuer Befund.

## Grenzen

- Synthetische Fragen: Die Leser der Fragetexte (Usage, Fragebank) sind nicht bei 10.000 gemessen. Dafür gilt das
  Slot-Profil des Hosts bis 10.000 Slots (#29, 04.12.).
- RSS-Spitzenwert und DB-Peak sind nicht verfügbar.
- Eine HTTP-Messung gibt es nicht; gemessen ist PHP-seitig in einem Prozess.
- Der Einmalnachweis ist nach Abnahme abzubestellen. Die Regression mit 250 Antworten bleibt in der CI beider Linien.
