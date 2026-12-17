<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\DocumentCategory;
use App\Models\Reference;
use App\Rules\LibraryFile;
use App\Rules\UniqueName;
use App\Services\Access\UserPermissions;
use App\Services\Library\DocumentAccess;
use App\Services\Library\LibraryAccess;
use App\Services\Notifications\UserAlerts;
use App\Support\FileHash;
use App\Support\WriteGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class DocumentController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->input('search');
        $categorySearch = $request->input('categorySearch');
        $permissions = app(UserPermissions::class);
        $user = Auth::user();
        $regionalRegionCode = $permissions->shouldScopeToRegion($user)
            ? $permissions->regionCodeFor($user)
            : null;
        $audienceOptions = app(LibraryAccess::class)->options($regionalRegionCode);

        return Inertia::render('Web/documentPage', [
            'documents' => Document::with(['category:id,name', 'targets'])
                ->tap(fn ($query) => app(DocumentAccess::class)->visibleTo($query, $user))
                ->when($search, function ($query, $search) {
                    $query->where(function ($q) use ($search) {
                        $q->where('title', 'ILIKE', "%{$search}%")
                            ->orWhere('description', 'ILIKE', "%{$search}%")
                            ->orWhere('original_filename', 'ILIKE', "%{$search}%");
                    });
                })
                ->latest()
                ->paginate(10)
                ->withQueryString(),
            'categories' => DocumentCategory::orderBy('sort_order')
                ->orderBy('name')
                ->when($categorySearch, function ($query, $categorySearch) {
                    $query->where(function ($q) use ($categorySearch) {
                        $q->where('name', 'ILIKE', "%{$categorySearch}%")
                            ->orWhere('description', 'ILIKE', "%{$categorySearch}%");
                    });
                })
                ->paginate(10)
                ->withQueryString(),
            'categoryOptions' => DocumentCategory::where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name']),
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
            $response = WriteGuard::transaction('document-library', function () use ($request, &$savedPath) {
                $data = $this->validateDocument($request);
                $targets = app(LibraryAccess::class)->authorizeTargets($data['targets'] ?? [], Auth::user());
                $file = $request->file('file');
                $fileHash = FileHash::uploadedFile($file);

                if (Document::where('file_hash', $fileHash)->exists()) {
                    return back()->with('flash', [
                        'status' => 'info',
                        'title' => 'Document Already Uploaded',
                        'message' => 'This exact document file already exists in the library.',
                    ]);
                }

                $path = $savedPath = $file->store('documents', 'sensitive');

                $document = Document::create([
                    'document_category_id' => $data['category_id'] ?? null,
                    'title' => $data['title'],
                    'description' => $data['description'] ?? null,
                    'file_path' => $path,
                    'original_filename' => $file->getClientOriginalName(),
                    'file_hash' => $fileHash,
                    'mime_type' => $file->getMimeType(),
                    'file_size' => $file->getSize(),
                    'is_active' => $request->boolean('is_active'),
                    'published_at' => $request->boolean('publish_now') ? now() : null,
                    'uploaded_by' => Auth::id(),
                ]);

                $this->syncTargets($document, $targets);
                app(UserAlerts::class)->notifyRegionalAndScholarshipStaff(
                    'downloadable_added',
                    'New downloadable added',
                    "{$document->title} was added to the document library.",
                    '/documents',
                    'documents',
                    $document->id,
                    Auth::id()
                );

                return back()->with('flash', [
                    'status' => 'success',
                    'title' => 'Document Uploaded',
                    'message' => 'The document is now available based on its selected audience.',
                ]);
            });
        } catch (\Throwable $exception) {
            if ($savedPath) {
                Storage::disk('sensitive')->delete($savedPath);
            }
            throw $exception;
        }

        return $response;
    }

    public function update(Request $request, Document $document)
    {
        $savedPath = null;
        $oldPath = $document->file_path;
        try {
            $response = WriteGuard::transaction('document-library', function () use ($request, $document, &$savedPath, &$oldPath) {
                $document->refresh();
                $oldPath = $document->file_path;
                app(DocumentAccess::class)->authorize($document, $request->user());
                $data = $this->validateDocument($request, $document);

                $targets = app(LibraryAccess::class)->authorizeTargets($data['targets'] ?? [], Auth::user());
                $payload = [
                    'document_category_id' => $data['category_id'] ?? null,
                    'title' => $data['title'],
                    'description' => $data['description'] ?? null,
                    'is_active' => $request->boolean('is_active'),
                    'published_at' => $request->boolean('publish_now')
                        ? ($document->published_at ?? now())
                        : null,
                    'updated_by' => Auth::id(),
                ];

                if ($request->hasFile('file')) {
                    $file = $request->file('file');
                    $fileHash = FileHash::uploadedFile($file);

                    if (Document::where('file_hash', $fileHash)->whereKeyNot($document->id)->exists()) {
                        return back()->with('flash', [
                            'status' => 'info',
                            'title' => 'Document Already Uploaded',
                            'message' => 'This exact document file already exists in the library.',
                        ]);
                    }

                    $payload = array_merge($payload, [
                        'file_path' => $savedPath = $file->store('documents', 'sensitive'),
                        'original_filename' => $file->getClientOriginalName(),
                        'file_hash' => $fileHash,
                        'mime_type' => $file->getMimeType(),
                        'file_size' => $file->getSize(),
                    ]);
                }

                $document->update($payload);
                $this->syncTargets($document, $targets);
                app(UserAlerts::class)->notifyRegionalAndScholarshipStaff(
                    'downloadable_updated',
                    'Downloadable updated',
                    "{$document->title} was updated in the document library.",
                    '/documents',
                    'documents',
                    $document->id,
                    Auth::id()
                );

                return back()->with('flash', [
                    'status' => 'success',
                    'title' => 'Document Updated',
                    'message' => 'The document details and availability were updated.',
                ]);
            });
        } catch (\Throwable $exception) {
            if ($savedPath) {
                Storage::disk('sensitive')->delete($savedPath);
            }
            throw $exception;
        }
        if ($savedPath && $oldPath) {
            Storage::disk('sensitive')->delete($oldPath);
        }

        return $response;
    }

    public function destroy(Document $document)
    {
        app(DocumentAccess::class)->authorize($document, Auth::user());
        $document->delete();

        return back()->with('flash', [
            'status' => 'success',
            'title' => 'Document Deleted',
            'message' => 'The document was removed from the list.',
        ]);
    }

    public function storeCategory(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', new UniqueName('document_categories')],
            'description' => ['nullable', 'string', 'max:200'],
            'is_active' => ['boolean'],
        ]);

        DocumentCategory::create([
            ...$data,
            'sort_order' => 0,
            'is_active' => $request->boolean('is_active'),
            'created_by' => Auth::id(),
        ]);

        return back()->with('flash', [
            'status' => 'success',
            'title' => 'Category Created',
            'message' => 'The document category has been added.',
        ]);
    }

    public function updateCategory(Request $request, DocumentCategory $category)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', new UniqueName('document_categories', $category->id)],
            'description' => ['nullable', 'string', 'max:200'],
            'is_active' => ['boolean'],
        ]);

        $category->update([
            ...$data,
            'is_active' => $request->boolean('is_active'),
            'updated_by' => Auth::id(),
        ]);

        return back()->with('flash', [
            'status' => 'success',
            'title' => 'Category Updated',
            'message' => 'The document category has been updated.',
        ]);
    }

    public function destroyCategory(DocumentCategory $category)
    {
        $category->delete();

        return back()->with('flash', [
            'status' => 'success',
            'title' => 'Category Deleted',
            'message' => 'The document category has been removed.',
        ]);
    }

    public function publicIndex(Request $request)
    {
        $documents = Document::with('category:id,name')
            ->where('is_active', true)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now())
            ->tap(fn ($query) => app(DocumentAccess::class)->visibleTo($query, $request->user()))
            ->latest('published_at')
            ->get()
            ->map(fn ($document) => [
                'id' => $document->id,
                'title' => $document->title,
                'description' => $document->description,
                'category' => $document->category?->name,
                'original_filename' => $document->original_filename,
                'mime_type' => $document->mime_type,
                'file_size' => $document->file_size,
                'published_at' => $document->published_at?->toDateTimeString(),
                'preview_url' => route('documents.preview', $document),
                'download_url' => route('documents.download', $document),
            ]);

        return response()->json($documents);
    }

    public function download(Document $document)
    {
        app(DocumentAccess::class)->authorize($document, Auth::user());
        abort_unless(Storage::disk('sensitive')->exists($document->file_path), 404);

        return Storage::disk('sensitive')->download($document->file_path, $document->original_filename, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function preview(Document $document)
    {
        app(DocumentAccess::class)->authorize($document, Auth::user());
        abort_unless(Storage::disk('sensitive')->exists($document->file_path), 404);

        $safeToPreview = in_array($document->mime_type, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true);

        return Storage::disk('sensitive')->response($document->file_path, $document->original_filename, [
            'Content-Type' => $document->mime_type ?: 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], $safeToPreview ? 'inline' : 'attachment');
    }

    private function validateDocument(Request $request, ?Document $document = null): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:200'],
            'category_id' => ['nullable', 'exists:document_categories,id'],
            'is_active' => ['boolean'],
            'publish_now' => ['boolean'],
            'file' => ['bail', $document ? 'nullable' : 'required', 'file', 'max:20480', new LibraryFile],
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

    private function syncTargets(Document $document, array $targets): void
    {
        $document->targets()->delete();

        collect($targets)
            ->filter(fn ($target) => ($target['target_type'] ?? null) === 'all' || filled($target['target_id'] ?? null))
            ->unique(fn ($target) => ($target['target_type'] ?? '').':'.($target['target_id'] ?? ''))
            ->each(fn ($target) => $document->targets()->create([
                'target_type' => $target['target_type'],
                'target_id' => $target['target_type'] === 'all' ? null : (string) $target['target_id'],
            ]));
    }
}
