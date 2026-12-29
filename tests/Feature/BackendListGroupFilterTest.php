<?php

namespace Tests\Feature;

use Tests\Support\BackendTestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class BackendListGroupFilterTest extends BackendTestCase {

    const PAST = '2000-01-01 00:00:00';
    const FUTURE = '2999-01-01 00:00:00';

    private function titles($path, array $form = []) {
        $titles = array_column($this->send($path, $form)->json()['data'], 'title');

        sort($titles);

        return $titles;
    }

    /**
     * @dataProvider groups
     */
    public function testScheduleGroups($group, array $expected) {
        $this->actingAs(1);

        foreach ([
            'live' => [self::PAST, null],
            'expiring' => [self::PAST, self::FUTURE],
            'ended' => [self::PAST, self::PAST],
            'scheduled' => [self::FUTURE, null],
            'draft' => [null, null],
        ] as $title => [$enable, $disable]) {
            $this->seed('Menu', ['title' => $title, 'enable_time' => $enable, 'disable_time' => $disable]);
        }

        $this->assertSame($expected, $this->titles('/backend/menu', $group === null ? [] : ['g' => $group]));
    }

    public function groups() {
        return [
            'all' => [null, ['draft', 'ended', 'expiring', 'live', 'scheduled']],
            'published' => ['1', ['expiring', 'live']],
            'unpublished' => ['2', ['draft', 'ended', 'scheduled']],
            'scheduled' => ['3', ['scheduled']],
            'expiring' => ['4', ['expiring']],
        ];
    }

    /**
     * @dataProvider menuLevels
     */
    public function testMenuListsOneLevelAtATime($suffix, array $form, array $expected) {
        $this->actingAs(1);
        $root = $this->seed('Menu', ['title' => 'root']);
        $this->seed('Menu', ['title' => 'child', 'parent_id' => $root['id']]);

        $this->assertSame($expected, $this->titles('/backend/menu' . ($suffix ? "/{$root['id']}/item" : ''), $form));
    }

    public function menuLevels() {
        return [
            'top level' => [false, [], ['root']],
            'children' => [true, [], ['child']],
            'parent comes from path' => [true, ['parent_id' => '999'], ['child']],
        ];
    }

    public function testPageBeyondEndFallsBackToLastPage() {
        $this->actingAs(1);
        $this->seed('Menu', ['title' => 'only']);

        $json = $this->send('/backend/menu', ['p' => '9', 's' => '10'])->json();

        $this->assertSame(1, $json['page']);
        $this->assertCount(1, $json['data']);
    }

    public function testListNeedsQueryPermission() {
        $this->actingAs(self::STAFF, ['page:query']);

        $this->assertSame(403, $this->send('/backend/menu')->status());
    }

}
