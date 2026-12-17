<?php

declare(strict_types=1);

class GEDAD_WSENS extends IPSModule
{
    public function Create()
    {
        // Never delete this line!
        parent::Create();

        $this->RegisterVariableFloat('Temperature', 'Temperature', '~Temperature', 10);
        $this->RegisterVariableInteger('Humidity', 'Humidity', '~Humidity', 20);
        $this->RegisterVariableInteger('AirQualityIndex', 'Air Quality Index', '', 30);
        $this->RegisterVariableInteger('CO2', 'CO2', '~Occurrence.CO2', 40);
        $this->RegisterVariableFloat('DuePoint', 'DuePoint', '~Temperature', 50);

        $this->RegisterVariableFloat('MoldRisk', 'MoldRisk', '~Temperature', 60);
        $this->RegisterVariableBoolean('MoldAlert', 'MoldAlert', '~Alert', 70);

        $this->RegisterVariableInteger('WhiteLightIntensity', 'WhiteLightIntensity', '~Illumination', 90);

        $this->RegisterPropertyInteger('UpdateInterval', 60);
        $this->RegisterPropertyString('IPAddress', '192.168.178.1');

        $this->RegisterTimer(
            'UpdateSensorData',
            $this->ReadPropertyInteger('UpdateInterval') * 1000,
            'WSENS_UpdateResult(' . $this->InstanceID . ');'
        );
    }

    public function ApplyChanges()
    {
        // Never delete this line!
        parent::ApplyChanges();

        $this->SetSummary($this->ReadPropertyString('IPAddress'));
        $this->SetTimerInterval('UpdateSensorData', $this->ReadPropertyInteger('UpdateInterval') * 1000);
        $this->UpdateResult();
    }

    public function UpdateResult()
    {
        $ipAddress = trim($this->ReadPropertyString('IPAddress'));
        $url = 'http://' . $ipAddress . '/JSON';

        $context = stream_context_create([
            'http' => [
                'method'  => 'GET',
                'timeout' => 3.0,
            ],
        ]);

        $rawData = @file_get_contents($url, false, $context);
        if ($rawData === false) {
            $this->SetStatus(200);
            return;
        }

        $data = json_decode($rawData, true);
        if (!is_array($data)) {
            $this->SetStatus(200);
            return;
        }

        $temperature = null;
        if (array_key_exists('Temperatur', $data)) {
            $temperature = (float)$data['Temperatur'];
            $this->SetValue('Temperature', $temperature);
        }

        $humidity = null;
        if (array_key_exists('Luftfeuchtigkeit', $data)) {
            $humidity = (int)$data['Luftfeuchtigkeit'];
            $this->SetValue('Humidity', $humidity);
        }

        if (array_key_exists('Luftqualitaet-Index', $data)) {
            $this->SetValue('AirQualityIndex', (int)$data['Luftqualitaet-Index']);
        }

        if (array_key_exists('CO2', $data)) {
            $this->SetValue('CO2', (int)$data['CO2']);
        }

        if (array_key_exists('Intensitaet-Weiss', $data)) {
            $this->SetValue('WhiteLightIntensity', (int)$data['Intensitaet-Weiss']);
        }

        if ($temperature !== null && $humidity !== null && $humidity > 0) {
            $dewPoint = $this->CalculateDuePoint($humidity, $temperature);
            $this->SetValue('DuePoint', $dewPoint);
            $this->SetValue('MoldRisk', $this->CalculateMoldRiskFromDewPoint($dewPoint, $temperature));
        }

        $this->SetStatus(102);
    }

    public function CalculateDuePoint(int $humidity, float $temperature): float
    {
        // Source: https://www.wetterochs.de/wetter/feuchte.html
        if ($temperature >= 0) {
            $a = 7.5;
            $b = 237.3;
        } else {
            $a = 7.6;
            $b = 240.7;
        }

        $sdd = function (float $temp) use ($a, $b): float {
            $value = 6.1078 * pow(10, (($a * $temp) / ($b + $temp)));
            $this->SendDebug('Saettigungsdampfdruck', $value . ' hPa', 0);
            return $value;
        };

        $dd = function (int $hum, float $temp) use ($sdd): float {
            $value = ($hum / 100) * $sdd($temp);
            $this->SendDebug('Dampfdruck', $value . ' hPa', 0);
            return $value;
        };

        $v = function (int $hum, float $temp) use ($dd): float {
            return log10($dd($hum, $temp) / 6.1078);
        };

        $vVal = $v($humidity, $temperature);
        return ($b * $vVal) / ($a - $vVal);
    }

    private function CalculateMoldRiskFromDewPoint(float $dewPoint, float $temperature): float
    {
        // Source: https://sicherheitsingenieur.nrw/rechner/taupunkt-berechnen-schimmelgefahr/
        $moldPoint = $dewPoint + 3.3;
        $this->SetAlert($moldPoint, $temperature);

        return $moldPoint;
    }

    private function SetAlert(float $moldPoint, float $temperature): void
    {
        $alert = (bool)$this->GetValue('MoldAlert');

        $this->SendDebug('AlertValue', $alert, 0);
        $this->SendDebug('Moldpoint', $moldPoint, 0);
        $this->SendDebug('Temperature', $temperature, 0);

        if (!$alert && ($moldPoint >= $temperature)) {
            $this->SetValue('MoldAlert', true);
        } elseif ($alert && (($moldPoint + 1) < $temperature)) {
            $this->SetValue('MoldAlert', false);
        }
    }
}
