<?php

declare(strict_types=1);

namespace G\Image\Driver;

/**
 * Consistency check of the box structure of an AVIF file.
 *
 * GD allocates the sizes announced by the file before reading the data: a few
 * hundred bytes announcing gigabytes end the script with an uncatchable
 * "Allowed memory size exhausted" error. The announced sizes are therefore
 * compared with the real length of the data before GD sees them.
 *
 * @internal
 */
final class AvifStructure
{
    /** Boxes containing other boxes => bytes standing before the first child. */
    private const CONTAINERS = [
        'meta' => 4, 'iprp' => 0, 'ipco' => 0,
        'moov' => 0, 'trak' => 0, 'mdia' => 0, 'minf' => 0, 'stbl' => 0,
    ];

    /** Position and length of the data of each item. */
    private const ITEM_LOCATIONS = 'iloc';

    /** Length of each frame of a sequence. */
    private const SAMPLE_SIZES = 'stsz';

    private const HEADER_LENGTH = 8;
    private const TYPE_LENGTH   = 4;
    private const UINT32_LENGTH = 4;
    private const UINT16_LENGTH = 2;

    /** Version and flags, at the start of the content of a "full" box. */
    private const FULL_BOX_LENGTH = 4;

    /** Real files stop at five levels ("moov" down to "stbl"). */
    private const MAX_DEPTH = 8;

    private const NIBBLE_BITS = 4;
    private const NIBBLE_MASK = 0x0F;
    private const BYTE_BITS   = 8;

    /** From this "iloc" version, item ids and counts are 32-bit integers. */
    private const ILOC_WIDE_VERSION = 2;

    private int $position = 0;

    private function __construct(private readonly string $data)
    {
    }

    /**
     * Tell whether every size announced by the file fits in the data.
     */
    public static function isSound(string $data): bool
    {
        return (new self($data))->checkBoxes(0, strlen($data));
    }

    private function checkBoxes(int $start, int $end, int $depth = 0): bool
    {
        if ($depth > self::MAX_DEPTH) {
            return false;
        }

        while ($start + self::HEADER_LENGTH <= $end) {
            $size = $this->integer($start, self::UINT32_LENGTH);
            $type = substr($this->data, $start + self::UINT32_LENGTH, self::TYPE_LENGTH);
            // 0 means "up to the end"; 1 (64-bit size) has no use below 4 GB
            $next = $size === 0 ? $end : $start + $size;

            if ($next < $start + self::HEADER_LENGTH || $next > $end) {
                return false;
            }

            $content = $start + self::HEADER_LENGTH;
            $sound   = match (true) {
                $type === self::ITEM_LOCATIONS => $this->checkItemLocations($content, $next),
                $type === self::SAMPLE_SIZES   => $this->checkSampleSizes($content, $next),
                isset(self::CONTAINERS[$type]) => $this->checkBoxes(
                    $content + self::CONTAINERS[$type],
                    $next,
                    $depth + 1,
                ),
                default                        => true,
            };
            if (!$sound) {
                return false;
            }

            $start = $next;
        }

        return true;
    }

    /**
     * The announced data must lie within the file.
     */
    private function checkItemLocations(int $start, int $end): bool
    {
        $version        = $this->integer($start, 1);
        $this->position = $start + self::FULL_BOX_LENGTH;
        $sizes          = $this->next(1);
        $baseSizes      = $this->next(1);
        $offsetLength   = $sizes >> self::NIBBLE_BITS;
        $lengthLength   = $sizes & self::NIBBLE_MASK;
        $baseLength     = $baseSizes >> self::NIBBLE_BITS;
        $indexLength    = $version > 0 ? $baseSizes & self::NIBBLE_MASK : 0;
        $idLength       = $version < self::ILOC_WIDE_VERSION ? self::UINT16_LENGTH : self::UINT32_LENGTH;

        if (max($offsetLength, $lengthLength, $baseLength, $indexLength) > self::BYTE_BITS) {
            return false;
        }

        for ($items = $this->next($idLength); $items > 0; $items--) {
            // Item id, construction method, data reference
            $this->position += $idLength + ($version > 0 ? self::UINT16_LENGTH : 0) + self::UINT16_LENGTH;
            $base  = $this->next($baseLength);
            $total = 0;
            $extents = $this->next(self::UINT16_LENGTH);

            // Extents described by no byte at all: their count is not bounded by the length of the file
            if ($extents > 1 && $indexLength + $offsetLength + $lengthLength === 0) {
                return false;
            }

            for (; $extents > 0; $extents--) {
                $this->position += $indexLength;
                $offset = $this->next($offsetLength);
                $length = $this->next($lengthLength);
                $total += $length;

                if (min($base, $offset, $length) < 0 || $base + $offset + $length > strlen($this->data)) {
                    return false;
                }

                if ($this->position > $end) {
                    return false;
                }
            }

            // The extents of an item are assembled in one buffer
            if ($total > strlen($this->data) || $this->position > $end) {
                return false;
            }
        }

        return true;
    }

    private function checkSampleSizes(int $start, int $end): bool
    {
        $this->position = $start + self::FULL_BOX_LENGTH;
        $common         = $this->next(self::UINT32_LENGTH);
        $count          = $this->next(self::UINT32_LENGTH);

        if ($common > 0) {
            return $common * $count <= strlen($this->data);
        }

        if ($this->position + $count * self::UINT32_LENGTH > $end) {
            return false;
        }

        $total = 0;
        for (; $count > 0; $count--) {
            $total += $this->next(self::UINT32_LENGTH);
        }

        return $total <= strlen($this->data);
    }

    /**
     * Read the next big-endian integer.
     */
    private function next(int $length): int
    {
        $value           = $this->integer($this->position, $length);
        $this->position += $length;

        return $value;
    }

    /**
     * Big-endian integer of $length bytes; missing bytes count as zero.
     */
    private function integer(int $offset, int $length): int
    {
        $value = 0;
        for ($i = 0; $i < $length; $i++) {
            $value = $value << self::BYTE_BITS | ord($this->data[$offset + $i] ?? '');
        }

        return $value;
    }
}
