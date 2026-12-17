<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Web\GeolocationRequest;
use App\Imports\GeolocationImport;
use App\Models\Geolocation;
use App\Models\GeolocationFile;
use App\Support\FileHash;
use App\Support\WriteGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

class GeolocationController extends Controller
{
    public function index()
    {
        return Inertia::render('Web/geolocationPage', [
            'locations' => Geolocation::paginate(10)->toArray(),
        ]);
    }

    public function store(GeolocationRequest $r)
    {
        return WriteGuard::transaction('geolocation-import', function () use ($r) {
            $data = $r->validated();
            $file = $data['files'][0];
            $fileHash = FileHash::uploadedFile($file);

            if (GeolocationFile::where('file_hash', $fileHash)->exists()) {
                return redirect()->back()->with('flash', [
                    'status' => 'info',
                    'title' => 'Geolocation File Already Imported',
                    'message' => 'This exact geolocation file was already processed, so it was not imported again.',
                ]);
            }

            $path = null;
            try {

                DB::transaction(function () use ($file, $fileHash, &$path) {

                    Excel::import(new GeolocationImport, $file);

                    $path = $file->storeAs(
                        'imports/locations',
                        $fileHash.'.'.$file->getClientOriginalExtension(),
                        'sensitive'
                    );

                    GeolocationFile::create([
                        'filename' => $file->getClientOriginalName(),
                        'path' => $path,
                        'created_by' => Auth::user()->profile->fullname,
                        'file_hash' => $fileHash,
                    ]);
                });

                return redirect()->back()->with('flash', [
                    'status' => 'success',
                    'title' => 'Excel Data save',
                    'message' => 'Excel data save successfully!',
                ]);
            } catch (\Throwable $e) {
                if ($path) {
                    Storage::disk('sensitive')->delete($path);
                }
                report($e);

                return redirect()->back()->with('flash', [
                    'status' => 'error',
                    'title' => 'Import Failed',
                    'message' => 'The location import could not be completed. Reload and try again, or contact support.',
                ]);
            }
        });
    }
}
