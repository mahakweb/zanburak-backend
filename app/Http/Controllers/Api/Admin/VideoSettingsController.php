<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Security\ContentScope;
use App\Services\Video\VideoSettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class VideoSettingsController extends Controller
{
    public function __construct(private VideoSettingsService $videoSettings)
    {
    }

    public function show()
    {
        return response()->json([
            'message' => 'Success',
            'settings' => $this->videoSettings->get(),
        ]);
    }

    public function update(Request $request)
    {
        $this->assertCanManageSettings($request);

        $request->validate([
            'default_storage_disk' => 'nullable|string|in:dl,static,media',
            'default_processing_mode' => 'nullable|string|in:local,server',
            'watermark_image' => 'nullable|image|mimes:png,jpg,jpeg,webp|max:4096',
        ]);

        $settings = $this->videoSettings->update(
            $request->all(),
            $request->file('watermark_image'),
            $request->boolean('remove_watermark_image'),
            $request->user()?->id
        );

        return response()->json([
            'message' => 'تنظیمات پیش‌فرض ویدیو و پردازش ذخیره شد.',
            'settings' => $settings,
        ]);
    }

    public function watermarkImage()
    {
        $settings = $this->videoSettings->get();
        $path = $settings['default_watermark_image_path'] ?? null;
        if (! $path || ! Storage::disk('local')->exists($path)) {
            abort(404, 'Watermark image not found.');
        }

        return Storage::disk('local')->response($path);
    }

    private function assertCanManageSettings(Request $request): void
    {
        $user = $request->user();
        if (! $user) {
            abort(401);
        }

        if ($user->isSuperUser() || $user->hasPermissionName('video.settings.update')) {
            return;
        }

        $scope = ContentScope::for($user);
        if ($scope->viewScope('courses') === ContentScope::ANY) {
            return;
        }

        abort(403, 'فقط مدیر کل یا مدیر بخش دوره‌ها می‌تواند تنظیمات پیش‌فرض ویدیو را تغییر دهد.');
    }
}
