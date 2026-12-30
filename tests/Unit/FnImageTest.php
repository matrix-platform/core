<?php

namespace Tests\Unit;

use matrix\utility\Func;
use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class FnImageTest extends TestCase {

    protected function setUp(): void {
        defined('FILES_HOME') || define('FILES_HOME', APP_DATA . 'public/');
        defined('PRIV_FILES_HOME') || define('PRIV_FILES_HOME', APP_DATA . 'private/');

        create_folder(FILES_HOME . '2026');
        create_folder(PRIV_FILES_HOME . '2026');

        $_SERVER['HTTP_ACCEPT'] = '';
        $_SERVER['HTTP_USER_AGENT'] = '';
    }

    private static function image($name, $width, $height, $type = 'png', $privilege = 0) {
        $folder = $privilege ? PRIV_FILES_HOME : FILES_HOME;
        $canvas = imagecreatetruecolor($width, $height);

        call_user_func("image{$type}", $canvas, "{$folder}2026/{$name}");

        return ['path' => "2026/{$name}", 'mime_type' => "image/{$type}", 'width' => $width, 'height' => $height, 'privilege' => $privilege];
    }

    private static function size($file, $folder = FILES_HOME) {
        $size = getimagesize($folder . $file);

        return [$size[0], $size[1], $size['mime']];
    }

    public function testResizesByWidthKeepingAspectRatio() {
        $file = Func::optimize_image(self::image('a.png', 400, 200), 100);

        $this->assertSame('2026/a.png.100.png', $file);
        $this->assertSame([100, 50, 'image/png'], self::size($file));
        $this->assertSame([400, 200, 'image/png'], self::size('2026/a.png'));
    }

    public function testResizesByHeightAndByBothLimits() {
        $data = self::image('b.png', 400, 200);

        $byHeight = Func::optimize_image($data, 0, 20);
        $byBoth = Func::optimize_image($data, 100, 10);

        $this->assertSame([40, 20, 'image/png'], self::size($byHeight));
        $this->assertSame([20, 10, 'image/png'], self::size($byBoth));
    }

    public function testNeverUpscales() {
        $file = Func::optimize_image(self::image('c.png', 40, 20), 1000, 1000);

        $this->assertSame([40, 20, 'image/png'], self::size($file));
    }

    public function testDefaultThumbLimitAppliesToTheLongerSide() {
        set_cfg('system.max-thumb-size', 50);

        $wide = Func::optimize_image(self::image('wide.png', 200, 100));
        $tall = Func::optimize_image(self::image('tall.png', 100, 200));
        $small = Func::optimize_image(self::image('small.png', 30, 20));

        $this->assertSame([50, 25, 'image/png'], self::size($wide));
        $this->assertSame([25, 50, 'image/png'], self::size($tall));
        $this->assertSame('2026/small.png.png', $small);
        $this->assertSame([30, 20, 'image/png'], self::size($small));
    }

    public function testJpegKeepsJpegAndWebpIsUsedWhenBrowserAccepts() {
        $this->assertSame('2026/p.jpg.10.jpeg', Func::optimize_image(self::image('p.jpg', 20, 20, 'jpeg'), 10));
    }

    public function testWebpOutputForWebpCapableBrowser() {
        $_SERVER['HTTP_ACCEPT'] = 'image/webp,*/*';

        $file = Func::optimize_image(self::image('w.png', 20, 20), 10);

        $this->assertSame('2026/w.png.10.webp', $file);
        $this->assertSame([10, 10, 'image/webp'], self::size($file));
    }

    public function testPrivateImagesStayInPrivateFolder() {
        $file = Func::optimize_image(self::image('s.png', 40, 40, 'png', 1), 10);

        $this->assertFileExists(PRIV_FILES_HOME . $file);
        $this->assertFileDoesNotExist(FILES_HOME . $file);
    }

    public function testExistingThumbnailIsReused() {
        $data = self::image('r.png', 40, 40);
        file_put_contents(FILES_HOME . '2026/r.png.10.png', 'cached');

        $this->assertSame('2026/r.png.10.png', Func::optimize_image($data, 10));
        $this->assertSame('cached', file_get_contents(FILES_HOME . '2026/r.png.10.png'));
    }

    public function testNonRasterAndUnreadableInputs() {
        $pdf = ['path' => '2026/doc.pdf', 'mime_type' => 'application/pdf'];
        $svg = ['path' => '2026/icon.svg', 'mime_type' => 'image/svg+xml'];
        $broken = ['path' => '2026/broken.png', 'mime_type' => 'image/png', 'width' => 40, 'height' => 40, 'privilege' => 0];
        file_put_contents(FILES_HOME . '2026/broken.png', 'garbage');

        $this->assertSame('2026/doc.pdf', Func::optimize_image($pdf, 10));
        $this->assertSame('2026/icon.svg', Func::optimize_image($svg, 10));
        $this->assertSame('2026/broken.png', Func::optimize_image($broken, 10));
    }

    public function testAcceptsFilePathAndReturnsInputWhenUnknownToCache() {
        create_folder(APP_DATA . 'files/2026');
        $data = self::image('k.png', 40, 40);
        file_put_contents(APP_DATA . 'files/2026/k.png', json_encode($data));
        file_put_contents(APP_DATA . 'files/2026/none.png', 'null');

        $this->assertSame('2026/k.png.10.png', Func::optimize_image('2026/k.png', 10));
        $this->assertSame('2026/none.png', Func::optimize_image('2026/none.png', 10));
    }

    public function testVeryNarrowImageStillHonoursHeightLimit() {
        $file = Func::optimize_image(self::image('n.png', 1, 500), 0, 100);

        $this->assertLessThanOrEqual(100, self::size($file)[1]);
    }

    public function testWideImageCanBeOnePixelWide() {
        $this->assertSame([1, 1], array_slice(self::size(Func::optimize_image(self::image('w.png', 400, 200), 1)), 0, 2));
        $this->assertSame([1, 1], array_slice(self::size(Func::optimize_image(self::image('x.png', 600, 200), 1, 100)), 0, 2));
    }

    public function testLargeImageIsServedAsIsWhenMemoryIsShort() {
        // 縮圖約需 3000 × 2000 × 8 = 48MB
        $data = self::image('big.png', 3000, 2000);
        $limit = ini_set('memory_limit', (string) (memory_get_usage(true) + (30 << 20)));

        try {
            $file = Func::optimize_image($data, 100);
        } finally {
            ini_set('memory_limit', $limit);
        }

        $this->assertSame('2026/big.png', $file);
        $this->assertSame('2026/big.png.100.png', Func::optimize_image($data, 100));
    }

    public function testMemoryIsUsedWhenThereIsEnough() {
        $data = self::image('fit.png', 3000, 2000);
        $limit = ini_set('memory_limit', (string) (memory_get_usage(true) + (64 << 20)));

        try {
            $file = Func::optimize_image($data, 100);
        } finally {
            ini_set('memory_limit', $limit);
        }

        $this->assertSame('2026/fit.png.100.png', $file);
    }

    public function testUnlimitedMemoryAlwaysResizes() {
        ini_set('memory_limit', '-1');

        $this->assertSame('2026/u.png.10.png', Func::optimize_image(self::image('u.png', 40, 40), 10));
    }

}
