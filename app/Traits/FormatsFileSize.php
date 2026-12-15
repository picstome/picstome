<?php

namespace App\Traits;

trait FormatsFileSize
{
    public function formatFileSize(int $bytes, int $precision = 2): string
    {
        if ($bytes == 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $unitIndex = floor(log($bytes, 1024));
        $unitIndex = min($unitIndex, count($units) - 1);
        $size = round($bytes / pow(1024, $unitIndex), $precision);

        return $size.' '.$units[$unitIndex];
    }

    public function formatFileSizePair(int $used, int $total, int $precision = 2): string
    {
        $usedFormatted = $this->formatFileSize($used, $precision);
        $totalFormatted = $this->formatFileSize($total, $precision);

        [$usedValue, $usedUnit] = explode(' ', $usedFormatted, 2);
        [$totalValue, $totalUnit] = explode(' ', $totalFormatted, 2);

        if ($usedUnit === $totalUnit) {
            return $usedValue.'/'.$totalValue.' '.$totalUnit;
        }

        return $usedFormatted.'/'.$totalFormatted;
    }
}
