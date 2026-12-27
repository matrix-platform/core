<?php

namespace Tests\Integration;

use matrix\db\Model;
use PDO;

/**
 * 後台測試的共用基底：以真正的 routing() 找 controller、execute() 走登入與權限判斷，再以資料庫資料列斷言。
 * USER_ID 是常數、load_resource 會快取 controller，所以子類別一律每個測試跑在獨立行程。
 */
abstract class AbstractBackendTest extends DatabaseTestCase {

    const STAFF = 5000;

    protected $output;

    protected function setUp(): void {
        parent::setUp();

        $_GET = [];
        $_POST = [];
        $_SERVER['HTTP_MATRIX_TOKEN'] = 'test-token';
        $_COOKIE['matrix-token'] = 'test-token';
        $_SERVER['REQUEST_URI'] = '/backend/test';

        unset($_SERVER['CONTENT_TYPE']);

        set_cfg('backend.menus', 'common|member|vendor|website');

        self::pdo()->exec("UPDATE base_user SET begin_date = '2020-01-01'");
    }

    protected function actingAs($id, array $permissions = [], $groupId = null) {
        if ($id > 2) {
            $this->exec("INSERT INTO base_user (id, username, password, group_id, begin_date, disabled) VALUES (?, ?, NULL, ?, '2020-01-01', FALSE)", [$id, "staff{$id}", $groupId]);
        }

        if ($permissions) {
            $this->writePermission("User/{$id}", $permissions);
        }

        ini_set('session.save_path', APP_DATA);
        session_start();

        $_SESSION['User'] = $this->row('SELECT * FROM base_user WHERE id = ?', [$id]);
    }

    protected function writePermission($name, array $permissions) {
        $data = [];

        foreach ($permissions as $permission) {
            list($path, $tag) = explode(':', $permission);

            $data[$path][$tag] = 1;
        }

        $file = APP_DATA . "permission/{$name}";

        create_folder(dirname($file));
        file_put_contents($file, json_encode($data));
    }

    protected function route($path, $method = 'POST') {
        return routing($path, $method);
    }

    protected function send($path, array $form = [], $method = 'POST') {
        $_GET = $method === 'GET' ? $form : [];
        $_POST = $method === 'POST' ? $form : [];

        $controller = $this->route($path, $method);

        $this->assertNotNull($controller, "no controller for {$path}");

        $controller->view('raw.php')->errorView('raw.php')->validationView('raw.php');

        return $this->dispatch($controller);
    }

    protected function dispatch($controller) {
        $previous = set_error_handler(function (...$args) use (&$previous) {
            // 同一行程第二次 execute() 只會重複 define USER_ID，其餘錯誤照原本的處理
            if (strpos($args[1], 'already defined') !== false) {
                return true;
            }

            return $previous ? $previous(...$args) : false;
        });

        ob_start();

        try {
            $controller->execute();
        } finally {
            $this->output = trim(ob_get_clean());
            restore_error_handler();
        }

        return $controller->response();
    }

    protected function exec($sql, array $bindings = []) {
        $statement = self::pdo()->prepare($sql);

        foreach ($bindings as $index => $value) {
            $statement->bindValue($index + 1, $value, is_bool($value) ? PDO::PARAM_BOOL : ($value === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
        }

        $statement->execute();

        return $statement;
    }

    protected function row($sql, array $bindings = []) {
        $row = $this->exec($sql, $bindings)->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    protected function value($sql, array $bindings = []) {
        return $this->exec($sql, $bindings)->fetchColumn();
    }

    protected function seed($model, array $data) {
        Model::enableAdministration();

        return model($model)->insert($data);
    }

    protected function seedMember(array $data = []) {
        return $this->seed('Member', $data + ['username' => 'alice', 'password' => 'Alice123', 'name' => 'Alice', 'mobile' => '0911111111', 'disabled' => false]);
    }

    protected function errors(array $json) {
        return array_map(function ($error) {
            return "{$error['name']}:{$error['type']}";
        }, $json);
    }

}
