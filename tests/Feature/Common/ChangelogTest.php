<?php

namespace Tests\Feature\Common;

use App\Utilities\Versions;
use Tests\Feature\FeatureTestCase;

class ChangelogTest extends FeatureTestCase
{
    public function testItShouldShowOnlyTheNotesOfNewerReleases()
    {
        $versions = new class extends Versions {
            // What GitHub answers, its tags start with a "v"
            public static function getReleases($timeout = 30)
            {
                $release = fn ($tag, $prerelease = false) => (object) [
                    'tag_name' => $tag,
                    'prerelease' => $prerelease,
                    'body' => "Notes of $tag",
                ];

                return [
                    $release('v99.1.0', true),
                    $release('v99.0.0'),
                    $release('v' . version('short')),
                    $release('v1.0.0'),
                ];
            }
        };

        $changelog = $versions::changelog();

        $this->assertStringContainsString('Notes of v99.0.0', $changelog);
        $this->assertSame(1, substr_count($changelog, 'Notes of'));
    }
}
