<?php

namespace Tests\Feature\Security;

use App\Models\Course;
use App\Models\Episode;
use App\Models\Section;
use App\Models\User;
use App\Support\HlsMedia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VideoAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'null']);
    }

    public function test_guest_cannot_fetch_locked_episode_playlist(): void
    {
        $episode = $this->publishedLockedEpisode();

        $this->getJson('/api/episode/'.$episode->id.'/playlist')
            ->assertForbidden();
    }

    public function test_unenrolled_user_cannot_fetch_locked_episode_playlist(): void
    {
        $episode = $this->publishedLockedEpisode();
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/episode/'.$episode->id.'/playlist')
            ->assertForbidden();
    }

    public function test_hls_rejects_secrets_disk(): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        HlsMedia::assertSafeDisk('secrets');
    }

    public function test_hls_rejects_path_traversal(): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        HlsMedia::assertSafePath('../app/secrets/key.pem');
    }

    private function publishedLockedEpisode(): Episode
    {
        $teacher = User::factory()->create();
        $course = Course::withoutSyncingToSearch(fn () => Course::create([
            'teacher_id' => $teacher->id,
            'title' => 'Paid course',
            'english_title' => 'paid-course-'.uniqid(),
            'description' => 'description',
            'price' => 1000000,
            'type' => 'cash',
            'publish' => true,
        ]));
        $section = Section::create([
            'course_id' => $course->id,
            'title' => 'Section',
            'english_title' => 'section-'.uniqid(),
            'publish' => true,
        ]);

        return Episode::withoutSyncingToSearch(fn () => Episode::create([
            'section_id' => $section->id,
            'title' => 'Locked episode',
            'english_title' => 'locked-episode-'.uniqid(),
            'lock' => true,
            'publish' => true,
            'order' => 1,
        ]));
    }
}
