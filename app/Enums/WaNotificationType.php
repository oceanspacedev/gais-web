<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum WaNotificationType: string implements HasLabel
{
    case Rent = 'RENT';
    case Insurance = 'INSURANCE';
    case VehicleInsurance = 'VEHICLE_INSURANCE';
    case RequestCutoff = 'REQUEST_SETTING';
    case ProblemReport = 'PROBLEM_REPORT';
    case Test = 'TEST';

    public function label(): string
    {
        return match ($this) {
            self::Rent => 'Sewa',
            self::Insurance => 'Asuransi Bangunan',
            self::VehicleInsurance => 'Asuransi Kendaraan',
            self::RequestCutoff => 'Cutoff Pengajuan',
            self::ProblemReport => 'Laporan Gangguan',
            self::Test => 'Uji Kirim',
        };
    }

    public function getLabel(): string
    {
        return $this->label();
    }
}
