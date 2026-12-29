<?php //>

return [

    'date' => 'Y-m-d',

    'debug' => false,

    'default-iv' => null,

    'default-key' => 'SECRET',

    'event-broadcast-url' => null,

    'event-notify-url' => null,

    'event-secret' => '',

    'event-secret-timeout' => 10000,

    'folder-mode' => '0777',

    'image-optimization' => true,

    'image-sizes' => '160|320|480|640|800|960|1280|1600|1920',

    'languages' => 'en|tw',

    'legacy-decrypt' => true,

    // 寫入記錄檔前要遮蔽的欄位，以 | 分隔，不分大小寫。網站覆寫時會取代整個值，要連同這裡的預設一起列出
    // 名稱完全相同（screct 是 cfg/sms.php 的欄位名稱）
    'masked-fields' => 'confirm|current|data|key|screct',

    // 名稱含有這些字
    'masked-keywords' => 'captcha|code|otp|pass|pwd|secret|token',

    'max-thumb-size' => 1920,

    'sms-cooldown' => 60,

    'time' => 'H:i',

    'timestamp' => 'Y-m-d H:i:s',

    'verification-code-timeout' => 300,

];
