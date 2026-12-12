<?php //>

namespace matrix\web\member;

use matrix\utility\Func;
use matrix\web\Controller;

class ForgotSms extends Controller {

    use VerificationCode;

    public function available() {
        return ($this->method() === 'POST' && $this->name() === $this->path());
    }

    protected function process($form) {
        $forgot = $this->get('Forgot');

        if ($forgot) {
            if ($forgot['time'] + $forgot['cooldown'] - time() > 0) {
                return ['error' => 'error.retry-sms-later'];
            }
        }

        $cooldown = cfg('system.sms-cooldown');

        if (Func::count_sms(REMOTE_ADDR, $cooldown) || $this->isSiteSmsLimited()) {
            return ['error' => 'error.retry-sms-later'];
        }

        $member = $this->queryMember($form);
        $code = $this->createVerificationCode();
        $sent = false;

        if ($member && !$member['disabled'] && !$this->isMobileSmsLimited($member['mobile'])) {
            if ($this->sendSms($member['mobile'], $code) !== true) {
                return ['error' => 'error.sms-failed'];
            }

            $sent = true;
        }

        $this->set('Forgot', [
            'member_id' => $sent ? $member['id'] : null,
            'code' => $code,
            'mobile' => $this->maskMobile($member ? $member['mobile'] : @$form['mobile']),
            'cooldown' => $cooldown,
            'time' => time(),
        ]);

        return ['success' => true, 'message' => i18n('common.forgot-sms-success')];
    }

    protected function queryMember($form) {
        return model('Member')->find(['mobile' => @$form['mobile']]);
    }

    protected function sendSms($mobile, $code) {
        $options = load_cfg('sms');
        $options['mobile'] = $mobile;
        $options['text'] = render(i18n('sms.forgot'), ['code' => $code]);

        return Func::send_sms($options);
    }

}
