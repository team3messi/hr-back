<?php

declare(strict_types=1);

namespace Modules\Complaints\Services;

use Modules\Complaints\Models\Complaint;
use RuntimeException;

/**
 * H-19 (P-B03): a complaint's number is a RANDOM reference (CMP-XXXX-XXXX, 8 characters from a 32-symbol alphabet
 * without look-alikes), not a gapless counter: two numbers reveal neither the order of filing nor how many complaints
 * (of any level) were filed in between. Unique; regenerated on the rare collision.
 */
final class ComplaintNumber
{
    private const string ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public function next(): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = '';

            for ($i = 0; $i < 8; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }

            $number = 'CMP-'.substr($code, 0, 4).'-'.substr($code, 4);

            if (! Complaint::query()->where('number', $number)->exists()) {
                return $number;
            }
        }

        throw new RuntimeException('Could not generate a unique complaint number.');
    }
}
