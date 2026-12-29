# maidemde/typovigil-agent

Kleine TYPO3-Extension für jede Website, die von Vigil (TypoVigil) überwacht wird. Sie meldet Core-Version und installierte Extensions an die Zentrale, den TypoVigil-Hub. Der Hub gleicht sie dort gegen die offiziellen TYPO3-Sicherheitsmeldungen und Packagist ab, sodass sich der Update- und Sicherheitsstand mehrerer Installationen zentral verfolgen lässt.

## Überblick

Die Extension meldet ausschließlich nach außen. Sie öffnet keinen eigenen Endpunkt, die überwachte Installation muss also von außen nicht erreichbar sein — der Agent funktioniert hinter einer Firewall oder im internen Netz.

Gemeldet werden:

- die TYPO3-Core-Version
- jede aktive Extension mit Composer-Namen und installierter Version

Keine Inhalte, keine Nutzerdaten, keine Zugangsdaten.

Die Versionsnummern stammen aus `Composer\InstalledVersions`, sofern verfügbar, da `ext_emconf.php` häufig von dem abweicht, was Composer tatsächlich aufgelöst hat.

## Voraussetzungen

- TYPO3 13.4 oder 14.x
- PHP 8.2+
- Ein erreichbarer TypoVigil-Hub mit angelegtem Projekt

## Installation

Im Hub ein Projekt anlegen. Das TypoVigil-Modul zeigt danach den fertigen Befehl samt Token zum Kopieren:

```bash
composer config repositories.typovigil-agent vcs https://github.com/maidem/typovigil-agent
composer require maidemde/typovigil-agent
vendor/bin/typo3 extension:setup
vendor/bin/typo3 typovigil-agent:connect https://zentrale.example.org <token>
```

`typovigil-agent:connect` sendet den ersten Bericht, speichert die Verbindung, sobald der Hub ihn angenommen hat, und legt die tägliche Planer-Aufgabe an. Ohne Token im Aufruf fragt der Befehl danach, dann landet er nicht in der Shell-Historie.

Der Planer braucht einen Cronjob auf dem Server, sonst wird die Aufgabe nie ausgeführt. Fehlt er, gibt der Befehl die passende Crontab-Zeile aus.

### Container-Deploys

Statt `connect` zwei Umgebungsvariablen setzen:

```
TYPOVIGIL_AGENT_HUB_URL=https://zentrale.example.org
TYPOVIGIL_AGENT_TOKEN=<token>
```

Den Rest erledigt `extension:setup` beim nächsten Deploy: Es legt die Planer-Aufgabe an und sendet den ersten Bericht. Auch hier muss im Container ein Cronjob `scheduler:run` aufrufen.

### Wo die Verbindung liegt

Umgebungsvariablen haben Vorrang. Die mit `connect` gespeicherte Verbindung liegt verschlüsselt in der Datenbank, nicht in `config/system`, weil dieses Verzeichnis bei Container-Deploys jedes Mal neu aus dem Image entsteht. Sie gilt nur in dem Application Context, in dem sie angelegt wurde: Eine Produktivdatenbank auf dem Entwicklungsrechner meldet also nichts an den Hub.

Die Hub-URL muss `https` verwenden (`http://localhost` und `http://127.0.0.1` sind erlaubt, etwa für einen Hub in derselben Installation). Über einfaches http verweigert der Agent den Versand, da der Bearer-Token sonst lesbar übertragen würde.

## Zeitpunkt der Übertragung

- einmal täglich über die Planer-Aufgabe
- bei jedem `extension:setup`, also auch nach jedem Deploy, sofern sich Versionen oder Extensions geändert haben
- unmittelbar nach dem Aktivieren oder Deaktivieren einer Extension im Backend

Der änderungsgesteuerte Versand entfällt, wenn sich tatsächlich nichts geändert hat. Die Markierung „bereits gesendet“ wird erst geschrieben, nachdem der Hub den Empfang bestätigt hat — ein fehlgeschlagener Versand wird also erneut versucht statt stillschweigend vergessen. `typovigil-agent:report` und die Planer-Aufgabe melden dagegen unbedingt, auch ohne Änderung — nur so zeigt der Hub verlässlich, ob eine Installation überhaupt noch erreichbar ist.

Ein Aufruf von `typovigil-agent:report` im Docker-Entrypoint ist seit v2.2 nicht mehr nötig, schadet aber auch nicht. Wird eine gelöschte Planer-Aufgabe vermisst: `extension:setup` legt sie nicht wieder an, `connect` schon.

## Technische Details

- **PackageCollector** — sammelt Core-Version und aktive Extensions, bevorzugt die von Composer aufgelösten Versionen aus `Composer\InstalledVersions`
- **ReportSender** — sendet den Bericht per POST an `<hubUrl>/typovigil/report`, authentifiziert per Bearer-Token, ohne Redirects zu folgen; ein Fehler beim Zusammenstellen des Berichts bricht die Planer-Aufgabe nicht ab; merkt sich einen Hash des letzten Berichts in der `Registry`, um unveränderte Berichte zu überspringen
- **HubConnection** — liefert Hub-URL und Token aus Umgebung oder Datenbank
- **ReportSchedule** — legt die Planer-Aufgabe an
- **ConnectCommand** — `typovigil-agent:connect`
- **SendReportTask** — die Planer-Aufgabe für den täglichen Versand
- **SendReportCommand** — `typovigil-agent:report`, für den Versand von Hand
- **PackageChangeListener** — stößt den Versand an, sobald sich der Extension-Bestand ändert

## Fehlersuche

`php vendor/bin/typo3 typovigil-agent:report` meldet das Ergebnis direkt auf der Kommandozeile. Schlägt ein Versand fehl, stehen die Details im TYPO3-Log (`var/log/typo3_*.log`), protokolliert von `Maidemde.TypovigilAgent.Service.ReportSender`:

| Meldung | Ursache |
| --- | --- |
| `hubUrl or token not configured` | Noch nicht verbunden, oder in einem anderen Application Context als hier: `typovigil-agent:connect` ausführen oder die Umgebungsvariablen setzen |
| `hubUrl must use https` | Einfaches http wird abgelehnt, https verwenden |
| `hub rejected the report`, Status 401 | Der Token passt nicht zum Projekt im Hub |
| `report failed` | Hub nicht erreichbar — URL und Netzwerk prüfen |

## Lizenz

GPL-2.0-or-later
