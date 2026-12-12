<?php //>

return [

    'mailer' => 'gmail',

    'to' => null,

    'subject' => '简讯发送量已达上限',

    'content' => '过去一小时已发送 {{ count }} 封简讯，达到上限 {{ limit }} 封，验证码简讯已暂停发送。如为正常流量，请调高 security.sms-site-hourly 设定。',

];
