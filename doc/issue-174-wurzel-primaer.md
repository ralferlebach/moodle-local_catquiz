# #174 – Wurzel und Primärskala im Ergebnis: Matrix und Quellpfad (Stand 02.12.2026)

Re-Audit 01.12.2026 abends: AK7, DoD1, DoD3, DoD5, DoD6.

## 1. Quellpfad des Ergebnisses

1. Jede Antwort führt `updatepersonability` aus. Die Schätzung jeder Skala mit einer produktiven Antwort, die Wurzel
   eingeschlossen, landet im Fortschritt (`progress`, #177: Kopf und Schritte).
2. Am Ende baut der Feedback-Generator die Projektion (`personabilities_abilities` bzw.
   `customscalefeedback_abilities`): Was wird berichtet, was ist primär, was ist verborgen?
3. `attempt_result_validator::validate()` baut das Ergebnis aus dem **Messzustand**
   (`complete_measurement_state()`): jede geschätzte Skala, mit den Prüfungen der Strategie. Die Projektion fügt nur
   ihre Entscheidungen hinzu (primär, berichtet, verborgen).
   - Bis 2026111706 baute er es aus der Projektion. Die Wurzel fehlte, wenn die Strategie nur eine Teilskala
     berichtete („global_scale_missing“).
   - Bei leerer Projektion gab es gar kein Ergebnis („no_stored_result“).
4. `attempt_finalizer::finalize()` schreibt je Skala eine Zeile in `local_catquiz_personparams` (`isvalid`,
   `isprimary`, `resultsource`) und schließt den CAT-Versuch (`endtime`). Ein zweiter Aufruf ändert nichts.
5. Der Adapter gibt Gültigkeit und Wert an den Host. Der Host schreibt Bewertung und Abschluss.

## 2. Matrix

| Form | Projektion | Wurzel | Primärskala | Test |
|---|---|---|---|---|
| LTI, niedrigste Kompetenz, 13 Fragen | nur die Teilskala 12, primär | eigene Zeile, eigener Wert, N = alle produktiven Antworten | 12 | `global_scale_invariant_test` (synthetisch, Golden); `cat-attempt-path.spec.ts` Länge 13 (Browser); Adapter-Kette LOWESTSUB |
| LTI, relevante Teilskalen, 17 Fragen | Teilskalen 11 (primär) und 13 | dto. | 11 | dto., Länge 17; Adapter-Kette RELSUBS |
| `no_stored_result`, leer | leer | eigene Zeile | keine | Golden „empty projection“ |
| `no_stored_result`, nicht leer | nur verborgene Skalen | eigene Zeile | keine | Golden „only hidden scales shown“ |
| `no_stored_result`, nicht leer | Primärskala ausgeschlossen (SE) | eigene Zeile | 12, ungültig | Golden „primary scale excluded“ |
| Rückfall | `personabilities_abilities` leer, `customscalefeedback_abilities` gefüllt | eigene Zeile | 13 | Golden „custom scale feedback as fallback“ |
| alte JSON-Form | skalare Einträge statt Arrays | eigene Zeile, alle geschätzten Skalen | keine | Golden „legacy scalar entries“ |
| echte Kette, sechs Strategien × zwei Strukturen | aus dem Feedback; Teilskalen berichtet, Wurzel nicht (wie LTI) | gemessen, eigene Zeile, `isprimary` = 0 neben einer Teilskala | von der Strategie; LOWESTSUB/RELSUBS: eine Teilskala | `global_scale_running_estimate_test` (Adapter) |

Golden: `tests/fixtures/root_result_golden.json`, Test
`global_scale_invariant_test::test_the_stored_forms_against_their_golden`. Je Form hält das Golden fest:
- Score, SE, N, gemessen, statistisch gültig, berichtet, primär, gültig und die Gründe jeder Skala;
- die geschriebenen Zeilen.

## 3. Nur lesend (AK7)

- `validate()` schreibt nichts. Der Test zählt die Schreibzugriffe und vergleicht das gespeicherte JSON.
- Die Finalisierung behält jeden gespeicherten Eintrag. Sie ergänzt nur, was ein Ende ergänzt (die Meldung der
  Einschreibung).
- Alte Versuche werden nicht neu bewertet, revalidiert oder repariert.

## 4. Echte Kette (DoD3)

`global_scale_running_estimate_test` (Adapter, beide Linien) spielt über `request_simulator` wie `attempt.php`. Ablauf:
- sechs Strategien auf zwei Skalenstrukturen: Items nur in den Blättern, oder gemischt auf zwei Ebenen;
- die Teilskalen berichtet, die Wurzel nicht, wie auf der LTI-Site. Die Wurzel steht damit nicht in der Projektion.

Nach jeder Antwort:
- Die Wurzel hat eine endliche Schätzung, die sich bewegt.
- N der Wurzel ist die Zahl der Antworten.
- Der Snapshot hat einen positiven SE.

Am Ende:
- Wurzel und Primärskala sind getrennt:
  - die Wurzel ist gemessen und hat eine eigene Zeile (`current`);
  - sie ist nur primär, wenn die Strategie sie nennt;
  - bei LOWESTSUB und RELSUBS ist eine Teilskala primär;
  - `isvalid` und `isprimary` der Zeilen entsprechen dem Ergebnis.
- Der CAT-Versuch ist geschlossen, der Host-Versuch `complete`.
- Bewertung und Abschluss folgen dem Ergebnis.
- **Idempotenz:** Eine zweite Finalisierung gibt `false` zurück. CAT-Versuch, Zeilen, Host-Versuch, Schritte der
  Fragennutzung, Bewertung und Abschluss bleiben unverändert.

**Befund beim Bau (Fixture, kein Produktfehler):** Ohne gesetzte Berichts-Checkboxen
(`catquiz_scalereportcheckbox_<id>`) bekommt jede Skala `reporting_disabled`. Dann gibt es keine Primärskala; bei
LOWESTSUB und HIGHESTSUB im Szenario ohne Einstellungen war das so. Das Messergebnis der Wurzel bleibt gültig
(Anzeigegründe), der Host meldet `resultvalid = 1`. Sind alle Skalen berichtet, wählt RELSUBS die Wurzel als primär.
Der Test setzt die Checkboxen deshalb wie die LTI-Site: Teilskalen ja, Wurzel nein.

## 5. Offen beim Betreiber

- **DoD5:** Der Staging-Fix kommt erst nach ausdrücklicher Freigabe des Deployments. Altversuche bleiben unverändert.
- Die alte Lab-Bereinigung wird nicht als Ursache behauptet. Belegt ist nur der Quellpfad oben: Ergebnis aus der
  Projektion statt aus dem Messzustand, behoben am 18.11.2026 (`f18cc79`).
