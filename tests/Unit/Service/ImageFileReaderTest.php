<?php

declare(strict_types=1);

namespace Semitexa\Media\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Media\Application\Service\ImageFile\AvifFile;
use Semitexa\Media\Application\Service\ImageFileReader;
use Semitexa\Media\Application\Service\ImagickImageProcessor;
use Semitexa\Media\Domain\Exception\MediaProcessingException;

/**
 * A request reads an uploaded picture without imagick (ImageFileReader). It has
 * to say what imagick said, and to refuse what imagick refused: the check of
 * cut, changed and made-up files must not get weaker.
 */
final class ImageFileReaderTest extends TestCase
{
    /** 32x20, made by libaom. */
    private const AVIF = 'AAAAIGZ0eXBhdmlmAAAAAGF2aWZtaWYxbWlhZk1BMUEAAAD5bWV0YQAAAAAAAAAvaGRscgAAAAAAAAAAcGljdAAAAAAAAAAAAAAAAFBpY3R1cmVIYW5kbGVyAAAAAA5waXRtAAAAAAABAAAAHmlsb2MAAAAARAAAAQABAAAAAQAAASEAAABzAAAAKGlpbmYAAAAAAAEAAAAaaW5mZQIAAAAAAQAAYXYwMUNvbG9yAAAAAGppcHJwAAAAS2lwY28AAAAUaXNwZQAAAAAAAAAgAAAAFAAAABBwaXhpAAAAAAMICAgAAAAMYXYxQ4EgAAAAAAATY29scm5jbHgAAgACAACAAAAAF2lwbWEAAAAAAAAAAQABBAECgwQAAAB7bWRhdAoIOBE/NtAQ0AIyZxyAAABY4IBAvDwC9GZj97xr+Uih2d3u4JylDV6RfgF7Dnx0CwpCr7rkNY0W2P9ESX2eQ//rZJPP/sFJgIUaX29MN9QAL27TuDzBLeNLtAWZ2dZe3Z+EMcW24vQIT785F9sgkEQp5oA=';

    /** @return iterable<string, array{string}> */
    public static function kinds(): iterable
    {
        foreach (['jpeg', 'jpeg progressive', 'jpeg grey', 'png', 'png interlaced', 'png palette', 'png alpha', 'gif', 'gif interlaced', 'gif animated', 'webp', 'webp lossless', 'webp animated', 'bmp', 'bmp palette', 'bmp packed', 'bmp packed small', 'avif', 'avif turned'] as $kind) {
            yield $kind => [$kind];
        }
        foreach (range(1, 8) as $orientation) {
            yield "jpeg orientation {$orientation}" => ["jpeg orientation {$orientation}"];
        }
    }

    #[Test]
    #[DataProvider('kinds')]
    public function it_says_what_imagick_says(string $kind): void
    {
        $bytes = self::picture($kind);

        self::assertEquals((new ImagickImageProcessor())->inspect($bytes), (new ImageFileReader())->read($bytes));
    }

    /**
     * Every kind is cut, changed, blanked, filled with noise and cut out of in
     * many places, the same ones at every run. What imagick refuses is refused.
     */
    #[Test]
    #[DataProvider('kinds')]
    public function a_damaged_file_imagick_refuses_is_refused(string $kind): void
    {
        $bytes = self::picture($kind);
        $size = strlen($bytes);
        // The picture's data has no checksum in these: only drawing it shows the damage, and media:work draws it.
        $onlyCut = str_starts_with($kind, 'webp') || str_starts_with($kind, 'avif');
        mt_srand(crc32($kind));
        $refused = 0;
        for ($i = 0; $i < 40; $i++) {
            $at = mt_rand(12, $size - 2);
            $some = min(mt_rand(1, 60), $size - $at);
            $damaged = ['cut off' => substr($bytes, 0, $at), 'cut at the end' => substr($bytes, 0, $size - mt_rand(3, 40))];
            if (!$onlyCut) {
                $damaged += [
                    'a byte' => substr_replace($bytes, chr(mt_rand(0, 255)), $at, 1),
                    'blanked' => substr_replace($bytes, str_repeat("\0", $some), $at, $some),
                    'a piece is gone' => substr_replace($bytes, '', $at, $some),
                ];
            }
            foreach ($damaged as $how => $file) {
                if (!self::imagickTakes($file)) {
                    $refused++;
                    self::assertFalse(self::readerTakes($file), "{$kind}, {$how} at {$at}, {$some} long");
                }
            }
        }
        self::assertGreaterThan(5, $refused, 'the damage was damage');
    }

    /** A header alone, or one with something else behind it. */
    #[Test]
    #[DataProvider('forged')]
    public function a_made_up_file_is_refused(string $bytes): void
    {
        $this->expectException(MediaProcessingException::class);

        (new ImageFileReader())->read($bytes);
    }

    /** @return iterable<string, array{string}> */
    public static function forged(): iterable
    {
        yield 'nothing' => [''];
        yield 'text' => ['just some words, no picture'];
        yield 'xpm, which imagick draws and no page shows' => ["/* XPM */\nstatic char *x[] = {\"1 1 1 1\", \"a c #000000\", \"a\"};\n"];
        yield 'svg' => ['<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><script>alert(1)</script></svg>'];
        $php = '<?php system($_GET["c"]); ?>' . str_repeat(' ', 200);
        yield 'php behind a jpeg signature' => ["\xFF\xD8\xFF\xE0\x00\x10JFIF\0\x01\x01\0\0\x01\0\x01\0\0" . $php];
        yield 'php behind a gif header' => ['GIF89a' . pack('vv', 10, 10) . "\0\0\0" . $php];
        yield 'php behind a png header' => ["\x89PNG\r\n\x1a\n" . self::chunk('IHDR', pack('NNCCCCC', 10, 10, 8, 2, 0, 0, 0)) . $php];
        yield 'php behind a webp header' => ['RIFF' . pack('V', 4 + 8 + strlen($php)) . 'WEBPVP8 ' . pack('V', strlen($php)) . $php];
        yield 'php behind a bmp header' => ['BM' . pack('VvvV', 54 + strlen($php), 0, 0, 54) . pack('VVVvvVVVVVV', 40, 500, 500, 1, 24, 0, 0, 0, 0, 0, 0) . $php];
        yield 'a png whose rows are not there' => [self::png(200, 200, '')];
        yield 'a png one row short' => [self::png(4, 4, str_repeat("\0" . str_repeat('abc', 4), 3))];
        yield 'a png with a row filter that does not exist' => [self::png(4, 4, str_repeat("\5" . str_repeat('abc', 4), 4))];
        yield 'a png with sides no picture has' => [self::png(0xFFFFFFFF, 0xFFFFFFFF, "\0abc")];
        yield 'an avif with sides no picture has' => [str_replace("ispe\0\0\0\0" . pack('NN', 32, 20), "ispe\0\0\0\0" . pack('NN', 0xFFFFFFFF, 0xFFFFFFFF), (string) base64_decode(self::AVIF))];
        yield 'a gif of no version there is' => [(string) preg_replace('/^GIF89a/', 'GIFxyz', "GIF89a\1\0\1\0\x80\0\0\0\0\0\xFF\xFF\xFF,\0\0\0\0\1\0\1\0\0\2\2D\1\0;")];
        yield 'a png that ends inside its header' => ["\x89PNG\r\n\x1a\n" . self::chunk('IHDR', pack('NN', 10, 10)) . str_repeat("\0", 40)];
        yield 'a bmp of two planes' => ['BM' . pack('VvvV', 58, 0, 0, 54) . pack('VVVvvVVVVVV', 40, 1, 1, 2, 24, 0, 0, 0, 0, 0, 0) . "abc\0"];
        yield 'an avif without a picture' => [substr((string) base64_decode(self::AVIF), 0, 0x121)];
    }

    /**
     * PHP's own reader of sizes knows Flash films too, and unpacks a packed one
     * whole: this one took all the memory a worker has, and the worker ended.
     */
    #[Test]
    public function a_packed_file_of_another_format_is_not_unpacked(): void
    {
        $film = 'CWS' . "\x06" . pack('V', 1 << 30) . gzcompress(str_repeat("\0", 60 << 20), 9);
        $before = memory_get_usage();
        memory_reset_peak_usage();
        foreach ([new ImageFileReader(), new ImagickImageProcessor()] as $reader) {
            try {
                $reader instanceof ImageFileReader ? $reader->read($film) : $reader->inspect($film);
                self::fail('a film is no picture');
            } catch (MediaProcessingException $e) {
                self::assertStringContainsString('Not an image in a supported format', $e->getMessage());
            }
        }
        self::assertLessThan(1024 * 1024, memory_get_peak_usage() - $before);
    }

    /** Numbers a file only names may multiply to more than an integer holds: a TypeError, and no refusal. */
    #[Test]
    public function an_animation_of_impossible_size_is_refused(): void
    {
        $picture = 'VP8L' . pack('V', 6) . "\x2F" . pack('V', 0) . "\0";
        $frame = 'ANMF' . pack('V', 16 + strlen($picture)) . str_repeat("\0", 16) . $picture;
        $in = 'VP8X' . pack('V', 10) . "\2\0\0\0" . str_repeat("\xFF", 6) . str_repeat($frame, 40_000);

        $this->expectException(MediaProcessingException::class);
        $this->expectExceptionMessage('16777216x16777216');
        (new ImageFileReader())->read('RIFF' . pack('V', 4 + strlen($in)) . 'WEBP' . $in);
    }

    /** @return iterable<string, array{string}> files small enough to upload, and slow to follow */
    public static function slowFiles(): iterable
    {
        yield 'gif of small frames' => ["GIF89a\1\0\1\0\x80\0\0\0\0\0\xFF\xFF\xFF" . str_repeat(",\0\0\0\0\1\0\1\0\0\2\2D\1\0", 200_000) . ';'];
        yield 'jpeg of tables' => ["\xFF\xD8\xFF\xC0" . pack('nCnnC', 17, 8, 10, 10, 3) . "\1\x11\0\2\x11\0\3\x11\0" . str_repeat("\xFF\xC4" . pack('n', 20) . "\x10\1" . str_repeat("\0", 15) . 'a', 200_000)];
        yield 'png in parts of nothing' => ["\x89PNG\r\n\x1a\n" . self::chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0)) . str_repeat(self::chunk('IDAT', ''), 400_000)];
    }

    /** The worker serves other requests too: a file that takes seconds held them all (independent review, semitexa-media#44). */
    #[Test]
    #[DataProvider('slowFiles')]
    public function a_file_slow_to_follow_lets_others_in_between(string $bytes): void
    {
        $turns = 0;
        $took = 0.0;
        \Swoole\Coroutine\run(static function () use ($bytes, &$turns, &$took): void {
            $reading = true;
            \Swoole\Coroutine::create(static function () use (&$reading, &$turns): void {
                while ($reading) {
                    $turns++;
                    \Swoole\Coroutine::sleep(0.001);
                }
            });
            $since = hrtime(true);
            self::readerTakes($bytes);
            $took = (hrtime(true) - $since) / 1e9;
            $reading = false;
        });
        self::assertGreaterThan(0.08, $took, 'else it says nothing');
        self::assertGreaterThanOrEqual(3, $turns);
    }

    /**
     * An encoder cuts the picture's data where it likes, and the last row may
     * come in many pieces (review, semitexa-media#44).
     */
    #[Test]
    public function a_png_in_many_small_parts_is_whole(): void
    {
        mt_srand(3);
        $row = "\0";
        for ($i = 0; $i < 12_000; $i++) {
            $row .= chr(mt_rand(0, 255));
        }
        $data = (string) gzcompress($row . $row);
        foreach ([strlen($data), 9_000, 700, 8, 1] as $size) {
            $parts = implode('', array_map(static fn (string $part): string => self::chunk('IDAT', $part), str_split($data, $size)));
            $png = "\x89PNG\r\n\x1a\n" . self::chunk('IHDR', pack('NNCCCCC', 4_000, 2, 8, 2, 0, 0, 0)) . $parts . self::chunk('IEND', '');

            self::assertSame(2, (new ImageFileReader())->read($png)->height, "in parts of {$size}");
        }
    }

    /** A property looked for from the first one on, for each item that names it, was 3 s of the processor for 25 KB. */
    #[Test]
    public function many_properties_of_an_avif_cost_one_look_each(): void
    {
        $box = static fn (string $type, string $in): string => pack('N', strlen($in) + 8) . $type . $in;
        $last = 0x7F;
        $list = str_repeat($box('free', ''), $last - 1);
        $read = static function (string $turn, int $entries) use ($box, $list, $last): array {
            $given = str_repeat(pack('nC', 1, 255) . str_repeat(chr($last - 1), 254) . chr($last), $entries);
            $avif = $box('meta', pack('N', 0) . $box('pitm', pack('Nn', 0, 1)) . $box('iprp', $box('ipco', $list . $turn) . $box('ipma', pack('NN', 0, $entries) . $given))) . $box('mdat', 'x');
            $facts = AvifFile::read($avif, 40, 30, static fn () => null);

            return [$facts->width, $facts->height];
        };
        self::assertSame([30, 40], $read($box('irot', "\1"), 1), 'the last of them is a turn');
        self::assertSame([40, 30], $read($box('irot', "\2"), 1), 'upside down is no quarter');

        $since = hrtime(true);
        self::assertSame([40, 30], $read($box('free', ''), 400));
        self::assertLessThan(1.0, (hrtime(true) - $since) / 1e9);
    }

    /** What a row is filled up with is no pixel. */
    #[Test]
    public function the_filling_of_a_bmp_row_names_no_colour(): void
    {
        foreach ([[8, 1, "\0\xFF\xFF\xFF"], [1, 3, "\x1F\xFF\xFF\xFF"], [4, 1, "\x0F\xFF\xFF\xFF"]] as [$bits, $width, $row]) {
            self::assertSame($width, (new ImageFileReader())->read(self::bmp($bits, $width, $row))->width, "{$bits} bits");
        }

        $this->expectException(MediaProcessingException::class);
        (new ImageFileReader())->read(self::bmp(8, 1, "\1\0\0\0"));
    }

    /** The mark that ends a packed picture says nothing of how much of it there is. */
    #[Test]
    public function a_packed_bmp_that_ends_early_is_refused(): void
    {
        $bmp = self::packedBmp();
        $lines = 12;
        $files = [
            'the last row ended by the mark alone' => [true, substr($bmp, 0, -4) . "\0\1\0\0"],
            'a row is missing' => [false, substr($bmp, 0, -14) . "\0\1" . str_repeat("\0", 12)],
            'all rows but one are missing' => [false, substr($bmp, 0, -2 - 12 * ($lines - 1)) . "\0\1" . str_repeat("\0", 12 * ($lines - 1))],
            'from the top down' => [false, substr_replace($bmp, pack('V', -$lines), 22, 4)],
            // 4x2, two runs, and nothing behind the last pixel.
            'nothing behind the last pixel' => [false, self::packedBmp(4, 2, "\4\0\0\0\4\0")],
            'the last row ended early, and nothing behind it' => [false, self::packedBmp(4, 2, "\4\0\0\0\3\1\0\0")],
            'a jump past the last row, and nothing behind it' => [false, self::packedBmp(4, 2, "\4\0\0\2\0\5")],
            'the last row ended early, and the mark' => [true, self::packedBmp(4, 2, "\4\0\0\0\3\1\0\0\0\1")],
        ];
        // verify:accept-test-change the same files and four more, asked in one loop: each has both questions
        foreach ($files as $what => [$sound, $file]) {
            self::assertSame($sound, self::imagickTakes($file), "imagick: {$what}");
            self::assertSame($sound, self::readerTakes($file), $what);
        }
    }

    /** Only the turn the picture itself was given counts, not one that lies in the file. */
    #[Test]
    public function an_avif_turn_given_to_nobody_turns_nothing(): void
    {
        $turned = self::picture('avif turned');
        // The picture's fifth property is the turn; the fourth, its colours, given twice.
        $given = (int) strpos($turned, 'ipma') + 4 + 8 + 3 + 4;
        self::assertSame("\x85", $turned[$given]);
        $turned[$given] = "\x04";

        self::assertSame(20, (new ImageFileReader())->read(self::picture('avif turned'))->width);
        self::assertSame(32, (new ImageFileReader())->read($turned)->width);
    }

    /** The size is checked, and the picture behind it is another one. */
    #[Test]
    public function a_webp_that_says_another_size_than_its_picture_is_refused(): void
    {
        $picture = substr(self::picture('webp'), 12);
        $webp = static fn (int $width, int $height): string => 'RIFF' . pack('V', 4 + 18 + strlen($picture)) . 'WEBP'
            . 'VP8X' . pack('V', 10) . "\0\0\0\0" . substr(pack('V', $width - 1), 0, 3) . substr(pack('V', $height - 1), 0, 3) . $picture;

        self::assertSame(40, (new ImageFileReader())->read($webp(40, 30))->width);
        self::assertTrue(self::imagickTakes($webp(40, 30)));
        self::assertFalse(self::imagickTakes($webp(1, 1)));

        $this->expectException(MediaProcessingException::class);
        $this->expectExceptionMessage('another size than it says');
        (new ImageFileReader())->read($webp(1, 1));
    }

    /** @return iterable<string, array{string}> */
    public static function filesOfManyParts(): iterable
    {
        $webp = str_repeat('VP8L' . pack('V', 6) . "\x2F" . pack('V', 0) . "\0", 300_000);
        yield 'webp of 1x1 pictures' => ['RIFF' . pack('V', 4 + strlen($webp)) . 'WEBP' . $webp];
        yield 'gif with a comment in blocks of one byte' => [
            "GIF89a\1\0\1\0\x80\0\0\0\0\0\xFF\xFF\xFF!\xFE" . str_repeat("\1a", 2_000_000) . "\0,\0\0\0\0\1\0\1\0\0\2\2D\1\0;",
        ];
        $boxes = '';
        for ($i = 0; $i < 300_000; $i++) {
            $boxes .= pack('NN', 8, 0x61000000 + $i);
        }
        yield 'avif with boxes of all names' => [(string) base64_decode(self::AVIF) . $boxes];
        yield 'png in parts of nothing' => [str_replace("\0\0\0\0IEND", str_repeat(self::chunk('IDAT', ''), 200_000) . "\0\0\0\0IEND", self::png(1, 1, "\0abc"))];
    }

    /**
     * Small in pixels, and made of parts without number: kept one by one, they
     * filled the worker's memory (review, semitexa-media#44).
     */
    #[Test]
    #[DataProvider('filesOfManyParts')]
    public function a_file_of_many_parts_takes_no_memory_for_them(string $bytes): void
    {
        $before = memory_get_usage();
        memory_reset_peak_usage();
        self::assertGreaterThan(0, (new ImageFileReader())->read($bytes)->width);
        self::assertLessThan(3 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /** It is refused from its header: nothing of it was unpacked. */
    #[Test]
    public function a_picture_of_too_many_pixels_is_refused_from_its_header(): void
    {
        $reader = new ImageFileReader();
        (new \ReflectionProperty($reader, 'maxPixels'))->setValue($reader, 10_000);

        $this->expectException(MediaProcessingException::class);
        $this->expectExceptionMessageMatches('/200x200 \(40000 pixels.*10000-pixel limit/');

        $reader->read(self::png(200, 200, ''));
    }

    #[Test]
    public function the_frames_of_an_animation_count_together(): void
    {
        $reader = new ImageFileReader();
        (new \ReflectionProperty($reader, 'maxPixels'))->setValue($reader, 40 * 30 * 3 - 1);

        foreach (['gif animated', 'webp animated'] as $kind) {
            try {
                $reader->read(self::picture($kind));
                self::fail("{$kind} is above the limit");
            } catch (MediaProcessingException $e) {
                self::assertStringContainsString('MEDIA_MAX_IMAGE_PIXELS', $e->getMessage(), $kind);
            }
        }
    }

    #[Test]
    public function a_side_media_work_could_not_draw_is_refused(): void
    {
        self::assertSame(16_000, (new ImageFileReader())->read(self::png(16_000, 1, "\0" . str_repeat('abc', 16_000)))->width);

        try {
            (new ImageFileReader())->read("GIF89a\1\0\1\0\x80\0\0\0\0\0\xFF\xFF\xFF,\0\0\0\0" . pack('vv', 16_001, 1) . "\0\2\2D\1\0;");
            self::fail('a frame larger than the animation says');
        } catch (MediaProcessingException $e) {
            self::assertStringContainsString('16001x1, and a side', $e->getMessage());
        }

        $this->expectException(MediaProcessingException::class);
        $this->expectExceptionMessage('16001x1');
        (new ImageFileReader())->read(self::png(16_001, 1, "\0" . str_repeat('abc', 16_001)));
    }

    #[Test]
    public function a_limit_that_is_no_limit_is_named(): void
    {
        $reader = new ImageFileReader();
        (new \ReflectionProperty($reader, 'maxPixels'))->setValue($reader, 0);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('MEDIA_MAX_IMAGE_PIXELS must be a positive integer, got 0.');
        $reader->read(self::picture('png'));
    }

    /** Drawn, twelve million pixels are some fifty megabytes and more. */
    #[Test]
    public function a_large_picture_takes_next_to_no_memory(): void
    {
        $image = new \Imagick();
        $image->newImage(4_000, 3_000, 'white');
        $image->setImageFormat('png');
        $bytes = $image->getImageBlob();
        $image->clear();

        $before = memory_get_usage();
        memory_reset_peak_usage();
        self::assertSame(4_000, (new ImageFileReader())->read($bytes)->width);
        self::assertLessThan(12 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    private static function readerTakes(string $bytes): bool
    {
        try {
            (new ImageFileReader())->read($bytes);

            return true;
        } catch (MediaProcessingException) {
            return false;
        }
    }

    private static function imagickTakes(string $bytes): bool
    {
        try {
            (new ImagickImageProcessor())->inspect($bytes);

            return true;
        } catch (MediaProcessingException) {
            return false;
        }
    }

    private static function picture(string $kind): string
    {
        if (str_starts_with($kind, 'avif')) {
            $avif = (string) base64_decode(self::AVIF);

            return $kind === 'avif' ? $avif : self::turned($avif);
        }
        if ($kind === 'bmp packed small') {
            return self::packedBmp();
        }
        $frames = str_ends_with($kind, 'animated') ? 3 : 1;
        $image = new \Imagick();
        for ($i = 0; $i < $frames; $i++) {
            $frame = new \Imagick();
            // Smooth and coloured, so its data is neither one run nor noise.
            $colours = [];
            for ($at = 0; $at < 40 * 30; $at++) {
                array_push($colours, $at % 40 * 6, intdiv($at, 40) * 8, ($at * (3 + $i)) % 256);
            }
            $frame->newImage(40, 30, 'white');
            $frame->importImagePixels(0, 0, 40, 30, 'RGB', \Imagick::PIXEL_CHAR, $colours);
            $image->addImage($frame);
        }
        $image->resetIterator();
        $image->setFirstIterator();
        [$format, $more] = explode(' ', $kind, 2) + [1 => ''];
        match ($more) {
            'progressive', 'interlaced' => $image->setInterlaceScheme(match ($format) { 'jpeg' => \Imagick::INTERLACE_JPEG, 'gif' => \Imagick::INTERLACE_GIF, default => \Imagick::INTERLACE_PNG }),
            'grey' => $image->transformImageColorspace(\Imagick::COLORSPACE_GRAY),
            'palette' => $image->quantizeImage(16, \Imagick::COLORSPACE_SRGB, 0, false, false) && $image->setImageType(\Imagick::IMGTYPE_PALETTE),
            'packed' => $image->quantizeImage(200, \Imagick::COLORSPACE_SRGB, 0, false, false) && $image->setImageType(\Imagick::IMGTYPE_PALETTE) && $image->setImageCompression(\Imagick::COMPRESSION_RLE),
            'alpha' => $image->setImageAlphaChannel(\Imagick::ALPHACHANNEL_SET) && $image->evaluateImage(\Imagick::EVALUATE_MULTIPLY, 0.5, \Imagick::CHANNEL_ALPHA),
            'lossless' => $image->setOption('webp:lossless', 'true'),
            default => null,
        };
        foreach ($image as $frame) {
            $frame->setImageFormat($format);
        }
        $image->setFirstIterator();
        $bytes = $frames > 1 ? $image->getImagesBlob() : $image->getImageBlob();
        if (str_starts_with($more, 'orientation')) {
            $exif = "Exif\0\0MM\0*" . pack('NnnnNnnN', 8, 1, 0x0112, 3, 1, (int) substr($more, -1), 0, 0);

            return "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($bytes, 2);
        }

        return $bytes;
    }

    /** The AVIF with a quarter turn asked for: one more property, and the boxes around it that much longer. */
    private static function turned(string $avif): string
    {
        $longer = static function (string $bytes, int $at, int $by): string {
            return substr_replace($bytes, pack('N', unpack('N', $bytes, $at)[1] + $by), $at, 4);
        };
        $box = static fn (string $type): int => (int) strpos($avif, $type) - 4;
        $ipma = $box('ipma');
        $avif = $longer($longer($longer($longer($avif, $box('ipma'), 1), $box('ipco'), 9), $box('iprp'), 10), $box('meta'), 10);
        // The one extent of iloc: where the picture's data begins.
        $avif = $longer($avif, (int) strpos($avif, 'iinf') - 4 - 8, 10);
        $count = $ipma + 18;

        return substr($avif, 0, $ipma) . pack('N', 9) . 'irot' . "\1"
            . substr($avif, $ipma, 18) . chr(ord($avif[$count]) + 1) . substr($avif, $count + 1, ord($avif[$count])) . "\x85" . substr($avif, $count + 1 + ord($avif[$count]));
    }

    /** One row, a palette of one colour. */
    private static function bmp(int $bits, int $width, string $row): string
    {
        return 'BM' . pack('VvvV', 62, 0, 0, 58) . pack('VVVvvVVVVVV', 40, $width, 1, 1, $bits, 0, 4, 0, 0, 1, 0) . "\0\0\0\0" . $row;
    }

    /** In 16 colours. Without rows of your own 20x12, runs and pixels one by one in turn: ImageMagick reads this kind and writes none. */
    private static function packedBmp(int $width = 20, int $height = 12, string $own = ''): string
    {
        $rows = '';
        for ($row = 0; $own === '' && $row < 12; $row++) {
            $rows .= chr(9) . chr(($row << 4 | 15 - $row) & 0xFF) . "\0\x05" . "\x12\x34\x50\0" . chr(6) . chr($row << 4 | $row) . "\0\0";
        }
        $rows = $own !== '' ? $own : $rows . "\0\1";
        $palette = '';
        for ($i = 0; $i < 16; $i++) {
            $palette .= chr($i * 16) . chr(255 - $i * 16) . chr($i * 8) . "\0";
        }

        return 'BM' . pack('VvvV', 118 + strlen($rows), 0, 0, 118) . pack('VVVvvVVVVVV', 40, $width, $height, 1, 4, 2, strlen($rows), 0, 0, 16, 0) . $palette . $rows;
    }

    private static function png(int $width, int $height, string $rows): string
    {
        return "\x89PNG\r\n\x1a\n"
            . self::chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            . self::chunk('IDAT', (string) gzcompress($rows))
            . self::chunk('IEND', '');
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }
}
