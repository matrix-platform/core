<?php //>

return [

    'mailer' => 'gmail',

    'to' => null,

    'subject' => '簡訊發送量已達上限',

    'content' => '過去一小時已發送 {{ count }} 封簡訊，達到上限 {{ limit }} 封，驗證碼簡訊已暫停發送。如為正常流量，請調高 security.sms-site-hourly 設定。',

];
