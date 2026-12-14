<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\Scholar\Requests\SubmissionPages;
use Illuminate\Http\Request;

class ScholarSubmissionController extends Controller
{
    public function index(Request $request)
    {
        return app(SubmissionPages::class)->index($request);
    }

    public function profileRequests(Request $request)
    {
        return app(SubmissionPages::class)->profileRequestsIndex($request);
    }

    public function landbankRequests(Request $request)
    {
        return app(SubmissionPages::class)->landbankRequestsIndex($request);
    }
}
