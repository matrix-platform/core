<?php

namespace Tests\Feature;

use matrix\db\Model;
use matrix\web\Attachment;
use matrix\web\Controller;
use Tests\Support\DatabaseTestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class AttachmentStorageTest extends DatabaseTestCase {

    const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void {
        parent::setUp();

        Model::enableAdministration();

        define('FILES_HOME', APP_DATA . 'pub/');
        define('PRIV_FILES_HOME', APP_DATA . 'priv/');
    }

    private function text($content) {
        return 'data:text/plain;base64,' . base64_encode($content);
    }

    private function png() {
        return 'data:image/png;base64,' . self::PNG;
    }

    private function wrapper() {
        return new class() extends Controller {

            public function __call($name, $args) {
                return strncmp($name, 'call', 4) === 0 ? $this->{lcfirst(substr($name, 4))}(...$args) : parent::__call($name, $args);
            }

        };
    }

    public function testSaveRegistersFileOnceAndReusesDuplicate() {
        $first = Attachment::from('photo.png', $this->png(), 'first');
        $path = $first->save();

        $row = model('File')->find(['path' => $path]);

        $this->assertSame('photo.png', $row['name']);
        $this->assertSame('image/png', $row['mime_type']);
        $this->assertSame(1, (int) $row['width']);
        $this->assertSame(-1, (int) $row['parent_id']);

        $second = Attachment::from('copy.png', $this->png(), 'second');
        $duplicate = $second->getInfo()['file'];

        $this->assertSame($path, $second->save());
        $this->assertFileDoesNotExist($duplicate);
        $this->assertSame(1, (int) model('File')->count());
    }

    public function testSameContentIsKeptSeparatelyPerParentAndPrivilege() {
        $paths = [
            Attachment::from('a.txt', $this->text('same'), null)->save(),
            Attachment::from('a.txt', $this->text('same'), null)->save(7),
            Attachment::from('a.txt', $this->text('same'), null, 1)->save(),
        ];

        $this->assertCount(3, array_unique($paths));
        $this->assertSame(3, (int) model('File')->count());
    }

    public function testValidateChecksMimeTypeOfNewAndStoredFiles() {
        $image = Attachment::from('a.png', $this->png(), null);
        $note = Attachment::from('a.txt', $this->text('hello'), null);
        $stored = $image->save();

        $type = 'image\/[\w+-]+';

        $this->assertTrue(Attachment::validate([$image, $stored], $type));
        $this->assertFalse(Attachment::validate([$image, $note], $type));
        $this->assertFalse(Attachment::validate(['20000101/missing'], $type));
        $this->assertTrue(Attachment::validate(['anything'], null));
        $this->assertSame('image', validate($note, ['validation' => 'image']));
        $this->assertTrue(validate($note, ['validation' => 'file']));
    }

    public function testCleanupRemovesOnlyFilesCreatedSinceLastCleanup() {
        $first = Attachment::from('a.txt', $this->text('a'), null)->getInfo()['file'];
        Attachment::cleanup();
        $second = Attachment::from('b.txt', $this->text('b'), null)->getInfo()['file'];
        file_put_contents($first, 'restored');
        Attachment::cleanup();

        $this->assertFileExists($first);
        $this->assertFileDoesNotExist($second);
    }

    public function testCleanupAfterDeduplicatedSaveIsSilent() {
        Attachment::from('a.txt', $this->text('same'), null)->save();
        Attachment::cleanup();
        Attachment::from('b.txt', $this->text('same'), null)->save();

        Attachment::cleanup();

        $this->assertSame(1, (int) model('File')->count());
    }

    public function testWrapFileConvertsSingleAndMultipleContents() {
        $form = [
            'one' => $this->text('one'),
            'one#filename' => 'one.txt',
            'one#description' => 'd1',
            'many' => [$this->text('two'), '20000101/existing', $this->png()],
            'many#filename' => ['two.txt', null, 'three.png'],
        ];

        $wrapper = $this->wrapper();
        $form = $wrapper->callWrapFile($form, 'one');
        $form = $wrapper->callWrapFile($form, 'many');

        $this->assertSame('one.txt', $form['one']->getInfo()['name']);
        $this->assertSame('d1', $form['one']->getInfo()['description']);
        $this->assertStringEqualsFile($form['many'][0]->getInfo()['file'], 'two');
        $this->assertSame('20000101/existing', $form['many'][1]);
        $this->assertSame('three.png', $form['many'][2]->getInfo()['name']);
    }

    public function testWrapFileResolvesBlobReferencesToUploadedParts() {
        file_put_contents(APP_DATA . 'part-1', 'blob one');
        file_put_contents(APP_DATA . 'part-2', 'blob two');

        $form = [
            'one' => 'blob:http://x.test/a.b',
            'one#filename' => 'one.txt',
            'many' => ['blob:second'],
            'many#filename' => ['two.txt'],
            'blob:http://x_test/a_b' => [['name' => 'blob', 'path' => APP_DATA . 'part-1']],
            'blob:second' => [['name' => 'blob', 'path' => APP_DATA . 'part-2']],
        ];

        $wrapper = $this->wrapper();
        $form = $wrapper->callWrapFile($form, 'one');
        $form = $wrapper->callWrapFile($form, 'many');

        $this->assertStringEqualsFile($form['one']->getInfo()['file'], 'blob one');
        $this->assertStringEqualsFile($form['many'][0]->getInfo()['file'], 'blob two');
    }

    public function testWrapFileLeavesExistingValue() {
        $form = $this->wrapper()->callWrapFile(['f' => '20000101/kept'], 'f');

        $this->assertSame(['f' => '20000101/kept'], $form);
    }

    public function testWrapAttachmentAcceptsUploadPayloadOrKnownPath() {
        $stored = Attachment::from('known.txt', $this->text('known'), null)->save();
        $wrapper = $this->wrapper();

        $this->assertSame($stored, $wrapper->callWrapAttachment(['f' => $stored], 'f'));
        $this->assertNull($wrapper->callWrapAttachment(['f' => '20000101/unknown'], 'f'));
        $this->assertNull($wrapper->callWrapAttachment([], 'f'));
        $this->assertNull($wrapper->callWrapAttachment(['f' => ['name' => 'x']], 'f'));

        $new = $wrapper->callWrapAttachment(['f' => ['name' => 'n.txt', 'data' => $this->text('new')]], 'f');

        $this->assertSame('n.txt', $new->getInfo()['name']);
    }

}
