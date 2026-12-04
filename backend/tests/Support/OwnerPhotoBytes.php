<?php

namespace Tests\Support;

use GdImage;
use RuntimeException;

/**
 * Image bytes for the owner photo tests (WP-84): a JPEG carrying an EXIF block with a description and a GPS IFD (the
 * leak of LB-APP-061), and plain JPEG, PNG, WebP and GIF canvases drawn with GD.
 */
final class OwnerPhotoBytes
{
    /** The description written into the EXIF block; a stored original must not contain it. */
    public const string EXIF_MARKER = 'HOMI-EXIF-MARKER-41.28512';

    public static function jpeg(int $width = 640, int $height = 480, int $seed = 1): string
    {
        return self::draw($width, $height, $seed, fn (GdImage $image) => imagejpeg($image, null, 90));
    }

    public static function png(int $width = 320, int $height = 240, int $seed = 2): string
    {
        return self::draw($width, $height, $seed, fn (GdImage $image) => imagepng($image));
    }

    public static function webp(int $width = 320, int $height = 240, int $seed = 3): string
    {
        return self::draw($width, $height, $seed, fn (GdImage $image) => imagewebp($image, null, 80));
    }

    public static function gif(int $width = 64, int $height = 64): string
    {
        return self::draw($width, $height, 4, fn (GdImage $image) => imagegif($image));
    }

    /** A JPEG with an APP1 EXIF segment: IFD0 with `ImageDescription` and a GPS IFD with `GPSLatitudeRef` = N. */
    public static function jpegWithExif(int $width = 640, int $height = 480): string
    {
        $jpeg = self::jpeg($width, $height, 7);
        $description = self::EXIF_MARKER."\0";
        $descriptionOffset = 8 + 2 + 2 * 12 + 4;
        $gpsOffset = $descriptionOffset + strlen($description) + (strlen($description) % 2);
        $tiff = "MM\x00\x2A".pack('N', 8)
            .pack('n', 2)
            .pack('nnNN', 0x010E, 2, strlen($description), $descriptionOffset)
            .pack('nnNN', 0x8825, 4, 1, $gpsOffset)
            .pack('N', 0)
            .str_pad($description, strlen($description) + (strlen($description) % 2), "\0")
            .pack('n', 1)
            .pack('nnN', 0x0001, 2, 2)."N\0\0\0"
            .pack('N', 0);
        $segment = "Exif\0\0".$tiff;

        return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($segment) + 2).$segment.substr($jpeg, 2);
    }

    /** @param  callable(GdImage): mixed  $encode */
    private static function draw(int $width, int $height, int $seed, callable $encode): string
    {
        $image = imagecreatetruecolor($width, $height) ?: throw new RuntimeException('GD could not create a canvas.');
        mt_srand($seed);

        for ($i = 0; $i < 12; $i++) {
            $colour = (int) imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
            imagefilledrectangle($image, mt_rand(0, $width - 1), mt_rand(0, $height - 1), mt_rand(0, $width - 1), mt_rand(0, $height - 1), $colour);
        }

        ob_start();
        $encode($image);

        return (string) ob_get_clean();
    }
}
