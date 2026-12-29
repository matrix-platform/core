<?php

// core 的棄用訊息、警告與通知都算失敗。相依套件自己的棄用訊息不是 core 能修的，不計。
// PHPUnit 發現已經有錯誤處理函式時會沿用，不再裝自己的。

if (class_exists(PHPUnit\Util\ErrorHandler::class)) {
    set_error_handler(function ($level, $message, $file, $line) {
        static $handler;

        if (($level === E_DEPRECATED || $level === E_USER_DEPRECATED) && strpos($file, getenv('MATRIX_VENDOR') . '/') === 0) {
            return true;
        }

        $handler = $handler ?? new PHPUnit\Util\ErrorHandler(true, true, true, true);

        return $handler($level, $message, $file, $line);
    });
}
