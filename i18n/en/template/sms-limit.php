<?php //>

return [

    'mailer' => 'gmail',

    'to' => null,

    'subject' => 'SMS Limit Reached',

    'content' => '{{ count }} SMS messages were sent in the past hour, reaching the limit of {{ limit }}. Verification code SMS has been paused. If this is normal traffic, please increase the security.sms-site-hourly setting.',

];
