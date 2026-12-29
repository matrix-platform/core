<?php //>

namespace Tests\Support;

/**
 * 只允許在沒有對外網路的環境執行。
 *
 * 寄信、簡訊與第三方登入各自以 PHPMailer、curl、fopen 連線，沒有共同的替換點，只能靠斷網擋下。
 */
class OutboundGuard {

    /**
     * UDP 的 connect 只查路由，不送出封包；192.0.2.0/24 是保留給文件使用的網段。
     */
    public static function reachable($target = 'udp://192.0.2.1:9') {
        $socket = @stream_socket_client($target, $code, $message, 1);

        if ($socket) {
            fclose($socket);
        }

        return (bool) $socket;
    }

    public static function check($reachable = null) {
        if ($reachable ?? self::reachable()) {
            throw new \RuntimeException('測試環境可以連到外部網路，可能寄出真正的通知。請用 ./test.sh 執行（容器不接網路）');
        }
    }

}
