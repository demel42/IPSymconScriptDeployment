# Versions-Historie

- 1.8.1 @ 07.12.2026 14:46
  - Fix: Quellsystem: „Skript ins Paket aufnehmen“ nur bei markiertem Eintrag und für das markierte Skript (statt Auswahlliste)
  - Änderung: Quellsystem: vorgemerkte Skripte stehen in der Liste der Änderungen (dort „Vormerkung entfernen“); die Listen werden beim Aufklappen des Bereichs ermittelt und wachsen bis 20 Zeilen
  - Fix: Quellsystem: eine direkt im Clone umbenannte Datei wird dem bisher verknüpften Skript zugeordnet; „Ins Repository übernehmen“ stellt die Verknüpfung um
  - Neu: Quellsystem: Eintrag „nicht im Repository“ kann aus der Liste gelöscht werden
  - Änderung: Quellsystem: Vorschlag des Dateinamens behält Groß-/Kleinschreibung bei
  - Änderung: Höhe der Tabelle der ausgeschlossenen Objekte

- 1.8 @ 06.12.2026 17:28
  - Neu: „Änderungen anzeigen“ zeigt bei geänderten bzw. aktualisierbaren Skripten die Unterschiede an
  - Fix: ein im Repository gelöschtes, aber noch installiertes Skript wurde bei jeder Prüfung erneut in die Liste aufgenommen
  - Fix: ausgeschlossene Objekte (Quellsystem) werden als Referenz registriert
  - Neu: Pflege des Repositorys auf dem Quellsystem: Vergleich der Skripte mit einem lokalen Clone, Aufnahme neuer Skripte aus festgelegten Kategorien (mit Vorschlag eines eindeutigen Dateinamens), Übernahme in den Clone inkl. dictionary.json (Version, Zeitpunkt, requires); Commit/Push weiterhin von Hand
  - Fix: Skripte, die neu im Repository und bereits verknüpft sind, verlieren bei der Prüfung nicht mehr die Verknüpfung

- 1.7 @ 06.12.2026 13:02
  - Fix: Abgleich: bei einem Fehler beim Auspacken blieb die Instanz gesperrt; ohne neues Archiv wird das aktuelle nicht mehr durch ein leeres ersetzt
  - Fix: Download mit Timeout; übernommen wird nur ein ZIP-Archiv mit HTTP-Code 200, sonst bleibt das bisherige Archiv erhalten
  - Fix: die zyklische Prüfung wird auch nach einer fehlgeschlagenen Prüfung neu geplant
  - Fix: Timer nach Neustart nur bei aktiver Instanz
  - Fix: fehlende Mapping-Funktion (z. B. ohne __autoload.php) führte zu einem Abbruch; jetzt gelten die geforderten Schlüsselworte als unbekannt
  - Fix: Einträge der dictionary.json werden geprüft (Dateiname ohne Pfad, Pflichtfelder)
  - Fix: Skriptnamen mit Sonderzeichen beim Anlegen/Kennzeichnen
  - Fix: Diff mit Leerzeichen im lokalen Pfad bzw. unter Docker
  - Fix: Skripte ohne Zielort (Wurzel des Objektbaums)
  - Neu: Zugangsdaten in der Download-URL werden im Debug maskiert; Schalter „Geheimnisse im Debug anzeigen“ unter „Information“
  - Dokumentation: README korrigiert (Funktionsreferenz inkl. BuildExport(), Aufbau der dictionary.json), Versions-Historie in CHANGELOG.md
  - interne Änderungen
    - GitHub-Action (Style-Check) entfernt
    - Code-Stil
  - update submodule CommonStubs
    - u. a. MaskSecrets(), GetArrayElem() korrigiert, GetOAuthState()/CheckOAuthState()/ClearOAuthState(), Fix UnregisterHook()

- 1.6 @ 09.05.2026 11:36
  - Fix: Änderung von deprecated php code
  - update submodule CommonStubs

- 1.5 @ 29.03.2026 14:54
  - Fix: Anpassung für IPS 9
  - update submodule CommonStubs

- 1.4 @ 05.08.2024 12:05
  - Verbesserung: weitere Absicherung der ZIP-Operationen
  - update submodule CommonStubs

- 1.3 @ 15.04.2024 11:51
  - Fix: Prüfung von "REQUIRES" wurde unter Umständen nicht korrekt durchgeführt
  - Fix: mögliches Problem bei der initialen Einrichtung behoben
  - Fix: Erkennung von neu im Repository hinzugefügte Dateien korrigiert

- 1.2 @ 21.02.2024 11:12
  - Fix: Absicherung gegen fehlenden Medienobjekte/Medienobjekt-Dateien
  - update submodule CommonStubs

- 1.1 @ 07.02.2024 14:35
  - Fix: Fehler im Info-Fenster des Eintrags

- 1.0 @ 06.02.2024 14:57
  - Initiale Version
