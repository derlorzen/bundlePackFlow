# BundlePackFlow 1.4.0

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

## Gewährleistungen und Prüfung der Packstückzahl ab 1.4.0

Die Aktion verarbeitet Kundenaufträge (Typ 1), Lieferaufträge (Typ 2) und Gewährleistungen (Typ 5). Die Gewährleistung muss die Bundle-Positionen und deren Referenzen selbst enthalten. Nur ihre eigene Auftrags-ID, ihre Mengen und ihre Pakete werden verwendet. Der ursprüngliche Kaufauftrag bleibt unverändert. Ohne Bundle greift die Aktion wie bisher nicht ein.

Bei **Auftrag erstellt** im Flow auch **Gewährleistung** als auslösenden Auftragstyp auswählen. Bei anderen Auslösern die Bedingungen und Filter für den Auftragstyp prüfen. Vor der Versandanmeldung einen Prüflauf mit der Gewährleistungs-ID durchführen.

Für einen Bundle-Kopf mit dem Rückgabewert 0 oder fehlender Packstückzahl prüft die Aktion die Variante zusätzlich per Einzelabfrage. Diese Abfrage erfolgt je Kopfvariante höchstens einmal im Flow-Aufruf. Die Historie zeigt für bis zu fünf Köpfe die Varianten-ID, Menge, Gewicht und Packstückzahl an und nennt bei einer Einzelabfrage beide Rückgabewerte. Die Fehlermeldung unterscheidet ein zu hohes Sammelgewicht von einer zu großen Paketanzahl.

**Kontrollbeispiel**

Bei 5 gekauften Köpfen à 15 kg mit Packstückzahl 1 und 75 Bestandteilen à 1 kg entstehen fünf Pakete mit je 15 kg Ware. Wenn die Bestandteile bereits zusammen verpackt sind, verteilt die aktivierte Aufteilungsoption je 15 Stück auf jedes Paket.

Falls beide Abfragen 0 melden, obwohl der Kopf einzeln versendet werden soll, kann unter **Einzelversand für Bundle-Köpfe** die Varianten-ID des Kopfs eingetragen werden. Die Einstellung gilt für alle Verwendungen im Plugin-Set. Vor dem Schreiben erneut den Prüflauf kontrollieren. Positive Packstückzahlen aus PlentyONE haben Vorrang. Unbestätigte oder fehlende Detaildaten lösen keine Ausnahme von der Sammelregel aus.

## Erwartete Ergebnisse

| Bestellposition | Packstück (Anzahl) pro Kopf | Bruttogewicht je Kopf | Versandpakete im Auftrag |
|---|---:|---:|---|
| 5 × 15 kg | 1 | 15.000 g | 5 × 15 kg |
| 1 × 60 kg | 2 | 60.000 g | 2 × 30 kg |
| 1 × 40 kg | 2 | 40.000 g | 30 kg + 10 kg |
| 8 × 5 kg | 1 | 5.000 g | 8 × 5 kg |
| 2 × 40 kg | 2 | 40.000 g | 2 × 30 kg und 2 × 10 kg |
| 1 × 60 kg und 2 × 5 kg | 2 und 1 | 60.000 g und 5.000 g | 2 × 30 kg und 2 × 5 kg |

Für getrennte 5-kg-Pakete am **5-kg-Bundle** eine **1** eintragen. 0 bedeutet Sammelpaket. Ein separat verkaufter 1-kg-Artikel ohne Bundle-Bezug löst die Aktion allein nicht aus. Ein individueller Versandwunsch in einem Freitext wird nicht ausgewertet.

## Mischaufträge ab 1.3.0

Für die Paketanzahl zählen nur Einzelartikel und Bundle-Köpfe. Alle Positionen mit **Packstück (Anzahl) = 0** kommen gemeinsam in genau ein Sammelpaket. Dieses Paket entfällt, wenn es keine solchen Positionen gibt. Bei positiven Werten zählt die Packstückzahl je bestellter Einheit. Der Wert am Paketbestandteil wird ignoriert.

| Position | Packstücke | Ergebnis bei jeweils einem gekauften Artikel |
|---|---:|---|
| Artikel 1 und 2 | jeweils 0 | 1 gemeinsames Paket |
| Artikel 3, Bundle-Kopf | 2 | 2 Pakete |
| Artikel 4, Bestandteil von Artikel 3 | 0 | Inhalt der beiden Bundle-Pakete, kein zusätzliches Paket |
| Artikel 5 | 1 | 1 eigenes Paket |

Das ergibt **vier Pakete**. Im Prüflauf nennt die Flow-Historie die Auftragspositions-IDs im Sammelpaket. Bei Übergewicht stoppt die Aktion, ohne das Sammelpaket eigenmächtig aufzuteilen.

Bei bereits zugeordneten Artikeln muss **Offene Paketinhalte aufteilen** aktiviert sein. Die Aktion vergleicht vorhandene Inhalte je Variante mit den vollständigen Auftragsmengen. Sie behält passende Pakete, verschiebt ganze Inhaltspositionen oder verteilt Teilmengen auf die vorgesehenen Pakete. Eine Variante, die zusätzlich zum Bundle einzeln bestellt wurde, zählt mit der separat bestellten Menge nach ihrer eigenen Packstückregel. Ohne vorhandene Inhaltspositionen erstellt die Aktion wie bisher die Paketdatensätze nach Gewicht. Aufträge ohne Bundle bleiben unverändert.

## Einstellungen

| Option | Standard | Wirkung |
|---|---|---|
| Schreibmodus | aus | Nur lesen, Plan protokollieren und Flow-Zweig beenden. Im Schreibmodus werden erfolgreiche Aufträge und Aufträge ohne Bundle weitergegeben. |
| Offene Paketinhalte aufteilen | aus | Nur im Schreibmodus und nur für eindeutig zugeordnete Bundle-Bestandteile. Im Prüflauf ist der Plan unabhängig vom Schalter sichtbar. |
| Einzelversand für Bundle-Köpfe | leer | Optionale kommagetrennte Varianten-IDs. Bei zweimal gemeldeter 0 für diesen Kopf ein Paket je bestellter Einheit. |
| Versandpaket-ID | 0 | Bei 0 die eindeutige Vorlage der vorhandenen Pakete übernehmen, sonst die einzige eingerichtete Vorlage verwenden. Bei mehreren Vorlagen eine ID eintragen. Neue Pakete erhalten die Packstückart 26 (Paket). |
| Höchstgewicht der Ware | 30.000 g | Steuert die Aufteilung der Varianten auf die vorgegebene Anzahl Pakete. |
| Gesamtgewichtslimit | 0 | Bei 0 gilt das bisherige Limit auch inklusive Verpackung. Ein anderer Wert in Gramm begrenzt das Gesamtgewicht, ohne die Aufteilung der Ware zu verändern. Nur das für den Versandtarif bestätigte Limit eintragen. |
| Paketlimit | 100 | Schutz pro Auftrag. Einstellbar von 1 bis 500. |

Einstellungen gelten für alle Verwendungen der Aktion im selben Plugin-Set. Für unterschiedliche Versandprofile den Flow entsprechend eingrenzen.

## Leere Zielpakete ab 1.2.1

Wenn ein Paket die Bestandteile enthält und ein weiteres offen und leer ist, verwendet die Aktion das leere Paket beim Aufteilen wieder. Die geladene Inhaltsliste muss leer sein. Das bisherige Gesamtgewicht muss nicht zur Zielmenge passen. Die Paket-ID bleibt erhalten.

Version 1.1.0 konnte nach einem Abbruch ein leeres Zielpaket mit vorgegebenem Gewicht hinterlassen. Die Aktion erkennt eine solche Vorgabe anhand der Werte. Das Artikelgewicht ist null oder fehlt, das Gesamtgewicht entspricht der Verpackung plus einer positiven Anpassung und das Gesamtgewicht oder die Anpassung entspricht exakt einem noch benötigten Warenanteil. Ein Beispiel ist ein leeres Paket mit 10.000 g Gesamtgewicht, 0 g Verpackung und 10.000 g Anpassung für 10 kg Ware.

**Vor dem Schreiben den Prüflauf kontrollieren.** Eine bewusst gesetzte Anpassung mit denselben Werten ist technisch nicht von einer alten Vorgabe zu unterscheiden. Steht in der Historie „Vorgabe“, prüfe, ob der angezeigte Wert durch das Warengewicht ersetzt werden soll. Bei aktiviertem Schreibmodus und aktivierter Aufteilung setzt die Aktion diese Anpassung vor dem Befüllen auf 0 g und liest die Pakete erneut. Bleibt die Bestätigung aus, wird keine Menge verschoben. Andere Gewichtsanpassungen bleiben am jeweiligen Paket. Nach einem Abbruch kann die Vorgabe bereits zurückgesetzt sein.

## Gewichtsanpassungen ab 1.2.0

PlentyONE unterscheidet Artikelgewicht, Verpackung und eine positive oder negative Gewichtsanpassung (`extraWeight`). Abgesehen von der oben beschriebenen Vorgabe verbleibt die Anpassung einmal am ursprünglichen Paket. Der Prüflauf nennt ihre Höhe in Gramm. Numerische Nullwerte wie `0.00` sperren die Verarbeitung nicht.

Die Aktion verwendet bei vorhandenem Artikelgewicht die Differenz aus Gesamtgewicht, Artikelgewicht und Anpassung als Verpackungsgewicht des bestehenden Pakets. Sonst verwendet sie das hinterlegte individuelle Gewicht der Paketvorlage, bei fehlender Angabe 0 g. Neue Pakete erhalten das Verpackungsgewicht ihrer Vorlage. Für die Aufteilung eines bereits befüllten Pakets werden die Zielpakete zunächst ohne manuell vorgegebenes Warengewicht angelegt. Nach der Zuordnung kontrolliert das Plugin die Gewichte erneut. Geschlossene Pakete und vorhandene Labels bleiben geschützt.

- **40 kg Ware, 150 g Anpassung, 0 g Verpackung, 30.000 g Gesamtlimit.** Das Ursprungspaket erhält 10 kg Ware und wiegt insgesamt 10.150 g. Das neue Paket erhält 30 kg.
- **60 kg Ware, zwei Pakete, 150 g Anpassung, 0 g Verpackung, 30.000 g Gesamtlimit.** Die Aktion stoppt vor der Aufteilung. Das erste Paket würde 30.150 g wiegen. Die Aktion erhöht das Limit und die Paketanzahl nicht selbstständig.
- **Separates Gesamtlimit.** Falls der Tarif beispielsweise 31.500 g zulässt, kann das Warenlimit auf 30.000 g bleiben. 60 kg ergeben weiterhin zwei Warenanteile zu je 30 kg. Verpackung und Anpassung zählen beim Abgleich mit den 31.500 g mit.

Vor der ersten Verwendung den Prüflauf ausführen und die Paketgewichte mit dem Versand-Center abgleichen. Warengewicht und Verpackung dürfen in den Stammdaten nicht doppelt enthalten sein. Bei einem Fehler nach einem Schreibzugriff zuerst die Paketdaten prüfen. Eine unerwartete Änderung der gespeicherten Anpassung während der Verarbeitung stoppt die Übergabe an den nächsten Schritt.

## Wie die Aktion rechnet

- Auftragspositionen vom Typ 3 verweisen über `references[].referenceType = bundle` und `referenceOrderItemId` auf die Position vom Typ 2. Die ID ist eine Auftragspositions-ID. Das Plugin liest `packingUnits` aus der aktuellen Variante des Kopfs. Jeder Kopf zählt einmal, auch wenn mehrere Bestandteile zu ihm gehören.
- Positive Packstückzahl × Menge der Kopfposition ergibt die Paketanzahl. Jeder gekaufte Kopf wird einzeln aufgeteilt. Die Menge des Brennholz-Bestandteils hat keinen Einfluss auf die Anzahl.
- Maßgeblich ist `weightG` der Kopfvariante. Bei fehlendem oder null Gramm schwerem Kopf verwendet das Plugin die Summe der Bruttogewichte der Komponenten multipliziert mit deren jeweiligen Auftragsmengen und dividiert durch die Bestellmenge des Kopfs. Das setzt voraus, dass die Komponentenmengen im Auftrag bereits Gesamtmengen sind. Das Ergebnis muss in ganzen Gramm vorliegen.
- Zuerst wird bis zum Höchstgewicht aufgefüllt. Würden so leere Pakete entstehen, erfolgt eine möglichst gleichmäßige Aufteilung in ganzen Gramm. Passt das Gewicht nicht in die vorgegebene Anzahl, stoppt der Auftrag mit einem Hinweis.
- Bei Mischaufträgen werden normale Varianten vom Typ 1 nach derselben Packstückregel berücksichtigt. Alle Positionen mit Wert 0 teilen sich ein gemeinsames Paket. Übergewicht oder eine unvollständige Verknüpfung führt zum Stopp. Versandkosten und sonstige unterstützte Nebenpositionen werden ignoriert. Sets und nicht zugeordnete Varianten erfordern eine manuelle Prüfung.
- Benötigte Varianten werden in Gruppen von bis zu 100 IDs geladen. Ein Zwischenspeicher pro Flow-Aufruf vermeidet erneute Abfragen. Ohne Bundle entfallen die Abfragen zu Varianten und Paketen.

## Wenn das Ausgangspaket bereits Artikel enthält

Vorhandene Pakete **nicht vorab leeren oder löschen**. Die Option **Offene Paketinhalte aufteilen** ist für einen Prozess vor dem physischen Packen vorgesehen. Ein offener Paketdatensatz kann auch von Hand befüllt worden sein. Das Plugin kann diesen Fall nicht von einer automatischen Zuordnung unterscheiden.

1. Schreibmodus ausschalten und den Flow auf einen Testauftrag eingrenzen. Im Verlauf Variante, Gesamtmenge, Zielmengen und die ID des Ursprungspakets prüfen.
2. Die bestehende Menge muss vollständig zum Auftrag gehören. Bei Mischaufträgen sind mehrere Varianten pro Paket zulässig. Pro Variante und Paket ist eine eindeutige Inhaltsposition erforderlich. Für eine aufzuteilende Variante darf nach Abzug passender Zuordnungen nur ein Ursprungspaket übrig bleiben. Die geplanten Gewichte müssen sich auf ganze Stücke verteilen lassen. Bei einer Abweichung die Paketinhaltsliste prüfen.
3. Im Testsystem **Offene Paketinhalte aufteilen** und den Schreibmodus einschalten. Die automatische Versandanmeldung während des Tests aussetzen.
4. Bei 40 Einheiten zu je 1 kg und einem Kopf mit zwei Packstücken bleiben 30 im ursprünglichen Paket. 10 gehen ins zweite Paket. Bei acht 5-kg-Köpfen mit jeweils einem Packstück entstehen acht Pakete zu je fünf Stück. Nach einem zweiten Lauf müssen IDs, Mengen und Gewichte unverändert sein.

Die Aktion legt zunächst fehlende Zielpakete an und prüft den Paketinhalt erneut. Bei Teilmengen reduziert sie die zugeordnete Menge im Ursprungspaket jeweils um die Menge für ein Zielpaket und weist diese dort zu. Bereits passende Pakete bleiben bestehen. Die Kontrolle prüft die Inhaltsmengen und Gewichte je Paket. Bei einer Störung wird vor jeder möglichen Rückbuchung die aktuelle Zuordnung gelesen. Nur eindeutig fehlende Mengen werden dem Ursprungspaket wieder zugeordnet. Leere Zielpakete können bestehen bleiben. Bei einem Fehler immer zuerst die Paketmengen im Versand-Center kontrollieren. Die einzelnen Schritte sind keine gemeinsame Transaktion.

## Schutz und Fehlerbehandlung

Kundenaufträge, Lieferaufträge und Gewährleistungen benötigen einen vollständigen Bundle-Bezug und dürfen keine untergeordneten Lieferaufträge haben. Aufträge mit Abschluss- oder Löschdatum werden angehalten. Den Flow auf versandbereite Aufträge beschränken, insbesondere stornierte Aufträge und konkurrierende Versandabläufe ausschließen.

Ein einzelnes offenes, unbefülltes Paket kann ein neues Gewicht erhalten. Das gilt auch bei zuvor manuell eingetragenem Gewicht. Fehlende Pakete werden ergänzt. Passende Pakete bleiben erhalten. Es gibt keine Löschfunktion. Überzählige Pakete, mehrere abweichende leere Pakete ohne eindeutige Zuordnung, geschlossene Pakete, Paletten, Sendungsnummern und vorhandene Labeldaten führen zum Stopp. Im Schreibmodus bleiben Pakete mit Inhalt ohne aktivierte Aufteilungsoption gesperrt. Die Option greift ausschließlich bei bereits vorhandenen Inhalten.

Nach dem Schreiben gleicht die Aktion IDs, Anzahl und Gewichte erneut ab. Bei Fehlern den Eintrag in der Flow-Historie und das Versand-Center prüfen. Der betroffene Auftrag wird nicht weitergereicht. Einzelne Schreibvorgänge können bereits gespeichert sein. Ein erneuter Lauf kann fehlende Pakete ergänzen. Gleichzeitige Ausführungen für denselben Auftrag vermeiden. Die Schnittstelle stellt für diese Folge von Einzeloperationen keine hier verwendete Transaktion oder Sperre bereit.

Zum Abschalten die Aktion aus dem Flow entfernen oder den Flow deaktivieren. Das Ausschalten des Schreibmodus aktiviert wieder den Prüflauf und stoppt die Weitergabe. Bereits gespeicherte Pakete bleiben erhalten.

## Paketlisten

Die Aktion verarbeitet sowohl den von PlentyONE zurückgegebenen Laravel-Paginator als auch Paketlisten im Array-Format. Sie verwendet denselben Zugriff für das erste Einlesen und die Kontrolle nach dem Schreiben.

Bei null gemeldeten Paketen kann die erste Seite leer sein, obwohl die Schnittstelle sie nicht als letzte Seite markiert. Die Aktion akzeptiert diesen Fall und liest bei mehreren Seiten auch die Folgepakete einschließlich ihrer Inhalte. Doppelte IDs, widersprüchliche Mengen oder unvollständige Antworten stoppen die Verarbeitung.

Meldet der Verlauf einen Fehler bei der Kontrolllesung nach dem Schreiben, vor einem erneuten Lauf die bereits gespeicherten Pakete im Versand-Center prüfen. Bei einem Fehler beim ersten Einlesen hat diese Aktion noch keine Pakete geändert.

## Technischer Prüfstand

Die lokalen Tests verwenden nachgebildete Plenty-Schnittstellen. Insbesondere das Anlegen der Paketpositionen und die automatische Gewichtsberechnung sind im Zielmandanten zu prüfen. Nach einem Update im Testsystem zuerst einen Auftrag ohne vorhandene Pakete und dann einen Auftrag mit einem offenen Paket prüfen. Im Schreibmodus die Anzahl und Gewichte kontrollieren und den Test wiederholen. Die Labelanzahl beim tatsächlichen Versanddienstleister separat prüfen.

## Quellen

- [Ereignisgesteuerte Flows und auslösende Auftragstypen](https://knowledge.plentyone.com/de-de/manual/main/automatisierung/plentyflow-studio-ereignisgesteuerten-flow-erstellen.html)
- [Gewährleistungen in PlentyONE](https://knowledge.plentyone.com/de-de/manual/main/auftraege/order-type-warranty.html)
- [Paketinhaltsliste, Paket erstellen und Artikel verpacken](https://knowledge.plentyone.com/de-de/manual/main/fulfillment/paketinhaltsliste-testphase.html)
- [Paketgewichte und Gewichtsanpassung](https://knowledge.plentyone.com/de-de/manual/main/fulfillment/paketgewichte.html)
- [Flow-Aktionen und Flow-Historie](https://developers.plentymarkets.com/en-gb/developers/main/how-to-plenty-flow.html)
- [Auftragspositionen und Bundle-Referenzen](https://developers.plentymarkets.com/en-gb/developers/main/rest-api-guides/order-data.html)
- [Varianten und packingUnits](https://developers.plentymarkets.com/en-gb/interface/stable7/Item.html)
- [Aufträge und Versandpakete](https://developers.plentymarkets.com/en-gb/interface/stable7/Order.html)
- [Versand-Center und Paketdaten](https://knowledge.plentyone.com/de-de/manual/main/fulfillment/versand-center-2-0.html)
