<?php

declare(strict_types=1);

namespace G\Image\Tests\Driver;

use G\Image\Color\Color;
use G\Image\Driver\DriverInterface;
use G\Image\Driver\GDDriver;
use G\Image\Driver\ImagickDriver;
use G\Image\Enum\Fit;
use G\Image\Enum\Format;
use G\Image\Enum\Position;
use Imagick;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * What the drivers produce, checked on the decoded output: transparency,
 * colours, metadata.
 */
final class PixelResultTest extends TestCase
{
    private const EXIF_MAKE = 'SecretCam';
    private const XMP_TEXT  = 'secret-xmp';
    private const IPTC_TEXT = 'secret-author';

    /** @return iterable<string, array{class-string<DriverInterface>}> */
    public static function drivers(): iterable
    {
        yield 'GD' => [GDDriver::class];

        if (extension_loaded('imagick')) {
            yield 'Imagick' => [ImagickDriver::class];
        }
    }

    // ── Metadata ──────────────────────────────────────────────────────────

    /** @return iterable<string, array{class-string<DriverInterface>, Format}> */
    public static function strippedOutputs(): iterable
    {
        foreach (self::drivers() as $name => [$driver]) {
            foreach ([Format::JPEG, Format::PNG, Format::WEBP] as $format) {
                yield $name . ' ' . $format->label() => [$driver, $format];
            }
        }
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('strippedOutputs')]
    public function testStripMetadataRemovesThemFromTheOutput(string $driver, Format $format): void
    {
        $output = (new $driver())->fromString(self::photo())->stripMetadata()->toFormat($format)->toString();

        foreach ([self::EXIF_MAKE, self::XMP_TEXT, self::IPTC_TEXT, 'Exif', 'http://ns.adobe.com', '8BIM'] as $needle) {
            self::assertStringNotContainsString($needle, $output);
        }
    }

    #[RequiresPhpExtension('imagick')]
    public function testMetadataIsKeptUnlessStripped(): void
    {
        $output = (new ImagickDriver())->fromString(self::photo())->toString();

        self::assertStringContainsString(self::EXIF_MAKE, $output);
        self::assertStringContainsString(self::XMP_TEXT, $output);
        self::assertStringContainsString(self::IPTC_TEXT, $output);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    #[RequiresPhpExtension('exif')]
    public function testStripMetadataAppliesTheOrientation(string $driver): void
    {
        $image = (new $driver())->fromString(self::photo())->stripMetadata();

        // Orientation 6: the 60×40 picture is displayed turned a quarter clockwise,
        // its red left half at the top
        self::assertSame([40, 60], [$image->getWidth(), $image->getHeight()]);
        self::assertColor([255, 0, 0, 0], $image->toPng()->toString(), 20, 10);
        self::assertColor([0, 0, 255, 0], $image->toString(), 20, 50);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    #[RequiresPhpExtension('exif')]
    public function testEveryOrientationIsApplied(string $driver): void
    {
        // Where the red top left quarter goes, and whether the sides are swapped
        $expected = [
            1 => [false, false, false],
            2 => [true, false, false],
            3 => [true, true, false],
            4 => [false, true, false],
            5 => [false, false, true],
            6 => [true, false, true],
            7 => [true, true, true],
            8 => [false, true, true],
        ];

        foreach ($expected as $orientation => [$right, $bottom, $swapped]) {
            $image = (new $driver())->fromString(self::photo($orientation, 20))->stripMetadata();
            $sides = $swapped ? [40, 60] : [60, 40];
            self::assertSame($sides, [$image->getWidth(), $image->getHeight()], "Orientation $orientation");

            [$left, $top] = [intdiv($sides[0], 4), intdiv($sides[1], 4)];
            foreach ([false, true] as $x) {
                foreach ([false, true] as $y) {
                    $colour = [$x, $y] === [$right, $bottom] ? [255, 0, 0, 0] : [0, 0, 255, 0];
                    self::assertColor($colour, $image->toPng()->toString(), $x ? 3 * $left : $left, $y ? 3 * $top : $top);
                }
            }
        }
    }

    #[RequiresPhpExtension('imagick')]
    public function testUnusableProfileIsIgnored(): void
    {
        $source = new Imagick();
        $source->newImage(10, 10, 'rgb(255,0,0)', 'png');
        $source->setImageProfile('icc', substr(self::swappedProfile(), 0, 200));

        $image = (new ImagickDriver())->fromBlob($source)->stripMetadata();

        self::assertSame([], $image->toBlob()->getImageProfiles('*'));
        self::assertColor([255, 0, 0, 0], $image->toString(), 5, 5);
    }

    #[RequiresPhpExtension('imagick')]
    public function testStripMetadataKeepsTheColoursOfAProfile(): void
    {
        $source = new Imagick();
        $source->newImage(10, 10, 'rgb(255,0,0)', 'png');
        $source->profileImage('icc', self::swappedProfile());

        $image = (new ImagickDriver())->fromBlob($source)->stripMetadata();

        self::assertSame([], $image->toBlob()->getImageProfiles('*'));
        self::assertColor([0, 255, 0, 0], $image->toString(), 5, 5);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testExifIsReadFromAnySource(string $driver): void
    {
        self::assertSame(self::EXIF_MAKE, (new $driver())->fromString(self::photo())->getExif()['Make'] ?? null);
    }

    // ── Colours ───────────────────────────────────────────────────────────

    /** @return iterable<string, array{Fit}> */
    public static function fits(): iterable
    {
        foreach (Fit::cases() as $fit) {
            yield $fit->name => [$fit];
        }
    }

    #[DataProvider('fits')]
    #[RequiresPhpExtension('imagick')]
    public function testCmykIsConverted(Fit $fit): void
    {
        $source = new Imagick();
        $source->newImage(40, 40, 'rgb(200,30,30)', 'png');
        $source->transformImageColorspace(Imagick::COLORSPACE_CMYK);
        $source->setImageFormat('jpeg');

        $image = (new ImagickDriver())->fromString($source->getImageBlob())->resize(20, 20, $fit)->toPng();

        self::assertColor([200, 30, 30, 0], $image->toString(), 10, 10);
    }

    #[DataProvider('fits')]
    #[RequiresPhpExtension('imagick')]
    public function testResizeKeepsTheColourProfile(Fit $fit): void
    {
        $source = new Imagick();
        $source->newImage(40, 20, 'rgb(255,0,0)', 'png');
        $source->profileImage('icc', self::swappedProfile());

        foreach ([true, false] as $upscale) {
            $image = (new ImagickDriver())->fromBlob($source)->resize(30, 30, $fit, upscale: $upscale);
            self::assertArrayHasKey('icc', $image->toBlob()->getImageProfiles('*'));
        }
    }

    // ── Transparency ──────────────────────────────────────────────────────

    /** @return iterable<string, array{class-string<DriverInterface>, string, list<int>}> */
    public static function colourFilters(): iterable
    {
        foreach (self::drivers() as $name => [$driver]) {
            yield $name . ' negate' => [$driver, 'negate', []];
            yield $name . ' contrast' => [$driver, 'contrast', [50]];
            yield $name . ' brightness' => [$driver, 'brightness', [50]];
            yield $name . ' grayscale' => [$driver, 'grayscale', []];
            yield $name . ' sepia' => [$driver, 'sepia', []];
            yield $name . ' emboss' => [$driver, 'emboss', []];
        }
    }

    /**
     * @param class-string<DriverInterface> $driver
     * @param list<int>                     $arguments
     */
    #[DataProvider('colourFilters')]
    public function testColourFiltersLeaveTransparencyAlone(string $driver, string $filter, array $arguments): void
    {
        $image = $this->logo($driver);
        $image->{$filter}(...$arguments);
        $output = $image->toPng()->toString();

        self::assertSame(127, self::pixel($output, 0, 0)[3]);
        self::assertSame(0, self::pixel($output, 20, 20)[3]);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testFadedWatermarkOnTransparentImage(string $driver): void
    {
        $watermark = $this->logo($driver);
        $output    = (new $driver())->fromBlank(60, 60)
            ->watermark($watermark, Position::TOP_LEFT, 50)
            ->toString();

        self::assertSame(127, self::pixel($output, 2, 2)[3]);
        self::assertEqualsWithDelta(63, self::pixel($output, 20, 20)[3], 1);
        self::assertSame(127, self::pixel($output, 50, 50)[3]);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testFadedWatermarkOnOpaqueImage(string $driver): void
    {
        $output = (new $driver())->fromBlank(60, 60, Color::fromRgb(255, 255, 255))
            ->watermark($this->logo($driver), Position::TOP_LEFT, 50)
            ->toString();

        self::assertColor([255, 255, 255, 0], $output, 2, 2);
        self::assertColor([128, 128, 128, 0], $output, 20, 20);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testFadedWatermarkLargerThanTheImage(string $driver): void
    {
        $output = (new $driver())->fromBlank(10, 10, Color::fromRgb(255, 255, 255))
            ->watermark($this->logo($driver), Position::MIDDLE_CENTER, 50)
            ->toString();

        self::assertColor([128, 128, 128, 0], $output, 5, 5);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testGifKeepsTransparency(string $driver): void
    {
        $gif = $this->logo($driver)->toGif()->toString();

        self::assertSame(127, self::pixel($gif, 0, 0)[3]);
        self::assertColor([0, 0, 0, 0], $gif, 20, 20);

        $again = (new $driver())->fromString($gif)->toString();
        self::assertSame(127, self::pixel($again, 0, 0)[3]);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testDrawingIsBlendedAfterRotation(string $driver): void
    {
        $output = (new $driver())->fromBlank(20, 20, Color::fromRgb(255, 255, 255))
            ->rotate(90.0)
            ->rect(0, 0, 20, 20, Color::transparent(), Color::fromRgba(0, 0, 0, 0.5))
            ->toString();

        self::assertColor([127, 127, 127, 0], $output, 10, 10);
    }

    #[RequiresPhpExtension('gd')]
    public function testPaletteImageGivenToGdCanBeEncoded(): void
    {
        $palette = imagecreate(10, 10);
        self::assertNotFalse($palette);
        imagecolorallocate($palette, 200, 100, 50);

        $output = (new GDDriver())->fromBlob($palette)->toWebp()->toString();
        self::assertStringStartsWith('RIFF', $output);
    }

    // ── Trim ──────────────────────────────────────────────────────────────

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testTrimSeesTransparency(string $driver): void
    {
        $image = $this->logo($driver)->trim();

        self::assertSame([20, 20], [$image->getWidth(), $image->getHeight()]);
        self::assertColor([0, 0, 0, 0], $image->toString(), 0, 0);
        self::assertColor([0, 0, 0, 0], $image->toString(), 19, 19);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testTrimComparesWithTheChosenCorner(string $driver): void
    {
        // Top half white, bottom half red
        $make = static fn (): DriverInterface => (new $driver())->fromBlank(40, 40, Color::fromRgb(255, 255, 255))
            ->rect(0, 20, 40, 20, Color::transparent(), Color::fromRgb(255, 0, 0));

        $top    = $make()->trim(0, Position::TOP_LEFT);
        $bottom = $make()->trim(0, Position::BOTTOM_RIGHT);

        self::assertSame([40, 20], [$top->getWidth(), $top->getHeight()]);
        self::assertColor([255, 0, 0, 0], $top->toString(), 5, 5);
        self::assertSame([40, 20], [$bottom->getWidth(), $bottom->getHeight()]);
        self::assertColor([255, 255, 255, 0], $bottom->toString(), 5, 5);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testTrimLeavesUniformImageAlone(string $driver): void
    {
        $image = (new $driver())->fromBlank(40, 30, Color::fromRgb(1, 2, 3))->trim();

        self::assertSame([40, 30], [$image->getWidth(), $image->getHeight()]);
    }

    // ── Geometry ──────────────────────────────────────────────────────────

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testCoverKeepsTheRequestedPart(string $driver): void
    {
        $make = static fn (): DriverInterface => (new $driver())->fromBlank(90, 30, Color::fromRgb(255, 0, 0))
            ->rect(30, 0, 30, 30, Color::transparent(), Color::fromRgb(0, 255, 0))
            ->rect(60, 0, 30, 30, Color::transparent(), Color::fromRgb(0, 0, 255));

        $colours = [
            [Position::MIDDLE_LEFT, [255, 0, 0, 0]],
            [Position::MIDDLE_CENTER, [0, 255, 0, 0]],
            [Position::MIDDLE_RIGHT, [0, 0, 255, 0]],
        ];
        foreach ($colours as [$position, $colour]) {
            $image = $make()->resize(15, 15, Fit::COVER, $position);
            self::assertSame([15, 15], [$image->getWidth(), $image->getHeight()]);
            self::assertColor($colour, $image->toString(), 7, 7);
        }
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testDerivedSizeIsNotUpscaled(string $driver): void
    {
        $image = (new $driver())->fromBlank(100, 50)->resize(4000, null, upscale: false);

        self::assertSame([100, 50], [$image->getWidth(), $image->getHeight()]);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testFullTurnArcIsFilled(string $driver): void
    {
        $output = (new $driver())->fromBlank(40, 40, Color::fromRgb(255, 255, 255))
            ->arc(20, 20, 30, 30, 0, 360, Color::transparent(), Color::fromRgb(255, 0, 0))
            ->toString();

        self::assertColor([255, 0, 0, 0], $output, 20, 20);
        self::assertColor([255, 0, 0, 0], $output, 20, 30);
    }

    #[RequiresPhpExtension('imagick')]
    public function testPositionOfAPngOnItsPageIsIgnored(): void
    {
        $source = new Imagick();
        $source->newImage(100, 80, 'red', 'png');
        $source->setImagePage(300, 300, 150, 150);

        $image = (new ImagickDriver())->fromString($source->getImageBlob())->crop(40, 40);

        self::assertSame([40, 40], [$image->getWidth(), $image->getHeight()]);
    }

    #[RequiresPhpExtension('imagick')]
    public function testFormatSetOnAnImagickInstanceDoesNotWin(): void
    {
        $source = new Imagick();
        $source->newImage(10, 10, 'red', 'png');
        $source->setFormat('png');

        self::assertStringStartsWith("\xFF\xD8", (new ImagickDriver())->fromBlob($source)->toJpeg()->toString());
    }

    #[RequiresPhpExtension('imagick')]
    public function testJpegXlRoundTrip(): void
    {
        $image = new ImagickDriver();
        if (!$image->supportsFormat(Format::JXL)) {
            self::markTestSkipped('This Imagick build has no JPEG XL support.');
        }

        $jxl = $image->fromBlank(20, 10, Color::fromRgb(255, 0, 0))->toJxl()->toString();

        self::assertSame(Format::JXL, $image->fromString($jxl)->getFormat());
        self::assertSame([20, 10], [$image->getWidth(), $image->getHeight()]);
    }

    public function testGdDoesNotAnnounceFormatsItCannotEncode(): void
    {
        $driver = (new GDDriver())->fromBlank(8, 8);

        self::assertFalse($driver->supportsFormat(Format::WBMP));
        self::assertFalse($driver->supportsFormat(Format::XBM));
        foreach ($driver->getSupportedFormats() as $format) {
            self::assertNotSame('', $driver->toFormat($format)->toString());
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    /**
     * A 40×40 transparent image with an opaque black 20×20 square in the middle.
     *
     * @param class-string<DriverInterface> $driver
     */
    private function logo(string $driver): DriverInterface
    {
        return (new $driver())->fromBlank(40, 40)
            ->rect(10, 10, 20, 20, Color::transparent(), Color::fromRgb(0, 0, 0));
    }

    /**
     * A 60×40 JPEG, red on the left and blue elsewhere, with EXIF (maker,
     * orientation), XMP and IPTC metadata.
     */
    private static function photo(int $orientation = 6, int $redHeight = 40): string
    {
        $image = imagecreatetruecolor(60, 40);
        self::assertNotFalse($image);
        imagefilledrectangle($image, 0, 0, 59, 39, 0x0000FF);
        imagefilledrectangle($image, 0, 0, 29, $redHeight - 1, 0xFF0000);
        ob_start();
        imagejpeg($image, null, 100);
        $jpeg = (string) ob_get_clean();

        $make = self::EXIF_MAKE . "\x00";
        $exif = "Exif\x00\x00II*\x00" . pack('Vv', 8, 2)
            . pack('vvVV', 0x010F, 2, strlen($make), 38)
            . pack('vvVV', 0x0112, 3, 1, $orientation)
            . pack('V', 0) . $make;
        $xmp  = "http://ns.adobe.com/xap/1.0/\x00<x:xmpmeta xmlns:x=\"adobe:ns:meta/\">" . self::XMP_TEXT . '</x:xmpmeta>';
        $iptc = "\x1C\x02\x50" . pack('n', strlen(self::IPTC_TEXT)) . self::IPTC_TEXT;
        $iptc = "Photoshop 3.0\x008BIM\x04\x04\x00\x00" . pack('N', strlen($iptc)) . $iptc;

        $segments = '';
        foreach ([["\xE1", $exif], ["\xE1", $xmp], ["\xED", $iptc]] as [$marker, $content]) {
            $segments .= "\xFF" . $marker . pack('n', strlen($content) + 2) . $content;
        }

        return substr($jpeg, 0, 2) . $segments . substr($jpeg, 2);
    }

    /**
     * An RGB profile whose red is the green of sRGB, and conversely.
     */
    private static function swappedProfile(): string
    {
        $constant = (new \ReflectionClass(ImagickDriver::class))->getConstant('SRGB_PROFILE');
        self::assertIsString($constant);

        return strtr((string) base64_decode($constant, true), ['rXYZ' => 'gXYZ', 'gXYZ' => 'rXYZ']);
    }

    /** @return array{int, int, int, int} red, green, blue, alpha (127 = transparent) */
    private static function pixel(string $data, int $x, int $y): array
    {
        $image = imagecreatefromstring($data);
        self::assertNotFalse($image);
        // GD reports the transparent colour of a palette or greyscale PNG apart from its alpha
        imagepalettetotruecolor($image);
        $colour = imagecolorsforindex($image, (int) imagecolorat($image, $x, $y));

        return [$colour['red'], $colour['green'], $colour['blue'], $colour['alpha']];
    }

    /** @param array{int, int, int, int} $expected */
    private static function assertColor(array $expected, string $data, int $x, int $y): void
    {
        $actual = self::pixel($data, $x, $y);
        foreach ($expected as $channel => $value) {
            self::assertEqualsWithDelta($value, $actual[$channel], 4, json_encode($actual, JSON_THROW_ON_ERROR));
        }
    }
}
