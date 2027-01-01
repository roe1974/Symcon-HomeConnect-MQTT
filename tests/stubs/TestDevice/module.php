<?php

require_once __DIR__ . '/../../../HomeConnectMQTTDevice/module.php';

// Das Gerätemodul mit vorgebbarer Uhr und lesbaren Timern, nur für die Tests
class TestDevice extends HomeConnectMQTTDevice
{
    public static $uhr = 0;

    protected function Jetzt(): int
    {
        return self::$uhr;
    }

    public function TimerMs(string $name): int
    {
        return $this->GetTimerInterval($name);
    }

    public function Wert(string $ident)
    {
        return @IPS_GetObjectIDByIdent($ident, $this->InstanceID) ? $this->GetValue($ident) : null;
    }

    // Symcon-Neustart nachstellen: Puffer sind weg, Attribute bleiben
    public function PufferLeeren(): void
    {
        foreach (['State', 'Pending', 'Hold'] as $p) {
            $this->SetBuffer($p, '');
        }
    }
}
