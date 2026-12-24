<?php

declare(strict_types=1);

namespace G\Image\Driver;

use G\Image\Exception\ImageSaveException;
use Psr\Http\Message\StreamInterface;

/**
 * Complete writing of the encoded image: a pipe, a socket or a full disk may
 * accept only a part of the data without reporting an error.
 *
 * @internal
 */
trait WritesOutput
{
    /**
     * @param resource $resource
     *
     * @throws ImageSaveException When the data cannot be written entirely.
     */
    private function writeToResource($resource, string $data): void
    {
        while ($data !== '') {
            [$written, $warning] = $this->captureWarning(static fn () => fwrite($resource, $data));

            if ($written === false || $written === 0) {
                throw new ImageSaveException(
                    'Failed to write image data to the resource.' . ($warning !== null ? ' ' . $warning : '')
                );
            }

            $data = substr($data, $written);
        }
    }

    /**
     * @throws ImageSaveException When the data cannot be written entirely.
     */
    private function writeToStream(StreamInterface $stream, string $data): void
    {
        try {
            while ($data !== '') {
                $written = $stream->write($data);

                if ($written <= 0) {
                    throw new ImageSaveException('The stream does not accept the image data.');
                }

                $data = substr($data, $written);
            }
        } catch (\RuntimeException $e) {
            throw $e instanceof ImageSaveException
                ? $e
                : new ImageSaveException('Failed to write image data to the stream.', previous: $e);
        }
    }
}
