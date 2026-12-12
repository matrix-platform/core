<?php //>

namespace matrix\model;

use matrix\db\pgsql\Dialect;

trait AuthTokenRevocation {

    protected function revokeAuthTokens($id, $type) {
        static $exists;

        $table = table('AuthToken');

        if ($exists === null) {
            $schema = ($this->dialect instanceof Dialect) ? 'current_schema()' : 'DATABASE()';
            $statement = $this->db->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = {$schema} AND table_name = ?");

            $statement->execute([$table->mapping()]);

            $exists = (bool) $statement->fetchColumn();
        }

        if (!$exists) {
            return;
        }

        $model = $table->model();
        $now = date(cfg('system.timestamp'));

        foreach ($model->query(['type' => $type, 'target_id' => $id, 'expire_time' => null]) as $token) {
            $token['expire_time'] = $now;

            $model->update($token);
        }
    }

}
