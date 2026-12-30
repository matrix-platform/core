<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class FileSystemTest extends TestCase {

    private $umask;

    protected function setUp(): void {
        $this->umask = umask(022);
    }

    protected function tearDown(): void {
        umask($this->umask);
    }

    private static function mode($path) {
        clearstatcache();

        return fileperms($path) & 0777;
    }

    private static function folder() {
        return APP_DATA . 'fs-' . bin2hex(random_bytes(4));
    }

    private static function override($data) {
        if (!is_dir(APP_DATA . 'cfg')) {
            mkdir(APP_DATA . 'cfg', 0700, true);
        }

        file_put_contents(APP_DATA . 'cfg/system', json_encode($data));
    }

    private static function snap($size) {
        $controller = require APP_HOME . 'controller/images.php';

        return (function ($size) {
            return $this->snap($size);
        })->call($controller, $size);
    }

    public function testCreateFolderDefaultsTo0777RegardlessOfUmask() {
        $root = self::folder();
        $path = create_folder("{$root}/a/b");

        $this->assertSame("{$root}/a/b", $path);
        $this->assertSame(0777, self::mode($root));
        $this->assertSame(0777, self::mode("{$root}/a"));
        $this->assertSame(0777, self::mode("{$root}/a/b"));
        $this->assertSame(022, umask());
    }

    public function testCreateFolderDoesNotTouchExistingFolder() {
        $root = self::folder();
        mkdir($root, 0700);

        create_folder($root);
        create_folder("{$root}/child");

        $this->assertSame(0700, self::mode($root));
        $this->assertSame(0777, self::mode("{$root}/child"));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testCreateFolderUsesOctalStringMode() {
        umask(022);
        set_cfg('system.folder-mode', '0750');
        $root = self::folder();

        create_folder("{$root}/x/y");

        $this->assertSame(0750, self::mode($root));
        $this->assertSame(0750, self::mode("{$root}/x"));
        $this->assertSame(0750, self::mode("{$root}/x/y"));
        $this->assertSame(022, umask());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testCreateFolderModeCanBeTightenedBeyondUmask() {
        umask(0);
        set_cfg('system.folder-mode', '0700');
        $root = self::folder();

        create_folder("{$root}/x");

        $this->assertSame(0700, self::mode($root));
        $this->assertSame(0700, self::mode("{$root}/x"));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testCreateFolderAcceptsIntegerMode() {
        umask(022);
        set_cfg('system.folder-mode', 0770);
        $root = self::folder();

        create_folder($root);

        $this->assertSame(0770, self::mode($root));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testCreateFolderFallsBackTo0777WhenModeIsEmpty() {
        umask(022);

        foreach (['', 0, false, null] as $mode) {
            set_cfg('system.folder-mode', $mode);
            $root = self::folder();

            create_folder($root);

            $this->assertSame(0777, self::mode($root), var_export($mode, true));
        }
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testCreateFolderReadsModeFromDataOverride() {
        umask(022);
        mkdir(APP_DATA . 'cfg', 0700);
        file_put_contents(APP_DATA . 'cfg/system', json_encode(['folder-mode' => '0750']));
        $root = self::folder();

        create_folder($root);

        $this->assertSame('0750', cfg('system.folder-mode'));
        $this->assertSame(0750, self::mode($root));
    }

    public function testLoadFileDataRejectsUnsafePaths() {
        if (!is_dir(APP_DATA . 'files/2026')) {
            mkdir(APP_DATA . 'files/2026', 0700, true);
        }

        file_put_contents(APP_DATA . 'secret.json', '{"path":"secret"}');
        file_put_contents(APP_DATA . 'files/secret.json', '{"path":"inside"}');

        $paths = [
            '../secret.json',
            '2026/../../secret.json',
            '2026/../secret.json',
            '..',
            '2026/..',
            '../',
            '/etc/passwd',
            '/secret.json',
            '..\\secret.json',
            '2026\\secret.json',
            "secret.json\0",
            "\0",
            "\xFF",
            "2026/\xC0\xAE",
        ];

        foreach ($paths as $path) {
            $this->assertNull(load_file_data($path), json_encode($path));
        }
    }

    public function testLoadFileDataReadsValidRelativePaths() {
        if (!is_dir(APP_DATA . 'files/2026')) {
            mkdir(APP_DATA . 'files/2026', 0700, true);
        }

        $cases = ['2026/abc', '2026/abc.pdf', '2026/a..b.jpg', '2026/..hidden', '2026/x..', 'top.png'];

        foreach ($cases as $path) {
            file_put_contents(APP_DATA . "files/{$path}", json_encode(['path' => $path]));
        }

        foreach ($cases as $path) {
            $this->assertSame(['path' => $path], load_file_data($path), $path);
        }
    }

    public function testImageSizesSnapUpToDefaultList() {
        $cases = [
            1 => 160,
            159 => 160,
            160 => 160,
            161 => 320,
            500 => 640,
            640 => 640,
            641 => 800,
            700 => 800,
            1281 => 1600,
            1919 => 1920,
            1920 => 1920,
            1921 => 1920,
            5000 => 1920,
            PHP_INT_MAX => 1920,
        ];

        foreach ($cases as $size => $expected) {
            $this->assertSame($expected, self::snap($size), "size {$size}");
        }
    }

    public function testImageSizeZeroOrNegativeMeansDefault() {
        $this->assertSame(0, self::snap(0));
        $this->assertSame(0, self::snap(-5));
    }

    public function testDefaultImageSizesConfig() {
        $this->assertSame('160|320|480|640|800|960|1280|1600|1920', cfg('system.image-sizes'));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testImageSizesOverrideReplacesWholeList() {
        self::override(['image-sizes' => '200|100']);

        $this->assertSame('200|100', cfg('system.image-sizes'));
        $this->assertSame(100, self::snap(1));
        $this->assertSame(200, self::snap(101));
        $this->assertSame(200, self::snap(5000));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testImageSizesOverrideWithEmptyStringDisablesSnapping() {
        self::override(['image-sizes' => '']);

        $this->assertSame(637, self::snap(637));
        $this->assertSame(5000, self::snap(5000));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testImageSizesOverrideWithArrayReplacesWholeList() {
        self::override(['image-sizes' => [300, 100]]);

        $this->assertSame([300, 100], cfg('system.image-sizes'));
        $this->assertSame(100, self::snap(1));
        $this->assertSame(300, self::snap(101));
        $this->assertSame(300, self::snap(5000));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testImageSizesOverrideWithEmptyArrayDisablesSnapping() {
        self::override(['image-sizes' => []]);

        $this->assertSame(637, self::snap(637));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testImageSizesEmptyListDisablesSnapping() {
        set_cfg('system.image-sizes', []);

        $this->assertSame(1, self::snap(1));
        $this->assertSame(637, self::snap(637));
        $this->assertSame(5000, self::snap(5000));
        $this->assertSame(0, self::snap(-1));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testImageSizesCustomUnsortedList() {
        set_cfg('system.image-sizes', [1000, 100, 500]);

        $this->assertSame(100, self::snap(1));
        $this->assertSame(500, self::snap(101));
        $this->assertSame(1000, self::snap(501));
        $this->assertSame(1000, self::snap(99999));
    }

    public function testFolderThatCannotBeCreatedIsReported() {
        $file = create_folder(APP_DATA) . 'not-a-folder';
        file_put_contents($file, '');
        $messages = [];

        set_error_handler(function ($level, $message) use (&$messages) {
            // 以 @ 隱藏的不算
            if (error_reporting() & $level) {
                $messages[] = $message;
            }

            return true;
        });

        try {
            create_folder("{$file}/child");
        } finally {
            restore_error_handler();
            unlink($file);
        }

        $this->assertContains("Unable to create folder: {$file}/child", $messages);
    }

}
