# BundlePackFlow 1.0.2

**PlentyONE Flow → Versandpakete aus Bundle-Köpfen setzen**

Die Aktion bereitet die Versandpakete direkt am Auftrag vor. Das Versand-Center verwendet eigene Paketdatensätze. Die Anmeldung beim Versanddienstleister und die Labelerzeugung bleiben im bisherigen Versandschritt. Das Plugin ändert weder Artikelstammdaten noch Bestände, Auftragspositionen oder Status.

## Einrichten und testen

1. In PlentyONE das Git-Repository `https://github.com/derlorzen/bundlePackFlow.git` mit dem Branch `main` hinzufügen. Die Datei `plugin.json` liegt direkt in der obersten Ebene.
2. Plugin über Git ins Testsystem einbinden, im Test-Plugin-Set installieren, aktivieren und bereitstellen. Die Flow-Ausführung muss dieses Set verwenden. Im Flow-Editor bei den Aktionen nach **Versandpakete aus Bundle-Köpfen setzen** suchen.
3. Unter Plugin-Konfiguration → Versandpakete die passende Versandpaket-ID und das Höchstgewicht prüfen. Die Paket-ID findest du unter Einrichtung → Aufträge → Versand → Versandpakete. Sie bezeichnet die Paketvorlage, nicht die Sendungsnummer oder die ID eines einzelnen Auftragspakets.
4. Zum Test einen eigenen Flow mit einem eng begrenzten Auslöser verwenden, z. B. einen Wechsel in einen eigenen Teststatus. Der Auftrag muss bereits alle Bundle-Positionen enthalten. Die Aktion vor dem ersten Verpacken und **vor der Versandanmeldung** ausführen. Für den Test alle weiteren Versandaktionen für diese Aufträge aussetzen.
5. Mit ausgeschaltetem Schreibmodus die drei Beispielfälle ausführen und die Flow-Historie prüfen. Der Prüflauf liefert für **alle** Eingaben keine Folgeobjekte. Andere Flows und parallele Zweige werden dadurch nicht angehalten.
6. Im Testsystem **Versandpakete schreiben und Auftrag weitergeben** aktivieren. Noch ohne nachgelagerten Versandschritt erneut ausführen. Im Versand-Center Anzahl, Bruttogewichte und Paketvorlagen kontrollieren. Die Aktion ein zweites Mal ausführen. Die Anzahl und IDs müssen gleich bleiben.
7. Erst nach diesem Abgleich die Versandanmeldung im selben Zweig hinter die Aktion setzen. Über den Testzugang des konkreten Versanddienstleisters prüfen, ob er mehrere Pakete und je Paket ein Label im gewünschten Format unterstützt. Einen produktiven Labelkauf beim Test vermeiden.

## Erwartete Ergebnisse

| Bestellposition | Packstück (Anzahl) pro Kopf | Bruttogewicht je Kopf | Versandpakete im Auftrag |
|---|---:|---:|---|
| 1 × 60 kg | 2 | 60.000 g | 2 × 30 kg |
| 1 × 40 kg | 2 | 40.000 g | 30 kg + 10 kg |
| 8 × 5 kg | 1 | 5.000 g | 8 × 5 kg |
| 2 × 40 kg | 2 | 40.000 g | 2 × 30 kg und 2 × 10 kg |
| 1 × 60 kg und 2 × 5 kg | 2 und 1 | 60.000 g und 5.000 g | 2 × 30 kg und 2 × 5 kg |

Für getrennte 5-kg-Pakete am **5-kg-Bundle** eine **1** eintragen. 0 bedeutet Sammelpaket. Ein separat verkaufter 1-kg-Artikel ohne Bundle-Bezug löst die Aktion allein nicht aus. Ein individueller Versandwunsch in einem Freitext wird nicht ausgewertet.

## Einstellungen

| Option | Standard | Wirkung |
|---|---|---|
| Schreibmodus | aus | Nur lesen, Plan protokollieren und Flow-Zweig beenden. Im Schreibmodus werden erfolgreiche Aufträge und Aufträge ohne Bundle weitergegeben. |
| Versandpaket-ID | 0 | Bei 0 die eindeutige Vorlage der vorhandenen Pakete übernehmen, sonst die einzige eingerichtete Vorlage verwenden. Bei mehreren Vorlagen eine ID eintragen. Neue Pakete erhalten die Packstückart 26 (Paket). |
| Höchstgewicht | 30.000 g | Gilt pro Paket einschließlich Verpackung. Mit den tatsächlichen Gewichten und der gewählten Versandart abgleichen. |
| Paketlimit | 100 | Schutz pro Auftrag. Einstellbar von 1 bis 500. |

Einstellungen gelten für alle Verwendungen der Aktion im selben Plugin-Set. Für unterschiedliche Versandprofile den Flow entsprechend eingrenzen.

## Wie die Aktion rechnet

- Auftragspositionen vom Typ 3 verweisen über `references[].referenceType = bundle` und `referenceOrderItemId` auf die Position vom Typ 2. Die ID ist eine Auftragspositions-ID. Das Plugin liest `packingUnits` aus der aktuellen Variante des Kopfs. Jeder Kopf zählt einmal, auch wenn mehrere Bestandteile zu ihm gehören.
- Positive Packstückzahl × Menge der Kopfposition ergibt die Paketanzahl. Jeder gekaufte Kopf wird einzeln aufgeteilt. Die Menge des Brennholz-Bestandteils hat keinen Einfluss auf die Anzahl.
- Maßgeblich ist `weightG` der Kopfvariante. Bei fehlendem oder null Gramm schwerem Kopf verwendet das Plugin die Summe der Bruttogewichte der Komponenten multipliziert mit deren jeweiligen Auftragsmengen und dividiert durch die Bestellmenge des Kopfs. Das setzt voraus, dass die Komponentenmengen im Auftrag bereits Gesamtmengen sind. Das Ergebnis muss in ganzen Gramm vorliegen.
- Zuerst wird bis zum Höchstgewicht aufgefüllt. Würden so leere Pakete entstehen, erfolgt eine möglichst gleichmäßige Aufteilung in ganzen Gramm. Passt das Gewicht nicht in die vorgegebene Anzahl, stoppt der Auftrag mit einem Hinweis.
- Bei Mischaufträgen werden normale Varianten vom Typ 1 nach derselben Packstückregel berücksichtigt. Alle Positionen mit Wert 0 teilen sich ein gemeinsames Paket. Übergewicht oder eine unvollständige Verknüpfung führt zum Stopp. Versandkosten und sonstige unterstützte Nebenpositionen werden ignoriert. Sets und nicht zugeordnete Varianten erfordern eine manuelle Prüfung.
- Benötigte Varianten werden in Gruppen von bis zu 100 IDs geladen. Ein Zwischenspeicher pro Flow-Aufruf vermeidet erneute Abfragen. Ohne Bundle entfallen die Abfragen zu Varianten und Paketen.

## Schutz und Fehlerbehandlung

Nur Kundenaufträge ohne untergeordnete Lieferaufträge sowie Lieferaufträge mit vollständigem Bundle-Bezug werden für Bundle-Änderungen akzeptiert. Aufträge mit Abschluss- oder Löschdatum werden angehalten. Den Flow auf versandbereite Aufträge beschränken, insbesondere stornierte Aufträge und konkurrierende Versandabläufe ausschließen.

Ein einzelnes offenes, unbefülltes Paket kann ein neues Gewicht erhalten. Das gilt auch bei zuvor manuell eingetragenem Gewicht. Fehlende Pakete werden ergänzt. Passende Pakete bleiben erhalten. Es gibt keine Löschfunktion. Überzählige Pakete, mehrere bereits vorhandene Pakete mit unpassenden Gewichten, geschlossene oder gepackte Pakete, Paletten, Zusatzgewichte, Sendungsnummern und vorhandene Labeldaten führen zum Stopp. Das Plugin erstellt keine Paketinhaltslisten.

Nach dem Schreiben gleicht die Aktion IDs, Anzahl und Gewichte erneut ab. Bei Fehlern den Eintrag in der Flow-Historie und das Versand-Center prüfen. Der betroffene Auftrag wird nicht weitergereicht. Einzelne Schreibvorgänge können bereits gespeichert sein. Ein erneuter Lauf kann fehlende Pakete ergänzen. Gleichzeitige Ausführungen für denselben Auftrag vermeiden. Die Schnittstelle stellt für diese Folge von Einzeloperationen keine hier verwendete Transaktion oder Sperre bereit.

Zum Abschalten die Aktion aus dem Flow entfernen oder den Flow deaktivieren. Das Ausschalten des Schreibmodus aktiviert wieder den Prüflauf und stoppt die Weitergabe. Bereits gespeicherte Pakete bleiben erhalten.

## Paketlisten ab Version 1.0.2

Die Aktion verarbeitet sowohl den von PlentyONE zurückgegebenen Laravel-Paginator als auch Paketlisten im Array-Format. Sie verwendet denselben Zugriff für das erste Einlesen und die Kontrolle nach dem Schreiben.

Bei null gemeldeten Paketen kann die erste Seite leer sein, obwohl die Schnittstelle sie nicht als letzte Seite markiert. Die Aktion akzeptiert diesen Fall und liest bei mehreren Seiten auch die Folgepakete einschließlich ihrer Inhalte. Doppelte IDs, widersprüchliche Mengen oder unvollständige Antworten stoppen die Verarbeitung.

Meldet der Verlauf einen Fehler bei der Kontrolllesung nach dem Schreiben, vor einem erneuten Lauf die bereits gespeicherten Pakete im Versand-Center prüfen. Bei einem Fehler beim ersten Einlesen hat diese Aktion noch keine Pakete geändert.

## Technischer Prüfstand

Die lokalen Tests verwenden nachgebildete Plenty-Schnittstellen. Nach einem Update im Testsystem zuerst einen Auftrag ohne vorhandene Pakete und dann einen Auftrag mit einem offenen Paket prüfen. Im Schreibmodus die Anzahl und Gewichte kontrollieren und den Test wiederholen. Die Labelanzahl beim tatsächlichen Versanddienstleister separat prüfen.

## Quellen

- [Flow-Aktionen und Flow-Historie](https://developers.plentymarkets.com/en-gb/developers/main/how-to-plenty-flow.html)
- [Auftragspositionen und Bundle-Referenzen](https://developers.plentymarkets.com/en-gb/developers/main/rest-api-guides/order-data.html)
- [Varianten und packingUnits](https://developers.plentymarkets.com/en-gb/interface/stable7/Item.html)
- [Aufträge und Versandpakete](https://developers.plentymarkets.com/en-gb/interface/stable7/Order.html)
- [Versand-Center und Paketdaten](https://knowledge.plentyone.com/de-de/manual/main/fulfillment/versand-center-2-0.html)
