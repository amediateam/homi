<?php

namespace App\Services\Photos;

use Intervention\Image\Interfaces\ImageInterface;

final class PhotoFingerprint
{
    /** One byte per row, with a set bit for each increase in brightness to the right. */
    public function hash(#[\SensitiveParameter] ImageInterface $image): string
    {
        $sample = (clone $image)->resize(9, 8)->grayscale();
        $hash = '';

        for ($y = 0; $y < 8; $y++) {
            $row = 0;
            $left = $sample->colorAt(0, $y)->channels()[0]->value();
            for ($x = 1; $x < 9; $x++) {
                $right = $sample->colorAt($x, $y)->channels()[0]->value();
                $row = ($row << 1) | (int) ($right > $left);
                $left = $right;
            }
            $hash .= sprintf('%02x', $row);
        }

        return $hash;
    }
}
