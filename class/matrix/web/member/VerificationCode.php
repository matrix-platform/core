<?php //>

namespace matrix\web\member;

use matrix\utility\Func;

trait VerificationCode {

    protected function createVerificationCode() {
        return str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    protected function isMobileSmsLimited($mobile) {
        foreach (['sms-mobile-hourly' => 3600, 'sms-mobile-daily' => 86400] as $name => $seconds) {
            $limit = cfg("security.{$name}");

            if ($limit > 0 && Func::count_sms(['receiver' => $mobile], $seconds) >= $limit) {
                return true;
            }
        }

        return false;
    }

    protected function isSiteSmsLimited() {
        $limit = cfg('security.sms-site-hourly');

        if ($limit > 0) {
            $count = Func::count_sms([], 3600);

            if ($count >= $limit) {
                $this->notifySmsLimit($count, $limit);

                return true;
            }
        }

        return false;
    }

    protected function maskMobile($mobile) {
        if (!is_string($mobile) || strlen($mobile) < 7) {
            return null;
        }

        return substr($mobile, 0, 4) . str_repeat('*', strlen($mobile) - 7) . substr($mobile, -3);
    }

    protected function verifyCode($name, $code) {
        $data = $this->get($name);

        if (!$data) {
            return null;
        }

        if (is_string($code) && hash_equals((string) $data['code'], $code)) {
            return $data;
        }

        $data['failures'] = (@$data['failures'] ?: 0) + 1;
        $max = cfg('security.verification-attempts');

        if ($max > 0 && $data['failures'] >= $max) {
            $this->remove($name);
        } else {
            $this->set($name, $data);
        }

        return null;
    }

    private function notifySmsLimit($count, $limit) {
        $file = APP_DATA . 'sms-limit-notified';

        if (is_file($file) && filemtime($file) > time() - 3600) {
            return;
        }

        touch($file);

        $content = load_i18n('template/sms-limit');

        if (@$content['to']) {
            $content['count'] = $count;
            $content['limit'] = $limit;

            Func::send_mail(array_merge(load_cfg($content['mailer']), $content));
        }
    }

}
