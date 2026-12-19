<?php

namespace App\Models\Concerns;

use App\Enums\EditRequestStatus;
use App\Models\EntryEditRequest;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * An approved cash entry that may be corrected through an edit request
 * (App\Services\EntryEdits).
 */
trait HasEditRequests
{
    /**
     * @return MorphMany<EntryEditRequest, $this>
     */
    public function editRequests(): MorphMany
    {
        return $this->morphMany(EntryEditRequest::class, 'entry');
    }

    /**
     * The request still open (requested, allowed or waiting approval), if any.
     *
     * @return MorphOne<EntryEditRequest, $this>
     */
    public function openEditRequest(): MorphOne
    {
        return $this->morphOne(EntryEditRequest::class, 'entry')
            ->ofMany(['id' => 'max'], fn ($query) => $query->whereIn('status', EditRequestStatus::open()));
    }
}
