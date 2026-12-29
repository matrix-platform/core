<?php

namespace Tests\Feature;

use matrix\core\AppException;
use matrix\db\Model;
use matrix\web\Attachment;
use matrix\web\Controller;
use RuntimeException;
use Tests\Support\DatabaseTestCase;

class HandlerLifecycleTest extends DatabaseTestCase {

    protected function setUp(): void {
        parent::setUp();

        Model::enableAdministration();

        $_GET = [];
        $_POST = [];
        unset($_SERVER['CONTENT_TYPE']);
    }

    protected function tearDown(): void {
        $_GET = [];
        $_POST = [];
    }

    private function run_(HandlerLifecycleController $controller, array $form = []) {
        $_POST = $form;
        $controller->response()->content('');
        $controller->method('POST')->name('/test')->path('/test');

        ob_start();

        try {
            $controller->execute();
        } finally {
            $output = ob_get_clean();
        }

        return [$controller->response()->json(), $output];
    }

    private function groups($title) {
        $statement = self::pdo()->prepare('SELECT COUNT(*) FROM base_group WHERE title = ?');
        $statement->execute([$title]);

        return (int) $statement->fetchColumn();
    }

    public function testInputIsTrimmedAndBlankBecomesNull() {
        $controller = new HandlerLifecycleController();

        $this->run_($controller, ['a' => '  x  ', 'b' => '   ', 'c' => ['  y ', ''], 'd' => '0']);

        $this->assertSame(['a' => 'x', 'b' => null, 'c' => ['y', null], 'd' => '0'], $controller->received);
    }

    public function testSuccessCommitsAndRendersSuccessView() {
        [$json] = $this->run_(new HandlerLifecycleController(), ['insert' => 'kept']);

        $this->assertSame(['success' => true], $json);
        $this->assertSame(1, $this->groups('kept'));
    }

    public function testFailureResultRollsBack() {
        [$json, $output] = $this->run_(new HandlerLifecycleController(), ['insert' => 'gone', 'fail' => 'error.update-failed']);

        $this->assertNull($json);
        $this->assertSame(i18n('error.update-failed') . "\n", $output);
        $this->assertSame(0, $this->groups('gone'));
    }

    public function testAppExceptionRollsBackAndBecomesErrorResult() {
        $controller = new HandlerLifecycleController(['errorView' => 'raw.php']);

        [$json] = $this->run_($controller, ['insert' => 'gone', 'throw' => 'app']);

        $this->assertSame(['error' => 'error.mobile-exists', 'message' => 'custom message', 'extra' => ['field' => 'mobile']], $json);
        $this->assertSame(0, $this->groups('gone'));
    }

    public function testUnexpectedExceptionRollsBackAndPropagates() {
        try {
            $this->run_(new HandlerLifecycleController(['errorView' => 'raw.php']), ['insert' => 'gone', 'throw' => 'runtime']);
            $this->fail('exception expected');
        } catch (RuntimeException $exception) {
            $this->assertSame('boom', $exception->getMessage());
        }

        $this->assertSame(0, $this->groups('gone'));
    }

    public function testValidationErrorSkipsProcessing() {
        $controller = new HandlerLifecycleController(['rules' => ['mail' => 'email', 'name' => 'string']]);

        [$json] = $this->run_($controller, ['mail' => 'not-a-mail', 'insert' => 'never']);

        $this->assertSame('validation', $json['type']);
        $this->assertSame([
            ['name' => 'mail', 'message' => i18n('validation.email'), 'type' => 'email'],
            ['name' => 'name', 'message' => i18n('validation.required'), 'type' => 'required'],
        ], $json['errors']);
        $this->assertNull($controller->received);
        $this->assertSame(0, $this->groups('never'));
    }

    public function testValidFormPassesRules() {
        $controller = new HandlerLifecycleController(['rules' => ['mail' => ['validation' => 'email']]]);

        [$json] = $this->run_($controller, ['mail' => 'a@example.test']);

        $this->assertSame(['success' => true], $json);
    }

    public function testResultViewOverridesControllerViews() {
        [$json] = $this->run_(new HandlerLifecycleController(['view' => 'empty.php']), ['view' => 'raw.php']);

        $this->assertSame(['success' => true, 'view' => 'raw.php'], $json);
    }

    public function testControllerViewOverridesDefaultSuccessView() {
        [$json, $output] = $this->run_(new HandlerLifecycleController(['view' => 'empty.php']));

        $this->assertNull($json);
        $this->assertSame('', $output);
    }

    public function testAppExceptionCarriesErrorMessageAndExtra() {
        $exception = new AppException('error.unknown');

        $this->assertSame('error.unknown', $exception->getError());
        $this->assertSame('', $exception->getMessage());
        $this->assertNull($exception->getExtra());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testFailedRequestRemovesUploadedFiles() {
        define('FILES_HOME', APP_DATA . 'pub/');

        $controller = new HandlerLifecycleController(['errorView' => 'raw.php']);

        $this->run_($controller, ['upload' => 'data:text/plain;base64,' . base64_encode('temporary'), 'fail' => 'error.update-failed']);

        $this->assertNotNull($controller->stored);
        $this->assertFileDoesNotExist($controller->stored);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testSuccessfulRequestKeepsUploadedFiles() {
        define('FILES_HOME', APP_DATA . 'pub/');

        $controller = new HandlerLifecycleController();

        $this->run_($controller, ['upload' => 'data:text/plain;base64,' . base64_encode('kept')]);

        $this->assertStringEqualsFile($controller->stored, 'kept');
    }

}

class HandlerLifecycleController extends Controller {

    public $received;
    public $stored;

    public function validation($error) {
        return null;
    }

    protected function validate($form) {
        $errors = [];

        foreach ($this->rules() ?: [] as $name => $options) {
            $value = @$form[$name];
            $type = $value === null ? 'required' : validate($value, $options);

            if ($type !== true) {
                $errors[] = ['name' => $name, 'type' => $type];
            }
        }

        return $errors;
    }

    protected function process($form) {
        $this->received = $form;

        if (isset($form['upload'])) {
            $file = Attachment::from('a.txt', $form['upload'], null);
            $this->stored = $file->getInfo()['file'];
        }

        if (isset($form['insert'])) {
            model('Group')->insert(['title' => $form['insert']]);
        }

        switch (@$form['throw']) {
        case 'app':
            throw new AppException('error.mobile-exists', 'custom message', ['field' => 'mobile']);
        case 'runtime':
            throw new RuntimeException('boom');
        }

        if (isset($form['fail'])) {
            return ['error' => $form['fail']];
        }

        return isset($form['view']) ? ['success' => true, 'view' => $form['view']] : ['success' => true];
    }

}
