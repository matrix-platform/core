<?php

namespace Tests\Feature;

use matrix\db\Model;
use matrix\web\Attachment;
use Tests\Support\DatabaseTestCase;

/**
 * controller/files.php 與 controller/images.php。
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class FilesImagesControllerTest extends DatabaseTestCase {

    protected function setUp(): void {
        parent::setUp();

        Model::enableAdministration();

        define('FILES_HOME', APP_DATA . 'pub/');
        define('PRIV_FILES_HOME', APP_DATA . 'priv/');

        $_COOKIE = [];
        $_SERVER['HTTP_ACCEPT'] = '';
        $_SERVER['HTTP_USER_AGENT'] = '';
        unset($_SERVER['HTTP_RANGE']);
    }

    private function image($width, $height, $privilege = 0) {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagepng($image);
        $data = 'data:image/png;base64,' . base64_encode(ob_get_clean());

        return Attachment::from('pic.png', $data, null, $privilege)->save();
    }

    private function request($path) {
        $controller = routing($path, 'GET');
        $controller->response()->content('');

        ob_start();
        $controller->execute();
        ob_end_clean();

        return $controller->response();
    }

    private function thumbnail($size, $path) {
        $response = $this->request("/images/{$size}" . base64_urlencode($path));
        $prefix = APP_PATH . 'files/';

        $this->assertStringStartsWith($prefix, $response->redirect());

        return substr($response->redirect(), strlen($prefix));
    }

    public function testPublicFileIsServed() {
        $path = $this->image(4, 4);

        $response = $this->request("/files/{$path}");

        $this->assertSame(FILES_HOME . $path, $response->file());
        $this->assertSame('image/png', $response->headers()['Content-Type']);
    }

    public function testUnknownFileIs404() {
        $this->assertSame(404, $this->request('/files/20000101/nothing.png')->status());
    }

    public function testRecordWithoutFileOnDiskIs404() {
        $path = $this->image(4, 4);

        Attachment::cleanup();

        $this->assertSame(404, $this->request("/files/{$path}")->status());
    }

    public function testPrivateFileNeedsSignedInUser() {
        $path = $this->image(4, 4, 1);

        $response = $this->request("/files/{$path}");

        $this->assertSame(404, $response->status());
        $this->assertNull($response->file());
    }

    public function testPrivateFileIsServedToSignedInUser() {
        $path = $this->image(4, 4, 1);
        $user = model('User')->insert(['id' => 5000, 'username' => 'boss', 'password' => 'Boss1234', 'begin_date' => '2020-01-01', 'disabled' => false]);

        ini_set('session.save_path', APP_DATA);
        session_start();
        $_SESSION['User'] = $user;

        $response = $this->request("/files/{$path}");

        $this->assertSame(PRIV_FILES_HOME . $path, $response->file());

        session_write_close();
    }

    public function testThumbnailSnapsToConfiguredSizeAndIsServable() {
        $path = $this->image(400, 200);

        $file = $this->thumbnail('100/', $path);

        $this->assertSame("{$path}.160.png", $file);
        $this->assertSame([160, 80], array_slice(getimagesize(FILES_HOME . $file), 0, 2));
        $this->assertSame(FILES_HOME . $file, $this->request("/files/{$file}")->file());
    }

    public function testHeightIsSnappedIndependently() {
        $path = $this->image(400, 400);

        $file = $this->thumbnail('0/200/', $path);

        $this->assertSame([320, 320], array_slice(getimagesize(FILES_HOME . $file), 0, 2));
    }

    public function testRequestBeyondLargestSizeDoesNotUpscale() {
        $path = $this->image(100, 50);

        $file = $this->thumbnail('99999/', $path);

        $this->assertSame([100, 50], array_slice(getimagesize(FILES_HOME . $file), 0, 2));
    }

    public function testWithoutSizeListTheRequestedSizeIsUsed() {
        set_cfg('system.image-sizes', '');
        $path = $this->image(400, 200);

        $this->assertSame("{$path}.100.png", $this->thumbnail('100/', $path));
    }

    public function testOptimizationCanBeDisabled() {
        set_cfg('system.image-optimization', false);

        $this->assertSame('20000101/a.png', $this->thumbnail('100/', '20000101/a.png'));
    }

    public function testUnknownImageRedirectsToRequestedPath() {
        $this->assertSame('20000101/none', $this->thumbnail('', '20000101/none'));
    }

    public function testImagePathWithControlCharactersIs404() {
        foreach ([true, false] as $optimize) {
            set_cfg('system.image-optimization', $optimize);

            foreach (["a\r\nSet-Cookie: x=1", "a\nb", "a\0b"] as $path) {
                $response = $this->request('/images/' . base64_urlencode($path));

                $this->assertSame(404, $response->status(), json_encode($path));
                $this->assertNull($response->redirect());
            }
        }
    }

}
