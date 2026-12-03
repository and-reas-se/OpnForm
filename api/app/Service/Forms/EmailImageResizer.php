<?php

namespace App\Service\Forms;

use Imagick;

/**
 * Downscales uploaded photos before they are embedded inline in submission notification emails.
 *
 * Fork patch: full-size phone photos (several MB each, base64-inflated by a third) pushed
 * notification emails past the SES 10 MB message limit, so they were lost. The email embeds a
 * small JPEG preview; the surrounding link still points at the original upload. Kept in its own
 * file so the patch on top of upstream OpnForm stays small.
 *
 * Imagick (rather than GD) is used because it decodes HEIC/HEIF, which some phones produce, and
 * applies EXIF orientation, without which phone photos come out rotated.
 */
class EmailImageResizer
{
    // Twice a typical 600px email body width, so previews stay sharp on high-DPI screens.
    private const MAX_DIMENSION = 1200;
    private const JPEG_QUALITY = 80;
    // Guards worker memory against decompression bombs from public uploads. 64 MP still covers
    // full-resolution 48/50 MP phone cameras.
    private const MAX_SOURCE_PIXELS = 64_000_000;

    /**
     * Returns the image re-encoded as a JPEG no larger than MAX_DIMENSION on either side, or
     * null if the source has too many pixels to decode safely.
     */
    public static function resize(string $contents): ?string
    {
        $probe = new Imagick();
        $probe->pingImageBlob($contents);
        if ($probe->getImageWidth() * $probe->getImageHeight() > self::MAX_SOURCE_PIXELS) {
            logger()->warning('Not embedding email image: too many pixels', [
                'width' => $probe->getImageWidth(),
                'height' => $probe->getImageHeight(),
                'limit_pixels' => self::MAX_SOURCE_PIXELS,
            ]);
            return null;
        }

        $image = new Imagick();
        // Lets libjpeg decode large JPEGs at a reduced scale, saving memory and time. Other
        // formats ignore it.
        $image->setOption('jpeg:size', self::MAX_DIMENSION . 'x' . self::MAX_DIMENSION);
        $image->readImageBlob($contents);
        $image->autoOrient();
        if (max($image->getImageWidth(), $image->getImageHeight()) > self::MAX_DIMENSION) {
            $image->thumbnailImage(self::MAX_DIMENSION, self::MAX_DIMENSION, true);
        }
        // Also drops EXIF metadata such as GPS location; the original upload keeps it.
        $image->stripImage();
        $image->setImageFormat('jpeg');
        $image->setImageCompressionQuality(self::JPEG_QUALITY);

        return $image->getImageBlob();
    }
}
