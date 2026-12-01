# #181 und #182 – Mindestpopulation und Zeitpönale als Einstellungen (Stand 30.11.2026 abends)

Gilt für beide Linien ab 2026120101 (1.3.2) bzw. 2026120100 (1.2.2). Die Einstellungen stehen unter
Website-Administration > Plugins > Lokale Plugins > CAT Quiz.

## #181 – `local_catquiz/population_minimum`

| Wert | Wirkung |
|---|---|
| nicht gesetzt (Upgrade) | 50, wie bisher im Code (`population_policy::DEFAULT_MINIMUM`) |
| 0 | aus: Startwert und Prior kommen nie aus der Population (Startwert 0, Streuung 1); die Population wird nicht gelesen. Es heißt nicht „ab null Personen“. |
| positive ganze Zahl n | Ab n Personen mit endlicher Fähigkeit im Test und in der Skala: deren Mittelwert ist der Startwert, deren Streuung der Prior. Sonst 0 und 1. |
| alles andere | 50; `effective()` meldet `default-invalid`; das Formular nimmt es nicht an |

Unverändert:
- eigene frühere Werte, Fortsetzen und Übernahme (`firstquestion_use_existing_data`, `ability_was_calculated`);
- die reguläre Neuschätzung;
- der Schutz vor nicht endlichen Werten (#116) und das Anheben einer zu kleinen Streuung (`sanitize_trusted_region_sd`);
- alle übrigen Statistiken.

**API:**
- `\local_catquiz\local\population_policy::effective()` liefert `['enabled' => bool, 'threshold' => int,
  'source' => config|default|default-invalid]`.
- Ein Lauf liest die Policy einmal in seinen Kontext (`population_policy`, `catquiz_handler`). Der Lauf entscheidet
  danach, auch wenn die Einstellung währenddessen geändert wird.
- Für das Lab: Fehlt die Klasse, ist die Engine älter. Dann gilt 50; „unbekannt“ bedeutet nicht „aus“.

**Nicht umgesetzt:**
- Die Policy steht nicht dauerhaft am Versuch; die Provenienz je Versuch ist offen.
- Der Guard des Labs (eigenes Repo).
- E2E CLASSIC/adaptiv.
- Kein Versprechen zur Kapazität.

**Tests:** `tests/local/population_policy_test.php`:
- gespeicherte Werte: unset, leer, 0, 1, 25, 50, 400, Leerzeichen, -1, abc, 1.5;
- n-1/n/n+1 je Mindestgröße (1, 25, 49, 50, 51, 400);
- Startwert nach Policy: Standard 49/50/51, 25, 1, 400, aus, ungültig;
- „aus“ liest die Population nicht (Zähler und DB-Lesezugriffe 0), Streuung 1;
- Streuung bei 25 aus 25;
- NaN/INF zählen nicht;
- Speichern und Neuladen der Einstellung über `admin_write_settings`.

## #182 – `local_catquiz/time_penalty_threshold` (Tage)

| Wert | Wirkung |
|---|---|
| nicht gesetzt | 10 Tage, der Standard der Einstellung. Vorher gab `intval(false)` 0 Sekunden und damit eine Division durch null. |
| 0 | aus: Der Faktor ist genau 1,0 für jede Frage; die Historie der Person wird dafür nicht gelesen. Vorher lehnte das Formular 0 ab. |
| positive ganze Zahl | wie bisher |
| alles andere | 10; `effective()` meldet `default-invalid`. Eine 0 wird nie zum Standard. |

Andere Pönalen, Exposure, Pilot, „schon gespielt“, Timeout und IRT bleiben unberührt.
- API: `\local_catquiz\local\time_penalty_policy::effective()`.
- Tests in `tests/local/time_penalty_policy_test.php`: gespeicherte Werte; „aus“ ergibt genau 1,0 auch ohne
  `userlastattempttime`; positiv wie bisher (0,5 nach genau einer Spanne); Speichern und Neuladen von 0, 1 und 10,
  Ablehnen von -1.

**Nicht umgesetzt:** Goldens aller sechs Strategien mit neutralem Faktor; die Prüfung, dass die vier gewichteten
Strategien den Faktor genau einmal anwenden.

## English summary

- Two settings with an effective policy each, `population_policy::effective()` and `time_penalty_policy::effective()`.
- Minimum population: unset is 50; 0 switches off start values and priors from the population (mean 0, SD 1) and
  reads no population.
- Time penalty: unset is 10 days; 0 switches the penalty off with a factor of exactly 1.0 and no read of the history.
- Invalid values fall back to the default and say so.
