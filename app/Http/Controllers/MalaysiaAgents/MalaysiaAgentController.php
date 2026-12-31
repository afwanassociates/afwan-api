<?php

namespace App\Http\Controllers\MalaysiaAgents;

use App\Http\Controllers\Controller;
use App\Http\Requests\MalaysiaAgents\StoreMalaysiaAgentRequest;
use App\Http\Requests\MalaysiaAgents\UpdateMalaysiaAgentRequest;
use App\Http\Resources\MalaysiaAgentResource;
use App\Models\MalaysiaAgent;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The Malaysia agents page (the accounts team) and the cash payment dropdown. Agents are
 * never deleted: deactivate one.
 */
class MalaysiaAgentController extends Controller
{
    /**
     * Every agent, active and inactive.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('manage', MalaysiaAgent::class);

        $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $search = trim((string) $request->input('q'));

        $agents = MalaysiaAgent::query()
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('name', 'like', Like::contains($search))
                ->orWhere('code', 'like', Like::contains($search))
                ->orWhere('phone', 'like', Like::contains($search))))
            ->when($request->has('is_active'), fn (Builder $q) => $q->where('is_active', $request->boolean('is_active')))
            ->orderBy('code')
            ->get();

        return MalaysiaAgentResource::collection($agents);
    }

    /**
     * Up to 20 active agents matching the search (the cash payment dropdown).
     */
    public function lookup(Request $request): JsonResponse
    {
        Gate::authorize('lookup', MalaysiaAgent::class);

        $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:100']]);
        $search = trim((string) $request->input('q'));

        $agents = MalaysiaAgent::query()
            ->active()
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('name', 'like', Like::contains($search))
                ->orWhere('code', 'like', Like::contains($search))
                ->orWhere('phone', 'like', Like::contains($search))))
            ->orderBy('code')
            ->limit(20)
            ->get()
            ->map(fn (MalaysiaAgent $agent) => MalaysiaAgentResource::summary($agent));

        return response()->json(['data' => $agents]);
    }

    public function store(StoreMalaysiaAgentRequest $request): MalaysiaAgentResource
    {
        Gate::authorize('create', MalaysiaAgent::class);

        $agent = DB::transaction(function () use ($request) {
            $agent = new MalaysiaAgent($request->validated());
            $agent->is_active = true;
            $agent->created_by = $request->user()->id;
            $agent->save();

            return $agent;
        });

        return new MalaysiaAgentResource($agent);
    }

    public function update(UpdateMalaysiaAgentRequest $request, MalaysiaAgent $malaysiaAgent): MalaysiaAgentResource
    {
        Gate::authorize('update', $malaysiaAgent);

        $malaysiaAgent->fill($request->safe()->except('is_active'));
        if ($request->has('is_active')) {
            $malaysiaAgent->is_active = $request->boolean('is_active');
        }
        $malaysiaAgent->save();

        return new MalaysiaAgentResource($malaysiaAgent);
    }
}
