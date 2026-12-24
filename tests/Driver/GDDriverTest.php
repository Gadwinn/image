<?php

declare(strict_types=1);

namespace G\Image\Tests\Driver;

use G\Image\Color\Color;
use G\Image\Driver\DriverInterface;
use G\Image\Driver\GDDriver;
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
use GdImage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

#[CoversClass(GDDriver::class)]
#[RequiresPhpExtension('gd')]
final class GDDriverTest extends TestCase
{
    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Build a minimal in-memory PNG binary string using GD directly.
     */
    private function makePng(int $width = 20, int $height = 20): string
    {
        $img = imagecreatetruecolor($width, $height);
        assert($img !== false);

        $color = imagecolorallocate($img, 200, 100, 50);
        assert($color !== false);

        imagefill($img, 0, 0, $color);
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    /**
     * Build a minimal in-memory JPEG binary string using GD directly.
     */
    private function makeJpeg(int $width = 20, int $height = 20): string
    {
        $img = imagecreatetruecolor($width, $height);
        assert($img !== false);

        $color = imagecolorallocate($img, 200, 100, 50);
        assert($color !== false);

        imagefill($img, 0, 0, $color);
        ob_start();
        imagejpeg($img, null, 85);

        return (string) ob_get_clean();
    }

    /**
     * Build a 30×30 PNG with a 10×10 red square centered at (10, 10) on a white canvas.
     * Useful for testing trim operations.
     */
    private function makeNonUniformPng(int $totalSize = 30, int $innerSize = 10, int $offset = 10): string
    {
        $img = imagecreatetruecolor($totalSize, $totalSize);
        assert($img !== false);

        $white = imagecolorallocate($img, 255, 255, 255);
        assert($white !== false);
        imagefill($img, 0, 0, $white);

        $red = imagecolorallocate($img, 255, 0, 0);
        assert($red !== false);
        imagefilledrectangle(
            $img,
            $offset,
            $offset,
            $offset + $innerSize - 1,
            $offset + $innerSize - 1,
            $red,
        );

        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    /**
     * Return a loaded GDDriver instance backed by a 20×20 PNG.
     */
    private function loaded(int $width = 20, int $height = 20): GDDriver
    {
        return (new GDDriver())->fromString($this->makePng($width, $height));
    }

    // =========================================================================
    // Constructor
    // =========================================================================

    public function testInstantiationSucceedsWhenGdIsLoaded(): void
    {
        $driver = new GDDriver();
        self::assertFalse($driver->isLoaded());
    }

    // =========================================================================
    // InputInterface
    // =========================================================================

    public function testFromStringLoadsPng(): void
    {
        $driver = (new GDDriver())->fromString($this->makePng());
        self::assertTrue($driver->isLoaded());
        self::assertSame(Format::PNG, $driver->getFormat());
    }

    public function testFromStringLoadsJpeg(): void
    {
        $driver = (new GDDriver())->fromString($this->makeJpeg());
        self::assertTrue($driver->isLoaded());
        self::assertSame(Format::JPEG, $driver->getFormat());
    }

    public function testFromStringThrowsOnInvalidData(): void
    {
        $this->expectException(ImageLoadException::class);
        (new GDDriver())->fromString('not image data at all');
    }

    public function testFromBase64LoadsImage(): void
    {
        $driver = (new GDDriver())->fromBase64(base64_encode($this->makePng()));
        self::assertTrue($driver->isLoaded());
        self::assertSame(Format::PNG, $driver->getFormat());
    }

    public function testFromBase64ThrowsOnInvalidPayload(): void
    {
        $this->expectException(ImageLoadException::class);
        (new GDDriver())->fromBase64('!!!invalid base64!!!');
    }

    public function testFromBlobAcceptsGdImage(): void
    {
        $gd = imagecreatefromstring($this->makePng());
        assert($gd instanceof GdImage);

        $driver = (new GDDriver())->fromBlob($gd);
        self::assertTrue($driver->isLoaded());
    }

    public function testFromBlobAcceptsBinaryString(): void
    {
        $driver = (new GDDriver())->fromBlob($this->makePng());
        self::assertTrue($driver->isLoaded());
    }

    public function testFromBlobThrowsOnUnsupportedType(): void
    {
        $this->expectException(ImageLoadException::class);
        (new GDDriver())->fromBlob(42);
    }

    public function testFromResourceLoadsImage(): void
    {
        $tmp = tmpfile();
        assert($tmp !== false);

        fwrite($tmp, $this->makePng());
        rewind($tmp);

        $driver = (new GDDriver())->fromResource($tmp);
        self::assertTrue($driver->isLoaded());

        fclose($tmp);
    }

    public function testFromResourceThrowsOnNonResource(): void
    {
        $this->expectException(ImageLoadException::class);
        (new GDDriver())->fromResource('not a resource');
    }

    public function testFromStreamLoadsImage(): void
    {
        $png    = $this->makePng();
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('__toString')->willReturn($png);

        $driver = (new GDDriver())->fromStream($stream);
        self::assertTrue($driver->isLoaded());
    }

    public function testFromStreamThrowsOnEmptyStream(): void
    {
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('__toString')->willReturn('');

        $this->expectException(ImageLoadException::class);
        (new GDDriver())->fromStream($stream);
    }

    public function testFromFileLoadsImageFromDisk(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'gd_test') . '.png';
        file_put_contents($path, $this->makePng());

        try {
            $driver = (new GDDriver())->fromFile($path);
            self::assertTrue($driver->isLoaded());
            self::assertSame(Format::PNG, $driver->getFormat());
        } finally {
            @unlink($path);
        }
    }

    public function testFromFileThrowsOnMissingFile(): void
    {
        $this->expectException(ImageLoadException::class);
        (new GDDriver())->fromFile('/nonexistent/path/image.png');
    }

    public function testFromFileWithJpegCoversExifBlock(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'gd_jpeg_') . '.jpg';

        try {
            imagejpeg(imagecreatetruecolor(20, 20), $path);
            $driver = (new GDDriver())->fromFile($path);
            self::assertSame(Format::JPEG, $driver->getFormat());
        } finally {
            @unlink($path);
        }
    }

    // =========================================================================
    // OutputInterface
    // =========================================================================

    public function testToStringReturnsBinaryData(): void
    {
        $data = $this->loaded()->toPng()->toString();
        self::assertNotEmpty($data);
        self::assertStringStartsWith("\x89PNG", $data);
    }

    public function testToBase64ReturnsValidBase64(): void
    {
        $b64 = $this->loaded()->toPng()->toBase64();
        self::assertNotEmpty($b64);
        self::assertNotFalse(base64_decode($b64, true));
    }

    public function testToBlobReturnsGdImage(): void
    {
        $blob = $this->loaded()->toBlob();
        self::assertInstanceOf(GdImage::class, $blob);
    }

    public function testSaveWritesFileToDisk(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'gd_save') . '.png';

        try {
            $this->loaded()->toPng()->save($path);
            self::assertFileExists($path);
            self::assertGreaterThan(0, filesize($path));
        } finally {
            @unlink($path);
        }
    }

    public function testToResourceWritesToStream(): void
    {
        $tmp = tmpfile();
        assert($tmp !== false);

        $this->loaded()->toPng()->toResource($tmp);
        self::assertGreaterThan(0, ftell($tmp));

        fclose($tmp);
    }

    public function testToStreamWritesToPsrStream(): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->expects(self::once())->method('write')->willReturnCallback(strlen(...));

        $this->loaded()->toPng()->toStream($stream);
    }

    public function testToStringThrowsWhenNoImageLoaded(): void
    {
        $this->expectException(ImageLoadException::class);
        (new GDDriver())->toString();
    }

    // =========================================================================
    // MetadataInterface
    // =========================================================================

    public function testGetWidthAndHeightMatchCreationSize(): void
    {
        $driver = $this->loaded(80, 60);
        self::assertSame(80, $driver->getWidth());
        self::assertSame(60, $driver->getHeight());
    }

    public function testGetFormatReturnsPngForPngInput(): void
    {
        self::assertSame(Format::PNG, $this->loaded()->getFormat());
    }

    public function testGetExifReturnsArrayForJpegInput(): void
    {
        $driver = (new GDDriver())->fromString($this->makeJpeg());
        self::assertIsArray($driver->getExif());
    }

    public function testGetExifThrowsForNonJpeg(): void
    {
        $this->expectException(UnsupportedOperationException::class);
        $this->loaded()->getExif(); // loaded as PNG
    }

    public function testSetExifAlwaysThrows(): void
    {
        $this->expectException(UnsupportedOperationException::class);
        $this->loaded()->setExif(['Author' => 'Test']);
    }

    public function testGetIptcThrowsForNonJpeg(): void
    {
        $this->expectException(UnsupportedOperationException::class);
        $this->loaded()->getIptc();
    }

    public function testSetIptcAlwaysThrows(): void
    {
        $this->expectException(UnsupportedOperationException::class);
        $this->loaded()->setIptc([]);
    }

    public function testStripMetadataClearsExifArray(): void
    {
        $driver = (new GDDriver())->fromString($this->makeJpeg());
        $driver->stripMetadata();
        self::assertSame([], $driver->getExif());
    }

    // =========================================================================
    // ResizableInterface
    // =========================================================================

    public function testResizeFillProducesExactDimensions(): void
    {
        $driver = $this->loaded(100, 100);
        $driver->resize(50, 30, Fit::FILL);
        self::assertSame(50, $driver->getWidth());
        self::assertSame(30, $driver->getHeight());
    }

    public function testResizeContainProducesCorrectDimensions(): void
    {
        $driver = $this->loaded(100, 100);
        $driver->resize(50, 50, Fit::CONTAIN);
        self::assertSame(50, $driver->getWidth());
        self::assertSame(50, $driver->getHeight());
    }

    public function testResizeCoverProducesExactDimensions(): void
    {
        $driver = $this->loaded(100, 100);
        $driver->resize(40, 60, Fit::COVER);
        self::assertSame(40, $driver->getWidth());
        self::assertSame(60, $driver->getHeight());
    }

    public function testResizeWidthOnlyComputesMissingHeight(): void
    {
        $driver = $this->loaded(100, 50);
        $driver->resize(50, null, Fit::FILL);
        self::assertSame(50, $driver->getWidth());
        self::assertSame(25, $driver->getHeight());
    }

    public function testResizeHeightOnlyComputesMissingWidth(): void
    {
        $driver = $this->loaded(100, 50);
        $driver->resize(null, 25, Fit::FILL);
        self::assertSame(50, $driver->getWidth());
        self::assertSame(25, $driver->getHeight());
    }

    public function testResizeThrowsWhenBothDimensionsAreNull(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->resize(null, null);
    }

    public function testResizeThrowsOnNegativeWidth(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->resize(-10, 20);
    }

    public function testResizeThrowsOnZeroHeight(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->resize(20, 0);
    }

    public function testScaleHalvesDimensions(): void
    {
        $driver = $this->loaded(100, 80);
        $driver->scale(50);
        self::assertSame(50, $driver->getWidth());
        self::assertSame(40, $driver->getHeight());
    }

    public function testScaleThrowsOnZeroPercentage(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->scale(0);
    }

    public function testScaleThrowsOnNegativePercentage(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->scale(-10);
    }

    // =========================================================================
    // CroppableInterface
    // =========================================================================

    public function testCropProducesCorrectDimensions(): void
    {
        $driver = $this->loaded(100, 100);
        $driver->crop(40, 30, 5, 5);
        self::assertSame(40, $driver->getWidth());
        self::assertSame(30, $driver->getHeight());
    }

    public function testCropThrowsOnNegativeDimension(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->crop(-1, 10);
    }

    public function testCropThrowsWhenRegionExceedsBounds(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        // 20×20 image, request 30 wide at x=0 → out of bounds
        $this->loaded(20, 20)->crop(30, 10);
    }

    public function testTrimOnSolidColorImageDoesNotThrow(): void
    {
        // Entirely uniform color → nothing to trim, image must remain loaded.
        $driver = $this->loaded(30, 30);
        $driver->trim(0);
        self::assertTrue($driver->isLoaded());
    }

    // =========================================================================
    // TransformableInterface
    // =========================================================================

    public function testRotate90DegreesSwapsDimensions(): void
    {
        $driver = $this->loaded(40, 20);
        $driver->rotate(90.0);
        // 40×20 rotated 90° clockwise → 20×40
        self::assertSame(20, $driver->getWidth());
        self::assertSame(40, $driver->getHeight());
    }

    public function testRotate0DegreesPreservesDimensions(): void
    {
        $driver = $this->loaded(30, 30);
        $driver->rotate(0.0);
        self::assertSame(30, $driver->getWidth());
        self::assertSame(30, $driver->getHeight());
    }

    public function testRotateThrowsOnNonFiniteAngle(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->rotate(INF);
    }

    public function testFlipHorizontalPreservesDimensions(): void
    {
        $driver = $this->loaded(30, 20);
        $driver->flip(Flip::HORIZONTAL);
        self::assertSame(30, $driver->getWidth());
        self::assertSame(20, $driver->getHeight());
    }

    public function testFlipVerticalPreservesDimensions(): void
    {
        $driver = $this->loaded(30, 20);
        $driver->flip(Flip::VERTICAL);
        self::assertSame(30, $driver->getWidth());
        self::assertSame(20, $driver->getHeight());
    }

    public function testFlipBothPreservesDimensions(): void
    {
        $driver = $this->loaded(30, 20);
        $driver->flip(Flip::BOTH);
        self::assertSame(30, $driver->getWidth());
        self::assertSame(20, $driver->getHeight());
    }

    // =========================================================================
    // FilterableInterface
    // =========================================================================

    public function testBlurExecutesWithoutException(): void
    {
        $this->loaded()->blur(2);
        self::assertTrue(true);
    }

    public function testBlurThrowsOnZeroAmount(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->blur(0);
    }

    public function testSharpenExecutesWithoutException(): void
    {
        $this->loaded()->sharpen(1);
        self::assertTrue(true);
    }

    public function testSharpenThrowsOnZeroAmount(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->sharpen(0);
    }

    public function testBrightnessExecutesWithoutException(): void
    {
        $this->loaded()->brightness(50);
        self::assertTrue(true);
    }

    public function testBrightnessThrowsWhenOutOfRange(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->brightness(101);
    }

    public function testContrastExecutesWithoutException(): void
    {
        $this->loaded()->contrast(-30);
        self::assertTrue(true);
    }

    public function testContrastThrowsWhenOutOfRange(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->contrast(-101);
    }

    public function testGrayscaleExecutesWithoutException(): void
    {
        $this->loaded()->grayscale();
        self::assertTrue(true);
    }

    public function testNegateExecutesWithoutException(): void
    {
        $this->loaded()->negate();
        self::assertTrue(true);
    }

    public function testSepiaExecutesWithoutException(): void
    {
        $this->loaded()->sepia();
        self::assertTrue(true);
    }

    public function testEmbossExecutesWithoutException(): void
    {
        $this->loaded()->emboss();
        self::assertTrue(true);
    }

    // =========================================================================
    // ConvertibleInterface
    // =========================================================================

    public function testToJpegChangesFormatAndOutputsMagicBytes(): void
    {
        $data = $this->loaded()->toJpeg(90)->toString();
        self::assertStringStartsWith("\xFF\xD8", $data);
        self::assertSame(Format::JPEG, $this->loaded()->toJpeg()->getFormat());
    }

    public function testToPngChangesFormatAndOutputsMagicBytes(): void
    {
        $data = $this->loaded()->toPng()->toString();
        self::assertStringStartsWith("\x89PNG", $data);
        self::assertSame(Format::PNG, $this->loaded()->toPng()->getFormat());
    }

    public function testToGifChangesFormatAndOutputsMagicBytes(): void
    {
        $data = $this->loaded()->toGif()->toString();
        self::assertStringStartsWith('GIF', $data);
        self::assertSame(Format::GIF, $this->loaded()->toGif()->getFormat());
    }

    public function testToTiffAlwaysThrowsUnsupportedFormatException(): void
    {
        $this->expectException(UnsupportedFormatException::class);
        $this->loaded()->toTiff();
    }

    public function testToHeicAlwaysThrowsUnsupportedFormatException(): void
    {
        $this->expectException(UnsupportedFormatException::class);
        $this->loaded()->toHeic();
    }

    public function testToJxlAlwaysThrowsUnsupportedFormatException(): void
    {
        $this->expectException(UnsupportedFormatException::class);
        $this->loaded()->toJxl();
    }

    public function testDoesNotSupportJxlFormat(): void
    {
        self::assertFalse((new GDDriver())->supportsFormat(Format::JXL));
    }

    public function testToFormatDelegatesToCorrectConverter(): void
    {
        $driver = $this->loaded()->toFormat(Format::PNG);
        self::assertSame(Format::PNG, $driver->getFormat());
    }

    public function testToFormatThrowsForTiff(): void
    {
        $this->expectException(UnsupportedFormatException::class);
        $this->loaded()->toFormat(Format::TIFF);
    }

    // =========================================================================
    // CompositionInterface
    // =========================================================================

    public function testRectDrawsWithoutException(): void
    {
        $this->loaded(100, 100)->rect(10, 10, 30, 20, Color::fromRgba(255, 0, 0, 1.0));
        self::assertTrue(true);
    }

    public function testRectThrowsOnNonPositiveDimension(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->rect(0, 0, -5, 20, Color::fromRgba(0, 0, 0, 1.0));
    }

    public function testRectWithFillColorDrawsWithoutException(): void
    {
        $this->loaded(100, 100)->rect(
            5,
            5,
            40,
            40,
            Color::fromRgba(255, 0, 0, 1.0),
            Color::fromRgba(0, 255, 0, 0.5),
        );
        self::assertTrue(true);
    }

    public function testEllipseDrawsWithoutException(): void
    {
        $this->loaded(100, 100)->ellipse(50, 50, 40, 30, Color::fromRgba(0, 255, 0, 1.0));
        self::assertTrue(true);
    }

    public function testEllipseThrowsOnNonPositiveDimension(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->ellipse(10, 10, 0, 20, Color::fromRgba(0, 0, 0, 1.0));
    }

    public function testLineDrawsWithoutException(): void
    {
        $this->loaded(100, 100)->line(0, 0, 99, 99, Color::fromRgba(0, 0, 255, 1.0));
        self::assertTrue(true);
    }

    public function testArcDrawsWithoutException(): void
    {
        $this->loaded(100, 100)->arc(50, 50, 80, 80, 0, 180, Color::fromRgba(255, 128, 0, 1.0));
        self::assertTrue(true);
    }

    public function testArcThrowsOnNonPositiveDimension(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->arc(10, 10, -1, 20, 0, 90, Color::fromRgba(0, 0, 0, 1.0));
    }

    public function testWatermarkOverlaysAnotherGdDriverInstance(): void
    {
        $base      = $this->loaded(100, 100);
        $watermark = $this->loaded(20, 20);
        $base->watermark($watermark, Position::BOTTOM_RIGHT);
        self::assertTrue($base->isLoaded());
    }

    public function testWatermarkOpacityBoundaryThrows(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $base      = $this->loaded(100, 100);
        $watermark = $this->loaded(20, 20);
        $base->watermark($watermark, Position::BOTTOM_RIGHT, 200); // > 100
    }

    // =========================================================================
    // AnimatableInterface
    // =========================================================================

    public function testGetFrameCountReturns1WhenLoaded(): void
    {
        self::assertSame(1, $this->loaded()->getFrameCount());
    }

    public function testGetFrameCountReturns0WhenNotLoaded(): void
    {
        self::assertSame(0, (new GDDriver())->getFrameCount());
    }

    public function testGetFramesReturnsListWithSingleGdImage(): void
    {
        $frames = $this->loaded()->getFrames();
        self::assertCount(1, $frames);
        self::assertInstanceOf(GdImage::class, $frames[0]);
    }

    public function testGetFramesReturnsEmptyListWhenNotLoaded(): void
    {
        self::assertSame([], (new GDDriver())->getFrames());
    }

    public function testGetFrameReturnsGdImageForIndex0(): void
    {
        $frame = $this->loaded()->getFrame(0);
        self::assertInstanceOf(GdImage::class, $frame);
    }

    public function testGetFrameThrowsForOutOfBoundsIndex(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->getFrame(1);
    }

    public function testAddFrameThrowsUnsupportedOperationException(): void
    {
        $this->expectException(UnsupportedOperationException::class);
        $this->loaded()->addFrame(null, 100);
    }

    public function testRemoveFrameThrowsUnsupportedOperationException(): void
    {
        $this->expectException(UnsupportedOperationException::class);
        $this->loaded()->removeFrame(0);
    }

    public function testGetFrameDelayReturns0ForIndex0(): void
    {
        self::assertSame(0, $this->loaded()->getFrameDelay(0));
    }

    public function testGetFrameDelayThrowsForOutOfBoundsIndex(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->getFrameDelay(2);
    }

    public function testSetFrameDelayThrowsUnsupportedOperationException(): void
    {
        $this->expectException(UnsupportedOperationException::class);
        $this->loaded()->setFrameDelay(0, 100);
    }

    public function testGetLoopCountAlwaysReturns0(): void
    {
        self::assertSame(0, $this->loaded()->getLoopCount());
    }

    public function testSetLoopCountThrowsUnsupportedOperationException(): void
    {
        $this->expectException(UnsupportedOperationException::class);
        $this->loaded()->setLoopCount(3);
    }

    // =========================================================================
    // CapabilityInterface
    // =========================================================================

    public function testSupportsJpegFormat(): void
    {
        self::assertTrue((new GDDriver())->supportsFormat(Format::JPEG));
    }

    public function testSupportsPngFormat(): void
    {
        self::assertTrue((new GDDriver())->supportsFormat(Format::PNG));
    }

    public function testSupportsGifFormat(): void
    {
        self::assertTrue((new GDDriver())->supportsFormat(Format::GIF));
    }

    public function testDoesNotSupportTiffFormat(): void
    {
        self::assertFalse((new GDDriver())->supportsFormat(Format::TIFF));
    }

    public function testDoesNotSupportHeicFormat(): void
    {
        self::assertFalse((new GDDriver())->supportsFormat(Format::HEIC));
    }

    public function testSupportsResizeOperation(): void
    {
        self::assertTrue((new GDDriver())->supportsOperation('resize'));
    }

    public function testSupportsRotateOperation(): void
    {
        self::assertTrue((new GDDriver())->supportsOperation('rotate'));
    }

    public function testDoesNotSupportUnknownOperation(): void
    {
        self::assertFalse((new GDDriver())->supportsOperation('unknownOperation'));
    }

    public function testGetSupportedFormatsAlwaysContainsBaseTriple(): void
    {
        $formats = (new GDDriver())->getSupportedFormats();
        self::assertContains(Format::JPEG, $formats);
        self::assertContains(Format::PNG, $formats);
        self::assertContains(Format::GIF, $formats);
    }

    // =========================================================================
    // ImageStateInterface
    // =========================================================================

    public function testIsLoadedReturnsFalseBeforeAnyInput(): void
    {
        self::assertFalse((new GDDriver())->isLoaded());
    }

    public function testIsLoadedReturnsTrueAfterFromString(): void
    {
        self::assertTrue($this->loaded()->isLoaded());
    }

    public function testCopyCreatesIndependentInstance(): void
    {
        $original = $this->loaded(50, 50);
        $copy     = $original->copy();

        self::assertTrue($copy->isLoaded());
        self::assertSame($original->getWidth(), $copy->getWidth());
        self::assertSame($original->getHeight(), $copy->getHeight());
        self::assertSame($original->getFormat(), $copy->getFormat());

        // Resize original — copy must be unaffected.
        $original->resize(10, 10, Fit::FILL);
        self::assertSame(50, $copy->getWidth());
        self::assertSame(50, $copy->getHeight());
    }

    public function testDestroyUnsetsLoadedState(): void
    {
        $driver = $this->loaded();
        self::assertTrue($driver->isLoaded());
        $driver->destroy();
        self::assertFalse($driver->isLoaded());
    }

    public function testOperationThrowsAfterDestroy(): void
    {
        $driver = $this->loaded();
        $driver->destroy();

        $this->expectException(ImageLoadException::class);
        $driver->toString();
    }

    // =========================================================================
    // Fluent chaining
    // =========================================================================

    public function testMethodChainingReturnsSameInstance(): void
    {
        $driver = $this->loaded(60, 60);
        $result = $driver
            ->resize(40, 40, Fit::FILL)
            ->grayscale()
            ->toPng();

        self::assertSame($driver, $result);
    }

    public function testCompleteRoundTrip(): void
    {
        // Load → transform → save → reload → verify dimensions
        $tmpPath = tempnam(sys_get_temp_dir(), 'gd_rt') . '.png';

        try {
            $this->loaded(100, 100)
                ->resize(60, 40, Fit::FILL)
                ->toPng()
                ->save($tmpPath);

            $reloaded = (new GDDriver())->fromFile($tmpPath);
            self::assertSame(60, $reloaded->getWidth());
            self::assertSame(40, $reloaded->getHeight());
            self::assertSame(Format::PNG, $reloaded->getFormat());
        } finally {
            @unlink($tmpPath);
        }
    }

    // =========================================================================
    // fromUrl
    // =========================================================================

    public function testFromUrlThrowsOnUnreachableUrl(): void
    {
        $nonExistent = 'file://' . sys_get_temp_dir() . '/gd_no_such_image_test_xyz.png';

        $this->expectException(ImageLoadException::class);
        (new GDDriver())->fromUrl($nonExistent);
    }

    // =========================================================================
    // trim — validation and pixel tracking
    // =========================================================================

    public function testTrimThrowsOnNegativeThreshold(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->trim(-1);
    }

    public function testTrimThrowsOnThresholdAboveMax(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->trim(256);
    }

    public function testTrimActuallyTrimsNonUniformImage(): void
    {
        // 30×30 white canvas with a 10×10 red square at (10, 10).
        // After trim(0), only the bounding box of the red square should remain.
        $driver = (new GDDriver())->fromString($this->makeNonUniformPng(30, 10, 10));
        $driver->trim(0);

        self::assertSame(10, $driver->getWidth());
        self::assertSame(10, $driver->getHeight());
    }

    // =========================================================================
    // scale — zero-dimension guard
    // =========================================================================

    public function testScaleThrowsWhenResultHasZeroDimension(): void
    {
        // A 1×1 image scaled to 1 % yields round(1 * 1 / 100) = 0 pixels.
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded(1, 1)->scale(1);
    }

    // =========================================================================
    // resize — upscale=false paths
    // =========================================================================

    public function testResizeFillWithUpscaleFalseCapsDimensionsToSource(): void
    {
        // Source 20×20, target 100×100, upscale=false: result must stay 20×20.
        $driver = $this->loaded(20, 20)->resize(
            100,
            100,
            Fit::FILL,
            Position::MIDDLE_CENTER,
            null,
            false,
        );

        self::assertSame(20, $driver->getWidth());
        self::assertSame(20, $driver->getHeight());
    }

    public function testResizeCoverWithUpscaleFalseProducesTargetSizeCanvas(): void
    {
        // COVER always produces a canvas at the target dimensions.
        $driver = $this->loaded(20, 20)->resize(
            100,
            100,
            Fit::COVER,
            Position::MIDDLE_CENTER,
            null,
            false,
        );

        self::assertSame(100, $driver->getWidth());
        self::assertSame(100, $driver->getHeight());
    }

    public function testResizeContainWithUpscaleFalseProducesTargetSizeCanvas(): void
    {
        // CONTAIN canvas is always target-sized; content is not upscaled.
        $driver = $this->loaded(20, 20)->resize(
            100,
            100,
            Fit::CONTAIN,
            Position::MIDDLE_CENTER,
            null,
            false,
        );

        self::assertSame(100, $driver->getWidth());
        self::assertSame(100, $driver->getHeight());
    }

    // =========================================================================
    // toFormat — default (unsupported) case
    // =========================================================================

    public function testToFormatDefaultCaseThrowsForUnsupportedFormat(): void
    {
        $this->expectException(UnsupportedFormatException::class);
        $this->loaded()->toFormat(Format::ICO);
    }

    // =========================================================================
    // toWebp / toAvif / toBmp — format setters
    // =========================================================================

    public function testToWebpSetsFormatAndReturnsInstance(): void
    {
        $driver = $this->loaded()->toWebp(80);

        self::assertSame(Format::WEBP, $driver->getFormat());
    }

    public function testToAvifSetsFormatAndReturnsInstance(): void
    {
        $driver = $this->loaded()->toAvif(70);

        self::assertSame(Format::AVIF, $driver->getFormat());
    }

    public function testToBmpSetsFormatAndReturnsInstance(): void
    {
        $driver = $this->loaded()->toBmp();

        self::assertSame(Format::BMP, $driver->getFormat());
    }

    // =========================================================================
    // watermark — OutputInterface path and incompatible type
    // =========================================================================

    public function testWatermarkViaOutputInterfaceAppliesOverlay(): void
    {
        $png  = $this->makePng(10, 10);
        $mock = $this->createStub(DriverInterface::class);
        $mock->method('toString')->willReturn($png);

        $base = $this->loaded(100, 100);
        $base->watermark($mock, Position::TOP_LEFT);

        self::assertTrue($base->isLoaded());
    }

    public function testWatermarkThrowsForIncompatibleType(): void
    {
        $this->expectException(UnsupportedOperationException::class);

        $incompatible = new class implements ImageInterface {};
        $this->loaded(100, 100)->watermark($incompatible, Position::TOP_LEFT);
    }

    public function testWatermarkViaOutputInterfaceWithInvalidDataThrows(): void
    {
        $this->expectException(ImageLoadException::class);

        $brokenWm = $this->createStub(DriverInterface::class);
        $brokenWm->method('toString')->willReturn('not valid image data');

        $this->loaded(100, 100)->watermark($brokenWm, Position::TOP_LEFT);
    }

    // =========================================================================
    // text — validation
    // =========================================================================

    public function testTextThrowsOnInvalidFontSize(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded()->text('hello', 10, 10, '/some/font.ttf', 0, Color::fromRgb(0, 0, 0));
    }

    public function testTextThrowsOnMissingFontFile(): void
    {
        $this->expectException(ImageLoadException::class);
        $this->loaded()->text('hello', 10, 10, '/nonexistent/font_xyz.ttf', 12, Color::fromRgb(0, 0, 0));
    }

    // =========================================================================
    // Composition — fill path coverage
    // =========================================================================

    public function testEllipseWithFillColorDrawsWithoutException(): void
    {
        $this->loaded(100, 100)->ellipse(
            50,
            50,
            40,
            30,
            Color::fromRgba(0, 255, 0, 1.0),
            Color::fromRgb(255, 0, 0),
        );
        self::assertTrue(true);
    }

    public function testArcWithFillColorDrawsWithoutException(): void
    {
        $this->loaded(100, 100)->arc(
            50,
            50,
            80,
            80,
            0,
            180,
            Color::fromRgba(255, 128, 0, 1.0),
            Color::fromRgb(128, 0, 255),
        );
        self::assertTrue(true);
    }

    public function testRectWithTransparentStrokeUsesFilledRectangleOnly(): void
    {
        $this->loaded(100, 100)->rect(
            10,
            10,
            50,
            50,
            Color::transparent(),
            Color::fromRgb(0, 0, 255),
        );
        self::assertTrue(true);
    }

    // =========================================================================
    // DriverAvailabilityInterface
    // =========================================================================

    public function testIsAvailableReturnsTrueWhenGdIsLoaded(): void
    {
        self::assertTrue(GDDriver::isAvailable());
    }

    // =========================================================================
    // fromBlank
    // =========================================================================

    public function testFromBlankCreatesLoadedPngCanvas(): void
    {
        $driver = (new GDDriver())->fromBlank(40, 30);

        self::assertTrue($driver->isLoaded());
        self::assertSame(40, $driver->getWidth());
        self::assertSame(30, $driver->getHeight());
        self::assertSame(Format::PNG, $driver->getFormat());
    }

    public function testFromBlankWithNullBackgroundIsFullyTransparent(): void
    {
        $driver = (new GDDriver())->fromBlank(10, 10);
        $image  = $driver->toBlob();
        self::assertInstanceOf(GdImage::class, $image);

        $rgba = imagecolorat($image, 5, 5);
        $alpha = ($rgba >> 24) & 0x7F;
        self::assertSame(127, $alpha); // GD alpha 127 = fully transparent
    }

    public function testFromBlankWithBackgroundFillsCanvas(): void
    {
        $driver = (new GDDriver())->fromBlank(10, 10, Color::fromRgb(255, 0, 0));
        $image  = $driver->toBlob();
        self::assertInstanceOf(GdImage::class, $image);

        $rgba = imagecolorat($image, 5, 5);
        self::assertSame(255, ($rgba >> 16) & 0xFF); // red channel
    }

    public function testFromBlankThrowsOnZeroWidth(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        (new GDDriver())->fromBlank(0, 10);
    }

    public function testFromBlankThrowsOnNegativeHeight(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        (new GDDriver())->fromBlank(10, -5);
    }

    public function testFromBlankAllowsDrawingOperations(): void
    {
        $driver = (new GDDriver())->fromBlank(50, 50);
        $driver->rect(5, 5, 20, 20, Color::fromRgb(0, 0, 0), Color::fromRgb(0, 255, 0));
        self::assertTrue($driver->isLoaded());
    }

    // =========================================================================
    // text — nullable font (built-in font support) and anchoring
    // =========================================================================

    public function testSupportsBuiltinFontOperation(): void
    {
        self::assertTrue((new GDDriver())->supportsOperation('text.builtinFont'));
    }

    public function testTextWithNullFontPathUsesBuiltinFont(): void
    {
        $driver = $this->loaded(100, 50);
        $driver->text('Hello', 10, 10, null, 12, Color::fromRgb(0, 0, 0));
        self::assertTrue($driver->isLoaded());
    }

    public function testTextWithNullFontPathAndNonZeroAngleThrows(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        $this->loaded(100, 50)->text('Hello', 10, 10, null, 12, Color::fromRgb(0, 0, 0), angle: 45.0);
    }

    public function testTextWithNullFontPathThrowsOnUnrepresentableCharacter(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        // U+20AC (€) is outside ISO-8859-1's representable range.
        $this->loaded(100, 50)->text('€', 10, 10, null, 12, Color::fromRgb(0, 0, 0));
    }

    public function testTextWithNullFontPathAccentedCharacterIsCenteredCorrectly(): void
    {
        // Regression guard for the "measure before converting" ordering trap:
        // if the built-in font conversion happened after measurement, the byte
        // count used for centering would be wrong for a UTF-8 multi-byte string
        // and the rendered pixels would land at a different X than expected.
        $driver = (new GDDriver())->fromBlank(100, 40);
        $driver->text('é', 50, 20, null, 12, Color::fromRgb(255, 255, 255), anchor: Position::MIDDLE_CENTER);

        $plainDriver = (new GDDriver())->fromBlank(100, 40);
        $plainDriver->text('e', 50, 20, null, 12, Color::fromRgb(255, 255, 255), anchor: Position::MIDDLE_CENTER);

        // Both are single-glyph built-in font renders of the same width class;
        // their leftmost lit pixel column must match if centering used the
        // correctly-converted (1-byte) string length rather than the raw
        // UTF-8 byte length of 'é' (2 bytes).
        $accentedImage = $driver->toBlob();
        $plainImage    = $plainDriver->toBlob();
        self::assertInstanceOf(GdImage::class, $accentedImage);
        self::assertInstanceOf(GdImage::class, $plainImage);

        self::assertSame(
            $this->leftmostLitColumn($plainImage, 100, 40),
            $this->leftmostLitColumn($accentedImage, 100, 40),
        );
    }

    /**
     * Find the leftmost X coordinate at which a non-transparent pixel appears.
     */
    private function leftmostLitColumn(GdImage $image, int $width, int $height): int
    {
        for ($x = 0; $x < $width; $x++) {
            for ($y = 0; $y < $height; $y++) {
                $rgba  = imagecolorat($image, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F;
                if ($alpha < 127) {
                    return $x;
                }
            }
        }

        return -1;
    }

    public function testTextWithFontFileAndAnchorMiddleCenterRendersWithoutException(): void
    {
        $fontPath = $this->findSystemTtfFont();
        if ($fontPath === null) {
            $this->markTestSkipped('No TrueType font file found on this system.');
        }

        $driver = $this->loaded(200, 100);
        $driver->text(
            'Hi',
            100,
            50,
            $fontPath,
            16,
            Color::fromRgb(0, 0, 0),
            anchor: Position::MIDDLE_CENTER,
        );
        self::assertTrue($driver->isLoaded());
    }

    public function testTextDefaultAnchorIsTopLeft(): void
    {
        $fontPath = $this->findSystemTtfFont();
        if ($fontPath === null) {
            $this->markTestSkipped('No TrueType font file found on this system.');
        }

        // Rendered near the top-left corner with the default anchor must not throw
        // even though the text would overflow a bottom/right anchored box at (2, 2).
        $driver = $this->loaded(200, 100);
        $driver->text('Hi', 2, 2, $fontPath, 16, Color::fromRgb(0, 0, 0));
        self::assertTrue($driver->isLoaded());
    }

    /**
     * Locate a TrueType font file available on the current system, if any.
     */
    private function findSystemTtfFont(): ?string
    {
        $candidates = [
            'C:\\Windows\\Fonts\\arial.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            '/usr/share/fonts/truetype/freefont/FreeSans.ttf',
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    // =========================================================================
    // PixelLimitInterface
    // =========================================================================

    public function testLimitPixelsIsInactiveByDefault(): void
    {
        // A tiny image must load fine when no limit has been configured.
        $driver = (new GDDriver())->fromString($this->makePng(500, 500));
        self::assertTrue($driver->isLoaded());
    }

    public function testLimitPixelsThrowsOnInvalidValue(): void
    {
        $this->expectException(InvalidImageArgumentException::class);
        (new GDDriver())->limitPixels(0);
    }

    public function testLimitPixelsAllowsNullToDisable(): void
    {
        $driver = (new GDDriver())->limitPixels(100)->limitPixels(null);
        $driver->fromString($this->makePng(50, 50)); // 2500 px, would exceed 100
        self::assertTrue($driver->isLoaded());
    }

    public function testLimitPixelsRejectsFromStringBasedOnHeaderWithoutDecoding(): void
    {
        // 50000×50000 header, but no real pixel data behind it: if the guard
        // decoded the image first, it would run out of memory / fail with a
        // decode error instead of a clean ImageLimitExceededException.
        $data = $this->buildTruncatedPngWithHeaderOnly(50000, 50000);

        $this->expectException(ImageLimitExceededException::class);
        (new GDDriver())->limitPixels(1_000_000)->fromString($data);
    }

    public function testLimitPixelsRejectsFromFileBasedOnHeaderWithoutDecoding(): void
    {
        $data = $this->buildTruncatedPngWithHeaderOnly(50000, 50000);
        $path = tempnam(sys_get_temp_dir(), 'gd_limit_') . '.png';
        file_put_contents($path, $data);

        try {
            $this->expectException(ImageLimitExceededException::class);
            (new GDDriver())->limitPixels(1_000_000)->fromFile($path);
        } finally {
            @unlink($path);
        }
    }

    public function testLimitPixelsAllowsImageUnderTheLimit(): void
    {
        $driver = (new GDDriver())->limitPixels(1_000_000)->fromString($this->makePng(100, 100));
        self::assertTrue($driver->isLoaded());
    }

    public function testLimitPixelsRejectsAlreadyDecodedGdImageViaFromBlob(): void
    {
        // The image is already fully decoded when handed to fromBlob(): the
        // guard cannot prevent the earlier memory allocation, but it must
        // still refuse to proceed with an object that violates the configured limit.
        $gdImage = imagecreatefromstring($this->makePng(200, 200));
        self::assertInstanceOf(GdImage::class, $gdImage);

        $this->expectException(ImageLimitExceededException::class);
        (new GDDriver())->limitPixels(1_000)->fromBlob($gdImage);
    }

    public function testLimitPixelsRejectsFromBlankExceedingTheLimit(): void
    {
        // No header to inspect here — the guard checks width × height directly.
        $this->expectException(ImageLimitExceededException::class);
        (new GDDriver())->limitPixels(1_000)->fromBlank(50, 50); // 2500 px
    }

    /**
     * Build a well-formed PNG signature + IHDR chunk announcing $width×$height,
     * with no IDAT data behind it — parseable by getimagesizefromstring(),
     * but guaranteed to fail a full imagecreatefromstring() decode.
     */
    private function buildTruncatedPngWithHeaderOnly(int $width, int $height): string
    {
        $signature = "\x89PNG\r\n\x1a\n";
        $ihdrData  = pack('NN', $width, $height) . pack('C5', 8, 6, 0, 0, 0);
        $crc       = crc32('IHDR' . $ihdrData);
        $ihdrChunk = pack('N', strlen($ihdrData)) . 'IHDR' . $ihdrData . pack('N', $crc);

        return $signature . $ihdrChunk;
    }

    // =========================================================================
    // Native warning capture — enriched exception messages
    // =========================================================================

    public function testSaveThrowsWithEnrichedMessageWhenDirectoryDoesNotExist(): void
    {
        $this->expectException(ImageSaveException::class);
        $this->loaded()->toPng()->save('/nonexistent/directory/xyz/output.png');
    }

    public function testFromFileWithNoExifDataDoesNotThrow(): void
    {
        // exif_read_data() warns routinely when there is no EXIF segment; this
        // must never surface as a failure — the warning is captured and discarded.
        $path = tempnam(sys_get_temp_dir(), 'gd_no_exif_') . '.jpg';
        imagejpeg(imagecreatetruecolor(10, 10), $path);

        try {
            $driver = (new GDDriver())->fromFile($path);
            self::assertTrue($driver->isLoaded());
            self::assertIsArray($driver->getExif());
        } finally {
            @unlink($path);
        }
    }

    // =========================================================================
    // Review fixes
    // =========================================================================

    public function testFromUrlRefusesAnythingButHttp(): void
    {
        $this->expectException(ImageLoadException::class);
        $this->expectExceptionMessage('Only http and https');

        (new GDDriver())->fromUrl('file:///etc/passwd');
    }

    public function testQualityOutsideTheDocumentedRangeIsRefused(): void
    {
        foreach ([fn () => $this->loaded()->toPng(85), fn () => $this->loaded()->toJpeg(0)] as $call) {
            try {
                $call();
                self::fail('Expected an InvalidImageArgumentException.');
            } catch (InvalidImageArgumentException) {
                self::assertSame(0, ob_get_level() - $this->bufferLevel, 'no output buffer left open');
            }
        }
    }

    public function testResizeIsBoundByThePixelLimit(): void
    {
        $driver = (new GDDriver())->limitPixels(10_000)->fromString($this->makePng(20, 20));

        $this->expectException(ImageLimitExceededException::class);

        $driver->resize(1000, 1000, Fit::FILL);
    }

    public function testCoverWithoutUpscaleKeepsTheTargetCanvasWithoutStretching(): void
    {
        $driver = (new GDDriver())->fromBlank(20, 20, Color::fromRgba(255, 0, 0, 1.0))
            ->resize(100, 100, Fit::COVER, upscale: false);

        $image = $driver->toBlob();
        self::assertInstanceOf(GdImage::class, $image);
        self::assertSame(100, imagesx($image));
        // Source pasted unscaled in the middle, transparent around it.
        self::assertSame(['red' => 255, 'green' => 0, 'blue' => 0, 'alpha' => 0], imagecolorsforindex($image, imagecolorat($image, 50, 50)));
        self::assertSame(127, imagecolorsforindex($image, imagecolorat($image, 5, 5))['alpha']);
    }

    public function testWatermarkKeepsItsTransparency(): void
    {
        $base = (new GDDriver())->fromBlank(10, 10, Color::fromRgba(255, 255, 255, 1.0));
        $mark = (new GDDriver())->fromBlank(10, 10); // fully transparent

        foreach ([100, 50] as $opacity) {
            $base->watermark($mark, Position::TOP_LEFT, $opacity);
            $image = $base->toBlob();
            self::assertInstanceOf(GdImage::class, $image);
            $pixel = imagecolorsforindex($image, imagecolorat($image, 5, 5));
            self::assertSame([255, 255, 255], [$pixel['red'], $pixel['green'], $pixel['blue']], "opacity $opacity");
        }
    }

    public function testAPaletteImageIsLoadedInTrueColour(): void
    {
        $palette = imagecreate(10, 10);
        imagecolorallocate($palette, 0, 0, 255);
        ob_start();
        imagegif($palette);
        $gif = (string) ob_get_clean();

        $image = (new GDDriver())->fromString($gif)->toBlob();

        self::assertInstanceOf(GdImage::class, $image);
        self::assertTrue(imageistruecolor($image));
    }

    public function testReadsTheIptcBlockOfAJpeg(): void
    {
        $iptc = "\x1C\x02\x05\x00\x05Title"; // record 2, dataset 5 (object name)
        $jpeg = iptcembed($iptc, $this->writeTempJpeg());
        self::assertIsString($jpeg);

        $driver = (new GDDriver())->fromString($jpeg);

        self::assertSame(['Title'], $driver->getIptc()['2#005'] ?? null);
    }

    private int $bufferLevel = 0;

    protected function setUp(): void
    {
        $this->bufferLevel = ob_get_level();
    }

    private function writeTempJpeg(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'gd_iptc_');
        self::assertIsString($path);
        imagejpeg(imagecreatetruecolor(4, 4), $path);
        register_shutdown_function(static fn () => @unlink($path));

        return $path;
    }
}
