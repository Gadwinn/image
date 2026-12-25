<?php

declare(strict_types=1);

namespace G\Image\Driver;

use G\Image\Enum\Format;
use G\Image\Exception\ImageLimitExceededException;
use G\Image\Exception\ImageLoadException;
use G\Image\Exception\InvalidImageArgumentException;

/**
 * Argument checks shared by the bundled drivers.
 *
 * @internal
 */
trait ValidatesInput
{
    /** Largest side GD and ImageMagick can represent (32-bit integer). */
    private const MAX_DIMENSION = 0x7FFFFFFF;

    /** Quality range of the lossy encoders (JPEG, WebP, AVIF, HEIC). */
    private const QUALITY_MIN = 1;
    private const QUALITY_MAX = 100;

    /** Compression range of the PNG encoder. */
    private const PNG_COMPRESSION_MIN = 0;
    private const PNG_COMPRESSION_MAX = 9;

    /** Compression flag of the BMP encoder (0 = none, 1 = RLE). */
    private const BMP_COMPRESSION_MIN = 0;
    private const BMP_COMPRESSION_MAX = 1;

    /** Signature => format, for the formats recognised by their first bytes. */
    private const SIGNATURES = [
        "\xFF\xD8\xFF"                          => Format::JPEG,
        "\x89PNG\r\n\x1A\n"                     => Format::PNG,
        'GIF87a'                                => Format::GIF,
        'GIF89a'                                => Format::GIF,
        'BM'                                    => Format::BMP,
        "II*\x00"                               => Format::TIFF, // little-endian
        "MM\x00*"                               => Format::TIFF, // big-endian
        "\xFF\x0A"                              => Format::JXL,  // naked codestream
        "\x00\x00\x00\x0CJXL \x0D\x0A\x87\x0A"  => Format::JXL,  // ISO BMFF container
    ];

    /** WebP: "RIFF", 4 size bytes, then "WEBP". */
    private const WEBP_PATTERN = '/\ARIFF.{4}WEBP/s';

    /** ISO base media file format: 4 size bytes, "ftyp", then the brand. */
    private const FTYP_PATTERN = '/\A.{4}ftyp(.{4})/s';

    /** Brands telling nothing about the codec, given by the compatible brands that follow. */
    private const GENERIC_BRANDS = ['mif1', 'msf1'];

    /** First of the compatible brands: size, "ftyp", major brand, minor version. */
    private const COMPATIBLE_BRANDS_OFFSET = 16;

    private const BRAND_LENGTH = 4;

    /** Brands of still images and image sequences; the others are videos, camera RAW files... */
    private const BRANDS = [
        'avif' => Format::AVIF,
        'avis' => Format::AVIF,
        'heic' => Format::HEIC,
        'heix' => Format::HEIC,
        'heim' => Format::HEIC,
        'heis' => Format::HEIC,
        'hevc' => Format::HEIC,
        'hevx' => Format::HEIC,
        'mif1' => Format::HEIC,
        'msf1' => Format::HEIC,
    ];

    /**
     * @throws InvalidImageArgumentException When $quality is outside [$min, $max].
     */
    private function assertQuality(?int $quality, int $min, int $max, string $format): void
    {
        if ($quality !== null && ($quality < $min || $quality > $max)) {
            throw new InvalidImageArgumentException(
                sprintf('%s quality must be between %d and %d, %d given.', $format, $min, $max, $quality)
            );
        }
    }

    private function assertLossyQuality(?int $quality, string $format): void
    {
        $this->assertQuality($quality, self::QUALITY_MIN, self::QUALITY_MAX, $format);
    }

    private function assertPngCompression(?int $quality): void
    {
        $this->assertQuality($quality, self::PNG_COMPRESSION_MIN, self::PNG_COMPRESSION_MAX, 'PNG');
    }

    private function assertBmpCompression(?int $quality): void
    {
        $this->assertQuality($quality, self::BMP_COMPRESSION_MIN, self::BMP_COMPRESSION_MAX, 'BMP');
    }

    /**
     * Format of the data according to its first bytes; anything else is refused.
     *
     * A decoder such as ImageMagick picks its coder from the content itself:
     * without this check, an SVG, MVG, MSL or "text:" payload uploaded under
     * an image name would reach coders able to read local files or fetch
     * URLs. Accepted: JPEG, PNG, GIF, WebP, BMP, TIFF, JPEG XL, AVIF and HEIC.
     *
     * @throws ImageLoadException When the signature is not recognised.
     */
    private function detectSignature(string $data): Format
    {
        foreach (self::SIGNATURES as $signature => $format) {
            if (str_starts_with($data, $signature)) {
                return $format;
            }
        }

        if (preg_match(self::WEBP_PATTERN, $data) === 1) {
            return Format::WEBP;
        }

        if (preg_match(self::FTYP_PATTERN, $data, $match) === 1 && isset(self::BRANDS[$match[1]])) {
            return in_array($match[1], self::GENERIC_BRANDS, true) && $this->isAvifCompatible($data)
                ? Format::AVIF
                : self::BRANDS[$match[1]];
        }
        throw new ImageLoadException(
            'The data is not a supported raster image (JPEG, PNG, GIF, WebP, BMP, TIFF, JPEG XL, AVIF or HEIC).'
        );
    }

    private function isAvifCompatible(string $data): bool
    {
        $length = (int) hexdec(bin2hex(substr($data, 0, self::BRAND_LENGTH))) - self::COMPATIBLE_BRANDS_OFFSET;
        $brands = str_split(substr($data, self::COMPATIBLE_BRANDS_OFFSET, max(0, $length)), self::BRAND_LENGTH);

        return array_intersect($brands, ['avif', 'avis']) !== [];
    }

    /**
     * @param float $pixelCount A float: the product of two dimensions may exceed PHP_INT_MAX.
     *
     * @throws ImageLimitExceededException When the limit is exceeded.
     */
    private function assertPixelCount(float $pixelCount, ?int $limit): void
    {
        if ($limit !== null && $pixelCount > $limit) {
            throw new ImageLimitExceededException(
                $pixelCount < PHP_INT_MAX ? (int) $pixelCount : PHP_INT_MAX,
                $limit,
            );
        }
    }

    /**
     * Dimensions wanted by resize(): a missing one follows the aspect ratio.
     * Without upscaling, a derived size never exceeds the one of the source.
     *
     * @param int<1, max>|null $width
     * @param int<1, max>|null $height
     *
     * @return array{int<1, max>, int<1, max>}
     */
    private function targetSize(?int $width, ?int $height, int $sourceWidth, int $sourceHeight, bool $upscale): array
    {
        if ($width !== null && $height !== null) {
            return [$width, $height];
        }

        $ratio = $width !== null ? $width / $sourceWidth : (int) $height / $sourceHeight;
        if (!$upscale) {
            $ratio = min($ratio, 1.0);
        }

        return [$this->toDimension($sourceWidth * $ratio), $this->toDimension($sourceHeight * $ratio)];
    }

    /**
     * Dimensions of the box containing a rotated image.
     *
     * @return array{int<1, max>, int<1, max>}
     */
    private function rotatedSize(int $width, int $height, float $angle): array
    {
        $cos = abs(cos(deg2rad($angle)));
        $sin = abs(sin(deg2rad($angle)));

        return [
            $this->toDimension($width * $cos + $height * $sin),
            $this->toDimension($width * $sin + $height * $cos),
        ];
    }

    /**
     * @return int<1, max>
     *
     * @throws InvalidImageArgumentException When no image can be that large.
     */
    private function toDimension(float $value): int
    {
        if ($value > self::MAX_DIMENSION) {
            throw new InvalidImageArgumentException('The resulting dimensions are too large.');
        }

        return max(1, (int) round($value));
    }
}
