# Datenverarbeitung und Datenqualität

[← Übersicht](../../README.de.md) · [English](../en/data-quality.md)

Diese Seite erklärt, wie aus der Cloud-Telemetrie eine Zeitreihe wird – und warum man jedem Wert ansehen können muss, wie frisch er ist.

## Vom Gerät zur Datenbank

1. Über die REST-API von EcoFlow holt der Logger die Zugangsdaten für den MQTT-Broker und abonniert das Topic des Geräts.
2. Viele MQTT-Nachrichten enthalten nur ein einzelnes Feld (Delta-Nachrichten), dazwischen kommen größere Datensätze (Snapshots). Wer jede Nachricht direkt speichert, erhält keine brauchbare Messreihe.
3. Ein **Status-Cache** merkt sich den letzten bekannten Wert jedes Felds **und den Zeitpunkt, zu dem er empfangen wurde**.
4. Ein Scheduler speichert jede Minute den bekannten Zustand. Kommt längere Zeit gar keine Nachricht (höchstens 20 Minuten), werden keine Minutenpunkte mehr erzeugt; die Lücke bleibt eine Lücke.
5. Nach einem Verbindungsabbruch wird erst wieder gespeichert, wenn eine neue echte Nachricht eingetroffen ist.

Ein gespeicherter Minutenwert heißt also nicht, dass der Wechselrichter genau in dieser Minute gemessen hat, sondern: Das war zu diesem Zeitpunkt der bekannte Zustand. Das Alter jedes Werts steht in der Datenbank (`pv1PowerAgeSeconds` usw.).

## Leistung und Kontrollwerte

Die direkt gemeldete PV-Leistung ist der Primärwert. Spannung × Strom dient nur zur Kontrolle, weil die drei Werte oft zu verschiedenen Zeitpunkten übertragen werden. Zwei Eigenschaften werden getrennt gespeichert:

- **Datenqualität** (`good`, `limited`, `poor`, `unknown`): Wie gut passen Leistung und Kontrollrechnung zusammen?
- **Frische** (`fresh`, `aging`, `stale`): Wie alt sind die Werte?

Ein Wert kann plausibel, aber alt sein – oder frisch und trotzdem auffällig.

## Energieberechnung

Tagesenergie wird mit der Trapezregel berechnet:

```
Energie in Wh = (Leistung vorher + Leistung aktuell) / 2 × Zeit in Stunden
```

Ein Intervall zählt nur, wenn

- zwei vorhandene Messpunkte **exakt 60 Sekunden** auseinanderliegen,
- die PV-Leistung an beiden Enden vorhanden ist und
- das Alter der Leistungswerte bekannt und höchstens 20 Minuten ist und
- ein fortgeschriebener Wert später durch eine neue Meldung bestätigt wurde.

Die letzte Bedingung betrifft das Ende einer Messreihe: Schaltet der Wechselrichter in der Dämmerung ab oder reißt die Verbindung ab, schreibt der Logger den letzten bekannten Wert noch bis zu 20 Minuten fort, obwohl die tatsächliche Leistung längst gesunken sein kann. Fortgeschrieben wird deshalb nur zwischen zwei echten Meldungen; nachlaufende Werte ohne spätere Meldung werden mit dem Grund `trailing_carry_over` ausgeschlossen. Beim laufenden Tag fehlen dadurch die letzten Minuten vorläufig, bis die nächste Meldung eintrifft.

Größere Lücken werden nicht überbrückt; nachts entsteht so keine Energie, die nie erzeugt wurde. Die integrierte Energie wird zusätzlich danach aufgeteilt, ob sie auf frischen, alternden oder länger zwischengespeicherten Werten beruht. Berichte und Dashboard verwenden dieselben Klassen (`EnergyIntegrationPolicy`, `EnergyCalculator`) und kommen daher immer zum selben Ergebnis.

## Vergleich mit der App

Die Rechenmethode der EcoFlow-App ist nicht bekannt. Die lokale Berechnung wird deshalb **nicht** an die App angepasst, Abweichungen werden nur ausgewiesen. Über rund 80 Vergleichstage lag die Abweichung insgesamt bei etwa −0,2 %. An Tagen mit sehr kleinem Ertrag zeigt das Dashboard die Differenz in Wattstunden statt in Prozent.

## Messdichte

Wie oft neue Werte kommen, schwankt stark und unabhängig vom Ertrag: In manchen Wochen kommt fast jede Minute ein neuer Leistungswert, in anderen nur alle 15 Minuten ein Snapshot mit einer Änderungsmeldung wenige Sekunden später. Die Ursache liegt auf der Seite von EcoFlow und ist nicht bekannt.

Das Dashboard weist deshalb für jeden Tag die **Messdichte** aus (Anteil der Erzeugungsminuten mit neuem Leistungswert), zeichnet fortgeschriebene Abschnitte gestrichelt und hebt Tage unter 25 % hervor. Ein auffälliges Muster aus kurzer Spitze und langem flachem Abschnitt ist kein Überschwingen des Wechselrichters, sondern zwei echte Messungen kurz hintereinander, gefolgt von einem fortgeschriebenen Wert.

## Bekannte Grenzen

- Der Wechselrichter meldet als Netzleistung praktisch denselben Wert wie als PV-Leistung. Ein Wirkungsgrad lässt sich daraus nicht berechnen.
- Die Temperatur wird gespeichert, ist aber nachts 0 (kein Wert) und wird im Dashboard nicht ausgewertet.
- Alle Daten stammen aus der EcoFlow-Cloud. Fällt die Cloud oder der Entwicklerzugang aus, kommen keine Daten.
