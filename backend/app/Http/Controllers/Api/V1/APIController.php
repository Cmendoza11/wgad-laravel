<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Traits\ApiResponses;

/**
 * Base class of the version 1 API controllers; shared helpers live here.
 */
abstract class APIController extends Controller
{
    use ApiResponses;

    /**
     * Whether the client asked for a relationship: /proposals/5?include=proponent,office makes include('office') true.
     */
    public function include(string $relationship): bool
    {
        $param = request()->query('include');

        if (! is_string($param)) {
            return false;
        }

        $includeValues = array_map('trim', explode(',', strtolower($param)));

        return in_array(strtolower($relationship), $includeValues, true);
    }
}
