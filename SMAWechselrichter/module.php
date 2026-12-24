<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/VerbindungKette.php';
require_once __DIR__ . '/../libs/Darstellung.php';

/**
 * SMA-Wechselrichter (Sunny Tripower, Sunny Boy) ueber das ModBus Gateway von
 * IP-Symcon. Nur lesend.
 *
 * Die Instanz haengt unter einem ModBus Gateway mit Client Socket. Adresse,
 * Port und Unit-ID stehen in dieser Instanz; sie traegt sie selbst in Gateway
 * und Socket ein (libs/VerbindungKette.php).
 *
 * Grundlage: SMA-Modbus-Profil (Register 30001ff.). Jedes verwendete Register
 * ist am echten Geraet geprueft (Geraetetyp 19051, Firmware 4.8.39.R).
 *
 * Eigenheiten des Geraets:
 * 1. Der Modbus-Server ist ab Werk aus; einschalten mit Installateur-Rechten
 *    (Geraeteparameter > Anlagenkommunikation > Modbus > TCP-Server).
 * 2. Die Unit-ID ist 3, nicht 1.
 * 3. Unbelegte Werte meldet das Geraet als NaN: 0x80000000 (S32),
 *    0xFFFFFFFF (U32) bzw. 0xFFFFFD (ENUM). Leistungen sind dann 0, z. B.
 *    nachts oder bei nicht belegtem Strang.
 * 4. 32-Bit-Werte: hohes Wort zuerst. Bloecke bis 72 Register kommen
 *    vollstaendig an, auch ueber unbelegte Adressen hinweg.
 */
class SMAWechselrichter extends IPSModuleStrict
{
    use \SymconSMA\VerbindungKette;
    use \SymconSMA\Darstellung;

    private const VERBINDUNG = ['Port' => 502, 'GatewayMode' => 0, 'LoggerSerial' => false];
    private const GATEWAY = '{A5F663AB-C400-4FE5-B207-4D67CC030564}';
    private const MODBUS_TX = '{E310B701-4AE7-458E-B618-EC13A1A6F6A8}';

    private const BLOECKE = [
        [30051, 10],   // Geraeteklasse, -typ, Firmware
        [30197, 52],   // Ereignis, Zustand, Netzrelais, Isolation, Nennleistung, Stoerung
        [30513, 24],   // Energiezaehler
        [30769, 72],   // Strang A, AC-Leistung, Spannung, Strom, Frequenz, Grenzen
        [30953, 30],   // Temperatur, Strang B, Strom je Phase
    ];

    /** Nach so vielen Sekunden ohne Antwort gelten die Leistungen als 0. */
    private const LEISTUNG_VERFALL = 300;

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyInteger('Interval', 10);
        $this->RegisterTimer('Update', 0, 'SMAWR_Update($_IPS[\'TARGET\']);');
        $this->registriereVerbindung();
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $this->registerVariables();
        $this->SetTimerInterval('Update', max(2, $this->ReadPropertyInteger('Interval')) * 1000);
        $this->wendeVerbindungAn();
    }

    public function GetConfigurationForm(): string
    {
        return $this->formularMitVerbindung(__DIR__ . '/form.json');
    }

    /**
     * Die Konsole legt beim Anlegen ein eigenes ModBus Gateway an (frueher
     * RequireParent). Ein Gateway je Geraet, weil das Geraet seine Unit-ID
     * dort selbst eintraegt (libs/VerbindungKette.php).
     */
    public function GetCompatibleParents(): string
    {
        return (string) json_encode(['type' => 'require', 'moduleIDs' => [self::GATEWAY]]);
    }

    // ===================== Oeffentliche Funktionen =====================

    /** Liest alle Register und schreibt die Variablen. */
    public function Update(): bool
    {
        $r = [];
        $fehlt = [];
        foreach (self::BLOECKE as [$start, $anzahl]) {
            $teil = $this->readRegisters($start, $anzahl);
            if ($teil === null || count($teil) < $anzahl) {
                $fehlt[] = $start;
            }
            $r += $teil ?? [];
        }

        // Ohne Zustand und Gesamtertrag nichts schreiben - lieber stehen lassen als Unsinn.
        if (!isset($r[30201], $r[30529])) {
            $this->SetValue('VERBINDUNG', false);
            $this->SendDebug('Update', 'Kernregister nicht lesbar', 0);
            if (time() - (int) $this->GetValue('STAND') > self::LEISTUNG_VERFALL) {
                $this->leistungenNull();
            }
            return false;
        }
        if ($fehlt !== []) {
            $this->SendDebug('Update', 'Bloecke unvollstaendig: ' . implode(', ', $fehlt), 0);
        }

        $this->writeValues($r);
        $this->SetValue('STAND', time());
        $this->SetValue('VERBINDUNG', true);
        return true;
    }

    /** Fuer "Verbindung testen" (libs/VerbindungKette.php). */
    private function hinweisOhneAntwort(): string
    {
        return 'Ist der Modbus-TCP-Server im Wechselrichter eingeschaltet, stimmen Adresse, Port und Unit-ID (meist 3)?';
    }

    // ===================== Modbus ueber das Gateway =====================

    /** Liest Holding-Register (Funktion 3). Gibt [Adresse => Wert] oder null. */
    private function readRegisters(int $start, int $anzahl): ?array
    {
        $daten = $this->sendModbus(3, $start, $anzahl);
        if ($daten === null) {
            return null;
        }
        $reg = [];
        for ($i = 0; $i + 1 < strlen($daten) && intdiv($i, 2) < $anzahl; $i += 2) {
            $reg[$start + intdiv($i, 2)] = (ord($daten[$i]) << 8) | ord($daten[$i + 1]);
        }
        return $reg;
    }

    /**
     * Eine Leseanfrage ans ModBus Gateway. Gibt die Registerdaten ohne
     * Funktionscode und Byteanzahl zurueck oder null bei Fehler.
     */
    private function sendModbus(int $funktion, int $adresse, int $anzahl): ?string
    {
        if (!$this->HasActiveParent()) {
            $this->weckeSocket();
            return null;
        }
        $fehler = '';
        set_error_handler(static function (int $nr, string $text) use (&$fehler): bool {
            $fehler = $text;
            return true;
        });
        try {
            $antwort = $this->SendDataToParent(json_encode([
                'DataID'   => self::MODBUS_TX,
                'Function' => $funktion,
                'Address'  => $adresse,
                'Quantity' => $anzahl,
                'Data'     => '',   // nur Lesen; Schreibdaten waeren HEX-kodiert
            ]));
        } catch (Throwable $e) {
            $fehler = $e->getMessage();
            $antwort = false;
        } finally {
            restore_error_handler();
        }
        if (!is_string($antwort) || strlen($antwort) < 2) {
            $this->SendDebug('Modbus', sprintf('F%d %d/%d: %s', $funktion, $adresse, $anzahl, $fehler ?: 'keine Antwort'), 0);
            return null;
        }
        // Ausnahme-Antwort: Bit 0x80 im Funktionscode, danach der Fehlercode.
        if (ord($antwort[0]) & 0x80) {
            $this->SendDebug('Modbus', sprintf('F%d %d/%d: Ausnahme %d', $funktion, $adresse, $anzahl, ord($antwort[1])), 0);
            return null;
        }
        // Die Antwort ist binaer: Funktionscode, Byteanzahl, dann die Daten.
        return substr($antwort, 2);
    }

    // ===================== Auswertung =====================

    private function writeValues(array $r): void
    {
        $teile = static fn (?int $w, float $f): ?float => $w === null ? null : round($w / $f, 3);
        // Leistungen: NaN heisst "nichts" (Eigenheit 3), also 0.
        $leistung = static fn (?int $w): int => $w ?? 0;

        // --- Status ---
        $zustand = self::u32($r, 30201);
        $this->setIf('ZUSTAND', $zustand);
        $this->setIf('NETZRELAIS', self::u32($r, 30217));
        $stoerung = self::u32($r, 30247);
        $this->SetValue('STOERUNG', $zustand === 35 || ($stoerung !== null && $stoerung !== 0 && $stoerung !== 886));
        $this->SetValue('STOERCODE', ($stoerung === null || $stoerung === 0 || $stoerung === 886) ? 0 : $stoerung);
        $this->setIf('R_ISO', $teile(self::u32($r, 30225), 1000));

        // --- Leistung ---
        $this->SetValue('P_AC', $leistung(self::i32($r, 30775)));
        $pa = $leistung(self::i32($r, 30773));
        $pb = $leistung(self::i32($r, 30961));
        $this->SetValue('P_DC_A', $pa);
        $this->SetValue('P_DC_B', $pb);
        $this->SetValue('P_DC', $pa + $pb);
        $this->SetValue('U_DC_A', $teile(self::i32($r, 30771), 100) ?? 0.0);
        $this->SetValue('U_DC_B', $teile(self::i32($r, 30959), 100) ?? 0.0);
        $this->SetValue('I_DC_A', $teile(self::i32($r, 30769), 1000) ?? 0.0);
        $this->SetValue('I_DC_B', $teile(self::i32($r, 30957), 1000) ?? 0.0);
        foreach ([1, 2, 3] as $n) {
            $this->SetValue("P_L$n", $leistung(self::i32($r, 30775 + 2 * $n)));
            $this->setIf("U_L$n", $teile(self::u32($r, 30781 + 2 * $n), 100));
            $this->SetValue("I_L$n", $teile(self::u32($r, 30975 + 2 * $n), 1000) ?? 0.0);
        }
        $this->setIf('FREQ', $teile(self::u32($r, 30803), 100));
        $this->setIf('TEMP', $teile(self::i32($r, 30953), 10));

        // --- Energie ---
        // Gesamtertrag nie auf 0 setzen: Eine 0 ist immer ein Lesefehler, und
        // das Archiv zaehlt sonst den ganzen Stand neu.
        $gesamt = self::u32($r, 30529);
        if ($gesamt !== null && $gesamt > 0) {
            $this->SetValue('E_GESAMT', $gesamt / 1000.0);
        }
        $this->setIf('E_HEUTE', $teile(self::u32($r, 30535), 1000));

        // --- Geraet ---
        $this->setIf('TYP', self::u32($r, 30053));
        $fw = self::u32($r, 30059);
        if ($fw !== null) {
            $this->SetValue('FIRMWARE', self::firmware($fw));
        }
        $this->setIf('P_NENN', self::u32($r, 30231));
        $this->setIf('P_GRENZE', self::u32($r, 30837));
    }

    /** Bei Verbindungsverlust: Leistungen auf 0, damit Bilanzen nicht alte Werte fortschreiben. */
    private function leistungenNull(): void
    {
        foreach (['P_AC', 'P_DC', 'P_DC_A', 'P_DC_B', 'P_L1', 'P_L2', 'P_L3'] as $ident) {
            if ($this->GetValue($ident) !== 0) {
                $this->SetValue($ident, 0);
            }
        }
    }

    // ===================== Variablen =====================

    private function registerVariables(): void
    {
        $pos = 0;
        $v = function (string $ident, string $name, int $typ, array $darstellung) use (&$pos): void {
            $pos += 10;
            $this->registriereVariable($ident, $name, $typ, $darstellung, $pos);
        };
        $bool = VARIABLETYPE_BOOLEAN;
        $int = VARIABLETYPE_INTEGER;
        $float = VARIABLETYPE_FLOAT;
        $text = VARIABLETYPE_STRING;

        $nenn = 0.0;
        $nennId = @IPS_GetObjectIDByIdent('P_NENN', $this->InstanceID);
        if ($nennId) {
            $nenn = (float) GetValue($nennId);
        }
        $pMax = $nenn > 0 ? $nenn : 10000.0;

        // Vorlagen von IP-Symcon. Leistungen zeigt die Vorlage ab 1000 W in kW.
        $leistung = static fn (string $icon, float $max = 0.0): array => self::pVorlage(
            VARIABLE_TEMPLATE_VALUE_PRESENTATION_POWER, ['ICON' => $icon, 'MIN' => 0, 'MAX' => $max]);
        $spannung = static fn (float $min, float $max): array => self::pVorlage(
            VARIABLE_TEMPLATE_VALUE_PRESENTATION_VOLTAGE, ['MIN' => $min, 'MAX' => $max]);
        $strom = static fn (): array => self::pVorlage(
            VARIABLE_TEMPLATE_VALUE_PRESENTATION_CURRENT, ['MIN' => 0, 'MAX' => 20]);

        // Status
        $v('VERBINDUNG', 'Verbindung', $bool, self::pBool('getrennt', 'verbunden', 'network-wired'));
        $v('STAND', 'Letzte Aktualisierung', $int, self::pZeit());
        $v('ZUSTAND', 'Betriebszustand', $int, self::pAufz([35 => 'Fehler', 303 => 'Aus', 307 => 'Ok', 455 => 'Warnung'], 'circle-info'));
        $v('NETZRELAIS', 'Netzrelais', $int, self::pAufz([51 => 'geschlossen', 311 => 'offen'], 'utility-pole'));
        $v('STOERUNG', 'Störung', $bool, self::pVorlage(VARIABLE_TEMPLATE_VALUE_PRESENTATION_FAULT));
        $v('STOERCODE', 'Störungscode', $int, self::pAufz([0 => 'keiner'], 'triangle-exclamation'));
        $v('R_ISO', 'Isolationswiderstand', $float, self::pWert(' kΩ', 0, 'omega'));

        // Leistung
        $v('P_AC', 'AC-Leistung', $int, $leistung('solar-panel', $pMax));
        $v('P_DC', 'DC-Leistung', $int, $leistung('solar-panel', $pMax));
        foreach (['A', 'B'] as $s) {
            $v("P_DC_$s", "String $s Leistung", $int, $leistung('solar-panel', $pMax));
            $v("U_DC_$s", "String $s Spannung", $float, $spannung(0, 1000));
            $v("I_DC_$s", "String $s Strom", $float, $strom());
        }
        foreach ([1, 2, 3] as $n) {
            $v("P_L$n", "Leistung L$n", $int, $leistung('bolt', $pMax / 3));
            $v("U_L$n", "Spannung L$n", $float, $spannung(200, 260));
            $v("I_L$n", "Strom L$n", $float, $strom());
        }
        $v('FREQ', 'Netzfrequenz', $float, self::pVorlage(VARIABLE_TEMPLATE_VALUE_PRESENTATION_FREQUENCY, ['ICON' => 'wave-sine', 'MIN' => 45, 'MAX' => 55]));
        $v('TEMP', 'Innentemperatur', $float, self::pWert(' °C', 1, 'temperature-half', -20, 90));

        // Energie. Eigene Darstellung: Die Vorlage "Energie" rechnet in Wh,
        // die Zaehler hier stehen in kWh.
        $v('E_HEUTE', 'Ertrag heute', $float, self::pWert(' kWh', 2, 'solar-panel', 0, 80));
        $v('E_GESAMT', 'Ertrag gesamt', $float, self::pWert(' kWh', 2, 'meter-bolt'));

        // Geraet
        $v('TYP', 'Gerätetyp', $int, self::pWert('', 0, 'circle-info'));
        $v('FIRMWARE', 'Firmware', $text, self::pText('microchip'));
        $v('P_NENN', 'Nennleistung', $int, $leistung('bolt'));
        $v('P_GRENZE', 'Wirkleistungsgrenze', $int, $leistung('gauge-max'));
    }

    private function setIf(string $ident, mixed $wert): void
    {
        if ($wert !== null) {
            $this->SetValue($ident, $wert);
        }
    }

    // ===================== Umrechnungen =====================

    /** U32 mit hohem Wort zuerst; NaN (0xFFFFFFFF, ENUM 0xFFFFFD) = null. */
    private static function u32(array $r, int $a): ?int
    {
        if (!isset($r[$a], $r[$a + 1])) {
            return null;
        }
        $v = ($r[$a] << 16) | $r[$a + 1];
        return ($v === 0xFFFFFFFF || $v === 0xFFFFFD) ? null : $v;
    }

    /** S32 mit hohem Wort zuerst; NaN (0x80000000) = null. */
    private static function i32(array $r, int $a): ?int
    {
        if (!isset($r[$a], $r[$a + 1])) {
            return null;
        }
        $v = ($r[$a] << 16) | $r[$a + 1];
        if ($v === 0x80000000) {
            return null;
        }
        return $v >= 0x80000000 ? $v - 0x100000000 : $v;
    }

    /** Firmware 30059: Haupt- und Nebenversion BCD, Build binaer, Art als Buchstabe. */
    private static function firmware(int $w): string
    {
        $bcd = static fn (int $b): int => ($b >> 4) * 10 + ($b & 0x0F);
        $art = ['N', 'E', 'A', 'B', 'R', 'S'][$w & 0xFF] ?? (string) ($w & 0xFF);
        return sprintf('%d.%d.%d.%s', $bcd(($w >> 24) & 0xFF), $bcd(($w >> 16) & 0xFF), ($w >> 8) & 0xFF, $art);
    }
}
