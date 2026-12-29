<?php

namespace Tests\Feature;

use Tests\Support\DatabaseTestCase;

class SqlLogTest extends DatabaseTestCase {

    private static function logs() {
        $text = '';

        foreach (glob(APP_LOG . 'cli-sql*') ?: [] as $file) {
            $text .= file_get_contents($file);
        }

        return $text;
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testBindingsAreNotLoggedWhenDebugIsOff() {
        set_cfg('system.debug', false);

        model('User')->find(['username' => 'binding-secret-off']);

        $log = self::logs();

        $this->assertStringContainsString('FROM base_user', $log);
        $this->assertStringNotContainsString('binding-secret-off', $log);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testBindingsAreLoggedWhenDebugIsOn() {
        set_cfg('system.debug', true);

        model('User')->find(['username' => 'binding-secret-on']);

        $this->assertStringContainsString('binding-secret-on', self::logs());
    }

}
