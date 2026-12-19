<?php

namespace App\Http\Resources;

use App\Models\MalaysiaAgent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MalaysiaAgent
 */
class MalaysiaAgentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'phone' => $this->phone,
            'address' => $this->address,
            'notes' => $this->notes,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * The short shape embedded in payments.
     *
     * @return array{id: int, code: string, name: string, phone: string|null}
     */
    public static function summary(MalaysiaAgent $agent): array
    {
        return ['id' => $agent->id, 'code' => $agent->code, 'name' => $agent->name, 'phone' => $agent->phone];
    }
}
