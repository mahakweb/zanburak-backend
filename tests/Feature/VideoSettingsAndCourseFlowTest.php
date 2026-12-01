<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Course;
use App\Models\Episode;
use App\Models\LocalProcessTask;
use App\Models\Role;
use App\Models\Section;
use App\Models\User;
use App\Models\Video;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VideoSettingsAndCourseFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function test_video_settings_and_course_section_episode_flows_for_manager_and_instructor(): void
    {
        Storage::fake('public');
        Storage::fake('dl');
        Storage::fake('static');

        // 1. Prepare Manager (course_manager / superuser) & Instructor (teacher) users
        $manager = User::query()->where('is_superuser', true)->first();
        if (! $manager) {
            $manager = User::factory()->create(['is_superuser' => true, 'is_staff' => true]);
        }

        $teacherRole = Role::query()->where('name', 'teacher')->firstOrFail();
        $teacher = User::factory()->create([
            'is_superuser' => false,
            'is_staff' => false,
        ]);
        $teacher->roles()->sync([$teacherRole->id]);

        $category = Category::query()->first();
        if (! $category) {
            $category = Category::create([
                'title' => 'تست',
                'english_title' => 'Test Cat',
                'slug' => 'test-cat-' . Str::random(5),
            ]);
        }
        $statusId = DB::table('statuses')->value('id') ?? 1;
        $levelId = DB::table('levels')->value('id') ?? 1;

        // 2. Manager updates video settings
        $this->app['auth']->forgetGuards();
        $this->withToken($manager->createToken('test')->plainTextToken);
        $settingsRes = $this->postJson('/api/admin/video-settings', [
            'default_storage_disk' => 'dl',
            'default_processing_mode' => 'local',
            'default_outputs' => ['stream'],
            'default_stream_qualities' => [720, 480],
            'default_download_qualities' => [],
            'default_thumbnails_enabled' => true,
            'default_trailer_process_enabled' => true,
            'default_trailer_storage_disk' => 'dl',
            'default_poster_storage_disk' => 'public',
            'default_attachment_storage_disk' => 'public',
            'instructor_lock_storage' => true,
            'instructor_lock_mode' => true,
            'instructor_lock_watermark' => true,
            'max_video_size_mb' => 1500,
            'max_trailer_size_mb' => 300,
            'max_attachment_size_mb' => 150,
            'max_poster_size_mb' => 8,
            'allowed_video_extensions' => ['.mp4', '.mkv'],
            'allowed_attachment_extensions' => ['.pdf', '.zip'],
            'default_watermark' => [
                'enabled' => true,
                'type' => 'text',
                'text' => 'zanburak.ir',
                'position' => 'bottom-right',
                'font_color' => '#FACC15',
                'font' => 'tahoma-bold',
                'opacity' => 0.9,
            ],
        ]);
        $settingsRes->assertOk()
            ->assertJsonPath('settings.default_storage_disk', 'dl')
            ->assertJsonPath('settings.max_video_size_mb', 1500)
            ->assertJsonPath('settings.default_watermark.text', 'zanburak.ir')
            ->assertJsonPath('settings.default_watermark.font_color', '#FACC15');

        // 3. Instructor cannot update video settings (403), but can read them (200)
        $this->app['auth']->forgetGuards();
        $this->withToken($teacher->createToken('test')->plainTextToken);
        $this->postJson('/api/admin/video-settings', [
            'default_storage_disk' => 'static',
        ])->assertStatus(403);

        $this->getJson('/api/admin/video-settings')
            ->assertOk()
            ->assertJsonPath('settings.default_storage_disk', 'dl');

        // 4. Manager creates a Course, Section, and Episode, edits them, and starts local process with custom disk & watermark
        $this->app['auth']->forgetGuards();
        $this->withToken($manager->createToken('test')->plainTextToken);
        $managerCourseRes = $this->postJson('/api/admin/course/create', [
            'title' => 'دوره تستی مدیر',
            'english_title' => 'Manager Test Course ' . Str::random(5),
            'description' => 'توضیحات تستی دوره مدیر',
            'body' => 'متن کامل تستی دوره مدیر',
            'short_description' => 'توضیح کوتاه تستی',
            'price' => 0,
            'type' => 'free',
            'level_id' => $levelId,
            'status_id' => $statusId,
            'categories' => [$category->id],
            'tags' => [],
            'publish' => 0,
        ]);
        $managerCourseRes->assertStatus(200);
        $managerCourseId = $managerCourseRes->json('course.id') ?? Course::query()->latest('id')->value('id');
        $managerCourse = Course::findOrFail($managerCourseId);

        // Manager creates section & episode
        $managerSection = Section::create([
            'course_id' => $managerCourse->id,
            'title' => 'فصل اول مدیر',
            'english_title' => 'Manager Section 1',
            'slug' => 'manager-sec-' . Str::random(5),
            'order' => 1,
        ]);

        $managerEpisode = Episode::create([
            'section_id' => $managerSection->id,
            'title' => 'جلسه اول مدیر',
            'english_title' => 'Manager Episode 1',
            'slug' => 'manager-ep-' . Str::random(5),
            'order' => 1,
            'total_time' => '0',
            'publish' => 0,
            'lock' => 0,
        ]);

        // Manager uploads attachment (uses default_attachment_storage_disk = 'public')
        $attachFile = UploadedFile::fake()->create('notes.pdf', 100, 'application/pdf');
        $this->postJson('/api/admin/course/uploadAttachedFile', [
            'course_id' => $managerCourse->id,
            'file' => $attachFile,
            'title' => 'جزوه تست',
        ])->assertOk();

        // Manager starts local process with custom disk 'static' and custom watermark
        $mgrLocalRes = $this->postJson('/api/admin/video/local-process/init', [
            'course_id' => $managerCourse->id,
            'episode_id' => $managerEpisode->id,
            'filename' => 'lesson-manager.mp4',
            'size' => 10485760,
            'duration' => 240,
            'storage_disk' => 'static',
            'outputs' => ['stream'],
            'stream_qualities' => [720, 480],
            'watermark' => [
                'enabled' => true,
                'type' => 'text',
                'text' => 'CUSTOM-MGR',
                'position' => 'top-left',
                'font_color' => '#FFFFFF',
            ],
        ]);
        $mgrLocalRes->assertOk()
            ->assertJsonPath('storage_disk', 'static');

        $mgrTask = LocalProcessTask::query()->where('public_id', $mgrLocalRes->json('task_id'))->firstOrFail();
        $this->assertSame('CUSTOM-MGR', $mgrTask->options['watermark']['text'] ?? null);
        $this->assertSame('240', (string) $managerEpisode->fresh()->total_time);

        // 5. Instructor creates/owns a Course, Section, and Episode, edits them, and starts local process
        $this->app['auth']->forgetGuards();
        $this->withToken($teacher->createToken('test')->plainTextToken);
        $teacherCourseRes = $this->postJson('/api/admin/course/create', [
            'title' => 'دوره تستی مدرس',
            'english_title' => 'Teacher Test Course ' . Str::random(5),
            'description' => 'توضیحات تستی دوره مدرس',
            'body' => 'متن کامل تستی دوره مدرس',
            'short_description' => 'توضیح کوتاه تستی',
            'price' => 0,
            'type' => 'free',
            'level_id' => $levelId,
            'status_id' => $statusId,
            'categories' => [$category->id],
            'tags' => [],
            'publish' => 0,
        ]);
        $teacherCourseRes->assertStatus(200);
        $teacherCourseId = $teacherCourseRes->json('course.id') ?? Course::query()->latest('id')->value('id');
        $teacherCourse = Course::findOrFail($teacherCourseId);

        $teacherSection = Section::create([
            'course_id' => $teacherCourse->id,
            'title' => 'فصل اول مدرس',
            'english_title' => 'Teacher Section 1',
            'slug' => 'teacher-sec-' . Str::random(5),
            'order' => 1,
        ]);

        $teacherEpisode = Episode::create([
            'section_id' => $teacherSection->id,
            'title' => 'جلسه اول مدرس',
            'english_title' => 'Teacher Episode 1',
            'slug' => 'teacher-ep-' . Str::random(5),
            'order' => 1,
            'total_time' => '0',
            'publish' => 0,
            'lock' => 0,
        ]);

        // Instructor attempts to pass storage_disk='static' and custom watermark -> backend MUST enforce 'dl' & 'zanburak.ir' yellow bottom-right!
        $teacherLocalRes = $this->postJson('/api/admin/video/local-process/init', [
            'course_id' => $teacherCourse->id,
            'episode_id' => $teacherEpisode->id,
            'filename' => 'lesson-teacher.mp4',
            'size' => 10485760,
            'duration' => 185,
            'storage_disk' => 'static',
            'outputs' => ['stream'],
            'stream_qualities' => [720, 480],
            'thumbnails_enabled' => true,
            'watermark' => [
                'enabled' => false,
                'type' => 'text',
                'text' => 'HACKED',
                'position' => 'top-left',
                'font_color' => '#FF0000',
            ],
        ]);

        $teacherLocalRes->assertOk()
            ->assertJsonPath('storage_disk', 'dl');

        $teacherTask = LocalProcessTask::query()->where('public_id', $teacherLocalRes->json('task_id'))->firstOrFail();
        $this->assertSame('dl', $teacherTask->storage_disk);
        $this->assertSame('zanburak.ir', $teacherTask->options['watermark']['text'] ?? null);
        $this->assertSame('#FACC15', $teacherTask->options['watermark']['font_color'] ?? null);
        $this->assertSame('bottom-right', $teacherTask->options['watermark']['position'] ?? null);
        $this->assertTrue((bool) ($teacherTask->options['thumbnails_enabled'] ?? false));

        // Verify duration saved on raw video & episode total_time
        $rawVideo = Video::findOrFail($teacherTask->video_id);
        $this->assertSame(185, (int) $rawVideo->duration);
        $this->assertSame('185', (string) $teacherEpisode->fresh()->total_time);
    }
}
