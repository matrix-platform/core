<?php //>

namespace matrix\web;

trait MemberAware {

    use member\RememberMe;

    private $member;

    public function member() {
        if ($this->member === null) {
            $this->member = false;

            $member = $this->get('Member');
            $recalled = false;

            if (!$member) {
                $member = $this->recall();
                $recalled = (bool) $member;
            }

            if ($member) {
                $current = @$member['original_user'] ? model('Member')->get($member['id']) : model('Member')->queryById($member['id']);

                if ($current && $current['password'] === $member['password']) {
                    $current['original_user'] = @$member['original_user'];

                    $this->member = $current;

                    if ($recalled) {
                        $this->regenerate();
                    }

                    $this->set('Member', $current);
                } else {
                    $this->remove('Member');
                }
            }
        }

        return $this->member;
    }

}
