# SymconSMA

IP-Symcon-Modul für **SMA-Wechselrichter** (Sunny Tripower, Sunny Boy). Es
liest den Wechselrichter über das ModBus Gateway von IP-Symcon aus, nur
lesend.

## Voraussetzungen

- IP-Symcon ab 8.0, getestet mit 9.0
- Wechselrichter im lokalen Netz, **Modbus-TCP-Server eingeschaltet**
- getestet mit Gerätetyp 19051, Firmware 4.8.39.R

Der Modbus-Server ist ab Werk aus. Einschalten lässt er sich nur mit
Installateur-Rechten: Weboberfläche des Wechselrichters → Geräteparameter →
Anlagenkommunikation → Modbus → TCP-Server → „Ist eingeschaltet" auf Ja,
Port 502.

## Einrichtung

1. In der **Modulsteuerung** (Kern-Instanzen → Modules) diese URL hinzufügen:
   `https://github.com/HeikoSchroers/SymconSMA`
2. Eine Instanz **SMA Wechselrichter** anlegen. Symcon legt dazu ein
   **ModBus Gateway** und einen **Client Socket** an.
3. In der Instanz eintragen:
   - Adresse des Wechselrichters
   - Port **502** und Unit-ID **3** (SMA antwortet nicht auf die Vorgabe 1)
   - Abfrageintervall (Vorgabe 10 Sekunden)
4. **Änderungen übernehmen**. Die Instanz stellt das Gateway auf Modbus TCP
   und trägt Adresse und Port in den Client Socket ein.

Gateway und Client Socket werden **nicht** von Hand eingestellt. Die Instanz
trägt ihre Werte selbst ein, und zwar nur, wenn sie abweichen.

**Verbindung testen** (unten im Formular) prüft Gateway und Socket und liest
einmal alle Werte. Darüber steht, wann zuletzt erfolgreich gelesen wurde.

## Variablen

| Bereich | Variablen |
|---|---|
| Status | Verbindung, letzte Aktualisierung, Betriebszustand, Netzrelais, Störung, Störungscode, Isolationswiderstand |
| Leistung | AC-Leistung, DC-Leistung, je String Leistung, Spannung und Strom, je Phase Leistung, Spannung und Strom, Netzfrequenz, Innentemperatur |
| Energie | Ertrag heute, Ertrag gesamt |
| Gerät | Gerätetyp, Firmware, Nennleistung, Wirkleistungsgrenze |

Der Gesamtertrag wird nie auf 0 gesetzt. Eine 0 ist immer ein Lesefehler,
und das Archiv würde den ganzen Stand sonst neu zählen.

Leistungen, die der Wechselrichter als „nicht vorhanden" meldet (nachts,
nicht belegter String), stehen auf 0. Antwortet er länger als 5 Minuten
nicht, gehen die Leistungen ebenfalls auf 0, damit Bilanzen keine alten
Werte fortschreiben. Die Zähler bleiben stehen.

## Eigenheiten des Geräts

- Unit-ID 3, nicht 1.
- Unbelegte Werte kommen als NaN: `0x80000000` (S32), `0xFFFFFFFF` (U32),
  `0xFFFFFD` (Aufzählung).
- 32-Bit-Werte stehen mit dem hohen Wort zuerst. Blöcke bis 72 Register
  kommen vollständig an, auch über unbelegte Adressen hinweg. Das Modul
  liest alles in fünf Anfragen.

## Lizenz

MIT, siehe [LICENSE](LICENSE).
