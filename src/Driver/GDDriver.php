<?php

declare(strict_types=1);

namespace G\Image\Driver;

use G\Image\Color\Color;
use G\Image\Enum\Fit;
use G\Image\Enum\Flip;
use G\Image\Enum\Format;
use G\Image\Enum\Position;
use G\Image\Exception\ImageLimitExceededException;
use G\Image\Exception\ImageLoadException;
use G\Image\Exception\ImageSaveException;
use G\Image\Exception\InvalidImageArgumentException;
use G\Image\Exception\UnsupportedFormatException;
use G\Image\Exception\UnsupportedOperationException;
use G\Image\ImageInterface;
use G\Image\Io\OutputInterface;
use GdImage;
use Psr\Http\Message\StreamInterface;

/**
 * GD-based image driver.
 *
 * Implements the full {@see DriverInterface} contract using PHP's built-in GD
 * extension (`ext-gd`).
 *
 * Supported formats: JPEG, PNG, GIF, WebP (if compiled), AVIF (PHP 8.1+), BMP (PHP 7.2+).
 * Not supported: TIFF, HEIC, JXL (throw {@see UnsupportedFormatException}).
 * Animation: GD only handles single frames; multi-frame methods throw
 * {@see UnsupportedOperationException}.
 * EXIF: readable for JPEG on load; writing throws {@see UnsupportedOperationException}.
 */
final class GDDriver implements DriverInterface, DriverAvailabilityInterface
{
    use CapturesNativeWarnings;
    use ValidatesInput;
    use WritesOutput;

    // ─── GD alpha (0 = opaque, 127 = transparent) ─────────────────────────────
    private const GD_ALPHA_TRANSPARENT = 127;

    // ─── True colour pixel: alpha in the high byte, then RGB ──────────────────
    private const GD_ALPHA_SHIFT = 24;
    private const RED_SHIFT      = 16;
    private const GREEN_SHIFT    =  8;
    private const GD_RGB_MASK    = 0xFFFFFF;

    // ─── GIF: one colour out of 256 stands for the transparent pixels ─────────
    private const GIF_COLORS          = 255;
    private const GIF_ALPHA_THRESHOLD = 64;

    /** EXIF orientation => clockwise rotation, then mirror, showing the picture upright. */
    private const EXIF_ANGLES = [3 => 180.0, 5 => 90.0, 6 => 90.0, 7 => 90.0, 8 => 270.0];
    private const EXIF_FLIPS  = [
        2 => Flip::HORIZONTAL,
        4 => Flip::VERTICAL,
        5 => Flip::HORIZONTAL,
        7 => Flip::VERTICAL,
    ];
    // ─── Default encoding quality per format ───────────────────────────────────
    private const DEFAULT_QUALITY_JPEG = 85;
    private const DEFAULT_QUALITY_WEBP = 80;
    private const DEFAULT_QUALITY_AVIF = 75;
    private const DEFAULT_QUALITY_PNG  = 6;

    // ─── Filter level range ────────────────────────────────────────────────────
    private const LEVEL_MIN         = -100;
    private const LEVEL_MAX         =  100;
    private const BRIGHTNESS_GD_MAX =  255;

    // ─── Sharpen convolution kernel ────────────────────────────────────────────
    // Kernel: [0,-a,0; -a,1+4a,-a; 0,-a,0] — sums to 1, sharpens with intensity `a`
    private const SHARPEN_SURROUNDING = 4;

    // ─── Sepia colorize tint (GD IMG_FILTER_COLORIZE values) ──────────────────
    private const SEPIA_RED   = 112;
    private const SEPIA_GREEN =  66;
    private const SEPIA_BLUE  =  20;

    // ─── Scale / dimension helpers ─────────────────────────────────────────────
    private const PERCENTAGE_DIVISOR = 100;
    private const CENTER_DIVISOR     =   2;
    private const NO_SCALE           = 1.0;
    // ─── Color channel max ─────────────────────────────────────────────────────
    private const CHANNEL_MAX  = 255;
    private const ALPHA_OPAQUE = 1.0;

    // ─── Built-in bitmap font index range (imagestring/imagefontwidth/height) ─
    private const BUILTIN_FONT_MIN = 1;
    private const BUILTIN_FONT_MAX = 5;

    // ─── Highest Unicode code point representable in ISO-8859-1 ───────────────
    private const LATIN1_MAX_CODEPOINT = 0xFF;

    // ─── Operations supported by this driver ──────────────────────────────────
    private const SUPPORTED_OPERATIONS = [
        'fromBlank',
        'resize', 'scale',
        'crop', 'trim',
        'rotate', 'flip',
        'blur', 'sharpen', 'brightness', 'contrast', 'grayscale', 'negate', 'sepia', 'emboss',
        'toJpeg', 'toPng', 'toWebp', 'toAvif', 'toGif', 'toBmp', 'toFormat',
        'watermark', 'text', 'text.builtinFont', 'rect', 'ellipse', 'line', 'arc',
        'getWidth', 'getHeight', 'getFormat', 'getExif', 'getIptc', 'stripMetadata',
        'getFrameCount', 'getFrames', 'getFrame', 'getFrameDelay', 'getLoopCount',
        'isLoaded', 'copy', 'destroy',
        'supportsFormat', 'supportsOperation', 'getSupportedFormats',
    ];

    // ─── State ─────────────────────────────────────────────────────────────────
    private ?GdImage $image = null;

    private Format $format = Format::JPEG;

    private ?int $quality = null;

    private ?int $maxPixels = null;

    /** @var array<string, mixed> */
    private array $exif = [];

    /** @var array<string, mixed> */
    private array $iptc = [];

    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @throws UnsupportedOperationException When the GD extension is not loaded.
     */
    public function __construct()
    {
        if (!extension_loaded('gd')) {
            throw new UnsupportedOperationException(
                'The GD extension (ext-gd) is required to use GDDriver.'
            );
        }
    }

    public static function isAvailable(): bool
    {
        return extension_loaded('gd');
    }

    // =========================================================================
    // PixelLimitInterface
    // =========================================================================

    public function limitPixels(?int $maxPixels): static
    {
        if ($maxPixels !== null && $maxPixels <= 0) {
            throw new InvalidImageArgumentException(
                'Pixel limit must be a positive integer, or null to disable it.'
            );
        }

        $this->maxPixels = $maxPixels;

        return $this;
    }

    // =========================================================================
    // InputInterface
    // =========================================================================

    public function fromBlank(int $width, int $height, ?Color $background = null): static
    {
        if ($width <= 0 || $height <= 0) {
            throw new InvalidImageArgumentException(
                sprintf('Canvas dimensions must be positive, got %d×%d.', $width, $height)
            );
        }

        $this->assertWithinPixelLimit($width, $height);

        $this->image  = $this->createCanvas($width, $height, $background);
        $this->format  = Format::PNG;
        $this->quality = null;
        $this->exif    = [];
        $this->iptc    = [];
        return $this;
    }

    public function fromFile(string $path): static
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new ImageLoadException(
                sprintf('File not found or not readable: "%s".', $path)
            );
        }

        // Header-only check on the file first: avoids reading a huge file into
        // memory at all when its announced dimensions already violate the limit.
        if ($this->maxPixels !== null) {
            [$info] = $this->captureWarning(static fn () => getimagesize($path));
            if (is_array($info)) {
                $this->assertWithinPixelLimit((int) $info[0], (int) $info[1]);
            }
        }

        [$data, $warning] = $this->captureWarning(static fn () => file_get_contents($path));
        if ($data === false) {
            throw new ImageLoadException(
                sprintf('Failed to read file: "%s".%s', $path, $warning !== null ? ' ' . $warning : '')
            );
        }

        return $this->fromString($data);
    }

    public function fromUrl(string $url): static
    {
        return $this->fromString((new UrlFetcher())->fetch($url));
    }

    public function fromString(string $data): static
    {
        $format = $this->detectSignature($data);
        $image  = $this->decode($data, $format);

        // Assigned last: a failure above leaves the previous image untouched.
        $this->image   = $image;
        $this->format  = $format;
        $this->quality = null;
        $this->exif    = $format === Format::JPEG ? $this->readExif($data) : [];
        $this->iptc    = $this->readIptc($data);
        return $this;
    }

    public function fromBase64(string $data): static
    {
        $decoded = base64_decode($data, strict: true);
        if ($decoded === false) {
            throw new ImageLoadException('Failed to decode base64 image data.');
        }

        return $this->fromString($decoded);
    }

    /**
     * Load an image from a driver-native GdImage instance or a raw binary string.
     *
     * **Format note:** when $blob is a {@see GdImage}, PHP provides no API to
     * recover the original file format from the in-memory pixel buffer.
     * The driver therefore retains whatever format was last set (default:
     * {@see Format::JPEG} on a fresh instance).  If you need a specific output
     * format after loading a raw GdImage, call the relevant conversion method
     * explicitly (e.g. {@see toPng()}, {@see toWebp()}) before any output call.
     *
     * When $blob is a binary string the format is detected automatically from
     * the data headers, matching the behaviour of {@see fromString()}.
     *
     * @param mixed $blob A GdImage instance or a raw binary image string.
     * @return static
     * @throws ImageLoadException When $blob is not a GdImage or a valid image string.
     */
    public function fromBlob(mixed $blob): static
    {
        if ($blob instanceof GdImage) {
            // Already decoded: only the existing dimensions can be checked, the
            // memory allocation (if any) already happened in the caller's code.
            $this->assertWithinPixelLimit(imagesx($blob), imagesy($blob));

            $this->image   = $this->toTrueColor($blob);
            $this->quality = null;
            $this->exif    = [];
            $this->iptc    = [];
            return $this;
        }

        if (is_string($blob)) {
            return $this->fromString($blob);
        }

        throw new ImageLoadException(
            'GDDriver::fromBlob() expects a GdImage instance or a raw binary string.'
        );
    }

    public function fromResource(mixed $resource): static
    {
        if (!is_resource($resource)) {
            throw new ImageLoadException(
                'GDDriver::fromResource() expects a valid PHP stream resource.'
            );
        }

        $data = stream_get_contents($resource);
        if ($data === false) {
            throw new ImageLoadException('Failed to read image data from resource.');
        }

        return $this->fromString($data);
    }

    public function fromStream(StreamInterface $stream): static
    {
        $data = (string) $stream;
        if ($data === '') {
            throw new ImageLoadException('Stream is empty or could not be read.');
        }

        return $this->fromString($data);
    }

    // =========================================================================
    // OutputInterface
    // =========================================================================

    public function save(string $path): static
    {
        $data = $this->toString();
        [$result, $warning] = $this->captureWarning(static fn () => file_put_contents($path, $data));
        if ($result === false) {
            throw new ImageSaveException(
                sprintf(
                    'Failed to write image to: "%s".%s',
                    $path,
                    $warning !== null ? ' ' . $warning : '',
                )
            );
        }

        return $this;
    }

    public function toString(): string
    {
        return $this->encode($this->requireImage(), $this->format, $this->quality);
    }

    public function toBase64(): string
    {
        return base64_encode($this->toString());
    }

    /**
     * Returns the underlying {@see GdImage} resource.
     *
     * Can be passed back to {@see fromBlob()} on another GDDriver instance
     * to share the pixel data without a re-encode/decode round-trip.
     */
    public function toBlob(): mixed
    {
        return $this->requireImage();
    }

    public function toResource(mixed $resource): static
    {
        if (!is_resource($resource)) {
            throw new ImageSaveException(
                'GDDriver::toResource() expects a valid PHP stream resource.'
            );
        }

        $this->writeToResource($resource, $this->toString());

        return $this;
    }

    public function toStream(StreamInterface $stream): static
    {
        $this->writeToStream($stream, $this->toString());

        return $this;
    }

    // =========================================================================
    // ResizableInterface
    // =========================================================================

    public function resize(
        ?int $width,
        ?int $height,
        Fit $fit = Fit::CONTAIN,
        Position $position = Position::MIDDLE_CENTER,
        ?Color $background = null,
        bool $upscale = true,
    ): static {
        if ($width === null && $height === null) {
            throw new InvalidImageArgumentException(
                'At least one of $width or $height must be non-null.'
            );
        }

        if ($width !== null && $width <= 0) {
            throw new InvalidImageArgumentException(
                sprintf('Width must be a positive integer, %d given.', $width)
            );
        }

        if ($height !== null && $height <= 0) {
            throw new InvalidImageArgumentException(
                sprintf('Height must be a positive integer, %d given.', $height)
            );
        }

        $src  = $this->requireImage();
        $srcW = imagesx($src);
        $srcH = imagesy($src);

        [$width, $height] = $this->targetSize($width, $height, $srcW, $srcH, $upscale);
        $this->image = match ($fit) {
            Fit::FILL    => $this->resizeFill($src, $srcW, $srcH, $width, $height, $upscale),
            Fit::COVER   => $this->resizeCover($src, $srcW, $srcH, $width, $height, $position, $upscale),
            Fit::CONTAIN => $this->resizeContain($src, $srcW, $srcH, $width, $height, $background, $upscale),
        };

        return $this;
    }

    public function scale(int $percentage): static
    {
        if ($percentage <= 0) {
            throw new InvalidImageArgumentException(
                sprintf('Scale percentage must be a positive integer, %d given.', $percentage)
            );
        }

        $src  = $this->requireImage();
        $newW = (int) round(imagesx($src) * $percentage / self::PERCENTAGE_DIVISOR);
        $newH = (int) round(imagesy($src) * $percentage / self::PERCENTAGE_DIVISOR);

        if ($newW <= 0 || $newH <= 0) {
            throw new InvalidImageArgumentException(
                'Resulting dimensions after scale are too small (less than 1 pixel).'
            );
        }

        $dst = $this->createCanvas($newW, $newH);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, imagesx($src), imagesy($src));
        $this->image = $dst;

        return $this;
    }

    // =========================================================================
    // CroppableInterface
    // =========================================================================

    public function crop(int $width, int $height, int $x = 0, int $y = 0): static
    {
        if ($width <= 0 || $height <= 0) {
            throw new InvalidImageArgumentException(
                'Crop dimensions must be positive integers.'
            );
        }

        $src  = $this->requireImage();
        $srcW = imagesx($src);
        $srcH = imagesy($src);

        if ($x < 0 || $y < 0 || $x + $width > $srcW || $y + $height > $srcH) {
            throw new InvalidImageArgumentException(
                'Crop region extends beyond the image boundaries.'
            );
        }

        $result = imagecrop($src, ['x' => $x, 'y' => $y, 'width' => $width, 'height' => $height]);
        if ($result === false) {
            throw new ImageLoadException('GD failed to crop the image.');
        }

        $this->image = $result;

        return $this;
    }

    public function trim(int $threshold = 0, Position $corner = Position::TOP_LEFT): static
    {
        if ($threshold < 0 || $threshold > self::CHANNEL_MAX) {
            throw new InvalidImageArgumentException(
                sprintf('Trim threshold must be between 0 and %d.', self::CHANNEL_MAX)
            );
        }

        $src = $this->requireImage();
        $w   = imagesx($src);
        $h   = imagesy($src);

        [$refX, $refY] = $corner->toOffset($w, $h, 1, 1);

        $reference = (int) imagecolorat($src, $refX, $refY);

        $top = 0;
        while ($top < $h && !$this->differsInRow($src, $top, $reference, $threshold)) {
            $top++;
        }

        // Uniform image: nothing to keep, nothing to trim
        if ($top === $h) {
            return $this;
        }

        $bottom = $h - 1;
        while (!$this->differsInRow($src, $bottom, $reference, $threshold)) {
            $bottom--;
        }

        $left  = $w - 1;
        $right = 0;
        for ($py = $top; $py <= $bottom; $py++) {
            for ($px = 0; $px < $left; $px++) {
                if ($this->differs((int) imagecolorat($src, $px, $py), $reference, $threshold)) {
                    $left = $px;
                }
            }

            for ($px = $w - 1; $px > $right; $px--) {
                if ($this->differs((int) imagecolorat($src, $px, $py), $reference, $threshold)) {
                    $right = $px;
                }
            }
        }

        return $this->crop($right - $left + 1, $bottom - $top + 1, $left, $top);
    }

    private function differsInRow(GdImage $image, int $y, int $reference, int $threshold): bool
    {
        for ($x = imagesx($image) - 1; $x >= 0; $x--) {
            if ($this->differs((int) imagecolorat($image, $x, $y), $reference, $threshold)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tell whether a channel of two true colour pixels, alpha included, differs by more than $threshold.
     */
    private function differs(int $color, int $reference, int $threshold): bool
    {
        if ($color === $reference) {
            return false;
        }

        $alpha          = $color >> self::GD_ALPHA_SHIFT;
        $referenceAlpha = $reference >> self::GD_ALPHA_SHIFT;

        // The colour of a transparent pixel cannot be seen
        if ($alpha === self::GD_ALPHA_TRANSPARENT && $referenceAlpha === self::GD_ALPHA_TRANSPARENT) {
            return false;
        }

        return max(
            abs($alpha - $referenceAlpha) * self::CHANNEL_MAX / self::GD_ALPHA_TRANSPARENT,
            abs(self::channel($color, self::RED_SHIFT) - self::channel($reference, self::RED_SHIFT)),
            abs(self::channel($color, self::GREEN_SHIFT) - self::channel($reference, self::GREEN_SHIFT)),
            abs(self::channel($color, 0) - self::channel($reference, 0)),
        ) > $threshold;
    }

    private static function channel(int $color, int $shift): int
    {
        return $color >> $shift & self::CHANNEL_MAX;
    }

    // =========================================================================
    // TransformableInterface
    // =========================================================================

    public function rotate(float $angle, ?Color $background = null): static
    {
        if (!is_finite($angle)) {
            throw new InvalidImageArgumentException(
                'Rotation angle must be a finite number.'
            );
        }

        [$boxW, $boxH] = $this->rotatedSize($this->getWidth(), $this->getHeight(), $angle);
        $this->assertWithinPixelLimit($boxW, $boxH);

        $src     = $this->requireImage();
        $bg      = $background ?? Color::transparent();
        $bgColor = $this->allocateColor($src, $bg);

        // GD rotates counter-clockwise; negate for a clockwise API
        $result = imagerotate($src, -$angle, $bgColor);
        if ($result === false) {
            throw new ImageLoadException('GD failed to rotate the image.');
        }

        // Blending on: what is drawn next is laid over the image.
        imagealphablending($result, true);
        imagesavealpha($result, true);
        $this->image = $result;
        return $this;
    }

    public function flip(Flip $direction): static
    {
        $src  = $this->requireImage();
        $mode = match ($direction) {
            Flip::HORIZONTAL => IMG_FLIP_HORIZONTAL,
            Flip::VERTICAL   => IMG_FLIP_VERTICAL,
            Flip::BOTH       => IMG_FLIP_BOTH,
        };

        imageflip($src, $mode);

        return $this;
    }

    // =========================================================================
    // FilterableInterface
    // =========================================================================

    public function blur(int $amount = 1): static
    {
        if ($amount <= 0) {
            throw new InvalidImageArgumentException(
                sprintf('Blur amount must be a positive integer, %d given.', $amount)
            );
        }

        $src = $this->requireImage();
        for ($i = 0; $i < $amount; $i++) {
            imagefilter($src, IMG_FILTER_GAUSSIAN_BLUR);
        }

        return $this;
    }

    public function sharpen(int $amount = 1): static
    {
        if ($amount <= 0) {
            throw new InvalidImageArgumentException(
                sprintf('Sharpen amount must be a positive integer, %d given.', $amount)
            );
        }

        $src    = $this->requireImage();
        $center = (float) (1 + self::SHARPEN_SURROUNDING * $amount);
        $edge   = (float) (-$amount);

        $kernel = [
            [0.0, $edge, 0.0],
            [$edge, $center, $edge],
            [0.0, $edge, 0.0],
        ];

        imageconvolution($src, $kernel, 1.0, 0.0);

        return $this;
    }

    public function brightness(int $level): static
    {
        if ($level < self::LEVEL_MIN || $level > self::LEVEL_MAX) {
            throw new InvalidImageArgumentException(
                sprintf('Brightness level must be between %d and %d.', self::LEVEL_MIN, self::LEVEL_MAX)
            );
        }

        $gdLevel = (int) round($level * self::BRIGHTNESS_GD_MAX / self::LEVEL_MAX);
        imagefilter($this->requireImage(), IMG_FILTER_BRIGHTNESS, $gdLevel);

        return $this;
    }

    public function contrast(int $level): static
    {
        if ($level < self::LEVEL_MIN || $level > self::LEVEL_MAX) {
            throw new InvalidImageArgumentException(
                sprintf('Contrast level must be between %d and %d.', self::LEVEL_MIN, self::LEVEL_MAX)
            );
        }

        // GD's contrast is inverted: positive = less contrast, negative = more contrast
        imagefilter($this->requireImage(), IMG_FILTER_CONTRAST, -$level);

        return $this;
    }

    public function grayscale(): static
    {
        imagefilter($this->requireImage(), IMG_FILTER_GRAYSCALE);

        return $this;
    }

    public function negate(): static
    {
        imagefilter($this->requireImage(), IMG_FILTER_NEGATE);

        return $this;
    }

    public function sepia(): static
    {
        $src = $this->requireImage();
        imagefilter($src, IMG_FILTER_GRAYSCALE);
        imagefilter($src, IMG_FILTER_COLORIZE, self::SEPIA_RED, self::SEPIA_GREEN, self::SEPIA_BLUE);

        return $this;
    }

    public function emboss(): static
    {
        imagefilter($this->requireImage(), IMG_FILTER_EMBOSS);

        return $this;
    }

    // =========================================================================
    // ConvertibleInterface
    // =========================================================================

    public function toJpeg(?int $quality = null): static
    {
        $this->assertLossyQuality($quality, 'JPEG');
        $this->format  = Format::JPEG;
        $this->quality = $quality;

        return $this;
    }

    public function toPng(?int $quality = null): static
    {
        $this->assertPngCompression($quality);
        $this->format  = Format::PNG;
        $this->quality = $quality;

        return $this;
    }

    public function toWebp(?int $quality = null): static
    {
        if (!function_exists('imagewebp')) {
            throw new UnsupportedFormatException(
                'WebP output is not supported by this GD build.'
            );
        }

        $this->assertLossyQuality($quality, 'WebP');
        $this->format  = Format::WEBP;
        $this->quality = $quality;

        return $this;
    }

    public function toAvif(?int $quality = null): static
    {
        if (!function_exists('imageavif')) {
            throw new UnsupportedFormatException(
                'AVIF output is not supported by this GD build (requires PHP 8.1+ with AVIF support).'
            );
        }

        $this->assertLossyQuality($quality, 'AVIF');
        $this->format  = Format::AVIF;
        $this->quality = $quality;

        return $this;
    }

    public function toGif(): static
    {
        $this->format  = Format::GIF;
        $this->quality = null;

        return $this;
    }

    public function toBmp(?int $quality = null): static
    {
        if (!function_exists('imagebmp')) {
            throw new UnsupportedFormatException(
                'BMP output is not supported by this GD build.'
            );
        }

        $this->assertBmpCompression($quality);
        $this->format  = Format::BMP;
        $this->quality = $quality;

        return $this;
    }

    public function toTiff(?int $quality = null): static
    {
        throw new UnsupportedFormatException('TIFF output is not supported by the GD driver.');
    }

    public function toHeic(?int $quality = null): static
    {
        throw new UnsupportedFormatException('HEIC output is not supported by the GD driver.');
    }

    public function toJxl(?int $quality = null): static
    {
        throw new UnsupportedFormatException('JPEG XL output is not supported by the GD driver.');
    }

    public function toFormat(Format $format, ?int $quality = null): static
    {
        return match ($format) {
            Format::JPEG => $this->toJpeg($quality),
            Format::PNG  => $this->toPng($quality),
            Format::WEBP => $this->toWebp($quality),
            Format::AVIF => $this->toAvif($quality),
            Format::GIF  => $this->toGif(),
            Format::BMP  => $this->toBmp($quality),
            Format::TIFF => $this->toTiff($quality),
            Format::HEIC => $this->toHeic($quality),
            Format::JXL  => $this->toJxl($quality),
            default      => throw new UnsupportedFormatException(
                sprintf('Format "%s" is not supported by the GD driver.', $format->value)
            ),
        };
    }

    // =========================================================================
    // CompositionInterface
    // =========================================================================

    public function watermark(
        ImageInterface $watermark,
        Position $position = Position::BOTTOM_RIGHT,
        int $opacity = self::OPACITY_FULL,
    ): static {
        if ($opacity < self::OPACITY_NONE || $opacity > self::OPACITY_FULL) {
            throw new InvalidImageArgumentException(
                sprintf('Opacity must be between %d and %d.', self::OPACITY_NONE, self::OPACITY_FULL)
            );
        }

        $dst = $this->requireImage();

        // Same-driver fast path: access GdImage directly
        if ($watermark instanceof self && $watermark->image !== null) {
            $wmImage = $watermark->image;
        } elseif ($watermark instanceof OutputInterface) {
            $wmData  = $watermark->toString();
            $wmImage = $this->decode($wmData, $this->detectSignature($wmData));
        } else {
            throw new UnsupportedOperationException(
                'The watermark must be a GDDriver instance or implement OutputInterface.'
            );
        }

        $wmW  = imagesx($wmImage);
        $wmH  = imagesy($wmImage);
        $dstW = imagesx($dst);
        $dstH = imagesy($dst);

        [$x, $y] = $position->toOffset($dstW, $dstH, $wmW, $wmH);

        $this->mergeWithAlpha($dst, $wmImage, $x, $y, $wmW, $wmH, $opacity);

        return $this;
    }

    /**
     * Copy $src onto $dst at the given opacity while honouring the alpha
     * channel of $src.
     *
     * imagecopymerge() ignores the alpha of both images. The opacity is
     * therefore applied to the alpha of a copy of the part of the watermark
     * that is visible, which is then blended like any other image.
     */
    private function mergeWithAlpha(GdImage $dst, GdImage $src, int $x, int $y, int $w, int $h, int $opacity): void
    {
        imagealphablending($dst, true);

        if ($opacity === self::OPACITY_FULL) {
            imagecopy($dst, $src, $x, $y, 0, 0, $w, $h);

            return;
        }

        $left   = max(0, -$x);
        $top    = max(0, -$y);
        $right  = min($w, imagesx($dst) - $x);
        $bottom = min($h, imagesy($dst) - $y);

        if ($opacity === self::OPACITY_NONE || $right <= $left || $bottom <= $top) {
            return;
        }

        $faded = $this->createCanvas($right - $left, $bottom - $top);
        imagealphablending($faded, false);

        for ($py = $top; $py < $bottom; $py++) {
            for ($px = $left; $px < $right; $px++) {
                $color  = (int) imagecolorat($src, $px, $py);
                $solid  = self::GD_ALPHA_TRANSPARENT - ($color >> self::GD_ALPHA_SHIFT);
                $alpha  = self::GD_ALPHA_TRANSPARENT - (int) round($solid * $opacity / self::OPACITY_FULL);
                $faint  = $color & self::GD_RGB_MASK | $alpha << self::GD_ALPHA_SHIFT;
                imagesetpixel($faded, $px - $left, $py - $top, $faint);
            }
        }

        imagecopy($dst, $faded, $x + $left, $y + $top, 0, 0, $right - $left, $bottom - $top);
    }

    public function text(
        string $content,
        int $x,
        int $y,
        ?string $fontPath,
        int $fontSize,
        Color $color,
        float $angle = 0.0,
        Position $anchor = Position::TOP_LEFT,
    ): static {
        if ($fontSize <= 0) {
            throw new InvalidImageArgumentException(
                'Font size must be a positive integer.'
            );
        }

        $src        = $this->requireImage();
        $colorIndex = $this->allocateColor($src, $color);

        if ($fontPath === null) {
            return $this->textWithBuiltinFont($src, $content, $x, $y, $fontSize, $colorIndex, $angle, $anchor);
        }

        if (!is_file($fontPath) || !is_readable($fontPath)) {
            throw new ImageLoadException(
                sprintf('Font file not found or not readable: "%s".', $fontPath)
            );
        }

        // GD angle is counter-clockwise; negate for clockwise API
        $gdAngle = -$angle;
        $box     = imagettfbbox((float) $fontSize, $gdAngle, $fontPath, $content);
        if ($box === false) {
            throw new ImageLoadException(
                'Failed to measure text (FreeType support may not be compiled into GD).'
            );
        }

        $corners = [];
        foreach ($box as $point) {
            if (!is_int($point)) {
                throw new ImageLoadException('GD returned an unexpected bounding box format.');
            }

            $corners[] = $point;
        }

        $minX = (float) min($corners[0], $corners[2], $corners[4], $corners[6]);
        $maxX = (float) max($corners[0], $corners[2], $corners[4], $corners[6]);
        $minY = (float) min($corners[1], $corners[3], $corners[5], $corners[7]);
        $maxY = (float) max($corners[1], $corners[3], $corners[5], $corners[7]);

        [$originX, $originY] = $anchor->toAnchorOrigin((float) $x, (float) $y, $minX, $minY, $maxX, $maxY);

        $result = imagettftext(
            $src,
            (float) $fontSize,
            $gdAngle,
            (int) round($originX),
            (int) round($originY),
            $colorIndex,
            $fontPath,
            $content,
        );
        if ($result === false) {
            throw new ImageLoadException(
                'Failed to render text (FreeType support may not be compiled into GD).'
            );
        }

        return $this;
    }

    /**
     * Render $content using one of GD's built-in bitmap fonts (imagestring()).
     *
     * $content must first be converted from UTF-8 to ISO-8859-1 (the only
     * range GD's built-in fonts can render) BEFORE measuring its bounding
     * box: imagefontwidth() counts bytes, not UTF-8 code points, so measuring
     * before converting silently mis-centres every non-ASCII string while
     * still "succeeding".
     *
     * @throws InvalidImageArgumentException When $angle is non-zero (built-in
     *                                        fonts do not support rotation) or
     *                                        $content contains a character
     *                                        outside the ISO-8859-1 range.
     */
    private function textWithBuiltinFont(
        GdImage $image,
        string $content,
        int $x,
        int $y,
        int $fontSize,
        int $colorIndex,
        float $angle,
        Position $anchor,
    ): static {
        if ($angle !== 0.0) {
            throw new InvalidImageArgumentException(
                'GD built-in fonts do not support rotation; $angle must be 0.0.'
            );
        }

        // Encoding conversion MUST happen before measurement (see docblock).
        $latin1    = $this->convertToBuiltinFontEncoding($content);
        $fontIndex = $this->nearestBuiltinFont($fontSize);

        $boxWidth  = (float) (imagefontwidth($fontIndex) * strlen($latin1));
        $boxHeight = (float) imagefontheight($fontIndex);

        [$originX, $originY] = $anchor->toAnchorOrigin((float) $x, (float) $y, 0.0, 0.0, $boxWidth, $boxHeight);

        imagestring($image, $fontIndex, (int) round($originX), (int) round($originY), $latin1, $colorIndex);

        return $this;
    }

    /**
     * Convert UTF-8 text to ISO-8859-1 for GD's built-in bitmap fonts.
     *
     * Never substitutes an unrepresentable character (no '?', no dropped
     * character): the caller must know upfront whether its string fits.
     *
     * @throws InvalidImageArgumentException When $content is not valid UTF-8, or
     *                                        contains a character above U+00FF.
     */
    private function convertToBuiltinFontEncoding(string $content): string
    {
        if (!mb_check_encoding($content, 'UTF-8')) {
            throw new InvalidImageArgumentException('Text content must be valid UTF-8.');
        }

        $converted = '';
        foreach (mb_str_split($content, 1, 'UTF-8') as $char) {
            $codepoint = mb_ord($char, 'UTF-8');
            if ($codepoint < 0 || $codepoint > self::LATIN1_MAX_CODEPOINT) {
                throw new InvalidImageArgumentException(sprintf(
                    'Character "%s" (U+%04X) cannot be rendered by the GD built-in font: '
                    . 'only the ISO-8859-1 range (code point <= U+00FF) is supported.',
                    $char,
                    $codepoint,
                ));
            }

            $converted .= chr($codepoint);
        }

        return $converted;
    }

    /**
     * Pick the GD built-in font index (1-5) whose height is nearest to $fontSize.
     */
    private function nearestBuiltinFont(int $fontSize): int
    {
        $best      = self::BUILTIN_FONT_MIN;
        $bestDelta = PHP_INT_MAX;

        for ($index = self::BUILTIN_FONT_MIN; $index <= self::BUILTIN_FONT_MAX; $index++) {
            $delta = abs(imagefontheight($index) - $fontSize);
            if ($delta < $bestDelta) {
                $bestDelta = $delta;
                $best      = $index;
            }
        }

        return $best;
    }

    public function rect(
        int $x,
        int $y,
        int $width,
        int $height,
        Color $stroke,
        ?Color $fill = null,
    ): static {
        if ($width <= 0 || $height <= 0) {
            throw new InvalidImageArgumentException(
                'Rectangle dimensions must be positive integers.'
            );
        }

        $src = $this->requireImage();
        $x2  = $x + $width - 1;
        $y2  = $y + $height - 1;

        if ($fill !== null) {
            imagefilledrectangle($src, $x, $y, $x2, $y2, $this->allocateColor($src, $fill));
        }

        if (!$stroke->isTransparent()) {
            imagerectangle($src, $x, $y, $x2, $y2, $this->allocateColor($src, $stroke));
        }

        return $this;
    }

    public function ellipse(
        int $cx,
        int $cy,
        int $width,
        int $height,
        Color $stroke,
        ?Color $fill = null,
    ): static {
        if ($width <= 0 || $height <= 0) {
            throw new InvalidImageArgumentException(
                'Ellipse dimensions must be positive integers.'
            );
        }

        $src = $this->requireImage();

        if ($fill !== null) {
            imagefilledellipse($src, $cx, $cy, $width, $height, $this->allocateColor($src, $fill));
        }

        if (!$stroke->isTransparent()) {
            imageellipse($src, $cx, $cy, $width, $height, $this->allocateColor($src, $stroke));
        }

        return $this;
    }

    public function line(int $x1, int $y1, int $x2, int $y2, Color $color): static
    {
        $src = $this->requireImage();
        imageline($src, $x1, $y1, $x2, $y2, $this->allocateColor($src, $color));

        return $this;
    }

    public function arc(
        int $cx,
        int $cy,
        int $width,
        int $height,
        int $startAngle,
        int $endAngle,
        Color $stroke,
        ?Color $fill = null,
    ): static {
        if ($width <= 0 || $height <= 0) {
            throw new InvalidImageArgumentException(
                'Arc bounding dimensions must be positive integers.'
            );
        }

        $src = $this->requireImage();

        if ($fill !== null) {
            imagefilledarc(
                $src,
                $cx,
                $cy,
                $width,
                $height,
                $startAngle,
                $endAngle,
                $this->allocateColor($src, $fill),
                IMG_ARC_PIE,
            );
        }

        if (!$stroke->isTransparent()) {
            imagearc($src, $cx, $cy, $width, $height, $startAngle, $endAngle, $this->allocateColor($src, $stroke));
        }

        return $this;
    }

    // =========================================================================
    // MetadataInterface
    // =========================================================================

    public function getWidth(): int
    {
        return imagesx($this->requireImage());
    }

    public function getHeight(): int
    {
        return imagesy($this->requireImage());
    }

    public function getFormat(): Format
    {
        return $this->format;
    }

    public function getExif(): array
    {
        if ($this->format !== Format::JPEG) {
            throw new UnsupportedOperationException(
                sprintf('EXIF metadata is only available for JPEG; current format is "%s".', $this->format->value)
            );
        }

        return $this->exif;
    }

    public function setExif(array $data): static
    {
        throw new UnsupportedOperationException('GD does not support writing EXIF metadata.');
    }

    public function getIptc(): array
    {
        if ($this->format !== Format::JPEG) {
            throw new UnsupportedOperationException(
                sprintf('IPTC metadata is only available for JPEG; current format is "%s".', $this->format->value)
            );
        }

        return $this->iptc;
    }

    public function setIptc(array $data): static
    {
        throw new UnsupportedOperationException('GD does not support writing IPTC metadata.');
    }

    public function stripMetadata(): static
    {
        $this->applyOrientation();

        $this->exif = [];
        $this->iptc = [];

        return $this;
    }

    // =========================================================================
    // AnimatableInterface
    // =========================================================================

    /**
     * GD only handles single-frame images; always returns 1 when loaded.
     */
    public function getFrameCount(): int
    {
        return $this->isLoaded() ? 1 : 0;
    }

    /**
     * Returns a list containing the single underlying {@see GdImage}.
     *
     * @return list<GdImage>
     */
    public function getFrames(): array
    {
        return $this->image !== null ? [$this->image] : [];
    }

    public function getFrame(int $index): mixed
    {
        if ($index !== 0 || !$this->isLoaded()) {
            throw new InvalidImageArgumentException(
                sprintf('Frame index %d is out of bounds (GDDriver only supports a single frame).', $index)
            );
        }

        return $this->image;
    }

    public function addFrame(mixed $frame, int $delay, ?int $index = null): static
    {
        throw new UnsupportedOperationException(
            'GDDriver does not support multi-frame animation.'
        );
    }

    public function removeFrame(int $index): static
    {
        throw new UnsupportedOperationException(
            'GDDriver does not support multi-frame animation.'
        );
    }

    public function getFrameDelay(int $index): int
    {
        if ($index !== 0 || !$this->isLoaded()) {
            throw new InvalidImageArgumentException(
                sprintf('Frame index %d is out of bounds (GDDriver only supports a single frame).', $index)
            );
        }

        return 0;
    }

    public function setFrameDelay(int $index, int $delay): static
    {
        throw new UnsupportedOperationException(
            'GDDriver does not support multi-frame animation.'
        );
    }

    public function getLoopCount(): int
    {
        return 0;
    }

    public function setLoopCount(int $count): static
    {
        throw new UnsupportedOperationException(
            'GDDriver does not support animation loop configuration.'
        );
    }

    // =========================================================================
    // CapabilityInterface
    // =========================================================================

    public function supportsFormat(Format $format): bool
    {
        return in_array($format, $this->getSupportedFormats(), strict: true);
    }

    public function supportsOperation(string $operation): bool
    {
        return in_array($operation, self::SUPPORTED_OPERATIONS, strict: true);
    }

    /** @return list<Format> */
    public function getSupportedFormats(): array
    {
        $formats = [Format::JPEG, Format::PNG, Format::GIF];

        if (function_exists('imagewebp')) {
            $formats[] = Format::WEBP;
        }

        if (function_exists('imageavif')) {
            $formats[] = Format::AVIF;
        }

        if (function_exists('imagebmp')) {
            $formats[] = Format::BMP;
        }

        return $formats;
    }

    // =========================================================================
    // ImageStateInterface
    // =========================================================================

    public function isLoaded(): bool
    {
        return $this->image !== null;
    }

    public function copy(): static
    {
        $src = $this->requireImage();
        $w   = imagesx($src);
        $h   = imagesy($src);

        $dst = $this->createCanvas($w, $h);
        imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);

        $clone          = new static();
        $clone->image   = $dst;
        $clone->format  = $this->format;
        $clone->quality = $this->quality;
        $clone->exif      = $this->exif;
        $clone->iptc      = $this->iptc;
        $clone->maxPixels = $this->maxPixels;

        return $clone;
    }

    public function destroy(): void
    {
        $this->image = null;
    }

    // =========================================================================
    // Private helpers
    // =========================================================================

    /**
     * Return the loaded GdImage, or throw if no image has been loaded.
     *
     * @throws ImageLoadException When no image is currently loaded.
     */
    private function requireImage(): GdImage
    {
        if ($this->image === null) {
            throw new ImageLoadException(
                'No image is loaded. Call a from*() method before applying operations.'
            );
        }

        return $this->image;
    }

    /**
     * Turn the image as asked by its EXIF orientation, which GD neither applies nor writes.
     */
    private function applyOrientation(): void
    {
        $orientation = $this->exif['Orientation'] ?? null;
        $orientation = is_int($orientation) ? $orientation : 0;

        $angle = self::EXIF_ANGLES[$orientation] ?? null;
        if ($angle !== null) {
            $this->rotate($angle);
        }

        $flip = self::EXIF_FLIPS[$orientation] ?? null;
        if ($flip !== null) {
            $this->flip($flip);
        }
    }

    /**
     * Decode raw binary data, without modifying the driver state.
     *
     * GD is only given data whose header announces a known format, dimensions
     * within the configured pixel limit, and (AVIF) plausible sizes: running
     * out of memory inside GD ends the script, it cannot be caught.
     *
     * @throws ImageLoadException When GD cannot decode the data.
     * @throws ImageLimitExceededException When a pixel limit is configured and exceeded.
     */
    private function decode(string $data, Format $format): GdImage
    {
        if (!$this->supportsFormat($format)) {
            throw new ImageLoadException(sprintf('GD cannot read %s images.', $format->label()));
        }

        [$info] = $this->captureWarning(static fn () => getimagesizefromstring($data));
        if ($info === false || ($format === Format::AVIF && !AvifStructure::isSound($data))) {
            throw new ImageLoadException(sprintf('The header of the %s image is invalid.', $format->label()));
        }

        $this->assertWithinPixelLimit($info[0], $info[1]);

        [$image, $warning] = $this->captureWarning(static fn () => imagecreatefromstring($data));
        if ($image === false) {
            throw new ImageLoadException(
                'GD could not decode the provided image data.' . ($warning !== null ? ' ' . $warning : '')
            );
        }

        return $this->toTrueColor($image);
    }

    /**
     * Prepare an image for drawing.
     *
     * A palette image (GIF, 8-bit PNG) runs out of colours as soon as
     * something is drawn on it: work in true colour.
     */
    private function toTrueColor(GdImage $image): GdImage
    {
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        imagealphablending($image, true);
        imagesavealpha($image, true);

        return $image;
    }

    /**
     * Throw when the configured pixel limit is exceeded.
     *
     * No-op when no limit is configured (default).
     *
     * @throws ImageLimitExceededException When the limit is configured and exceeded.
     */
    private function assertWithinPixelLimit(int $width, int $height): void
    {
        if ($this->maxPixels === null) {
            return;
        }

        $this->assertPixelCount((float) $width * $height, $this->maxPixels);
    }

    /**
     * Create a new true-color canvas with alpha-channel support.
     *
     * When $background is null the canvas is filled with full transparency.
     *
     * @throws ImageLoadException When GD cannot create the canvas.
     */
    private function createCanvas(int $width, int $height, ?Color $background = null): GdImage
    {
        if ($width < 1 || $height < 1) {
            throw new ImageLoadException(
                sprintf('Canvas dimensions must be positive, got %d×%d.', $width, $height)
            );
        }

        // Every operation that allocates a new canvas (resize, scale...) is
        // bound by the limit, not only the decoding of the input.
        $this->assertWithinPixelLimit($width, $height);

        try {
            [$canvas] = $this->captureWarning(static fn () => imagecreatetruecolor($width, $height));
        } catch (\ValueError) {
            $canvas = false;
        }

        if ($canvas === false) {
            throw new ImageLoadException(
                sprintf('GD failed to allocate a %d×%d canvas.', $width, $height)
            );
        }
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);

        if ($background !== null) {
            $bgColor = $this->allocateColor($canvas, $background);
            imagefilledrectangle($canvas, 0, 0, $width - 1, $height - 1, $bgColor);
        } else {
            $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, self::GD_ALPHA_TRANSPARENT);
            if ($transparent !== false) {
                imagefilledrectangle($canvas, 0, 0, $width - 1, $height - 1, $transparent);
            }
        }

        imagealphablending($canvas, true);

        return $canvas;
    }

    /**
     * Allocate a GD color index from a {@see Color} value object.
     *
     * GD uses alpha 0 (opaque) → 127 (transparent), opposite of our 0.0–1.0 range.
     *
     * @throws ImageLoadException When color allocation fails.
     */
    private function allocateColor(GdImage $image, Color $color): int
    {
        $gdAlpha = (int) round((self::ALPHA_OPAQUE - $color->alpha) * self::GD_ALPHA_TRANSPARENT);
        $r       = max(0, min(self::CHANNEL_MAX, $color->red));
        $g       = max(0, min(self::CHANNEL_MAX, $color->green));
        $b       = max(0, min(self::CHANNEL_MAX, $color->blue));
        $a       = max(0, min(self::GD_ALPHA_TRANSPARENT, $gdAlpha));
        $index   = imagecolorallocatealpha($image, $r, $g, $b, $a);

        if ($index === false) {
            throw new ImageLoadException('GD failed to allocate a color in the image palette.');
        }

        return $index;
    }

    /**
     * Read the IPTC block (APP13 segment) of JPEG data, keyed like iptcparse().
     *
     * @return array<string, mixed>
     */
    private function readIptc(string $data): array
    {
        [$size] = $this->captureWarning(static function () use ($data, &$segments) {
            return getimagesizefromstring($data, $segments);
        });

        if ($size === false || !is_array($segments) || !isset($segments['APP13']) || !is_string($segments['APP13'])) {
            return [];
        }

        [$iptc] = $this->captureWarning(static fn () => iptcparse($segments['APP13']));

        /** @var array<string, mixed> $parsed */
        $parsed = is_array($iptc) ? $iptc : [];

        return $parsed;
    }

    /**
     * Read the EXIF data of a JPEG.
     *
     * @return array<string, mixed>
     */
    private function readExif(string $data): array
    {
        if (!function_exists('exif_read_data')) {
            return [];
        }

        $stream = fopen('php://memory', 'r+b');
        if ($stream === false) {
            return [];
        }

        fwrite($stream, $data);
        rewind($stream);

        // A warning here is routine (e.g. no EXIF segment) and never an error:
        // it is captured only to be discarded, never escalated into a failure.
        [$exif] = $this->captureWarning(static fn () => exif_read_data($stream));
        fclose($stream);

        /** @var array<string, mixed> $safe */
        $safe = is_array($exif) ? $exif : [];

        return $safe;
    }

    /**
     * Encode a GdImage to a binary string in the specified format and quality.
     *
     * @throws ImageSaveException When GD encoding fails.
     */
    private function encode(GdImage $image, Format $format, ?int $quality): string
    {
        if (!ob_start()) {
            throw new ImageSaveException('Failed to start output buffering for image encoding.');
        }

        // Always closed, even when the encoder throws: a buffer left open
        // would swallow the output of the following requests in a worker.
        // Warnings are captured: displayed, they would end up in the image.
        try {
            [$ok] = $this->captureWarning(fn () => $this->renderToBuffer($image, $format, $quality));
        } finally {
            $data = ob_get_clean();
        }

        if (!$ok || $data === false || $data === '') {
            throw new ImageSaveException(
                sprintf('GD failed to encode the image as %s.', $format->value)
            );
        }

        return $data;
    }

    /**
     * Write encoded image bytes to the current output buffer.
     *
     * @return bool True on success.
     */
    private function renderToBuffer(GdImage $image, Format $format, ?int $quality): bool
    {
        return match ($format) {
            Format::JPEG => imagejpeg($image, null, $quality ?? self::DEFAULT_QUALITY_JPEG),
            Format::PNG  => imagepng($image, null, $quality ?? self::DEFAULT_QUALITY_PNG),
            Format::WEBP => imagewebp($image, null, $quality ?? self::DEFAULT_QUALITY_WEBP),
            Format::AVIF => imageavif($image, null, $quality ?? self::DEFAULT_QUALITY_AVIF),
            Format::GIF  => imagegif($this->toGifPalette($image)),
            Format::BMP  => imagebmp($image, null, $quality === null || $quality !== 0),
            default      => false,
        };
    }

    /**
     * Copy of the image reduced to the palette of a GIF, transparency included.
     *
     * GIF pixels are either opaque or transparent: those at least half
     * transparent become fully transparent. Left to itself, imagegif() drops
     * the alpha channel and transparent areas come out black.
     */
    private function toGifPalette(GdImage $image): GdImage
    {
        $width   = imagesx($image);
        $height  = imagesy($image);
        $palette = $this->createCanvas($width, $height, Color::fromHex('#000000'));
        $holes   = false;

        imagealphablending($palette, false);
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $color = (int) imagecolorat($image, $x, $y);
                $holes = $holes || $color >> self::GD_ALPHA_SHIFT >= self::GIF_ALPHA_THRESHOLD;
                imagesetpixel($palette, $x, $y, $color & self::GD_RGB_MASK);
            }
        }

        imagetruecolortopalette($palette, true, self::GIF_COLORS);

        if (!$holes) {
            return $palette;
        }

        $transparent = (int) imagecolorallocate($palette, 0, 0, 0);
        imagecolortransparent($palette, $transparent);
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if ((int) imagecolorat($image, $x, $y) >> self::GD_ALPHA_SHIFT >= self::GIF_ALPHA_THRESHOLD) {
                    imagesetpixel($palette, $x, $y, $transparent);
                }
            }
        }
        return $palette;
    }

    // ─── Resize helpers ───────────────────────────────────────────────────────
    private function resizeFill(
        GdImage $src,
        int $srcW,
        int $srcH,
        int $dstW,
        int $dstH,
        bool $upscale,
    ): GdImage {
        if (!$upscale) {
            $dstW = min($dstW, $srcW);
            $dstH = min($dstH, $srcH);
        }

        $dst = $this->createCanvas($dstW, $dstH);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

        return $dst;
    }

    private function resizeCover(
        GdImage $src,
        int $srcW,
        int $srcH,
        int $dstW,
        int $dstH,
        Position $position,
        bool $upscale,
    ): GdImage {
        $ratio = max($dstW / $srcW, $dstH / $srcH);

        // Without upscaling a source smaller than the target is never
        // stretched: the canvas keeps the requested size and receives the
        // source as is (cropped where it is larger), placed at $position.
        if (!$upscale && $ratio > self::NO_SCALE) {
            $cropW = min($dstW, $srcW);
            $cropH = min($dstH, $srcH);
            [$fromX, $fromY] = $position->toOffset($srcW, $srcH, $cropW, $cropH);
            [$toX, $toY]     = $position->toOffset($dstW, $dstH, $cropW, $cropH);

            $dst = $this->createCanvas($dstW, $dstH);
            imagecopy($dst, $src, $toX, $toY, $fromX, $fromY, $cropW, $cropH);

            return $dst;
        }

        // Size of the scaled source in destination pixels
        $scaledW = (int) round($srcW * $ratio);
        $scaledH = (int) round($srcH * $ratio);

        // Anchor: how far into the scaled image the crop window starts
        [$cropX, $cropY] = $position->toOffset($scaledW, $scaledH, $dstW, $dstH);

        // Back-project the crop offset into source-image coordinates
        $srcCropX = (int) round($cropX / $ratio);
        $srcCropY = (int) round($cropY / $ratio);
        $srcRegW  = (int) round($dstW / $ratio);
        $srcRegH  = (int) round($dstH / $ratio);

        // Clamp to avoid reading outside the source image
        $srcCropX = max(0, min($srcCropX, $srcW - 1));
        $srcCropY = max(0, min($srcCropY, $srcH - 1));
        $srcRegW  = max(1, min($srcRegW, $srcW - $srcCropX));
        $srcRegH  = max(1, min($srcRegH, $srcH - $srcCropY));

        $dst = $this->createCanvas($dstW, $dstH);
        imagecopyresampled($dst, $src, 0, 0, $srcCropX, $srcCropY, $dstW, $dstH, $srcRegW, $srcRegH);

        return $dst;
    }

    private function resizeContain(
        GdImage $src,
        int $srcW,
        int $srcH,
        int $dstW,
        int $dstH,
        ?Color $background,
        bool $upscale,
    ): GdImage {
        $ratio = min($dstW / $srcW, $dstH / $srcH);

        if (!$upscale) {
            $ratio = min($ratio, 1.0);
        }

        $fitW    = max(1, (int) round($srcW * $ratio));
        $fitH    = max(1, (int) round($srcH * $ratio));
        $offsetX = (int) (($dstW - $fitW) / self::CENTER_DIVISOR);
        $offsetY = (int) (($dstH - $fitH) / self::CENTER_DIVISOR);

        $canvas = $this->createCanvas($dstW, $dstH, $background);
        imagecopyresampled($canvas, $src, $offsetX, $offsetY, 0, 0, $fitW, $fitH, $srcW, $srcH);

        return $canvas;
    }
}
