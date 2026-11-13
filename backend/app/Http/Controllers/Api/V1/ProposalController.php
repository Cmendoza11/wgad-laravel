<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Proposal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

/**
 * Version 1 of the proposals API (/api/v1/proposals), for API clients such as Postman or a mobile app.
 * The React app keeps using its own session-based routes in routes/api.php.
 */
class ProposalController extends Controller
{
    /**
     * GET /api/v1/proposals: the proposals the signed-in user may see (pagination and filters come later).
     *
     * @return Collection<int, Proposal>
     */
    public function index(Request $request): Collection
    {
        return Proposal::visibleTo($request->user())->latest('id')->get();
    }
}
