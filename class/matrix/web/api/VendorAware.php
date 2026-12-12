<?php //>

namespace matrix\web\api;

trait VendorAware {

    use AuthTokenAware;

    private $vendor;

    public function vendor() {
        if ($this->vendor === null) {
            $this->vendor = false;

            $token = $this->findAuthToken(3);
            $vendor = $token ? model('Vendor')->queryById($token['target_id']) : null;

            if ($vendor) {
                $this->vendor = $vendor;
            }
        }

        return $this->vendor;
    }

}
