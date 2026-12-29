<?php

namespace Tests\Feature;

use Tests\Support\DatabaseTestCase;

/**
 * controller/console/*。會寫檔或掃描 RESOURCE_FOLDERS 的指令，在子行程以暫存目錄當應用程式根目錄執行。
 */
class ConsoleCommandTest extends DatabaseTestCase {

    private $app;

    protected function setUp(): void {
        parent::setUp();

        $this->dropFixtures();

        $this->app = APP_DATA . 'app-' . bin2hex(random_bytes(4)) . '/';

        foreach (['table', 'pub', 'priv', 'data', 'work'] as $folder) {
            mkdir($this->app . $folder, 0700, true);
        }
    }

    protected function tearDown(): void {
        $this->dropFixtures();
    }

    private function dropFixtures() {
        if (defined('DB_NAME')) {
            self::pdo()->exec('DROP TABLE IF EXISTS zz_console_widget; DROP SEQUENCE IF EXISTS zz_console_daily, zz_console_never');
        }
    }

    private function console($command, array $arguments = [], array $languages = ['tw']) {
        $script = $this->app . 'run.php';
        $defines = [
            'APP_HOME' => $this->app,
            'APP_DATA' => $this->app . 'data/',
            'FILES_HOME' => $this->app . 'pub/',
            'PRIV_FILES_HOME' => $this->app . 'priv/',
            'RESOURCE_FOLDERS' => ['base' => $this->app, 'core' => APP_HOME],
            'LANGUAGES' => $languages,
            'REMOTE_ADDR' => null,
        ];

        $code = "<?php\n";

        foreach ($defines as $name => $value) {
            $code .= "define('{$name}', " . var_export($value, true) . ");\n";
        }

        $code .= 'require ' . var_export(APP_HOME . 'tests/bootstrap.php', true) . ";\n"
            . "require find_resource('include/ansi.php');\n"
            . "\$controller = routing(\$_SERVER['argv'][1], 'cli');\n"
            . "define('CONTROLLER', \$controller->name());\n"
            . "ob_start();\n"
            . "\$controller->execute();\n"
            . "\$controller->response()->content(ob_get_clean())->send();\n";

        file_put_contents($script, $code);

        $process = proc_open(array_merge([PHP_BINARY, $script, $command], $arguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->app . 'work');
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), $output);
        $this->assertDoesNotMatchRegularExpression('/(Fatal error|Warning|Deprecated):/', $output);

        return $output;
    }

    private function widgetTable($body) {
        file_put_contents($this->app . 'table/ZzConsoleWidget.php', "<?php\n"
            . "use matrix\\db\\column\\FormNumber;\nuse matrix\\db\\column\\Text;\nuse matrix\\db\\Table;\n"
            . "\$tbl = new Table('zz_console_widget');\n{$body}\nreturn \$tbl;\n");
    }

    private function columns($table) {
        $statement = self::pdo()->prepare('SELECT column_name FROM information_schema.columns WHERE table_name = ? ORDER BY ordinal_position');
        $statement->execute([$table]);

        return $statement->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function testCheckDbIsSilentForShippedSchema() {
        $this->assertSame('', $this->console('/console/check-db'));
    }

    public function testCheckDbReportsMissingColumn() {
        self::pdo()->exec('CREATE TABLE zz_console_widget (id INTEGER PRIMARY KEY, title TEXT)');
        $this->widgetTable("\$tbl->add('title', Text::class);\n\$tbl->add('absent', Text::class);");

        $output = $this->console('/console/check-db');

        $this->assertStringContainsString('zz_console_widget.absent NOT FOUND', $output);
        $this->assertStringNotContainsString('zz_console_widget.title', $output);
    }

    public function testInitMultilingualAddsAndFillsColumnsOnce() {
        self::pdo()->exec("CREATE TABLE zz_console_widget (id INTEGER PRIMARY KEY, title TEXT); INSERT INTO zz_console_widget VALUES (1, 'hello')");
        $this->widgetTable("\$tbl->add('title', Text::class)->multilingual(true);\n\$tbl->versionable(true);");

        $output = $this->console('/console/init-multilingual', [], ['tw', 'en']);

        $this->assertStringContainsString('ADD COLUMN title__tw TEXT', $output);
        $this->assertSame(['id', 'title', 'title__tw', 'title__en', '__version__'], $this->columns('zz_console_widget'));
        $this->assertSame(['hello', 'hello', 1], array_values(self::pdo()->query('SELECT title__tw, title__en, __version__ FROM zz_console_widget')->fetch(\PDO::FETCH_ASSOC)));
        $this->assertSame('', $this->console('/console/init-multilingual', [], ['tw', 'en']));
    }

    public function testResetSequenceRestartsOnlyDailyNumbers() {
        self::pdo()->exec('CREATE SEQUENCE zz_console_daily; CREATE SEQUENCE zz_console_never');
        self::pdo()->query("SELECT setval('zz_console_daily', 50), setval('zz_console_never', 50)");
        $this->widgetTable("\$tbl->add('daily', FormNumber::class)->sequence('zz_console_daily');\n"
            . "\$tbl->add('never', FormNumber::class)->sequence('zz_console_never')->reset(FormNumber::RESET_NONE);");

        $this->console('/console/reset-sequence');

        $this->assertSame(1, (int) self::pdo()->query("SELECT nextval('zz_console_daily')")->fetchColumn());
        $this->assertSame(51, (int) self::pdo()->query("SELECT nextval('zz_console_never')")->fetchColumn());
    }

    public function testInitModelGeneratesLoadableFilesAndKeepsExistingOnes() {
        self::pdo()->exec('CREATE TABLE zz_console_widget (id INTEGER PRIMARY KEY, title VARCHAR(20) NOT NULL, amount BIGINT, create_time TIMESTAMP, title__tw TEXT)');

        $this->console('/console/init-model', ['table=zz_console_widget']);

        $table = file_get_contents($this->app . 'table/ConsoleWidget.php');

        $this->assertStringContainsString("new Table('zz_console_widget')", $table);
        $this->assertStringContainsString("add('title', Text::class)", $table);
        $this->assertStringContainsString("add('amount', Integer::class)", $table);
        $this->assertStringContainsString("add('create_time', CreateTime::class)", $table);
        $this->assertStringNotContainsString('title__tw', $table);

        $generated = [
            'table/ConsoleWidget.php',
            'i18n/tw/table/ConsoleWidget.php',
            'controller/backend/console-widget.php',
            'controller/backend/console-widget/content.php',
            'controller/backend/console-widget/delete.php',
            'controller/backend/console-widget/insert.php',
            'controller/backend/console-widget/new.php',
            'controller/backend/console-widget/update.php',
        ];

        foreach ($generated as $file) {
            exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($this->app . $file) . ' 2>&1', $lines, $status);
            $this->assertSame(0, $status, $file);
        }

        file_put_contents($this->app . 'table/ConsoleWidget.php', 'edited by hand');

        $output = $this->console('/console/init-model', ['table=zz_console_widget']);

        $this->assertStringEqualsFile($this->app . 'table/ConsoleWidget.php', 'edited by hand');
        $this->assertStringContainsString($this->app . 'table/ConsoleWidget.php', $output);
    }

    public function testInitModelRejectsMissingArgumentAndUnknownTable() {
        $this->console('/console/init-model');
        $this->console('/console/init-model', ['table=zz_console_absent']);

        $this->assertSame([], glob($this->app . 'table/*'));
        $this->assertDirectoryDoesNotExist($this->app . 'controller');
    }

    public function testInitRsaKeysCreatesPairOnce() {
        $this->console('/console/init-rsa-keys');

        $private = file_get_contents($this->app . 'data/rsa-private-key');
        $public = file_get_contents($this->app . 'pub/rsa-public-key');

        openssl_public_encrypt('probe', $encrypted, $public);
        openssl_private_decrypt($encrypted, $decrypted, $private);

        $this->assertSame('probe', $decrypted);

        $this->console('/console/init-rsa-keys');

        $this->assertStringEqualsFile($this->app . 'data/rsa-private-key', $private);
    }

    public function testJsonAndXlsxRoundTrip() {
        $data = ['title' => '標題', 'menu' => ['home' => '首頁', 'deep' => ['key' => '=1+1']]];
        file_put_contents($this->app . 'work/input.json', json_encode($data));

        $this->console('/console/json-to-xlsx', ['file=input.json']);
        $this->console('/console/xlsx-to-json', ['file=output.xlsx']);

        $this->assertSame($data, json_decode(file_get_contents($this->app . 'work/output.json'), true));
    }

    public function testImportFileRegistersExistingFileOnce() {
        mkdir($this->app . 'pub/20000101');
        file_put_contents($this->app . 'pub/20000101/note', 'imported');

        $this->console('/console/import-file', ['path=20000101/note', 'name=note.txt']);
        $this->console('/console/import-file', ['path=20000101/note']);

        $rows = self::pdo()->query('SELECT name, path, size, parent_id FROM base_file')->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertSame([['name' => 'note.txt', 'path' => '20000101/note', 'size' => 8, 'parent_id' => -1]], $rows);
    }

    public function testImportFileIgnoresBadArguments() {
        $this->console('/console/import-file');
        $this->console('/console/import-file', ['path=20000101/absent']);

        $this->assertSame(0, (int) self::pdo()->query('SELECT COUNT(*) FROM base_file')->fetchColumn());
    }

    public function testFindRotatedImageListsOnlyRotatedOnes() {
        mkdir($this->app . 'pub/20000101');
        $insert = self::pdo()->prepare("INSERT INTO base_file (id, type, name, path, mime_type, privilege, modified_time, deleted) VALUES (?, 2, 'x', ?, 'image/jpeg', 0, '2020-01-01', false)");

        foreach (['rotated' => 6, 'upright' => 1] as $name => $orientation) {
            $image = imagecreatetruecolor(2, 2);
            ob_start();
            imagejpeg($image);
            $jpeg = ob_get_clean();
            $exif = "Exif\0\0II*\0" . pack('Vv', 8, 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0);

            file_put_contents($this->app . "pub/20000101/{$name}.jpg", substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));
            $insert->execute([$orientation, "20000101/{$name}.jpg"]);
        }

        $this->assertSame($this->app . "pub/20000101/rotated.jpg\n", $this->console('/console/find-rotated-image'));
    }

}
