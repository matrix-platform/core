<?php

namespace Tests\Feature;

use matrix\cli\Controller;
use matrix\cli\Mutex;
use matrix\cli\NotFound;
use matrix\cli\Response;
use Tests\Support\DatabaseTestCase;

class CliControllerTest extends DatabaseTestCase {

    private $argv;

    protected function setUp(): void {
        parent::setUp();

        $this->argv = $_SERVER['argv'];
    }

    protected function tearDown(): void {
        $_SERVER['argv'] = $this->argv;
    }

    private function execute($controller) {
        $controller->response()->content('');

        ob_start();
        $controller->execute();

        return ob_get_clean();
    }

    public function testArgumentsAfterTheCommandBecomeTheForm() {
        $_SERVER['argv'] = ['index.php', '/console/x', 'name=value', ' spaced = a=b ', 'flag', 'empty='];
        $controller = new CliControllerProbe();

        $this->execute($controller);

        $this->assertSame(['name' => 'value', 'spaced' => 'a=b', 'flag' => true, 'empty' => null], $controller->received);
    }

    public function testAvailableOnlyFromCommandLineForOwnPathAndBelow() {
        $controller = (new CliControllerProbe())->name('/console/x');

        foreach (['/console/x' => true, '/console/x/1/2' => true, '/console/xy' => false, '/console' => false] as $path => $expected) {
            $this->assertSame($expected, (bool) $controller->method('cli')->path($path)->available(), $path);
        }

        $this->assertFalse($controller->method('GET')->path('/console/x')->available());
        $this->assertTrue($controller->verify());
    }

    public function testErrorIsPrinted() {
        $_SERVER['argv'] = ['index.php', '/console/x'];
        $controller = new CliControllerProbe();
        $controller->result = ['error' => 'error.unknown'];

        $this->assertSame(i18n('error.unknown') . "\n", $this->execute($controller));
    }

    public function testMutexSkipsWhileAnotherInstanceHoldsTheLock() {
        $_SERVER['argv'] = ['index.php', '/console/locked'];
        $held = fopen(create_folder(APP_DATA) . '.console.locked', 'w');
        flock($held, LOCK_EX);

        $blocked = (new CliControllerLocked())->name('/console/locked');
        $this->execute($blocked);

        flock($held, LOCK_UN);
        fclose($held);

        $free = (new CliControllerLocked())->name('/console/locked');
        $this->execute($free);

        $this->assertNull($blocked->received);
        $this->assertSame([], $free->received);
    }

    public function testMutexNameCanBeShared() {
        $_SERVER['argv'] = ['index.php', '/console/locked'];
        $held = fopen(create_folder(APP_DATA) . 'group.jobs', 'w');
        flock($held, LOCK_EX);

        $controller = (new CliControllerLocked(['mutex' => 'group/jobs']))->name('/console/locked');
        $this->execute($controller);

        flock($held, LOCK_UN);
        fclose($held);

        $this->assertNull($controller->received);
    }

    public function testNotFoundNamesThePath() {
        ob_start();
        (new NotFound('/console/none'))->execute();

        $this->assertSame("Controller \"/console/none\" not found.\n", ob_get_clean());
    }

    public function testResponsePrintsContentBeforeJson() {
        ob_start();
        (new Response())->content('text')->json(['a' => 1])->send();
        $content = ob_get_clean();

        ob_start();
        (new Response())->content('')->json(['a' => '中'])->send();
        $json = ob_get_clean();

        $this->assertSame('text', $content);
        $this->assertSame(['a' => '中'], json_decode($json, true));
        $this->assertStringContainsString('中', $json);
    }

}

class CliControllerProbe extends Controller {

    public $received;
    public $result = ['success' => true];

    protected function process($form) {
        $this->received = $form;

        return $this->result;
    }

}

class CliControllerLocked extends CliControllerProbe {

    use Mutex;

}
