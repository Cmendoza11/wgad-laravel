<?php

namespace App\Http\Controllers;

use App\Models\Office;
use Illuminate\Http\JsonResponse;

class OfficeController extends Controller
{
    /**
     * Active colleges and offices, for the registration, profile and proposal forms.
     */
    public function index(): JsonResponse
    {
        return response()->json([
            'offices' => Office::active()->get(['id', 'name', 'code']),
        ]);
    }
}
