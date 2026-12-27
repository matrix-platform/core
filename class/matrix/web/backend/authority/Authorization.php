<?php //>

namespace matrix\web\backend\authority;

use matrix\utility\Func;

trait Authorization {

    private $menus;
    private $permissions;

    public function menus() {
        if ($this->menus === null) {
            $this->menus = Func::load_menu(explode('|', cfg('backend.menus')));

            if (USER_ID !== 1) {
                $excludes = cfg('backend.exclude-menu-nodes');

                if ($excludes) {
                    foreach (explode('|', $excludes) as $path) {
                        if (key_exists($path, $this->menus)) {
                            $this->menus[$path]['parent'] = null;

                            unset($this->menus[$path]['ranking']);
                        }
                    }
                }
            }
        }

        return $this->menus;
    }

    public function grantable() {
        $menus = $this->menus();
        $grantable = [];

        foreach ($menus as $path => $menu) {
            $tag = $menu['tag'] ?? null;

            if ($tag && $tag !== 'system' && $tag !== 'user' && $this->reachable($menus, $path)) {
                $name = @$menu['group'] ? $path : $menu['parent'];
                $grantable[$name][$tag] = $tag;
            }
        }

        return $grantable;
    }

    public function permitted($node) {
        $menus = $this->menus();
        $menu = @$menus[$node];

        if ($menu) {
            $path = @$menu['group'] ? $node : $menu['parent'];
            $permissions = $this->permissions();
            $tag = $menu['tag'];

            if (@$permissions[$path][$tag] || $tag === 'user' || USER_LEVEL <= ($tag === 'system' ? 1 : 2)) {
                return $menu;
            }
        }

        return false;
    }

    private function reachable($menus, $path) {
        // exclude-menu-nodes 只切斷被排除的節點，底下的項目要往上走到根才知道是否還在權限樹上
        while (key_exists($menus[$path]['parent'] ?? '', $menus)) {
            $path = $menus[$path]['parent'];
        }

        return (bool) @$menus[$path]['ranking'];
    }

    private function permissions() {
        if ($this->permissions === null) {
            $user = $this->user();

            $u = load_data("permission/User/{$user['id']}");
            $g = load_data("permission/Group/{$user['group_id']}");

            $this->permissions = $u ? ($g ? array_replace_recursive($g, $u) : $u) : $g;
        }

        return $this->permissions;
    }

}
