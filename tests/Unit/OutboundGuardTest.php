<?php //>

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\OutboundGuard;

class OutboundGuardTest extends TestCase {

    public function testEnvironmentHasNoRouteToTheOutside() {
        $this->assertFalse(OutboundGuard::reachable());
    }

    public function testReachableNetworkIsDetected() {
        $this->assertTrue(OutboundGuard::reachable('udp://127.0.0.1:9'), '有路由的位址應判定為可連線');
    }

    public function testTestsRefuseToRunWithNetworkAccess() {
        $this->expectException(RuntimeException::class);

        OutboundGuard::check(true);
    }

}
