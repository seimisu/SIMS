<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Reference;
use App\Models\VideoResource;
use App\Services\Access\UserPermissions;
use App\Services\Library\LibraryAccess;
use App\Services\Notifications\UserAlerts;
use App\Support\FileHash;
use App\Support\WriteGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class VideoResourceController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->input('search');
        $permissions = app(UserPermissions::class);
        $user = Auth::user();
        $regionalRegionCode = $permissions->shouldScopeToRegion($user)
            ? $permissions->regionCodeFor($user)
            : null;
        $audienceOptions = app(LibraryAccess::class)->options($regionalRegionCode);

        return Inertia::render('Web/videoResourcePage', [
            'resources' => VideoResource::with('targets')
                ->when($search, function ($query, $search) {
                    $query->where(function ($q) use ($search) {
                        $q->where('title', 'ILIKE', "%{$search}%")
                            ->orWhere('description', 'ILIKE', "%{$search}%")
                            ->orWhere('video_url', 'ILIKE', "%{$search}%");
                    });
                })
                ->latest()
                ->paginate(10)
                ->through(fn ($resource) => [
                    'id' => $resource->id,
                    'title' => $resource->title,
                    'description' => $resource->description,
                    'video_url' => $resource->video_url,
                    'thumbnail_url' => $this->thumbnailUrl($resource),
                    'is_active' => $resource->is_active,
                    'published_at' => $resource->published_at,
                    'targets' => $resource->targets,
                ])
                ->withQueryString(),
            'regionOptions' => $audienceOptions['regions'],
            'schoolOptions' => $audienceOptions['schools'],
            'scholarshipOptions' => Reference::where('is_active', true)
                ->where('is_delete', false)
                ->where('classification', 'Scholarship')
                ->where('type', 'Category')
                ->whereIn('name', ['RA 7687', 'MERIT', 'RA 10612'])
                ->orderByRaw("CASE name WHEN 'RA 7687' THEN 1 WHEN 'MERIT' THEN 2 WHEN 'RA 10612' THEN 3 ELSE 4 END")
                ->get(['id', 'name']),
            'programOptions' => Reference::where('is_active', true)
                ->where('is_delete', false)
                ->where('classification', 'Type')
                ->where('type', 'Category')
                ->whereIn('name', ['Undergraduate', 'JLSS'])
                ->orderByRaw("CASE name WHEN 'Undergraduate' THEN 1 WHEN 'JLSS' THEN 2 ELSE 3 END")
                ->get(['id', 'name']),
            'targetingScope' => [
                'is_region_locked' => (bool) $regionalRegionCode,
                'region' => $regionalRegionCode ? $audienceOptions['regions']->first() : null,
            ],
        ]);
    }

    public function store(Request $request)
    {
        $savedPath = null;
        try {
            $response = WriteGuard::transaction('video-library', function () use ($request, &$savedPath) {
                $data = $this->validateResource($request);
                $targets = app(LibraryAccess::class)->authorizeTargets($data['targets'] ?? [], Auth::user());
                $thumbnail = $request->file('thumbnail');
                $thumbnailHash = $thumbnail ? FileHash::uploadedFile($thumbnail) : null;
                $thumbnailPath = $savedPath = $thumbnail ? $thumbnail->store('video-thumbnails', 'public') : null;

                $resource = VideoResource::create([
                    'title' => $data['title'],
                    'description' => $data['description'] ?? null,
                    'video_url' => $data['video_url'],
                    'thumbnail_url' => $data['thumbnail_url'] ?? null,
                    'thumbnail_path' => $thumbnailPath,
                    'thumbnail_hash' => $thumbnailHash,
                    'is_active' => $request->boolean('is_active'),
                    'published_at' => $request->boolean('publish_now') ? now() : null,
                    'created_by' => Auth::id(),
                ]);

                $this->syncTargets($resource, $targets);
                app(UserAlerts::class)->notifyRegionalAndScholarshipStaff(
                    'video_added',
                    'New video added',
                    "{$resource->title} was added to the video library.",
                    '/video-resources',
                    'video_resources',
                    $resource->id
                );

                return back()->with('flash', [
                    'status' => 'success',
                    'title' => 'Video Resource Created',
                    'message' => 'The video resource is now available based on its selected audience.',
                ]);
            });
        } catch (\Throwable $exception) {
            if ($savedPath) {
                Storage::disk('public')->delete($savedPath);
            }
            throw $exception;
        }

        return $response;
    }

    public function update(Request $request, VideoResource $videoResource)
    {
        $savedPath = null;
        $oldPath = $videoResource->thumbnail_path;
        try {
            $response = WriteGuard::transaction('video-library', function () use ($request, $videoResource, &$savedPath, &$oldPath) {
                $videoResource->refresh();
                $oldPath = $videoResource->thumbnail_path;
                $data = $this->validateResource($request);
                $targets = app(LibraryAccess::class)->authorizeTargets($data['targets'] ?? [], Auth::user());
                $payload = [
                    'title' => $data['title'],
                    'description' => $data['description'] ?? null,
                    'video_url' => $data['video_url'],
                    'thumbnail_url' => $data['thumbnail_url'] ?? null,
                    'is_active' => $request->boolean('is_active'),
                    'published_at' => $request->boolean('publish_now')
                        ? ($videoResource->published_at ?? now())
                        : null,
                    'updated_by' => Auth::id(),
                ];

                if ($request->hasFile('thumbnail')) {

                    $thumbnail = $request->file('thumbnail');
                    $payload['thumbnail_path'] = $savedPath = $thumbnail->store('video-thumbnails', 'public');
                    $payload['thumbnail_hash'] = FileHash::uploadedFile($thumbnail);
                }

                $videoResource->update($payload);

                $this->syncTargets($videoResource, $targets);
                app(UserAlerts::class)->notifyRegionalAndScholarshipStaff(
                    'video_updated',
                    'Video updated',
                    "{$videoResource->title} was updated in the video library.",
                    '/video-resources',
                    'video_resources',
                    $videoResource->id
                );

                return back()->with('flash', [
                    'status' => 'success',
                    'title' => 'Video Resource Updated',
                    'message' => 'The video resource details and availability were updated.',
                ]);
            });
        } catch (\Throwable $exception) {
            if ($savedPath) {
                Storage::disk('public')->delete($savedPath);
            }
            throw $exception;
        }
        if ($savedPath && $oldPath) {
            Storage::disk('public')->delete($oldPath);
        }

        return $response;
    }

    public function destroy(VideoResource $videoResource)
    {
        $videoResource->delete();

        return back()->with('flash', [
            'status' => 'success',
            'title' => 'Video Resource Deleted',
            'message' => 'The video resource was removed from the list.',
        ]);
    }

    public function publicIndex(Request $request)
    {
        $resources = VideoResource::where('is_active', true)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now())
            ->tap(fn ($query) => app(LibraryAccess::class)->applyPublicVisibility($query, $request))
            ->latest('published_at')
            ->get()
            ->map(fn ($resource) => [
                'id' => $resource->id,
                'title' => $resource->title,
                'description' => $resource->description,
                'video_url' => $resource->video_url,
                'thumbnail_url' => $this->thumbnailUrl($resource),
                'published_at' => $resource->published_at?->toDateTimeString(),
            ]);

        return response()->json($resources);
    }

    private function validateResource(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:200'],
            'video_url' => ['required', 'url:http,https', 'max:2048'],
            'thumbnail_url' => ['nullable', 'url:http,https', 'max:2048'],
            'thumbnail' => ['nullable', 'image', 'max:5120'],
            'is_active' => ['boolean'],
            'publish_now' => ['boolean'],
            'targets' => ['required', 'array', 'min:1'],
            'targets.*.target_type' => ['required', Rule::in(['all', 'region', 'scholarship_program', 'program', 'school'])],
            'targets.*.target_id' => ['nullable', 'string', 'max:255'],
        ], [
            'title.max' => 'Please shorten the title.',
            'description.max' => 'Please shorten the description.',
            'video_url.max' => 'Please use a shorter video link.',
            'thumbnail_url.max' => 'Please use a shorter preview image link.',
            'targets.*.target_id.max' => 'The selected audience is invalid.',
        ]);
    }

    private function syncTargets(VideoResource $resource, array $targets): void
    {
        $resource->targets()->delete();

        collect($targets)
            ->filter(fn ($target) => ($target['target_type'] ?? null) === 'all' || filled($target['target_id'] ?? null))
            ->unique(fn ($target) => ($target['target_type'] ?? '').':'.($target['target_id'] ?? ''))
            ->each(fn ($target) => $resource->targets()->create([
                'target_type' => $target['target_type'],
                'target_id' => $target['target_type'] === 'all' ? null : (string) $target['target_id'],
            ]));
    }

    private function thumbnailUrl(VideoResource $resource): ?string
    {
        if ($resource->thumbnail_path) {
            return Storage::disk('public')->url($resource->thumbnail_path);
        }

        return $resource->thumbnail_url;
    }
}
