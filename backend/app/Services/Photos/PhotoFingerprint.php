<?php

namespace App\Services\Photos;

use Intervention\Image\Interfaces\ImageInterface;

final class PhotoFingerprint
{
    /** Fewer set (or unset) bits than this say nothing: a wall, a sky, a blank card. */
    private const int DETAIL = 8;

    /**
     * One byte per row, with a set bit for each increase in brightness to the right; `null` for a picture too plain to
     * be told from another plain one.
     */
    public function hash(#[\SensitiveParameter] ImageInterface $image): ?string
    {
        $sample = (clone $image)->resize(9, 8)->grayscale();
        $hash = '';
        $set = 0;

        for ($y = 0; $y < 8; $y++) {
            $row = 0;
            $left = $sample->colorAt(0, $y)->channels()[0]->value();
            for ($x = 1; $x < 9; $x++) {
                $right = $sample->colorAt($x, $y)->channels()[0]->value();
                $row = ($row << 1) | (int) ($right > $left);
                $set += (int) ($right > $left);
                $left = $right;
            }
            $hash .= sprintf('%02x', $row);
        }

        return $set < self::DETAIL || $set > 64 - self::DETAIL ? null : $hash;
    }
}
