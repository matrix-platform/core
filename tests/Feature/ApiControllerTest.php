<?php

namespace Tests\Feature;

use Exception;
use matrix\db\Model;
use matrix\web\api\Controller;
use matrix\web\api\member\Login;
use matrix\web\api\Validator;
use Tests\Support\DatabaseTestCase;

class ApiControllerTest extends DatabaseTestCase {

    private $alice;

    protected function setUp(): void {
        parent::setUp();

        Model::enableAdministration();

        $_GET = [];
        $_POST = [];
        $_COOKIE = [];
        unset($_SERVER['CONTENT_TYPE']);

        $this->alice = model('Member')->insert(['username' => 'alice', 'password' => 'Alice123', 'mobile' => '0911111111', 'disabled' => false]);
    }

    protected function tearDown(): void {
        $_POST = [];
        unset($_SERVER['HTTP_USER_AGENT']);
    }

    private function execute($controller, array $form) {
        $_POST = $form;
        $controller->response()->content('');
        $controller->method('POST')->name('/api/x')->path('/api/x');

        ob_start();
        $controller->execute();
        $output = ob_get_clean();

        return [$controller->response(), trim($output)];
    }

    private function tokens() {
        return self::pdo()->query('SELECT * FROM base_auth_token')->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function testResponseAllowsCrossOriginAndPostNeedsNoCsrfToken() {
        [$response] = $this->execute(new Controller(), []);

        $this->assertSame(['Access-Control-Allow-Headers' => '*', 'Access-Control-Allow-Origin' => '*'], $response->headers());
        $this->assertSame(['success' => true], $response->json());
        $this->assertTrue((new Controller())->method('POST')->verify());
    }

    public function testApiControllersHaveNoSession() {
        foreach ([['get', ['a']], ['set', ['a', 1]], ['remove', ['a']]] as list($method, $args)) {
            try {
                (function () use ($method, $args) {
                    $this->{$method}(...$args);
                })->call(new Controller());
                $this->fail("{$method} should be rejected");
            } catch (Exception $exception) {
                $this->assertSame('Unsupported operation.', $exception->getMessage());
            }
        }
    }

    public function testLoginIssuesMemberTokenRecordingUserAgent() {
        $_SERVER['HTTP_USER_AGENT'] = 'TestApp/1.0';

        [$response] = $this->execute(new Login(), ['username' => ' alice ', 'password' => 'Alice123']);

        $json = $response->json();
        $token = $this->tokens()[0];

        $this->assertSame($this->alice['id'], $json['id']);
        $this->assertSame($token['token'], $json['token']);
        $this->assertSame(2, (int) $token['type']);
        $this->assertSame($this->alice['id'], (int) $token['target_id']);
        $this->assertSame('TestApp/1.0', $token['user_agent']);
    }

    public function testLoginRequiresBothFields() {
        [$response] = $this->execute(new Login(), ['username' => 'alice']);

        $this->assertSame('validation', $response->json()['type']);
        $this->assertSame([['name' => 'password', 'message' => i18n('validation.required'), 'type' => 'required']], $response->json()['errors']);
        $this->assertSame([], $this->tokens());
    }

    public function testLoginValidatesIdentityFormat() {
        [$response] = $this->execute(new Login('mobile'), ['mobile' => '12345', 'password' => 'x']);

        $this->assertSame('mobile', $response->json()['errors'][0]['name']);
        $this->assertSame('regex', $response->json()['errors'][0]['type']);
        $this->assertSame([], $this->tokens());
    }

    public function testLoginByAlternativeIdentity() {
        [$response] = $this->execute(new Login('mobile'), ['mobile' => '0911111111', 'password' => 'Alice123']);

        $this->assertTrue($response->json()['success']);
    }

    public function testDisabledMemberGetsNoToken() {
        self::pdo()->exec('UPDATE base_member SET disabled = true');

        [, $output] = $this->execute(new Login(), ['username' => 'alice', 'password' => 'Alice123']);

        $this->assertSame(i18n('error.member-disabled'), $output);
        $this->assertSame([], $this->tokens());
    }

    public function testValidationMessagePrefersExplicitThenColumnLabel() {
        $validator = new ApiControllerValidator();
        $column = table('Member')->username;

        $this->assertSame('custom', $validator->validation(['message' => 'custom', 'type' => 'required']));
        $this->assertSame(i18n('validation.required'), $validator->validation(['type' => 'required']));
        $this->assertSame(i18n($column->i18n()) . ': ' . i18n('validation.required'), $validator->validation(['type' => 'required', 'column' => $column]));
        $this->assertSame('unheard-of', $validator->validation(['type' => 'unheard-of']));
        $this->assertNull($validator->validation([]));
    }

    public function testRequirednessFollowsColumnEvenWhenFieldIsAbsent() {
        $validator = new ApiControllerValidator();

        $this->assertTrue($validator->isRequired(table('Member')->username, false));
        $this->assertNotTrue($validator->isRequired(table('Member')->mail, false));

        $errors = $validator->check([]);

        $this->assertSame(['username', 'disabled'], array_column($errors, 'name'));
    }

}

class ApiControllerValidator {

    use Validator;

    public function check($form) {
        return $this->validateModel($form);
    }

    protected function table() {
        return table('Member');
    }

    protected function columns() {
        return ['username', 'mail', 'disabled'];
    }

    protected function formId() {
        return null;
    }

}
