<?php

declare(strict_types=1);

namespace G\Image\Tests\Driver;

use G\Image\Color\Color;
use G\Image\Driver\AvifStructure;
use G\Image\Driver\DriverInterface;
use G\Image\Driver\GDDriver;
use G\Image\Driver\ImagickDriver;
use G\Image\Enum\Fit;
use G\Image\Enum\Format;
use G\Image\Exception\ImageExceptionInterface;
use G\Image\Exception\ImageLimitExceededException;
use G\Image\Exception\ImageLoadException;
use G\Image\Exception\ImageSaveException;
use Imagick;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

/**
 * Files made to exhaust the memory, to reach unexpected decoders, or to bypass
 * the pixel limit.
 */
final class HostileInputTest extends TestCase
{
    /** @return iterable<string, array{class-string<DriverInterface>}> */
    public static function drivers(): iterable
    {
        yield 'GD' => [GDDriver::class];

        if (extension_loaded('imagick')) {
            yield 'Imagick' => [ImagickDriver::class];
        }
    }

    // ── Formats that must not reach a decoder ─────────────────────────────

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testWbmpIsRefusedBeforeBeingDecoded(string $driver): void
    {
        // 48 bytes announcing 6000×6000: imagecreatefromstring() accepts it and runs out of memory
        $wbmp = "\x00\x00\xAE\x70\xAE\x70" . str_repeat("\x00", 42);

        $this->expectException(ImageLoadException::class);
        (new $driver())->fromString($wbmp);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testGd2IsRefused(string $driver): void
    {
        ob_start();
        imagegd2(self::gd(10, 10));

        $this->expectException(ImageLoadException::class);
        (new $driver())->fromString((string) ob_get_clean());
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testCameraRawBrandIsRefused(string $driver): void
    {
        $this->expectException(ImageLoadException::class);
        $this->expectExceptionMessage('not a supported raster image');
        (new $driver())->fromString("\x00\x00\x00\x18ftypcrx \x00\x00\x00\x01crx isom" . str_repeat("\x00", 64));
    }

    // ── AVIF announcing more data than it has ─────────────────────────────

    /** @return iterable<string, array{string}> */
    public static function avifBoxes(): iterable
    {
        yield 'metadata box' => ['meta'];
        yield 'item locations' => ['iloc'];
        yield 'properties' => ['iprp'];
        yield 'image data' => ['mdat'];
    }

    #[DataProvider('avifBoxes')]
    #[RequiresFunction('imageavif')]
    public function testAvifWithOversizedBoxIsRefusedByGd(string $box): void
    {
        $avif     = self::avif();
        $position = strpos($avif, $box);
        self::assertIsInt($position);

        $this->expectException(ImageLoadException::class);
        (new GDDriver())->fromString(substr_replace($avif, "\x60\x00\x00\x00", $position - 4, 4));
    }

    #[RequiresFunction('imageavif')]
    public function testAvifWithOversizedItemIsRefusedByGd(): void
    {
        $avif     = self::avif();
        $position = strpos($avif, 'iloc');
        self::assertIsInt($position);

        // "iloc" version 0, 4-byte offsets and lengths: the last 4 bytes of the box are a length
        $header = substr($avif, $position - 4, 4);
        $size   = ord($header[2]) << 8 | ord($header[3]);

        $this->expectException(ImageLoadException::class);
        (new GDDriver())->fromString(substr_replace($avif, "\x60\x00\x00\x00", $position - 4 + $size - 4, 4));
    }

    #[RequiresFunction('imageavif')]
    public function testValidAvifIsStillRead(): void
    {
        self::assertSame(40, (new GDDriver())->fromString(self::avif())->getWidth());
    }

    public function testAvifExtentsWithoutDescriptionAreRefused(): void
    {
        // "iloc" version 0, sizes of 0 byte: 4000 items of 65535 extents each, in 24 kB
        $items = str_repeat("\x00\x01\x00\x00\xFF\xFF", 4000);
        $iloc  = "iloc\x00\x00\x00\x00\x00\x00" . pack('n', 4000) . $items;
        $meta  = "meta\x00\x00\x00\x00" . pack('N', strlen($iloc) + 4) . $iloc;
        $start = microtime(true);

        self::assertFalse(AvifStructure::isSound(pack('N', strlen($meta) + 4) . $meta));
        self::assertLessThan(1.0, microtime(true) - $start);
    }

    #[RequiresFunction('imageavif')]
    public function testDeeplyNestedAvifBoxesAreRefused(): void
    {
        $boxes = '';
        for ($i = 0; $i < 5000; $i++) {
            $boxes = pack('N', strlen($boxes) + 8) . 'iprp' . $boxes;
        }

        $this->expectException(ImageLoadException::class);
        (new GDDriver())->fromString(self::avif() . $boxes);
    }

    #[RequiresFunction('imageavif')]
    public function testAvifWithAGenericBrandIsRecognised(): void
    {
        $avif = substr_replace(self::avif(), 'mif1', 8, 4);

        self::assertSame(Format::AVIF, (new GDDriver())->fromString($avif)->getFormat());

        // Same file without "avif" among the compatible brands: HEIC, unknown to GD
        $this->expectException(ImageLoadException::class);
        $this->expectExceptionMessage('GD cannot read HEIC images');
        (new GDDriver())->fromString(str_replace('avif', 'heic', $avif));
    }

    // ── Pixel limit ───────────────────────────────────────────────────────

    #[RequiresPhpExtension('imagick')]
    public function testLimitCountsEveryPageOfTiff(): void
    {
        $tiff = self::sequence([[1, 1], [1100, 1100]], 'tiff');

        $this->expectException(ImageLimitExceededException::class);
        (new ImagickDriver())->limitPixels(1_000_000)->fromString($tiff);
    }

    #[RequiresPhpExtension('imagick')]
    public function testLimitCountsEveryFrameOfGif(): void
    {
        $gif = self::sequence(array_fill(0, 5, [500, 500]), 'gif');

        self::assertSame(5, (new ImagickDriver())->limitPixels(1_250_000)->fromString($gif)->getFrameCount());

        $this->expectException(ImageLimitExceededException::class);
        (new ImagickDriver())->limitPixels(1_249_999)->fromString($gif);
    }

    #[RequiresPhpExtension('imagick')]
    public function testLimitCountsTheCanvasOfAnAnimation(): void
    {
        // Two 10×10 frames on a 2000×2000 screen become two 2000×2000 images
        $gif = self::sequence([[10, 10], [10, 10]], 'gif', [2000, 2000]);

        $this->expectException(ImageLimitExceededException::class);
        (new ImagickDriver())->limitPixels(5_000_000)->fromString($gif);
    }

    #[RequiresPhpExtension('imagick')]
    public function testCopyKeepsTheLimit(): void
    {
        $copy = (new ImagickDriver())->limitPixels(1_000)->fromBlank(10, 10)->copy();

        $this->expectException(ImageLimitExceededException::class);
        $copy->fromBlank(100, 100);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testLimitAppliesToRotation(string $driver): void
    {
        $image = (new $driver())->limitPixels(10_000)->fromBlank(100, 100);

        $this->expectException(ImageLimitExceededException::class);
        $image->rotate(45.0);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testCountBeyondIntegersIsReportedByTheLimit(string $driver): void
    {
        $image = (new $driver())->limitPixels(10_000)->fromBlank(10, 10);

        $this->expectException(ImageLimitExceededException::class);
        $image->resize(10 ** 10, 10 ** 10);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testImpossibleDimensionsAreReportedByThePackage(string $driver): void
    {
        $image = (new $driver())->fromBlank(10, 10);

        $this->expectException(ImageExceptionInterface::class);
        $image->resize(PHP_INT_MAX, null);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testCoverOfVeryNarrowImageDoesNotScaleAllOfIt(string $driver): void
    {
        $image = (new $driver())->fromBlank(1, 6_000, Color::fromRgb(255, 0, 0));
        $start = microtime(true);

        $image->resize(300, 300, Fit::COVER);

        self::assertSame([300, 300], [$image->getWidth(), $image->getHeight()]);
        self::assertLessThan(5.0, microtime(true) - $start);
    }

    // ── State ─────────────────────────────────────────────────────────────

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testFailedLoadKeepsThePreviousImage(string $driver): void
    {
        $image = (new $driver())->fromBlank(30, 20)->limitPixels(1_000);

        try {
            $image->fromString(self::png(100, 100));
            self::fail('The limit is exceeded.');
        } catch (ImageLimitExceededException) {
            self::assertSame([30, 20], [$image->getWidth(), $image->getHeight()]);
        }
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testQualityIsForgottenByTheNextImage(string $driver): void
    {
        $jpeg     = (new $driver())->fromString(self::png(64, 64))->toJpeg()->toString();
        $expected = (new $driver())->fromString($jpeg)->toString();

        $image = (new $driver())->fromString(self::png(64, 64))->toPng(6);
        self::assertSame(strlen($expected), strlen($image->fromString($jpeg)->toString()));

        // 85 is not a PNG compression level
        $image->toJpeg(85)->fromString(self::png(64, 64));
        self::assertStringStartsWith("\x89PNG", $image->toString());
    }

    // ── Partial writes ────────────────────────────────────────────────────

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testStreamReceivesTheWholeImage(string $driver): void
    {
        $image    = (new $driver())->fromString(self::png(64, 64));
        $received = '';
        $stream   = $this->createStub(StreamInterface::class);
        $stream->method('write')->willReturnCallback(static function (string $data) use (&$received): int {
            $part      = substr($data, 0, 100);
            $received .= $part;

            return strlen($part);
        });

        $image->toStream($stream);
        self::assertSame($image->toString(), $received);
    }

    /** @param class-string<DriverInterface> $driver */
    #[DataProvider('drivers')]
    public function testStreamFailureIsReportedByThePackage(string $driver): void
    {
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('write')->willThrowException(new \RuntimeException('detached'));

        $this->expectException(ImageSaveException::class);
        (new $driver())->fromBlank(5, 5)->toStream($stream);
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private static function gd(int $width, int $height): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);

        for ($i = 0; $i < $width; $i++) {
            imageline($image, $i, 0, $width - $i, $height, $i * 1027 & 0xFFFFFF);
        }

        return $image;
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private static function png(int $width, int $height): string
    {
        ob_start();
        imagepng(self::gd($width, $height));

        return (string) ob_get_clean();
    }

    private static function avif(): string
    {
        ob_start();
        imageavif(self::gd(40, 30));

        return (string) ob_get_clean();
    }

    /**
     * @param non-empty-list<array{int, int}> $sizes
     * @param array{int, int}|null            $screen
     */
    private static function sequence(array $sizes, string $format, ?array $screen = null): string
    {
        $sequence = new Imagick();
        foreach ($sizes as $index => [$width, $height]) {
            $sequence->newImage($width, $height, $index % 2 === 0 ? 'red' : 'blue', $format);
            if ($screen !== null) {
                $sequence->setImagePage($screen[0], $screen[1], $index, $index);
            }
        }

        $sequence->setFormat($format);

        return $sequence->getImagesBlob();
    }
}
