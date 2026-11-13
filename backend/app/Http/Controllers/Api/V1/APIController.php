<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Traits\ApiResponses;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

/**
 * Base class of the version 1 API controllers; shared helpers live here.
 */
abstract class APIController extends Controller
{
    use ApiResponses, AuthorizesRequests;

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

    /**
     * Asks the policy whether the signed-in user may do $ability on $target, answering true or false instead of
     * throwing: isAble('update', $proposal) calls V1\ProposalPolicy::update(). A refusal is written to the audit log,
     * like every other blocked attempt.
     *
     * @param  mixed  $target  a model, a model class, or [model class, extra policy arguments...]
     */
    public function isAble(string $ability, mixed $target): bool
    {
        try {
            $this->authorize($ability, $target);

            return true;
        } catch (AuthorizationException) {
            Audit::log('access_denied', request()->method().' '.request()->path()." ({$ability})");

            return false;
        }
    }
}
